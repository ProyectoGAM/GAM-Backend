# Respaldos locales de GAM

El servicio `scheduler` ejecuta `app:backup-local` a las 02:00 de `America/Montevideo` en producción. Spatie genera un ZIP con el esquema y los datos de la conexión `pgsql` y los adjuntos de `storage/app/private` y `storage/app/public`, incluidos los comprobantes de combustible y los documentos de vehículos y mantenimiento. Se excluye `storage/app/private/report-exports`; los archivos de entorno, los logs, la caché y los ZIP anteriores quedan fuera de los directorios de origen. Si durante la comprobación previa se detecta un enlace que apunta fuera de los directorios de adjuntos, el comando cancela el respaldo. Los adjuntos se leen del disco en vivo: no corresponden a una instantánea atómica con el dump PostgreSQL.

Los ZIP se guardan en `GAM/` dentro del volumen privado `backup-data`, montado en el Scheduler en `/var/www/html/storage/app/backups`. El volumen persiste al recrear el contenedor. La recuperación depende del disco de la VPS. Los respaldos usan un comando de consola y no agregan endpoints, migraciones ni permisos en GAM.

## Configuración

En producción, configurar `ADMIN_EMAIL` y el transporte real de Laravel en `.env.production`. Para SMTP se usa `MAIL_MAILER=smtp` y las variables `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` y `MAIL_FROM_ADDRESS` que correspondan al proveedor. `MAIL_MAILER=log` no entrega correo: escribe el mensaje si el canal de logs admite el nivel `debug`. El aviso `GAM: respaldo realizado` incluye el nombre del ZIP; si falla la generación o la publicación, el comando intenta enviar `GAM: fallo del respaldo local`.

| Variable | Valor inicial | Efecto |
| --- | --- | --- |
| `BACKUP_MAX_STORAGE_MB` | `1024` | Presupuesto en MiB para las copias conservadas. |
| `BACKUP_MIN_FREE_MB` | `512` | Margen en MiB que se suma al espacio estimado para generar el dump y el ZIP. |

Antes de generar el dump y el ZIP temporal, el comando comprueba que haya espacio para ambos y para el margen configurado. Valida que el ZIP del directorio temporal del volumen se pueda abrir y contenga el dump no vacío de `pgsql` antes de moverlo a `GAM/`. Los archivos temporales de una ejecución interrumpida quedan fuera de `GAM/` y se limpian en el siguiente intento.

Solo después de publicar, el comando considera los ZIP regulares de `GAM/` con nombres `AAAA-MM-DD-HH-MM-SS.zip` válidos en UTC. Conserva hasta siete copias recientes y el último respaldo publicado de cada uno de los dos meses calendario cerrados, según `America/Montevideo`. En diciembre selecciona octubre y noviembre; en enero, noviembre y diciembre. Si falta un mes, no busca un reemplazo más antiguo. Un ZIP que cumple ambas reglas se conserva y se cuenta una sola vez.

Primero se eliminan las copias fuera de ambas ventanas. Si el total todavía supera `BACKUP_MAX_STORAGE_MB`, se eliminan las copias exclusivamente mensuales, de la más antigua a la más nueva, y luego las recientes más antiguas si todavía falta espacio. El ZIP recién verificado se conserva aunque supere por sí solo el tope. Los nombres ajenos y los archivos en subdirectorios no forman parte de la rotación.

## Ejecución y verificación

Con el `RELEASE_SHA` del despliegue y `.env.production` disponibles, el mismo comando se puede ejecutar o inspeccionar desde el contenedor que monta el volumen.

```bash
docker compose --env-file .env.production -f compose.prod.yaml exec scheduler php artisan app:backup-local --no-interaction
docker compose --env-file .env.production -f compose.prod.yaml exec scheduler php artisan backup:list --no-interaction
```

`app:backup-local` es el único comando admitido para crear y rotar copias. `backup:list` solo sirve para inspeccionar el destino. No usar `backup:run` ni `backup:clean`: los comandos de Spatie modifican el volumen sin respetar el bloqueo ni las garantías de publicación y retención de GAM.

- Si el bloqueo del volumen está ocupado, la ejecución manual o programada informa `Hay un respaldo de GAM en ejecución.` y sale con código `0`, sin generar, rotar ni enviar correo.
- Si falta espacio o falla la generación, validación o publicación, el comando sale con código `1`, conserva las copias anteriores e intenta avisar a `ADMIN_EMAIL`.
- Si falla la limpieza después de publicar, el comando sale con código `1`, conserva el ZIP nuevo y advierte del fallo en el aviso de éxito. Si falla el envío, se registra el error y se conserva el ZIP sin cambiar el código de salida del respaldo. Si `ADMIN_EMAIL` no es válido, se registra una advertencia y no se envía correo.

Para comprobar la recuperación, usar un entorno aislado con PostgreSQL compatible. Extraer el ZIP, importar el SQL de `db-dumps/` en una base vacía con `psql -v ON_ERROR_STOP=1`, y colocar `private/` y `public/` dentro de `storage/app/`. Verificar datos de negocio y la descarga de un adjunto. Conservar por separado la configuración y los secretos del entorno necesarios para recuperar el servicio.

Las pruebas de backend ejecutan `app:backup-local` con `pg_dump` contra PostgreSQL aislado, leen el dump y los adjuntos del ZIP publicado y comprueban los avisos con el transporte de memoria. También prueban la retención, el bloqueo ocupado, el espacio insuficiente, el rechazo de un ZIP inválido y el fallo de correo. Para validar la recuperación, importar el dump en una base vacía y comprobar los datos; abrir el ZIP no sustituye esa prueba.
