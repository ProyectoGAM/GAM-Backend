# Respaldos locales de GAM

El servicio `scheduler` ejecuta `app:backup-local` a las 02:00 de Montevideo en producción. Spatie genera un ZIP con un dump completo de la base PostgreSQL configurada y los archivos de `storage/app/private` y `storage/app/public`. Las exportaciones temporales de reportes se excluyen. El alcance incluye los comprobantes de combustible y los documentos de vehículos y mantenimiento, además de todas las tablas del sistema.

Los ZIP se guardan en `GAM/` dentro del volumen privado `backup-data`, montado en el Scheduler en `/var/www/html/storage/app/backups`. El volumen persiste al recrear el contenedor. La recuperación depende del disco de la VPS. Los respaldos usan un comando de consola y no agregan endpoints, migraciones ni permisos en GAM.

## Configuración

En producción, configurar `ADMIN_EMAIL` y el transporte real de Laravel en `.env.production`. Para SMTP se usa `MAIL_MAILER=smtp` y las variables `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` y `MAIL_FROM_ADDRESS` que correspondan al proveedor. Con `MAIL_MAILER=log`, Laravel registra el mensaje localmente. El correo de éxito se envía después de guardar el ZIP validado. Si el respaldo falla, el Scheduler envía un aviso de fallo. Los errores de correo se registran y la copia guardada se conserva.

| Variable | Valor inicial | Efecto |
| --- | --- | --- |
| `BACKUP_MAX_STORAGE_MB` | `1024` | Presupuesto en MiB para las copias conservadas. |
| `BACKUP_MIN_FREE_MB` | `512` | Margen en MiB que se suma al espacio estimado para generar el dump y el ZIP. |

El comando comprueba el espacio libre antes de crear la copia. Se pueden conservar hasta siete ZIP. La limpieza se ejecuta tras publicar la copia y elimina primero las más antiguas hasta cumplir el límite de cantidad y el presupuesto. Se conserva el ZIP más reciente aunque sea mayor que el presupuesto. Un bloqueo sobre el volumen coordina las invocaciones manuales y programadas. Un archivo interrumpido en el directorio temporal queda fuera de la lista de respaldos y se limpia en el siguiente intento.

## Ejecución y verificación

Con el `RELEASE_SHA` del despliegue y `.env.production` disponibles, el mismo comando se puede ejecutar o inspeccionar desde el contenedor que monta el volumen.

```bash
docker compose --env-file .env.production -f compose.prod.yaml exec scheduler php artisan app:backup-local --no-interaction
docker compose --env-file .env.production -f compose.prod.yaml exec scheduler php artisan backup:list --no-interaction
```

Para comprobar la recuperación, usar un entorno aislado con PostgreSQL compatible. Extraer el ZIP, importar el SQL de `db-dumps/` en una base vacía con `psql -v ON_ERROR_STOP=1`, y colocar `private/` y `public/` dentro de `storage/app/`. Verificar datos de negocio y la descarga de un adjunto. Conservar por separado la configuración y los secretos del entorno necesarios para recuperar el servicio.

Las pruebas de backend generan un ZIP con `pg_dump` contra la base aislada de PHPUnit, verifican su contenido y comprueban el correo con el transporte de memoria. También ejercitan las reglas de retención y la cancelación por espacio insuficiente. Se probó la restauración del dump en otra base PostgreSQL y la extracción de un adjunto en el entorno de pruebas. La entrega de correo por SMTP y la recuperación del volumen en la VPS se verifican en el despliegue.
