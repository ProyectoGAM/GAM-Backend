# Catálogo de presentaciones de huevos

Administración gestiona el catálogo común a todas las UP desde Inventario:
puede crear, editar y eliminar presentaciones. Los endpoints requieren el rol
`admin`; el backend mantiene la autoridad sobre equivalencias y precios.

## Contrato

| Método | Ruta | Resultado |
| --- | --- | --- |
| GET | `/api/v1/inventario/presentaciones-huevos` | Catálogo disponible y `meta.locked` |
| POST | `/api/v1/inventario/presentaciones-huevos` | Creación: 201 |
| PATCH | `/api/v1/inventario/presentaciones-huevos/{presentation}` | Modificación: 200 |
| DELETE | `/api/v1/inventario/presentaciones-huevos/{presentation}` | Eliminación: 204 sin cuerpo |

El identificador público es `code`, expuesto como `id`. Crear requiere `name`,
`eggs_per_unit` entero positivo y `default_unit_price` entero no negativo en UYU.
Ejemplo: `{"name":"Caja de 45 huevos","eggs_per_unit":45,"default_unit_price":100}`.
Los precios nulos de las definiciones importadas siguen significando «sin configurar».

Las escrituras de presentaciones base responden 409 mientras exista cualquier reparto activo.
La eliminación exige confirmación en la pantalla; el servidor valida el rol y el
bloqueo en su propia transacción. Una presentación inexistente o eliminada responde
404; repetir DELETE no crea otra auditoría. No se requiere clave de idempotencia.

## Persistencia e historial

La migración `2026_10_10_025700_add_deleted_at_to_egg_presentations_table` añade
`deleted_at` nullable con zona horaria. `SoftDeletes` oculta las presentaciones
eliminadas tanto en Administración como en el catálogo de cargas y sus consultas
de validación. Los códigos no se reutilizan y los registros previos se conservan.
Las cargas, entregas y devoluciones históricas mantienen sus instantáneas de nombre,
equivalencia, cantidad y precio aplicado.

El catálogo conserva el bloqueo de su primera fila incluyendo las eliminadas.
Así se mantiene la serialización con el inicio de repartos incluso después de
eliminar la última presentación, y se puede crear una nueva en un catálogo vacío.
La reversión de la migración elimina las marcas de borrado y vuelve a mostrar los
registros retirados; para evitarlo, preferir una corrección hacia adelante.

`DeleteEggPresentationAction` registra `egg_presentation_deleted` mediante
`AuditRecorder` en la misma transacción del borrado lógico. Conserva actor,
identificadores de operación y traza, instantánea permitida y cambio de `deleted_at`.
Una falla de auditoría revierte el borrado. No modifica auditorías anteriores.

## Verificación

Las pruebas de `EggPresentationEndpointTest` cubren creación y edición, eliminación
con conservación de historial, ausencia en ambos catálogos, catálogo vacío seguido
de nueva creación, autenticación, rol administrativo, bloqueo por reparto activo,
404 después del borrado y reversión ante falla de auditoría.

Las pruebas de la pantalla ejercitan el formulario visible, nueva presentación,
confirmación y cancelación, refresco tras borrado, conflicto del servidor y prevención
de solicitudes simultáneas.

Verificación ejecutada: 49 pruebas de Inventario y Repartos con 448 aserciones;
8 pruebas específicas de la pantalla y suite completa del frontend; lint, build,
Pint, parsing del contrato OpenAPI y revisión de diferencias. El build finaliza
correctamente con advertencias de presupuestos de estilos y dependencias CommonJS.

En Chrome con sesión administrativa local se comprobó la pantalla en escritorio
oscuro y teléfono claro de 390 px, sin desbordamiento horizontal; apertura y
cancelación del diálogo con foco dentro de él; y habilitación del botón de crear
al completar el formulario. Esta comprobación no creó ni eliminó presentaciones
reales; las escrituras se verificaron en la base aislada de pruebas.

## Tipos, colores y excepciones de precio

La migración de catálogos agrega tres tablas vacías y conserva los códigos, equivalencias, precios y bajas anteriores. No necesita seeds. Revertirla elimina las configuraciones nuevas, por lo que se deben respaldar si están en uso.

Bajo `/api/v1/inventario`, el administrador gestiona `tipos-huevos` y `colores-huevos` con GET, POST y PATCH. Cada opción tiene un nombre textual único dentro de su catálogo, sin distinguir mayúsculas ni espacios exteriores. GET incluye inactivas para permitir su reactivación. La inactivación conserva las excepciones y bloquea su uso y edición hasta reactivar. La baja lógica de una presentación conserva sus referencias.

Para una presentación identificada por su código público, bajo `presentaciones-huevos/{presentation}`:

- GET `precios` devuelve solo las excepciones guardadas, incluidas las asociadas a opciones inactivas.
- POST `precios/{type}/{color}` agrega exclusivamente un precio nuevo. Está habilitado incluso durante repartos activos.
- Sin repartos activos, PUT `precios/{type}/{color}` establece `unit_price` por unidad de presentación en pesos uruguayos enteros entre 0 y 2147483647. Los parámetros son los identificadores de ambas opciones. DELETE en la misma ruta retira la excepción.
- GET `precio?egg_type_id=1&egg_color_id=4` consulta sin escribir. Una coincidencia exacta devuelve `specific`, incluso si vale cero. En su ausencia devuelve `base` o `unconfigured` con importe nulo si falta el precio heredado.

Por ejemplo, un maple con base 300 y excepción 330 para tipo 1 blanco sigue costando 330 para esa combinación al cambiar el base a 350. Retirar la excepción hace que cueste 350.

### Agregar precio durante un reparto

El listado de presentaciones devuelve `meta.locked` y `meta.can_create_specific_price`. Con `locked: true` se bloquean todas las escrituras de presentaciones base, tipos y colores, además de PUT y DELETE de precios. El botón **Agregar precio** se guía por `can_create_specific_price`, que vale `true` para el administrador incluso con bloqueo. Hace falta una presentación vigente y una combinación de tipo y color activos sin excepción previa.

Usar siempre POST para ese botón, también sin bloqueo. Por ejemplo, POST `/api/v1/inventario/presentaciones-huevos/maple/precios/1/4` con `{"unit_price":330}` devuelve 201 y `{"data":{"egg_type_id":1,"egg_color_id":4,"unit_price":330}}`. Un alta repetida o concurrente devuelve 409 aunque coincida el importe. No convertir el intento en PUT.

La API decide al guardar bajo el bloqueo de la fila común. Si empieza un reparto después de leer la pantalla, PUT, DELETE y las demás escrituras restringidas reciben 409. Si termina el último reparto, vuelven a estar disponibles. POST conserva la condición de alta en ambos estados. Una opción inactiva da 409 y un recurso desaparecido da 404. Ante 404 o 409, volver a consultar presentaciones, tipos, colores y precios antes de continuar.

El alta y la auditoría se confirman juntas. El inicio del reparto y las recargas clasificadas comparten la sincronización del catálogo. Las líneas ya cargadas mantienen el precio original incluso si se venden después del alta. Las nuevas cargas utilizan la excepción confirmada. El contrato HTTP está en `contracts/openapi/deliveries.yaml`.

## Carga y venta por variante

GET `/api/v1/repartos/unidades` conserva `data` y agrega `egg_types` y `egg_colors` activos con identificador y nombre. El inicio también los incluye junto a `catalog`. Los permisos siguen siendo los de cada operación de Repartos.

En el inicio o en una carga adicional, cada elemento de `items` puede especificar la pareja completa. Por ejemplo:

```json
{"unit":"maple","eggs_per_unit":30,"amount":"0.5","egg_type_id":1,"egg_color_id":4}
```

Los identificadores son ilustrativos. El servidor valida equivalencia y opciones activas, resuelve el precio específico o base y guarda la línea en el JSON existente con `load_line_id` (ULID), nombres, códigos, identificadores, equivalencia, moneda, origen y precios. Sin precio se rechaza la carga con 422. Una excepción de cero es válida. La migración agrega comprobaciones PostgreSQL para escrituras nuevas sin reconstruir los datos anteriores.

Para vender, usar los campos del ejemplo con la cantidad solicitada y agregar `load_line_id` desde `unit_balances.rows` cuando quede más de una línea disponible de esa variante, aunque los precios coincidan. Para consumir dos cargas se envían dos elementos. La API verifica la identidad completa y el saldo agregado por línea. Cada variante conserva su precio de carga durante la venta, la rectificación por índice y las consultas históricas. No se admite `unit_price` manual en ventas clasificadas. Las cantidades admiten hasta tres decimales y deben equivaler a huevos enteros. Los importes se calculan en UYU con tres decimales.

Los clientes anteriores pueden seguir omitiendo ambos identificadores. Esas líneas conservan el precio manual o el predeterminado compatible de la entrega y nunca consumen una variante. Los repartos sin clasificación mantienen las alertas por faltante. Antes de incorporar variantes se deben regularizar saldos negativos o sin detalle. En repartos mixtos se exige saldo por línea para evitar compensaciones cruzadas. El stock de la unidad productiva sigue contabilizado en huevos.

Para cerrar un reparto con variantes, detallar toda devolución positiva en `returned_items` con las mismas claves de asignación. Se admiten hasta veinte entradas o el número de líneas cargadas si es mayor. Sin sobrantes se puede informar `returned_quantity` igual a cero. La unidad de destino debe ser un origen de carga. Los reintentos conservan la clave de idempotencia y los datos de la solicitud original.

El [cierre automático](automatic-delivery-closure.md) retira al reparto de los activos al cerrar. La conciliación pendiente no bloquea el catálogo. Las líneas ya cargadas conservan su precio, equivalencia y variante aunque se edite el catálogo antes de confirmar la devolución.
