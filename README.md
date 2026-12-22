GAM: http://localhost:8080

Estado de la aplicación: http://localhost:8080/status

Mailpit: http://localhost:8025

Horizon: http://localhost:8080/horizon

Pulse: http://localhost:8080/pulse


## Documentación

La documentación del proyecto está reunida en el [índice de `docs`](docs/README.md). Allí se encuentran la arquitectura, las bibliotecas, el seguimiento de módulos y los contratos de API. Las guías de los cambios funcionales del backend están en [implementaciones](docs/implementations/README.md), incluida la API de pesajes diarios por lote.

Los contratos OpenAPI permanecen en `contracts/openapi` porque Swagger UI y las pruebas los consumen desde esa ubicación; el índice de `docs` indica cómo encontrarlos. `README.md`, `AGENTS.md` y `CLAUDE.md` permanecen en la raíz por su función de entrada e instrucciones.

### Documentación obligatoria antes de un commit o PR

Todo commit o PR que agregue, corrija o cambie código del backend debe incluir en el mismo cambio una guía nueva o una actualización de la guía correspondiente en `docs/implementations`. Esto también aplica a modificaciones de una funcionalidad existente: se actualiza su documentación en vez de dejar una descripción anterior desfasada. La documentación debe estar lista **antes** de crear el commit o abrir la PR.

La guía debe explicar qué cambió y por qué, el comportamiento observable y las decisiones de negocio, las rutas y contratos cuando correspondan, los cambios de datos o migraciones, permisos, auditoría e idempotencia, y la verificación ejecutada con sus límites. Si cambia una API, se actualiza además su contrato OpenAPI. El índice de implementaciones debe enlazar cualquier guía nueva. Un cambio del backend no está listo para commit o PR mientras falten estas actualizaciones.

Checklist de cada entrega: guía actualizada y enlazada, contratos OpenAPI coherentes con las rutas y respuestas, migraciones/datos explicados, autorización y auditoría documentadas, idempotencia y concurrencia verificadas, pruebas y límites de verificación registrados. La [alimentación de lotes](docs/implementations/flock-feeding-implementation.md) documenta el modo automático, la configuración manual, el regreso explícito, las jornadas pendientes y sus rectificaciones compensatorias.

Swagger UI (desarrollo): [http://localhost:8080/docs/](http://localhost:8080/docs/)

La documentación se sirve desde el servicio `swagger-ui` de Compose y permite
seleccionar los contratos de autenticación, Lotes/producción de huevos,
mantenimientos, medicamentos, vacunas, pesajes, planes de manejo, plantas de
ración, recetas y cálculo, y reporting. El
botón **Authorize** usa el token Bearer emitido por el login.

docker compose -f compose.dev.yaml up -d --build

La imagen del backend usa PHP 8.5.13 con FPM sobre Alpine 3.24 para disponer de actualizaciones de las bibliotecas del runtime. Desarrollo, CI y producción usan la misma base. El usuario www-data conserva UID y GID 33 para poder leer y escribir en los volúmenes creados antes del cambio. La imagen incluye las utilidades de backup de PostgreSQL 18. [PHP 8.5.13](https://www.php.net/releases/8_5_13.php)

## URLs según el entorno

`APP_ENV` define el entorno. `compose.dev.yaml` usa `local` por defecto y entrega el mismo valor al API y al gateway; `compose.prod.yaml` fija `production`.

En `local`, el gateway conserva el puerto del encabezado `Host`: un enlace temporal de reportes solicitado desde `http://localhost:4200` vuelve a ese origen, y uno solicitado directamente desde `http://localhost:8080` vuelve al API. Los puertos locales no representan la configuración del sitio final.

En `production` y los demás entornos, conserva el comportamiento del dominio sin puerto explícito. El proxy público debe enviar el dominio en `Host` y el protocolo externo en `X-Forwarded-Proto`; por ejemplo, `https://granja.example`. `APP_URL` debe contener la URL pública real para enlaces generados sin una petición HTTP. No usar los puertos internos de Docker como URL pública.

El gateway genera su configuración desde `docker/nginx/default.conf.template` al arrancar. Sólo sustituye `APP_ENV`, conservando las variables propias de Nginx, mediante el [entrypoint de la imagen](https://github.com/nginx/docker-nginx/blob/master/mainline/alpine-slim/20-envsubst-on-templates.sh). Si cambia el entorno o la plantilla, recrear el gateway con el Compose correspondiente; no editar ni reescribir enlaces firmados después de generarlos, porque su dominio, protocolo y parámetros forman parte de la firma.

```bash
docker compose -f compose.dev.yaml up -d --no-deps --force-recreate gateway
```

## Tests y Artisan

La estrategia oficial de testing ejecuta PHPUnit dentro del contenedor `api`. PHPUnit usa PostgreSQL en `DB_HOST=postgres` y deriva la base aislada agregando `_testing` al `DB_DATABASE` normal del entorno. Con la configuración local actual, la base normal es `gam` y la de testing es `gam_testing`; las credenciales se heredan del servicio PostgreSQL definido en Compose.

```bash
docker compose -f compose.dev.yaml exec -T \
  -e APP_ENV=testing \
  -e DB_CONNECTION=pgsql \
  -e DB_HOST=postgres \
  -e DB_PORT=5432 \
  -e CACHE_STORE=array \
  -e QUEUE_CONNECTION=sync \
  -e SESSION_DRIVER=array \
  -e MAIL_MAILER=array \
  -e BROADCAST_CONNECTION=null \
  -e PULSE_ENABLED=false \
  -e TELESCOPE_ENABLED=false \
  -e NIGHTWATCH_ENABLED=false \
  -e IDENTITY_PIN_PEPPER= \
  api php artisan test --compact
docker compose -f compose.dev.yaml exec api php artisan optimize:clear
```

El bootstrap de PHPUnit conserva la conexión PostgreSQL y transforma el nombre normal configurado en `<DB_DATABASE>_testing`. Además, `Tests\TestCase` aborta antes de los traits de base de datos si `APP_ENV` no es `testing`, la conexión no es PostgreSQL o la base efectiva no termina en `_testing`.

Compose crea esa base automáticamente dentro de la instancia PostgreSQL existente mediante `postgres-test-database`; el servicio es idempotente y también cubre volúmenes ya inicializados. Para verificar la conexión efectiva:

```bash
docker compose -f compose.dev.yaml exec -T \
  -e APP_ENV=testing \
  -e DB_CONNECTION=pgsql \
  -e DB_HOST=postgres \
  -e DB_PORT=5432 \
  -e DB_DATABASE=gam_testing \
  api php artisan config:show database.default
docker compose -f compose.dev.yaml exec -T \
  -e APP_ENV=testing \
  -e DB_CONNECTION=pgsql \
  -e DB_HOST=postgres \
  -e DB_PORT=5432 \
  -e DB_DATABASE=gam_testing \
  api php artisan config:show database.connections.pgsql.database
```

La salida debe ser `pgsql` y `gam_testing` (la base normal local es `gam`; en otro entorno, sustituir ambos nombres por `<DB_DATABASE>` y `<DB_DATABASE>_testing`).

Para la comprobación adicional con un pepper temporal no persistido, reemplazá el valor vacío por `-e IDENTITY_PIN_PEPPER=test-only-temporary-value`.

No ejecutes `docker compose down -v`: elimina los volúmenes y los datos existentes.
## Datos de prueba locales

Cuando `APP_ENV=local`, `DatabaseSeeder` ejecuta también `LocalDemoDataSeeder` y carga datos ficticios pero coherentes de granjas, galpones avícolas y plantas de ración, proveedores, productos, medicamentos, inventario, reservas, reportes, una plantilla publicada de plan de manejo y lotes con redistribuciones, mortalidad, recolección y pesajes. La carga es idempotente y también se habilita en `production` únicamente con `DEMO_DB_RESET_ENABLED=true`, según el procedimiento de demo descrito más abajo.

Para reconstruir la base local desde cero:

```bash
docker compose -f compose.dev.yaml exec api php artisan migrate:fresh --seed --force
```

Para una base local que conserva el demo anterior, esta reconstrucción reemplaza
los balances y movimientos de maíz y soja que estaban expresados en kg por su
representación canónica en gramos.

Las decisiones para corregir, regenerar o reconstruir datos de prueba del entorno local no requieren confirmación adicional: son datos ficticios, no pertenecen a producción y su reemplazo no afecta negativamente el desarrollo. Esta autorización se limita a `APP_ENV=local` y no aplica a datos reales ni a otros entornos.

Cada módulo nuevo debe incluir su seeder de datos demo y registrarlo en `LocalDemoDataSeeder` (o en un seeder del módulo invocado por este), para que sus datos estén disponibles automáticamente cuando el ambiente sea local.

El catálogo global de recetas incluye una combinación demo de maíz y soja. Su alta y cálculo no modifican stock. El segundo bloque agrega elaboración inmediata, cancelación compensatoria, ajustes independientes y alimento acumulado por receta y UP. La demo incluye una elaboración cancelada y un recuento independiente de alimento. El contrato y los pasos de uso están en la [guía de recetas](docs/implementations/feed-recipes-implementation.md). El tercer bloque agrega [alimentación de lotes](docs/implementations/flock-feeding-implementation.md), con etapas copiadas, modo manual fijo, consumo a medianoche de Montevideo, recuperación y rectificaciones. La demo oficial incluye tres jornadas y una rectificación auditada.

La carga general incluye `LOT-EGG-TEST` con ocho semanas de postura y pesajes, y `LOT-PESAJE-TEST` con un lote de 60 semanas y jornadas con anomalías. Los datos y comandos para repetir cada seeder están en las guías de [postura](docs/implementations/egg-production-implementation.md#fixture-demo-lot-egg-test) y [pesajes diarios](docs/implementations/daily-weighing-implementation.md#fixture-demo-para-diseño-del-frontend).

La carga general también incluye `LOT-FEED-TEST` con 120 aves, un plan publicado, prácticas, vacunación, siete consumos y una rectificación. El comando y su efecto en el stock están en la [guía de alimentación](docs/implementations/flock-feeding-implementation.md#fixture-demo-lot-feed-test). Repetirlo conserva los datos existentes. Los tres fixtures recientes se ejecutan después de los demos básicos y de reportes, tanto en local como en producción con la opción demo habilitada.

## Despliegue de producción

El despliegue automático se ejecuta únicamente desde el repositorio raíz Granja-Milpa, usando sus commits de submódulos fijados. No se ejecutan reset ni seeders en producción. Mantener `DEMO_DB_RESET_ENABLED=false` en `.env.production`. Los datos de demo se usan en entornos locales descartables.

## Autenticación multi-login

Define ADMIN_PASSWORD e IDENTITY_PIN_PEPPER en el entorno antes de sembrar datos. La web usa cookies stateful y CSRF; nativo usa PAT Bearer. El acceso compartido se vincula con un código de 10 caracteres y conserva una credencial de dispositivo independiente.

La guía operativa y el contrato de identidad y acceso se encuentran desde el [índice de documentación](docs/README.md).

Pruebas backend con Docker Compose:

    docker compose -f compose.dev.yaml exec -T api vendor/bin/phpunit --configuration phpunit.xml tests/Feature/IdentityAndAccess

Si se revoca un dispositivo, hay que vincularlo otra vez; si se deshabilita o cambia el PIN, el empleado vuelve al selector aunque la tablet siga vinculada.
