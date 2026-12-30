# Implementaciones del backend

Cada guía describe el alcance entregado, las decisiones de negocio, el contrato público, la persistencia, los permisos, la auditoría y la verificación. Se actualiza la guía existente cuando cambia una funcionalidad; se crea una guía nueva cuando empieza un área que todavía no tiene documentación.

## Guías

- [Medición reproducible de cobertura del backend](backend-coverage.md)
- [Actualización de seguridad de PHP en Docker](php-runtime-security-update.md)
- [Identidad y acceso](identity-access-implementation.md)
- [Modalidades de acceso, credenciales y dispositivos por UP](access-methods-and-production-unit-implementation.md)
- [Acceso, registro y dispositivos por UP — plan de implementación](access-methods-and-production-unit-implementation-plan.md)
- [Roles y permisos — plan de implementación](roles-and-permissions-implementation-plan.md)
- [Roles y permisos configurables — API e integración](roles-and-permissions-implementation.md)
- [Auditoría: resumen y detalle bajo demanda](audit-presentation-implementation.md)
- [Informe de integración de auditoría para frontend](audit-frontend-integration.md)
- [Lotes y cría](lots-implementation.md)
- [Producción y stock de huevos](egg-production-implementation.md)
- [Catálogo de presentaciones de huevos](egg-presentations-implementation.md)
- [Pesajes individuales y grupales](weighing-implementation.md)
- [Pesajes diarios por lote](daily-weighing-implementation.md)
- [Mantenimientos de galpones](maintenance-implementation.md)
- [Medicamentos](medication-implementation-plan.md)
- [Vacunas](vaccination-implementation.md)
- [Almacenamiento, regularización y sanidad reservada](inventory-storage-implementation.md)
- [Plantas de ración y stock de ingredientes](feed-stock-implementation.md)
- [Retirada operativa de productos finished_feed](finished-feed-retirement.md)
- [Recetas, elaboración inmediata, ajustes y stock de alimento](feed-recipes-implementation.md)
- [Alimentación de lotes, consumo diario y rectificaciones](flock-feeding-implementation.md)
- [Clientes y cuenta corriente — implementación de las cards 13 y 15](customers-and-accounts-implementation.md)
- [Clientes y cuenta corriente — plan y decisiones de alcance](customers-and-accounts-implementation-plan.md)
- [Seeders del reset de demo y datos de Repartos](deliveries-demo-seeding.md)
- [Cierre automático y conciliación de repartos](automatic-delivery-closure.md)
- [Notificaciones en la app y futuras alertas por módulo — plan de implementación](alerts-and-notifications-implementation-plan.md)
- [Notificaciones en la app — API y tiempo real](notifications-implementation.md)
- [Resumen operativo — plan de backend y guía de consumo de la API](operational-summary-implementation-plan.md)
- [Resumen operativo — API entregada e integración](operational-summary-implementation.md)

## Qué registrar en cada cambio

La guía afectada debe indicar qué cambió y por qué, las rutas y ejemplos de entrada/salida cuando corresponda, reglas de negocio y compatibilidad, migraciones o datos, autorización, idempotencia y auditoría, y las pruebas ejecutadas con sus límites. Los contratos OpenAPI se actualizan junto a los cambios de API.

Volver al [índice de documentación](../README.md).
- [Reportes y exportación](reporting-implementation.md)
