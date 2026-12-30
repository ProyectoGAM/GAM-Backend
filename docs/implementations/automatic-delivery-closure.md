# Cierre automático y conciliación de repartos

A las 00:00 de America/Montevideo, el scheduler encola un job por reparto activo que empezó antes de esa medianoche. El despacho corre en segundo plano, en paralelo al consumo de ración. Vuelve a buscar vencidos cada cinco minutos para recuperar una caída del scheduler o un trabajo fallido. Los trabajos usan la cola Redis `default` atendida por Horizon. El comando `php artisan repartos:cerrar-vencidos --no-interaction` permite recuperar los mismos vencidos de forma idempotente. La primera ejecución incluye repartos activos anteriores que hayan quedado abiertos.

El job completa el reparto, conserva el resumen financiero y deja constancia del saldo teórico y las visitas pendientes. `cierre_automatico.corte_en` indica la primera medianoche posterior al inicio y `closed_at` registra cuándo se pudo ejecutar el cierre. Si hay una demora en la cola, las ventas que alcancen a confirmar antes del bloqueo de cierre se incluyen en el resumen. Una venta ya confirmada puede reproducir su respuesta con la clave original.

Las cargas ya descontaron existencias de sus UP. El cierre automático deja esos huevos fuera de las cuentas de stock hasta verificar el retorno físico. Las visitas pendientes se conservan con su estado y sin hora de visita inventada. Se libera el uso del vehículo con la hora real de cierre y el odómetro final desconocido. Cuando ya no quedan repartos activos, Admin puede volver a editar o retirar precios existentes. Durante un reparto activo sigue disponible el alta de un precio específico inexistente. Los precios capturados en las cargas y entregas conservan su valor.

## Conciliación desde el reparto

El detalle `GET /api/v1/repartos/{reparto}` indica `conciliacion_pendiente` incluso si el saldo teórico es cero. Un Admin con sesión personal y acceso al Historial de Repartos puede llamar a `POST /api/v1/repartos/{reparto}/conciliacion` con un UUID en `Idempotency-Key`. Este ejemplo confirma 15 huevos físicos de un reparto sin variantes en la UP 4.

```json
{
  "returned_quantity": 15,
  "return_production_unit_id": 4,
  "motivo_diferencia": "Quince huevos rotos durante el reparto."
}
```

Para variantes, una devolución positiva requiere `returned_items` con sus líneas y conversiones históricas. Para confirmar que no hubo devolución se envía `{"returned_quantity": 0}`. La UP de destino de una devolución positiva debe encontrarse operativa y ser uno de los orígenes de la carga. La diferencia entre saldo teórico y recuento físico, en total o por línea, exige justificación. El máximo atribuible al reparto es la cantidad originalmente cargada y, si se informan líneas, su cantidad cargada individual. Solo el retorno comprobado acredita existencias. Las correcciones administrativas de ventas por saldo negativo conservan su compensación en cuenta corriente y el recuento físico se registra exclusivamente en la conciliación.

La respuesta conserva el saldo histórico de cierre y muestra el saldo vigente al conciliar y la diferencia resultante. Solo las devoluciones físicas confirmadas cuentan en los reportes. Repetir la misma solicitud con el mismo Admin y clave reproduce la conciliación. Otra solicitud para un reparto ya conciliado devuelve 409.

## Ventas y cobros offline

El repartidor sincroniza por las rutas existentes de `entregas` y `cobros`. Para recibir un evento nuevo después del cierre automático se exige su UUID original en `client_event_id` y en `Idempotency-Key`, y la fecha original en `occurred_at` con zona explícita. Se admite una fecha desde el inicio del reparto hasta antes de su medianoche de Montevideo. El comprobante conserva fecha declarada, fecha de recepción, pago y precios de las líneas cargadas. Una venta histórica sin variante debe suministrar el precio original. La API devuelve 202 con `estado: pending`. Reintentar el mismo evento reproduce su comprobante o su resultado confirmado y reutilizar la clave con otros datos devuelve 409.

Un Admin con sesión personal, Historial de Repartos y autorización de ajustes de cuenta corriente revisa los comprobantes paginados desde `GET /api/v1/repartos/{reparto}/operaciones-tardias`. El detalle indica la cantidad pendiente. En `POST /api/v1/repartos/{reparto}/operaciones-tardias/{operacion}/revision` se envía un `Idempotency-Key` propio y `decision` igual a `aprobar` o `rechazar`. El rechazo exige `motivo`. Se conserva la recepción original y se registra por separado quién revisó y cuándo.

Mientras el evento esté pendiente, queda fuera del saldo del cliente, de los cobros oficiales, del reporte y del cálculo de sobrantes. Al aprobar una venta se contabiliza el cargo con su precio histórico y, cuando incluye pago, se registra otro movimiento con su importe y medio. Una venta fiada genera solo el cargo. Un cobro independiente conserva su evento y su movimiento. Un cobro puede vincularse vía `delivery_stop_id` a una entrega ya contabilizada o vía `venta_evento_id` a una venta tardía recibida previamente del mismo cliente y reparto. Aprobar el cobro vinculado exige que la venta esté confirmada. Un rechazo deja la auditoría y el comprobante sin movimientos contables.

El control de cobros usa los movimientos existentes de cuenta corriente. `financial_summary` muestra los cobros aprobados por medio, incluidos los independientes. El reporte Reparto completo suma los cobros vinculados a cada visita. El movimiento conserva la fecha original en `occurred_at` y la de aprobación en `created_at`. `closed_financial_summary` preserva el cierre anterior a la revisión, mientras el resumen vigente y el reporte reflejan las operaciones aprobadas.

La conciliación física espera hasta que se decidan todas las operaciones pendientes. Si ya se había registrado una devolución física y se aprueba una venta tardía compatible, Admin confirma otra vez el mismo recuento con el saldo actualizado. Esa revisión conserva el movimiento de devolución ya registrado. Una venta incompatible con lo entregado y devuelto no puede contabilizarse.

## Persistencia, alertas y auditoría

La migración agrega dos instantáneas opcionales a `deliveries`. Los repartos manuales e históricos mantienen ambas en nulo. El cierre protege la fila del reparto con el mismo bloqueo de ventas, cobros, cargas y cierre manual. Se registran juntos el cambio de estado, la auditoría de sistema y un episodio medio de tipo `delivery_automatically_closed`. Nivel 2 corresponde a `medio` en el sistema. La alerta referencia el identificador público del reparto. La proyección deduplica el episodio con el tipo y la clave de origen y la bandeja añade el destinatario a esa identidad. Al completar la conciliación, se guardan la devolución, la auditoría administrativa y la resolución del episodio y las notificaciones en una sola transacción.

La alerta operativa está disponible para Admin con permiso de Historial de Repartos. La bandeja requiere además permiso de notificaciones. El episodio de urgencia media y sus avisos se actualizan con los pendientes. Solo se resuelven al completar ambas revisiones. Si aparece otro evento después de resolver, se reactiva el mismo episodio y los mismos avisos. El aviso de sobrantes del cierre manual y la alerta de saldo negativo de reparto conservan sus reglas.

La tabla `delivery_operation_reviews` vincula el comprobante con la identidad de recepción y la operación de decisión. El cierre, la recepción, la revisión y la conciliación usan el bloqueo de la fila del reparto. La decisión y los movimientos de cuenta corriente se confirman juntos, con auditoría síncrona. La recepción y el rechazo guardan auditoría en sus propias transacciones.

## Verificación

`php artisan schedule:list --no-interaction` muestra el despacho y `php artisan route:list --path=api/v1/repartos --no-interaction` confirma el endpoint. Las pruebas `AutomaticDeliveryClosureTest` y `AutomaticDeliveryClosureConcurrencyTest` usan PostgreSQL aislado. Cubren el corte de Montevideo, la recuperación, los permisos de Admin, el saldo cero, la devolución parcial, las visitas pendientes y la preservación del precio. La prueba concurrente enfrenta una venta con dos cierres en procesos independientes y verifica que exista un solo episodio y que el cierre refleje el orden de confirmación.

La verificación de despacho se realiza con el scheduler y la cola síncrona de pruebas. `LateDeliveryOperationTest` cubre recepción a las 00:05, fecha original de las 23:58, pagos parciales, fiados, cobro vinculado e independiente, permisos, rechazo, reporte y conciliación sin duplicar la devolución. Las pruebas concurrentes enfrentan dos reintentos de una venta con dos cierres y dos aprobaciones del mismo cobro con una conciliación.

La regresión de Repartos, Cuenta Corriente, Alertas, precios, reportes y aislamiento por UP pasó en PostgreSQL aislado con 109 pruebas y 1505 aserciones. Los procesos concurrentes se ejecutaron desde el disco interno de Docker. También pasaron Pint y la lectura YAML de los contratos. La validación de las operaciones tardías se hizo sobre la API HTTP.
