# VideoShare

Página mínima para compartir vídeos MP4 protegidos con contraseña. PHP puro, sin base de
datos ni dependencias: un `index.php`, un `.htaccess` y una carpeta de datos fuera del docroot.

Quien entra en `https://<dominio>/mivideo` ve un formulario de contraseña y, si acierta, el
reproductor. Funciona en navegadores de escritorio y móviles, incluido Safari en iPhone.

## Estructura

```
public/          ← docroot del dominio
  index.php
  .htaccess
  robots.txt
datos/           ← fuera del docroot; su contenido no va al repositorio
  videos.csv
  mivideo.mp4
```

## Añadir un vídeo

1. Sube el fichero a `datos/` con un nombre de letras, números, `-` o `_` y extensión `.mp4`
   (por ejemplo `mivideo.mp4`). Mejor por SFTP o FTP si pesa mucho.
2. Añade una línea a `datos/videos.csv` con el nombre sin extensión y la contraseña:

   ```
   mivideo,contraseña
   ```

   Vale coma o punto y coma (Excel en español guarda con `;`), en UTF-8 o en el formato por
   defecto de Excel. Las líneas que empiezan por `#` se ignoran.
3. Comparte `https://<dominio>/mivideo` y la contraseña.

Para retirar un vídeo, borra su línea del CSV o el fichero. Si cambias la contraseña, los
accesos ya concedidos dejan de valer al momento. Un acceso dura 12 horas en ese navegador.

### Preparar el MP4 para móviles

Para que empiece a reproducirse sin descargarse entero y funcione en iPhone, el MP4 debe ir en
H.264 + AAC y con el índice al principio (`faststart`). Si no sabes cómo viene, conviértelo:

```
ffmpeg -i original.mov -c:v libx264 -pix_fmt yuv420p -crf 23 -c:a aac -b:a 128k -movflags +faststart mivideo.mp4
```

## Despliegue en Plesk

1. Crea el subdominio con PHP 7.4 o superior.
2. Despliega el repositorio (Git de Plesk o subiendo los ficheros) y apunta el **docroot** a
   la carpeta `public/`. Así `datos/` queda fuera del docroot y no se puede descargar.
3. Sube los vídeos y `videos.csv` a `datos/` y comprueba que PHP puede leerlos.
4. Activa el certificado SSL del subdominio.

La carpeta de datos se puede mover a otro sitio definiendo la variable de entorno
`VIDEOSHARE_DATOS` con su ruta completa.

Si el hosting sirve PHP solo con nginx (sin Apache, y por tanto sin `.htaccess`), añade en las
directivas adicionales de nginx:

```
location / { try_files $uri /index.php$is_args$args; }
```

## Cómo funciona

- `/{nombre}` busca el nombre en `videos.csv`. Al acertar la contraseña deja una cookie con
  un token firmado (HMAC con la propia contraseña como clave) que caduca a las 12 horas.
- `/{nombre}/video?t=<token>` sirve el MP4 desde PHP con soporte de `Range`. Safari en iOS no
  reproduce si el servidor no responde con `206 Partial Content`. El token va en la URL para no
  depender de que el reproductor envíe cookies.
- Cuando el navegador pide un rango abierto (`bytes=N-`), la respuesta se corta en trozos de
  4 MB. Así un vídeo en pausa no deja un proceso PHP ocupado; el navegador pide el resto solo.

No pretende ser un sistema seguro de distribución: quien tenga la contraseña puede descargar
el vídeo. Para uso puntual basta.

## Probar en local

```
# copia un mp4 a datos/mivideo.mp4 y crea datos/videos.csv con «mivideo,prueba»
php -S 127.0.0.1:8099 -t public public/index.php
```

Y abre `http://127.0.0.1:8099/mivideo`.
