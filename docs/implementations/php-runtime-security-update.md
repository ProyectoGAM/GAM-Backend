# Actualización de seguridad de PHP en Docker

PHP 8.5.12 corrigió CVE-2026-109618 y CVE-2026-109619, dos vulnerabilidades críticas que pueden permitir ejecución remota de código sin autenticación. La base actual de desarrollo y producción es la imagen oficial `php:8.5.13-fpm-alpine3.24`, fijada por digest en el `Dockerfile`. [Aviso oficial de PHP 8.5.12](https://www.php.net/releases/8_5_12.php)

CI y el despliegue toman la versión del mismo `Dockerfile`. La actualización se aplica al reconstruir y recrear los servicios PHP. El cambio no requiere migraciones ni modifica el contrato HTTP.

La actualización a 8.5.12 se verificó en Compose local en la API, las colas, el planificador y el monitor. El endpoint de salud respondió a través del gateway y pasaron 30 pruebas de autenticación, PIN y clientes en PostgreSQL aislado. La imagen de producción se construyó localmente y pasó `php-fpm -t`.

## Instalación de PhpRedis

La etapa `phpredis-source` obtiene el commit oficial de PhpRedis 6.3.0 con su submódulo `liblzf`. BuildKit monta ese checkout durante la compilación de `php-base`. Así, una compilación limpia puede obtener la extensión aunque PECL devuelva un error al servir su archivo. La ruta local del instalador usa los archivos que requiere `package.xml`. [Release oficial de PhpRedis](https://github.com/phpredis/phpredis/releases/tag/6.3.0) · [Referencias Git en Dockerfile](https://docs.docker.com/reference/dockerfile/#adding-files-from-a-git-repository)

La imagen local de la etapa `development` se reconstruyó en Alpine. En un contenedor de esa imagen, `php --ri redis` confirmó PhpRedis 6.3.0 y la compresión LZF, Zstandard y LZ4.

## Verificación de diciembre de 2026

Actualizamos Laravel a 13.45.0 y fijamos mínimos para BusyBox, OpenSSL y libxml2 donde forman parte del runtime. Compose construye Redis desde su imagen oficial fijada por digest y actualiza sus paquetes Alpine, con el mismo puerto interno, autenticación y volumen de datos. El release debe construir las imágenes con `RELEASE_SHA` y recrear los servicios. La actualización de paquetes no modifica datos ni contratos HTTP.

El mismo corte actualiza Livewire a 4.4.8 y `symfony/yaml` a 8.1.11. La comprobación de Composer se hace sobre el lockfile que se usa para compilar el runtime.
