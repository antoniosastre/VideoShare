<?php
/**
 * VideoShare: vídeos MP4 protegidos con contraseña.
 *
 * Rutas:
 *   GET  /{nombre}        formulario de contraseña, o el reproductor si ya se acertó
 *   POST /{nombre}        comprueba la contraseña
 *   GET  /{nombre}/video  el MP4, con soporte de Range (Safari en iOS lo exige)
 *
 * Los datos viven fuera del docroot, en la carpeta DATOS:
 *   DATOS/videos.csv      una línea por vídeo: nombre,contraseña
 *   DATOS/{nombre}.mp4    el vídeo
 */

declare(strict_types=1);

// Con el servidor de desarrollo de PHP, los ficheros reales (robots.txt) se sirven tal cual.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

define('DATOS', rtrim(getenv('VIDEOSHARE_DATOS') ?: dirname(__DIR__) . '/datos', '/\\'));
const VALIDEZ = 12 * 3600;          // segundos que dura el acceso tras acertar la contraseña
const TROZO_MAX = 4 * 1024 * 1024;  // tope por respuesta cuando el navegador pide un rango abierto

$ruta = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$partes = array_values(array_filter(explode('/', $ruta), 'strlen'));
$nombre = $partes[0] ?? '';
$accion = $partes[1] ?? '';

if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/', $nombre) || count($partes) > 2 || !in_array($accion, ['', 'video'], true)) {
    pagina_error(404, 'Aquí no hay nada.');
}

$clave = buscar_clave($nombre);
$fichero = DATOS . '/' . $nombre . '.mp4';
if ($clave === null || !is_file($fichero)) {
    pagina_error(404, 'Este vídeo no existe o ya no está disponible.');
}

if ($accion === 'video') {
    if (!token_valido($nombre, $clave, (string) ($_GET['t'] ?? ''))) {
        http_response_code(403);
        exit;
    }
    servir_video($fichero);
    exit;
}

$cookie = 'vs_' . $nombre;
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (hash_equals($clave, trim((string) ($_POST['clave'] ?? '')))) {
        setcookie($cookie, crear_token($nombre, $clave), [
            'expires' => time() + VALIDEZ,
            'path' => '/' . $nombre,
            'secure' => es_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        // Redirigir tras el POST evita el aviso de «reenviar formulario» al recargar.
        header('Location: /' . $nombre, true, 303);
        exit;
    }
    sleep(1); // frena un poco los intentos a ciegas
    $error = 'La contraseña no es correcta.';
}

if (token_valido($nombre, $clave, (string) ($_COOKIE[$cookie] ?? ''))) {
    // Token nuevo para el vídeo: así no caduca a mitad de reproducción.
    pagina_video($nombre, crear_token($nombre, $clave));
}
pagina_clave($nombre, $error);


// ---------------------------------------------------------------------------
// Datos

/** Devuelve la contraseña del vídeo según videos.csv, o null si no está. */
function buscar_clave(string $nombre): ?string
{
    $lineas = @file(DATOS . '/videos.csv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lineas === false) {
        return null;
    }
    foreach ($lineas as $linea) {
        $linea = trim(a_utf8(preg_replace('/^\xEF\xBB\xBF/', '', $linea)));
        if ($linea === '' || $linea[0] === '#') {
            continue;
        }
        // Coma o punto y coma: Excel en español guarda los CSV con «;».
        $comaEn = strpos($linea, ',');
        $puntoComaEn = strpos($linea, ';');
        $separador = ($puntoComaEn !== false && ($comaEn === false || $puntoComaEn < $comaEn)) ? ';' : ',';
        $campos = str_getcsv($linea, $separador, '"', '');
        if (count($campos) >= 2 && trim((string) $campos[0]) === $nombre) {
            $clave = trim((string) $campos[1]);
            return $clave === '' ? null : $clave;
        }
    }
    return null;
}

/** Si el CSV se guardó en Windows-1252 (Excel), lo pasa a UTF-8 para que la «ñ» case con la del navegador. */
function a_utf8(string $texto): string
{
    if (preg_match('//u', $texto)) {
        return $texto;
    }
    if (function_exists('mb_convert_encoding')) {
        return mb_convert_encoding($texto, 'UTF-8', 'Windows-1252');
    }
    return (string) @iconv('Windows-1252', 'UTF-8//IGNORE', $texto);
}


// ---------------------------------------------------------------------------
// Tokens de acceso: «caducidad.firma», firmados con la contraseña del vídeo.
// Si cambia la contraseña en el CSV, los tokens anteriores dejan de valer.

function crear_token(string $nombre, string $clave): string
{
    $caduca = time() + VALIDEZ;
    return $caduca . '.' . hash_hmac('sha256', $nombre . '|' . $caduca, $clave);
}

function token_valido(string $nombre, string $clave, string $token): bool
{
    $trozos = explode('.', $token, 2);
    if (count($trozos) !== 2 || !ctype_digit($trozos[0]) || (int) $trozos[0] < time()) {
        return false;
    }
    return hash_equals(hash_hmac('sha256', $nombre . '|' . $trozos[0], $clave), $trozos[1]);
}

function es_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}


// ---------------------------------------------------------------------------
// Vídeo

/**
 * Sirve el MP4 respetando la cabecera Range.
 * Safari en iOS empieza pidiendo «bytes=0-1» y sin una respuesta 206 exacta no reproduce.
 */
function servir_video(string $fichero): void
{
    $tamano = (int) filesize($fichero);
    $inicio = 0;
    $fin = $tamano - 1;
    $parcial = false;

    // Varios rangos o un formato raro: se ignora la cabecera y se sirve entero (lo permite el estándar).
    $rango = trim((string) ($_SERVER['HTTP_RANGE'] ?? ''));
    if (preg_match('/^bytes=(\d*)-(\d*)$/', $rango, $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') {
            // «bytes=-500»: los últimos 500 bytes
            $inicio = max(0, $tamano - (int) $m[2]);
        } else {
            $inicio = (int) $m[1];
            // Rango cerrado: se respeta tal cual. Rango abierto: se corta en TROZO_MAX para no
            // dejar un proceso PHP ocupado mientras el vídeo está en pausa; el navegador pide el resto.
            $fin = $m[2] !== '' ? min((int) $m[2], $tamano - 1) : min($inicio + TROZO_MAX - 1, $tamano - 1);
        }
        if ($inicio > $fin) {
            http_response_code(416);
            header("Content-Range: bytes */$tamano");
            return;
        }
        $parcial = true;
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    @ini_set('zlib.output_compression', 'Off');
    if (function_exists('apache_setenv')) {
        @apache_setenv('no-gzip', '1');
    }
    @set_time_limit(0);

    header('Content-Type: video/mp4');
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, max-age=3600');
    header('X-Accel-Buffering: no');
    header('X-Robots-Tag: noindex, nofollow');
    if ($parcial) {
        http_response_code(206);
        header("Content-Range: bytes $inicio-$fin/$tamano");
    }
    header('Content-Length: ' . ($fin - $inicio + 1));

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
        return;
    }

    $f = fopen($fichero, 'rb');
    fseek($f, $inicio);
    $quedan = $fin - $inicio + 1;
    while ($quedan > 0 && !connection_aborted()) {
        $trozo = fread($f, min(256 * 1024, $quedan));
        if ($trozo === false || $trozo === '') {
            break;
        }
        echo $trozo;
        flush();
        $quedan -= strlen($trozo);
    }
    fclose($f);
}


// ---------------------------------------------------------------------------
// Páginas

function e(string $texto): string
{
    return htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function titulo_de(string $nombre): string
{
    return str_replace(['-', '_'], ' ', $nombre);
}

function pagina_clave(string $nombre, string $error): void
{
    $aviso = $error !== '' ? '<p class="error" role="alert">' . e($error) . '</p>' : '';
    pagina(200, titulo_de($nombre), '
      <form class="caja" method="post" action="/' . e($nombre) . '">
        <h1>' . e(titulo_de($nombre)) . '</h1>
        <p>Este vídeo está protegido. Escribe la contraseña para verlo.</p>
        ' . $aviso . '
        <label for="clave">Contraseña</label>
        <input id="clave" name="clave" type="password" autocomplete="current-password"
               autocapitalize="off" autocorrect="off" spellcheck="false" required autofocus>
        <button type="submit">Ver vídeo</button>
      </form>');
}

function pagina_video(string $nombre, string $token): void
{
    $src = '/' . $nombre . '/video?t=' . rawurlencode($token);
    pagina(200, titulo_de($nombre), '
      <main class="video">
        <h1>' . e(titulo_de($nombre)) . '</h1>
        <video controls playsinline preload="metadata" controlslist="nodownload">
          <source src="' . e($src) . '" type="video/mp4">
          Tu navegador no puede reproducir este vídeo.
        </video>
      </main>');
}

function pagina_error(int $codigo, string $mensaje): void
{
    pagina($codigo, 'No disponible', '
      <div class="caja"><h1>No disponible</h1><p>' . e($mensaje) . '</p></div>');
}

/** Pinta la página completa y termina. */
function pagina(int $codigo, string $titulo, string $cuerpo): void
{
    http_response_code($codigo);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    echo '<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>' . e($titulo) . '</title>
  <style>
    :root { color-scheme: dark; }
    * { box-sizing: border-box; }
    body {
      margin: 0; min-height: 100vh; min-height: 100dvh;
      display: grid; place-items: center; padding: 16px;
      background: #0f1115; color: #e8e8ea;
      font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
    }
    h1 { font-size: 1.25rem; margin: 0 0 12px; font-weight: 600; }
    p { margin: 0 0 16px; color: #b4b6bd; }
    .caja {
      width: 100%; max-width: 380px; padding: 28px 24px;
      background: #181b22; border: 1px solid #262a33; border-radius: 14px;
    }
    label { display: block; font-size: .875rem; margin-bottom: 6px; color: #b4b6bd; }
    input {
      width: 100%; padding: 12px 14px; margin-bottom: 16px;
      font-size: 16px; /* 16px o más: iOS no hace zoom al enfocar */
      color: inherit; background: #0f1115; border: 1px solid #333846; border-radius: 10px;
    }
    input:focus { outline: 2px solid #4c8dff; outline-offset: 1px; border-color: transparent; }
    button {
      width: 100%; padding: 12px; font-size: 16px; font-weight: 600; cursor: pointer;
      color: #fff; background: #2f6fed; border: 0; border-radius: 10px;
    }
    button:hover { background: #2a63d4; }
    .error { color: #ff8a80; }
    .video { width: 100%; max-width: 1200px; }
    video { display: block; width: 100%; max-height: 80vh; max-height: 80dvh; background: #000; border-radius: 10px; }
  </style>
</head>
<body>' . $cuerpo . '
</body>
</html>
';
    exit;
}
