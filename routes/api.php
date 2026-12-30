<?php

use App\Http\Controllers\AuditAndTraceability\AuditActorController;
use App\Http\Controllers\AuditAndTraceability\AuditEntryController;
use App\Http\Controllers\CustomersAndAccounts\CustomerAccountController;
use App\Http\Controllers\CustomersAndAccounts\CustomerController;
use App\Http\Controllers\Deliveries\DeliveryController;
use App\Http\Controllers\FarmStructure\MaintenanceController;
use App\Http\Controllers\FarmStructure\PoultryHouseController;
use App\Http\Controllers\FarmStructure\PoultryHouseStatusController;
use App\Http\Controllers\FarmStructure\ProductionUnitController;
use App\Http\Controllers\FarmStructure\ProductionUnitStatusController;
use App\Http\Controllers\Geography\DepartmentController;
use App\Http\Controllers\Geography\LocalityController;
use App\Http\Controllers\IdentityAndAccess\AdminController;
use App\Http\Controllers\IdentityAndAccess\AuthController;
use App\Http\Controllers\IdentityAndAccess\OwnCredentialController;
use App\Http\Controllers\IdentityAndAccess\RoleController;
use App\Http\Controllers\IdentityAndAccess\SharedDeviceController;
use App\Http\Controllers\IdentityAndAccess\UserManagementController;
use App\Http\Controllers\Inventory\EggColorController;
use App\Http\Controllers\Inventory\EggDonationController;
use App\Http\Controllers\Inventory\EggPresentationController;
use App\Http\Controllers\Inventory\EggPresentationPriceController;
use App\Http\Controllers\Inventory\EggStockController;
use App\Http\Controllers\Inventory\EggTypeController;
use App\Http\Controllers\Inventory\FeedAdjustmentController;
use App\Http\Controllers\Inventory\FeedBalanceController;
use App\Http\Controllers\Inventory\FeedBalanceMinimumController;
use App\Http\Controllers\Inventory\FeedConsumptionController;
use App\Http\Controllers\Inventory\FeedCoverageThresholdController;
use App\Http\Controllers\Inventory\FeedManufactureController;
use App\Http\Controllers\Inventory\FeedRecipeController;
use App\Http\Controllers\Inventory\FeedStockController;
use App\Http\Controllers\Inventory\FlockFeedingController;
use App\Http\Controllers\Inventory\InventoryMovementController;
use App\Http\Controllers\Inventory\InventoryReadController;
use App\Http\Controllers\Inventory\StockLocationController;
use App\Http\Controllers\Inventory\StockLocationStatusController;
use App\Http\Controllers\Inventory\StockRegularizationController;
use App\Http\Controllers\Lots\BreedController;
use App\Http\Controllers\Lots\DailyWeighingController;
use App\Http\Controllers\Lots\EggCollectionController;
use App\Http\Controllers\Lots\FlockController;
use App\Http\Controllers\Lots\FlockRedistributionController;
use App\Http\Controllers\Lots\FlockStatusController;
use App\Http\Controllers\Lots\MortalityController;
use App\Http\Controllers\Lots\WeighingController;
use App\Http\Controllers\ManagementPlans\FeedSupplyController;
use App\Http\Controllers\ManagementPlans\FlockManagementHistoryController;
use App\Http\Controllers\ManagementPlans\FlockPlanController;
use App\Http\Controllers\ManagementPlans\ManagementExecutionController;
use App\Http\Controllers\ManagementPlans\PlanTemplateController;
use App\Http\Controllers\Notifications\AlertConfigurationController;
use App\Http\Controllers\Notifications\AlertTimingThresholdController;
use App\Http\Controllers\Notifications\NotificationController;
use App\Http\Controllers\Notifications\OperationalAlertController;
use App\Http\Controllers\ReferenceData\ReferenceOptionsController;
use App\Http\Controllers\ReportingAndAnalytics\ExpenseSummaryController;
use App\Http\Controllers\ReportingAndAnalytics\ReportExportController;
use App\Http\Controllers\ReportingAndAnalytics\ReportOptionsController;
use App\Http\Controllers\ReportingAndAnalytics\ReportPresetController;
use App\Http\Controllers\ReportingAndAnalytics\ReportSourceController;
use App\Http\Controllers\SuppliersAndCatalogs\MedicineController;
use App\Http\Controllers\SuppliersAndCatalogs\ProductController;
use App\Http\Controllers\SuppliersAndCatalogs\ProductStatusController;
use App\Http\Controllers\SuppliersAndCatalogs\SupplierController;
use App\Http\Controllers\SuppliersAndCatalogs\SupplierStatusController;
use App\Http\Controllers\SuppliersAndCatalogs\VaccineController;
use App\Http\Controllers\SuppliersAndCatalogs\VaccineStatusController;
use App\Http\Controllers\Vehicles\VehicleController;
use App\Http\Middleware\EnforceProductionUnitAccess;
use App\Http\Middleware\ReportDownloadAccess;
use App\Http\Middleware\ValidateCurrentAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::get('/health', fn (): JsonResponse => response()->json(['status' => 'ok']))->name('health');

    Route::prefix('auth')->name('auth.')->middleware(['throttle:auth', 'throttle:auth-account'])->group(function (): void {
        Route::post('/login', [AuthController::class, 'login'])->name('login');
    });

    Route::post('/shared-devices/pairing', [SharedDeviceController::class, 'redeemCode'])
        ->middleware('throttle:pairing')
        ->name('shared-devices.pair');

    Route::get('/shared-device', [SharedDeviceController::class, 'status'])
        ->middleware('shared.device:native')
        ->name('shared-device.status');
    Route::get('/shared-device/users', [SharedDeviceController::class, 'users'])
        ->middleware(['shared.device:native', 'throttle:shared-device'])
        ->name('shared-device.users');
    Route::post('/shared-device/login-pin', [SharedDeviceController::class, 'loginPin'])
        ->middleware(['shared.device:native', 'throttle:pin'])
        ->name('shared-device.pin-login');
    Route::post('/shared-device/finalize', [SharedDeviceController::class, 'finalize'])
        ->middleware('shared.device:native')
        ->name('shared-device.finalize');
    Route::delete('/shared-device/pairing', [SharedDeviceController::class, 'revokeLocal'])
        ->middleware('shared.device:native')
        ->name('shared-device.local-revoke');

    Route::middleware(['auth:sanctum', ValidateCurrentAccess::class, EnforceProductionUnitAccess::class])->group(function (): void {
        Route::prefix('notificaciones')->name('notifications.')->group(function (): void {
            Route::get('/', [NotificationController::class, 'index'])->name('index');
            Route::get('/resumen', [NotificationController::class, 'summary'])->name('summary');
            Route::post('/canal', [NotificationController::class, 'authorizeChannel'])->middleware('throttle:60,1')->name('channel');
            Route::get('/{notificacion}', [NotificationController::class, 'show'])->whereUlid('notificacion')->name('show');
            Route::patch('/{notificacion}/lectura', [NotificationController::class, 'markRead'])->whereUlid('notificacion')->name('read');
        });
        Route::get('/unidades-productivas/{productionUnit}/umbrales-alertas/{alertType}', [AlertTimingThresholdController::class, 'show'])->name('notifications.thresholds.show');
        Route::put('/unidades-productivas/{productionUnit}/umbrales-alertas/{alertType}', [AlertTimingThresholdController::class, 'update'])->name('notifications.thresholds.update');
        Route::get('/configuracion-alertas', [AlertConfigurationController::class, 'index'])->name('notifications.configuration.index');
        Route::get('/alertas-operativas', [OperationalAlertController::class, 'index'])->name('notifications.operational-alerts.index');
        Route::get('/alertas-operativas/resumen', [OperationalAlertController::class, 'summary'])->name('notifications.operational-alerts.summary');
        Route::patch('/configuracion-alertas/{operationalAlertType}', [AlertConfigurationController::class, 'update'])->name('notifications.configuration.update');
        Route::get('/unidades-productivas/{productionUnit}/configuracion-alertas', [AlertConfigurationController::class, 'index'])->name('notifications.unit-configuration.index');
        Route::patch('/unidades-productivas/{productionUnit}/configuracion-alertas/{operationalAlertType}', [AlertConfigurationController::class, 'updateUnit'])->name('notifications.unit-configuration.update');
        Route::patch('/auth/contrasena', [OwnCredentialController::class, 'update'])->defaults('credential', 'password')->middleware('throttle:credentials')->name('auth.password.update');
        Route::patch('/auth/pin', [OwnCredentialController::class, 'update'])->defaults('credential', 'access_pin')->middleware('throttle:credentials')->name('auth.pin.update');
        Route::put('/auth/pin-operativo', [OwnCredentialController::class, 'update'])->defaults('credential', 'operation_pin')->middleware('throttle:credentials')->name('auth.operation-pin.update');
        Route::patch('/usuarios/{user}/unidad-productiva', [UserManagementController::class, 'productionUnit'])->name('users.production-unit.update');
        Route::get('/vehiculos/conductores', [VehicleController::class, 'drivers'])->name('vehicles.drivers');
        Route::get('/vehiculos/disponibles', [VehicleController::class, 'available'])->name('vehicles.available');
        Route::get('/vehiculos', [VehicleController::class, 'index'])->name('vehicles.index');
        Route::post('/vehiculos', [VehicleController::class, 'store'])->name('vehicles.store');
        Route::get('/vehiculos/{vehiculo}', [VehicleController::class, 'show'])->name('vehicles.show');
        Route::patch('/vehiculos/{vehiculo}', [VehicleController::class, 'update'])->name('vehicles.update');
        Route::patch('/vehiculos/{vehiculo}/estado', [VehicleController::class, 'status'])->name('vehicles.status');
        Route::get('/vehiculos/{vehiculo}/lecturas', [VehicleController::class, 'readings'])->name('vehicles.readings.index');
        Route::post('/vehiculos/{vehiculo}/lecturas', [VehicleController::class, 'recordReading'])->name('vehicles.readings.store');
        Route::get('/vehiculos/{vehiculo}/usos', [VehicleController::class, 'usages'])->name('vehicles.usages.index');
        Route::post('/vehiculos/{vehiculo}/usos', [VehicleController::class, 'startUsage'])->name('vehicles.usages.store')->middleware('throttle:delivery-commands');
        Route::post('/vehiculos/usos/{uso}/cierre', [VehicleController::class, 'closeUsage'])->name('vehicles.usages.close')->middleware('throttle:delivery-commands');
        Route::get('/vehiculos/{vehiculo}/combustible', [VehicleController::class, 'fuel'])->name('vehicles.fuel.index');
        Route::post('/vehiculos/{vehiculo}/combustible', [VehicleController::class, 'recordFuel'])->name('vehicles.fuel.store')->middleware('throttle:delivery-commands');
        Route::get('/vehiculos/{vehiculo}/combustible/{combustible}/comprobante', [VehicleController::class, 'downloadFuelReceipt'])->name('vehicles.fuel.receipt');
        Route::get('/vehiculos/{vehiculo}/planes-mantenimiento', [VehicleController::class, 'plans'])->name('vehicles.plans.index');
        Route::post('/vehiculos/{vehiculo}/planes-mantenimiento', [VehicleController::class, 'createPlan'])->name('vehicles.plans.store');
        Route::patch('/vehiculos/{vehiculo}/planes-mantenimiento/{plan}', [VehicleController::class, 'updatePlan'])->name('vehicles.plans.update');
        Route::get('/vehiculos/{vehiculo}/mantenimientos', [VehicleController::class, 'maintenances'])->name('vehicles.maintenances.index');
        Route::post('/vehiculos/{vehiculo}/mantenimientos', [VehicleController::class, 'createMaintenance'])->name('vehicles.maintenances.store');
        Route::post('/vehiculos/mantenimientos/{mantenimiento}/inicio', [VehicleController::class, 'startMaintenance'])->name('vehicles.maintenances.start');
        Route::post('/vehiculos/mantenimientos/{mantenimiento}/finalizacion', [VehicleController::class, 'completeMaintenance'])->name('vehicles.maintenances.complete');
        Route::post('/vehiculos/mantenimientos/{mantenimiento}/anulacion', [VehicleController::class, 'cancelMaintenance'])->name('vehicles.maintenances.cancel');
        Route::post('/vehiculos/{vehiculo}/mantenimientos/{mantenimiento}/documentos', [VehicleController::class, 'uploadMaintenanceDocument'])->name('vehicles.maintenances.documents.store');
        Route::get('/vehiculos/{vehiculo}/mantenimientos/{mantenimiento}/documentos/{documento}', [VehicleController::class, 'downloadMaintenanceDocument'])->name('vehicles.maintenances.documents.download');
        Route::post('/vehiculos/{vehiculo}/documentos', [VehicleController::class, 'uploadDocument'])->name('vehicles.documents.store');
        Route::get('/vehiculos/{vehiculo}/documentos/{document}', [VehicleController::class, 'downloadDocument'])->name('vehicles.documents.download');

        Route::middleware(['shared.device:any', 'shared.session.conditional'])->name('customers.')->group(function (): void {
            Route::get('/clientes', [CustomerController::class, 'index'])->name('index');
            Route::post('/clientes', [CustomerController::class, 'store'])->name('store');
            Route::post('/clientes/validar-ubicacion', [CustomerController::class, 'resolveLocation'])
                ->middleware('throttle:customer-location')->name('validate-location');
            Route::get('/clientes/mapa', [CustomerController::class, 'map'])->name('map');
            Route::get('/clientes/{cliente}', [CustomerController::class, 'show'])->name('show');
            Route::patch('/clientes/{cliente}', [CustomerController::class, 'update'])->name('update');
            Route::patch('/clientes/{cliente}/estado', [CustomerController::class, 'status'])->name('status');
            Route::get('/clientes/{cliente}/entregas', [CustomerController::class, 'deliveries'])->name('deliveries');
            Route::get('/clientes/{cliente}/cuenta-corriente', [CustomerAccountController::class, 'show'])->name('account');
            Route::get('/clientes/{cliente}/movimientos', [CustomerAccountController::class, 'index'])->name('movements');
            Route::post('/clientes/{cliente}/pagos', [CustomerAccountController::class, 'pay'])->name('payments.store');
            Route::post('/clientes/{cliente}/ajustes', [CustomerAccountController::class, 'adjust'])->name('adjustments.store');
            Route::post('/clientes/{cliente}/movimientos/{movimiento}/reversion', [CustomerAccountController::class, 'reverse'])->name('movements.reverse');
        });
        Route::middleware(['shared.device:any', 'shared.session.conditional'])->name('management-plans.')->group(function (): void {
            Route::get('/plantillas-manejo', [PlanTemplateController::class, 'index'])->name('templates.index');
            Route::get('/alimentacion/productos', [FeedSupplyController::class, 'products'])->name('feed.products');
            Route::get('/flocks/{flock}/alimentacion', [FeedSupplyController::class, 'index'])->name('feed.index');
            Route::post('/flocks/{flock}/alimentacion', [FeedSupplyController::class, 'store'])->name('feed.store');
            Route::post('/flocks/{flock}/alimentacion/{feedSupply}/anulacion', [FeedSupplyController::class, 'cancel'])->name('feed.cancel');
            Route::post('/plantillas-manejo', [PlanTemplateController::class, 'store'])->name('templates.store');
            Route::get('/plantillas-manejo/{planTemplate}', [PlanTemplateController::class, 'show'])->name('templates.show');
            Route::patch('/plantillas-manejo/{planTemplate}', [PlanTemplateController::class, 'update'])->name('templates.update');
            Route::post('/plantillas-manejo/{planTemplate}/publicacion', [PlanTemplateController::class, 'publish'])->name('templates.publish');
            Route::post('/plantillas-manejo/{planTemplate}/retiro', [PlanTemplateController::class, 'retire'])->name('templates.retire');
            Route::post('/plantillas-manejo/{planTemplate}/activacion', [PlanTemplateController::class, 'activate'])->name('templates.activate');
            Route::get('/flocks/{flock}/plan-manejo', [FlockPlanController::class, 'show'])->name('flock.show');
            Route::post('/flocks/{flock}/plan-manejo', [FlockPlanController::class, 'assign'])->name('flock.assign');
            Route::patch('/flocks/{flock}/plan-manejo', [FlockPlanController::class, 'update'])->name('flock.update');
            Route::get('/flocks/{flock}/manejos', [FlockManagementHistoryController::class, 'index'])->name('history.index');
            Route::post('/flocks/{flock}/vacunaciones', [ManagementExecutionController::class, 'applyVaccination'])->name('vaccinations.store');
            Route::post('/flocks/{flock}/medicaciones', [ManagementExecutionController::class, 'applyMedicine'])->name('medications.store');
            Route::post('/flocks/{flock}/cambios-racion', [ManagementExecutionController::class, 'changeRation'])->name('ration-changes.store');
            Route::post('/flocks/{flock}/practicas', [ManagementExecutionController::class, 'recordManualPractice'])->name('manual-practices.store');
            Route::post('/flocks/{flock}/manejos/{executionType}/{execution}/correcciones', [ManagementExecutionController::class, 'correctExecution'])->name('executions.correct');
            Route::post('/medicines/{medicine}/ajustes-stock', [ManagementExecutionController::class, 'adjustMedicineStock'])->name('medicines.stock-adjustments.store');
            Route::get('/medicines/{medicine}/stock', [ManagementExecutionController::class, 'showMedicineStock'])->name('medicines.stock.show');
        });
        Route::middleware(['shared.device:any', 'shared.session.conditional'])->name('weighings.')->group(function (): void {
            Route::get('/pesajes-diarios', [DailyWeighingController::class, 'index'])->name('daily.index');
            Route::get('/lotes/{lote}/pesajes-diarios/{fecha}', [DailyWeighingController::class, 'showByDate'])->where('fecha', '\\d{4}-\\d{2}-\\d{2}')->name('daily.by-date');
            Route::post('/lotes/{lote}/pesajes-diarios/ingresos', [DailyWeighingController::class, 'storeEntry'])->name('daily.entries.store');
            Route::get('/pesajes-diarios/{jornada}/distribucion', [DailyWeighingController::class, 'distribution'])->name('daily.distribution');
            Route::delete('/pesajes-diarios/{jornada}/ingresos/{ingreso}', [DailyWeighingController::class, 'deleteEntry'])->name('daily.entries.delete');
            Route::post('/pesajes-diarios/{jornada}/ingresos/{ingreso}/confirmacion-anomalia', [DailyWeighingController::class, 'confirmAnomaly'])->name('daily.entries.confirm-anomaly');
            Route::get('/pesajes-diarios/{jornada}', [DailyWeighingController::class, 'show'])->name('daily.show');
            Route::get('/configuracion-pesajes', [WeighingController::class, 'settings'])->name('settings.show');
            Route::put('/configuracion-pesajes', [WeighingController::class, 'updateSettings'])->name('settings.update');
            Route::get('/pesajes/evolucion', [WeighingController::class, 'evolution'])->name('evolution');
            Route::get('/pesajes', [WeighingController::class, 'index'])->name('index');
            Route::post('/pesajes', [WeighingController::class, 'store'])->name('store');
            Route::get('/pesajes/{pesaje}/distribucion', [WeighingController::class, 'distribution'])->name('distribution');
            Route::get('/pesajes/{pesaje}', [WeighingController::class, 'show'])->name('show');
            Route::patch('/pesajes/{pesaje}', [WeighingController::class, 'update'])->name('update');
            Route::post('/pesajes/{pesaje}/confirmacion-anomalia', [WeighingController::class, 'confirmAnomaly'])->name('confirm-anomaly');
        });

        Route::name('lots.')->group(function (): void {
            Route::get('/lotes/resumen', [FlockController::class, 'summary'])->name('summary');
            Route::get('/flocks', [FlockController::class, 'index'])->name('index');
            Route::post('/flocks', [FlockController::class, 'store'])->name('store');
            Route::get('/flocks/{flock}', [FlockController::class, 'show'])->name('show');
            Route::patch('/flocks/{flock}', [FlockController::class, 'update'])->name('update');
            Route::patch('/flocks/{flock}/status', [FlockStatusController::class, 'update'])->name('status');
            Route::post('/flocks/{flock}/finalization', [FlockStatusController::class, 'finalize'])->name('finalize');
            Route::post('/flocks/{flock}/redistributions', [FlockRedistributionController::class, 'store'])->name('redistribute');
            Route::post('/redistributions/{redistribution}/reversals', [FlockRedistributionController::class, 'reverse'])->name('redistributions.reverse');
            Route::get('/flocks/{flock}/history', [FlockController::class, 'history'])->name('history');
            Route::get('/poultry-houses/{poultryHouse}/flocks', [FlockController::class, 'index'])->name('by-house');
            Route::get('/breeds', [BreedController::class, 'index'])->name('breeds.index');
            Route::post('/breeds', [BreedController::class, 'store'])->name('breeds.store');
            Route::patch('/breeds/{breed}', [BreedController::class, 'update'])->name('breeds.update');
            Route::get('/mortalities', [MortalityController::class, 'index'])->name('mortality.index');
            Route::get('/mortalidades/resumen', [MortalityController::class, 'summary'])->name('mortality.summary');
            Route::get('/mortalities/{mortality}', [MortalityController::class, 'show'])->name('mortality.show');
            Route::get('/flocks/{flock}/mortalities', [MortalityController::class, 'byFlock'])->name('mortality.by-flock');
            Route::post('/flocks/{flock}/mortalities', [MortalityController::class, 'store'])->name('mortality.store');
            Route::patch('/mortalities/{mortality}', [MortalityController::class, 'update'])->name('mortality.update');
            Route::post('/mortalities/{mortality}/cancellation', [MortalityController::class, 'cancel'])->name('mortality.cancel');
            Route::get('/collections', [EggCollectionController::class, 'indexAll'])->name('collections.index-all');
            Route::get('/collections/metrics', [EggCollectionController::class, 'metricsAll'])->name('collections.metrics');
            Route::get('/flocks/{flock}/collections', [EggCollectionController::class, 'index'])->name('collections.index');
            Route::get('/collections/{collection}', [EggCollectionController::class, 'show'])->name('collections.show');
            Route::post('/flocks/{flock}/collections', [EggCollectionController::class, 'store'])->name('collections.store');
            Route::patch('/collections/{collection}', [EggCollectionController::class, 'update'])->name('collections.update');
            Route::post('/collections/{collection}/cancellation', [EggCollectionController::class, 'cancel'])->name('collections.cancel');
            Route::get('/flocks/{flock}/metrics', [EggCollectionController::class, 'metrics'])->name('metrics');
        });

        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::get('/sessions', [AuthController::class, 'sessions'])->name('auth.sessions');
        Route::delete('/sessions/{session}', [AuthController::class, 'revokeSession'])->name('auth.sessions.revoke');
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::post('/auth/confirm-password', [AuthController::class, 'confirmPassword'])->name('auth.confirm-password');

        Route::post('/repartos', [DeliveryController::class, 'store'])
            ->middleware('throttle:delivery-commands')
            ->name('deliveries.store');
        Route::get('/repartos/actuales', [DeliveryController::class, 'current'])
            ->name('deliveries.current');
        Route::get('/repartos/clientes', [DeliveryController::class, 'clients'])
            ->name('deliveries.clients');
        Route::get('/repartos/clientes/{cliente}/historial', [DeliveryController::class, 'clientHistory'])
            ->whereUlid('cliente')->name('deliveries.clients.history');
        Route::get('/repartos/unidades-productivas', [DeliveryController::class, 'productionUnits'])->name('deliveries.production-units');
        Route::get('/inventario/tipos-huevos', [EggTypeController::class, 'index'])->name('egg-types.index');
        Route::post('/inventario/tipos-huevos', [EggTypeController::class, 'store'])->name('egg-types.store');
        Route::patch('/inventario/tipos-huevos/{type}', [EggTypeController::class, 'update'])->whereNumber('type')->name('egg-types.update');
        Route::get('/inventario/colores-huevos', [EggColorController::class, 'index'])->name('egg-colors.index');
        Route::post('/inventario/colores-huevos', [EggColorController::class, 'store'])->name('egg-colors.store');
        Route::patch('/inventario/colores-huevos/{color}', [EggColorController::class, 'update'])->whereNumber('color')->name('egg-colors.update');
        Route::get('/inventario/presentaciones-huevos/{presentation}/precio', [EggPresentationPriceController::class, 'resolve'])->name('egg-prices.resolve');
        Route::get('/inventario/presentaciones-huevos/{presentation}/precios', [EggPresentationPriceController::class, 'index'])->name('egg-prices.index');
        Route::post('/inventario/presentaciones-huevos/{presentation}/precios/{type}/{color}', [EggPresentationPriceController::class, 'store'])->whereNumber(['type', 'color'])->name('egg-prices.create');
        Route::put('/inventario/presentaciones-huevos/{presentation}/precios/{type}/{color}', [EggPresentationPriceController::class, 'store'])->whereNumber(['type', 'color'])->name('egg-prices.store');
        Route::delete('/inventario/presentaciones-huevos/{presentation}/precios/{type}/{color}', [EggPresentationPriceController::class, 'destroy'])->whereNumber(['type', 'color'])->name('egg-prices.destroy');
        Route::get('/inventario/presentaciones-huevos', [EggPresentationController::class, 'index'])->name('egg-presentations.index');
        Route::post('/inventario/presentaciones-huevos', [EggPresentationController::class, 'store'])->name('egg-presentations.store');
        Route::patch('/inventario/presentaciones-huevos/{presentation}', [EggPresentationController::class, 'update'])->name('egg-presentations.update');
        Route::delete('/inventario/presentaciones-huevos/{presentation}', [EggPresentationController::class, 'destroy'])->name('egg-presentations.destroy');

        Route::get('/repartos/unidades', [DeliveryController::class, 'units'])
            ->name('deliveries.units');
        Route::get('/repartos', [DeliveryController::class, 'index'])
            ->name('deliveries.index');
        Route::get('/repartos/{reparto}', [DeliveryController::class, 'show'])
            ->name('deliveries.show');
        Route::post('/repartos/{reparto}/entregas', [DeliveryController::class, 'stop'])
            ->middleware('throttle:delivery-commands')
            ->name('deliveries.stops.store');
        Route::post('/repartos/{reparto}/cobros', [DeliveryController::class, 'payment'])->middleware('throttle:delivery-commands')->name('deliveries.payments.store');
        Route::post('/repartos/{reparto}/cobros/{cobro}/rectificaciones', [DeliveryController::class, 'correctPayment'])
            ->whereUlid('cobro')->middleware('throttle:delivery-commands')->name('deliveries.payments.correct');
        Route::post('/repartos/{reparto}/entregas/{entrega}/rectificaciones', [DeliveryController::class, 'correctStop'])
            ->whereNumber('entrega')->middleware('throttle:delivery-commands')->name('deliveries.stops.correct');
        Route::post('/repartos/{reparto}/cargas', [DeliveryController::class, 'load'])
            ->middleware('throttle:delivery-commands')
            ->name('deliveries.loads.store');
        Route::post('/repartos/{reparto}/ubicaciones/lote', [DeliveryController::class, 'locations'])
            ->middleware('throttle:delivery-location')
            ->name('deliveries.locations.store');
        Route::post('/repartos/{reparto}/cierre', [DeliveryController::class, 'close'])
            ->middleware('throttle:delivery-commands')
            ->name('deliveries.close');
        Route::post('/repartos/{reparto}/conciliacion', [DeliveryController::class, 'reconcile'])
            ->middleware('throttle:delivery-commands')
            ->name('deliveries.reconcile');
        Route::get('/repartos/{reparto}/operaciones-tardias', [DeliveryController::class, 'operationReviews'])->name('deliveries.operation-reviews.index');
        Route::post('/repartos/{reparto}/operaciones-tardias/{operacion}/revision', [DeliveryController::class, 'reviewOperation'])
            ->whereUlid('operacion')->middleware('throttle:delivery-commands')->name('deliveries.operation-reviews.store');

        Route::get('/permisos', [RoleController::class, 'permissions'])->name('permissions.index');
        Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
        Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
        Route::get('/roles/{role}', [RoleController::class, 'show'])->whereNumber('role')->name('roles.show');
        Route::patch('/roles/{role}', [RoleController::class, 'update'])->whereNumber('role')->name('roles.update');
        Route::put('/roles/{role}/permisos', [RoleController::class, 'updatePermissions'])->whereNumber('role')->name('roles.permissions.update');
        Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->whereNumber('role')->name('roles.destroy');
        Route::put('/usuarios/{user}/rol', [UserManagementController::class, 'roles'])->whereNumber('user')->withTrashed()->name('users.role.update');

        Route::get('/users', [UserManagementController::class, 'index'])
            ->middleware('permission:can_manage_users')
            ->name('users.index');
        Route::post('/users', [UserManagementController::class, 'store'])
            ->middleware('permission:can_manage_users')
            ->name('users.store');
        Route::patch('/users/{user}/status', [UserManagementController::class, 'status'])
            ->middleware('permission:can_manage_users')
            ->withTrashed()
            ->name('users.status');
        Route::put('/users/{user}/roles', [UserManagementController::class, 'roles'])
            ->middleware('permission:can_manage_users')
            ->name('users.roles');
        Route::put('/users/{user}/pin', [UserManagementController::class, 'setPin'])
            ->middleware('permission:can_manage_user_pins')
            ->name('users.pin.update');
        Route::delete('/users/{user}/pin', [UserManagementController::class, 'deletePin'])
            ->middleware('permission:can_manage_user_pins')
            ->name('users.pin.destroy');
        Route::post('/users/{user}/pin/unlock', [UserManagementController::class, 'unlockPin'])
            ->middleware('permission:can_manage_user_pins')
            ->name('users.pin.unlock');
        Route::put('/users/{user}/password', [UserManagementController::class, 'password'])
            ->middleware('permission:can_manage_users')
            ->name('users.password');
        Route::delete('/users/{user}/sessions', [UserManagementController::class, 'sessions'])
            ->middleware('permission:can_manage_user_sessions')
            ->name('users.sessions.revoke');

        Route::post('/shared-devices/codes', [SharedDeviceController::class, 'generateCode'])
            ->middleware('permission:can_manage_shared_devices')
            ->name('shared-devices.codes.store');
        Route::get('/shared-devices', [SharedDeviceController::class, 'managedIndex'])
            ->middleware('permission:can_manage_shared_devices')
            ->name('shared-devices.index');
        Route::delete('/shared-devices/{sharedDevice}/pairing', [SharedDeviceController::class, 'revokeDevice'])
            ->middleware('permission:can_manage_shared_devices')
            ->name('shared-devices.revoke');

        Route::post('/shared-device/activity', [SharedDeviceController::class, 'activity'])
            ->middleware(['shared.device:native', 'auth:sanctum', 'shared.session'])
            ->name('shared-device.activity');
        Route::get('/reference/options', ReferenceOptionsController::class)->name('reference-options.index');

        Route::get('/audit/entries', [AuditEntryController::class, 'index'])->name('audit.entries.index');
        Route::get('/auditoria/entradas/{auditEntry}', [AuditEntryController::class, 'show'])->whereNumber('auditEntry')->name('audit.entries.show');
        Route::get('/auditoria/responsables', [AuditActorController::class, 'index'])->name('audit.actors.index');
        Route::get('/gastos/resumen', ExpenseSummaryController::class)->name('reports.expenses.summary');

        Route::middleware(['shared.device:any', 'shared.session.conditional'])->group(function (): void {
            Route::get('/reports/sources', [ReportSourceController::class, 'index'])->name('reports.sources.index');
            Route::get('/donaciones/unidades-productivas', [EggDonationController::class, 'units'])->middleware(['shared.device:any', 'shared.session.conditional'])->name('egg-donations.units');
            Route::get('/reportes/fuentes', [ReportSourceController::class, 'index'])->name('reports.sources.es');
            Route::get('/reportes/{source}/opciones', [ReportOptionsController::class, 'index'])->name('reports.options');
            Route::post('/reportes/{source}/previsualizaciones', [ReportSourceController::class, 'preview'])->middleware('throttle:reporting')->name('reports.previews.es');
            Route::get('/configuraciones-reportes', [ReportPresetController::class, 'index'])->name('report-presets.index.es');
            Route::post('/configuraciones-reportes', [ReportPresetController::class, 'store'])->name('report-presets.store.es');
            Route::get('/configuraciones-reportes/{reportPreset}', [ReportPresetController::class, 'show'])->name('report-presets.show.es');
            Route::patch('/configuraciones-reportes/{reportPreset}', [ReportPresetController::class, 'update'])->name('report-presets.update.es');
            Route::delete('/configuraciones-reportes/{reportPreset}', [ReportPresetController::class, 'destroy'])->name('report-presets.destroy.es');
            Route::post('/reportes/{source}/exportaciones', [ReportExportController::class, 'store'])->middleware('throttle:reporting')->name('report-exports.store.es');
            Route::post('/exportaciones-reportes/combinadas', [ReportExportController::class, 'storeCombined'])->middleware('throttle:reporting')->name('report-exports.combined.store');
            Route::get('/exportaciones-reportes', [ReportExportController::class, 'index'])->name('report-exports.index.es');
            Route::get('/exportaciones-reportes/{reportExport}', [ReportExportController::class, 'show'])->name('report-exports.show.es');
            Route::post('/exportaciones-reportes/{reportExport}/enlaces-temporales', [ReportExportController::class, 'share'])->name('report-exports.share.es');
            Route::post('/unidades-productivas/{productionUnit}/donaciones', [EggDonationController::class, 'store'])
                ->middleware(['shared.device:any', 'shared.session.conditional'])->name('egg-donations.store');
            Route::post('/reports/{source}/previews', [ReportSourceController::class, 'preview'])
                ->middleware('throttle:reporting')
                ->name('reports.previews.store');

            Route::get('/report-presets', [ReportPresetController::class, 'index'])->name('report-presets.index');
            Route::post('/report-presets', [ReportPresetController::class, 'store'])->name('report-presets.store');
            Route::get('/report-presets/{reportPreset}', [ReportPresetController::class, 'show'])->name('report-presets.show');
            Route::patch('/report-presets/{reportPreset}', [ReportPresetController::class, 'update'])->name('report-presets.update');
            Route::delete('/report-presets/{reportPreset}', [ReportPresetController::class, 'destroy'])->name('report-presets.destroy');

            Route::post('/reports/{source}/exports', [ReportExportController::class, 'store'])
                ->middleware('throttle:reporting')
                ->name('report-exports.store');
            Route::get('/report-exports', [ReportExportController::class, 'index'])->name('report-exports.index');
            Route::get('/report-exports/{reportExport}', [ReportExportController::class, 'show'])->name('report-exports.show');
            Route::post('/report-exports/{reportExport}/temporary-links', [ReportExportController::class, 'share'])
                ->name('report-exports.share');
        });

        Route::get('/departments', [DepartmentController::class, 'index'])->name('departments.index');
        Route::post('/departments', [DepartmentController::class, 'store'])->name('departments.store');
        Route::patch('/departments/{department}', [DepartmentController::class, 'update'])
            ->name('departments.update');
        Route::get('/departments/{department}/localities', [LocalityController::class, 'index'])
            ->name('departments.localities.index');
        Route::post('/departments/{department}/localities', [LocalityController::class, 'store'])
            ->name('departments.localities.store');
        Route::patch('/localities/{locality}', [LocalityController::class, 'update'])
            ->name('localities.update');

        Route::get('/production-units', [ProductionUnitController::class, 'index'])
            ->name('production-units.index');
        Route::post('/production-units', [ProductionUnitController::class, 'store'])
            ->name('production-units.store');
        Route::post('/production-units/validate-location', [ProductionUnitController::class, 'validateLocation'])
            ->name('production-units.validate-location');
        Route::get('/production-units/{productionUnit}', [ProductionUnitController::class, 'show'])
            ->name('production-units.show');
        Route::patch('/production-units/{productionUnit}', [ProductionUnitController::class, 'update'])
            ->name('production-units.update');
        Route::patch('/production-units/{productionUnit}/status', [ProductionUnitStatusController::class, 'update'])
            ->name('production-units.status.update');
        Route::get('/production-units/{productionUnit}/poultry-houses', [PoultryHouseController::class, 'index'])
            ->name('production-units.poultry-houses.index');
        Route::get('/production-units/{productionUnit}/egg-stock', [EggStockController::class, 'balance'])->name('egg-stock.balance');
        Route::get('/production-units/{productionUnit}/egg-stock/movements', [EggStockController::class, 'index'])->name('egg-stock.index');
        Route::post('/production-units/{productionUnit}/egg-stock/receipts', [EggStockController::class, 'receipt'])->name('egg-stock.receipts.store');
        Route::post('/production-units/{productionUnit}/egg-stock/issues', [EggStockController::class, 'issue'])->name('egg-stock.issues.store');
        Route::get('/egg-stock/movements/{movement}', [EggStockController::class, 'show'])->name('egg-stock.show');
        Route::patch('/egg-stock/movements/{movement}', [EggStockController::class, 'update'])->name('egg-stock.update');
        Route::post('/egg-stock/movements/{movement}/cancellation', [EggStockController::class, 'cancel'])->name('egg-stock.cancel');
        Route::post('/production-units/{productionUnit}/poultry-houses', [PoultryHouseController::class, 'store'])
            ->name('production-units.poultry-houses.store');
        Route::get('/poultry-houses/{poultryHouse}', [PoultryHouseController::class, 'show'])
            ->name('poultry-houses.show');
        Route::patch('/poultry-houses/{poultryHouse}', [PoultryHouseController::class, 'update'])
            ->name('poultry-houses.update');
        Route::patch('/poultry-houses/{poultryHouse}/status', [PoultryHouseStatusController::class, 'update'])
            ->name('poultry-houses.status.update');

        Route::get('/stock-alimentacion', [FeedStockController::class, 'global'])
            ->name('feed-stock.global');

        Route::middleware(['shared.device:any', 'shared.session.conditional'])->name('flock-feeding.')->group(function (): void {
            Route::get('/lotes/{flock}/alimentacion', [FlockFeedingController::class, 'show'])->name('feeding.show');
            Route::get('/lotes/{flock}/alimentacion/historial', [FlockFeedingController::class, 'history'])->name('feeding.history');
            Route::post('/lotes/{flock}/alimentacion/manual', [FlockFeedingController::class, 'manual'])->name('feeding.manual');
            Route::post('/lotes/{flock}/alimentacion/manual/confirmacion', [FlockFeedingController::class, 'confirmManual'])->name('feeding.manual.confirm');
            Route::post('/lotes/{flock}/alimentacion/automatico', [FlockFeedingController::class, 'automatic'])->name('feeding.automatic');
            Route::get('/lotes/{flock}/consumos-alimento', [FeedConsumptionController::class, 'index'])->name('consumptions.index');
            Route::get('/lotes/{flock}/consumos-alimento/{consumption}', [FeedConsumptionController::class, 'show'])->whereNumber('consumption')->name('consumptions.show');
            Route::post('/lotes/{flock}/consumos-alimento/{consumption}/rectificaciones', [FeedConsumptionController::class, 'correct'])->whereNumber('consumption')->name('consumptions.correct');
        });
        Route::middleware(['shared.device:any', 'shared.session.conditional'])->name('feed-recipes.')->group(function (): void {
            Route::get('/elaboraciones', [FeedManufactureController::class, 'index'])->name('manufactures.index');
            Route::post('/elaboraciones', [FeedManufactureController::class, 'store'])->name('manufactures.store');
            Route::get('/elaboraciones/{operation}', [FeedManufactureController::class, 'show'])->whereNumber('operation')->name('manufactures.show');
            Route::post('/elaboraciones/{operation}/cancelacion', [FeedManufactureController::class, 'cancel'])->whereNumber('operation')->name('manufactures.cancel');
            Route::get('/saldos-alimento', [FeedBalanceController::class, 'index'])->name('balances.index');
            Route::get('/unidades-productivas/{productionUnit}/recetas/{recipe}/saldo', [FeedBalanceController::class, 'show'])->name('balances.show');
            Route::patch('/unidades-productivas/{productionUnit}/recetas/{recipe}/minimo', [FeedBalanceMinimumController::class, 'update'])->name('balances.minimum');
            Route::get('/unidades-productivas/{productionUnit}/alertas-cobertura-racion', [FeedCoverageThresholdController::class, 'show'])->name('coverage-alerts.show');
            Route::put('/unidades-productivas/{productionUnit}/alertas-cobertura-racion', [FeedCoverageThresholdController::class, 'update'])->name('coverage-alerts.update');
            Route::get('/ajustes-alimentacion', [FeedAdjustmentController::class, 'index'])->name('adjustments.index');
            Route::post('/unidades-productivas/{productionUnit}/recetas/{recipe}/ajustes', [FeedAdjustmentController::class, 'feed'])->name('adjustments.feed');
            Route::post('/plantas-racion/{poultryHouse}/ingredientes/{product}/ajustes', [FeedAdjustmentController::class, 'ingredient'])->name('adjustments.ingredient');
        });
        Route::get('/recetas', [FeedRecipeController::class, 'index'])->name('feed-recipes.index');
        Route::post('/recetas', [FeedRecipeController::class, 'store'])->name('feed-recipes.store');
        Route::get('/recetas/{recipe}', [FeedRecipeController::class, 'show'])->whereNumber('recipe')->name('feed-recipes.show');
        Route::patch('/recetas/{recipe}/cantidades', [FeedRecipeController::class, 'update'])->whereNumber('recipe')->name('feed-recipes.quantities.update');
        Route::patch('/recetas/{recipe}/estado', [FeedRecipeController::class, 'status'])->whereNumber('recipe')->name('feed-recipes.status.update');
        Route::post('/recetas/{recipe}/calculo', [FeedRecipeController::class, 'calculate'])->whereNumber('recipe')->name('feed-recipes.calculate');
        Route::get('/unidades-productivas/{productionUnit}/stock-alimentacion', [FeedStockController::class, 'byProductionUnit'])
            ->name('feed-stock.production-units.show');
        Route::get('/plantas-racion/{poultryHouse}/stock', [FeedStockController::class, 'byHouse'])
            ->name('feed-stock.plants.show');
        Route::post('/plantas-racion/{poultryHouse}/ingredientes', [FeedStockController::class, 'store'])
            ->name('feed-stock.ingredients.store');

        Route::get('/poultry-houses/{poultryHouse}/maintenances', [MaintenanceController::class, 'index'])->name('maintenances.index');
        Route::get('/poultry-houses/{poultryHouse}/maintenances/latest', [MaintenanceController::class, 'latest'])->name('maintenances.latest');
        Route::post('/poultry-houses/{poultryHouse}/maintenances', [MaintenanceController::class, 'store'])->name('maintenances.store');
        Route::get('/maintenances/{maintenance}', [MaintenanceController::class, 'show'])->name('maintenances.show');
        Route::patch('/maintenances/{maintenance}', [MaintenanceController::class, 'update'])->name('maintenances.update');
        Route::post('/maintenances/{maintenance}/cancellation', [MaintenanceController::class, 'cancel'])->name('maintenances.cancel');

        Route::get('/administration', AdminController::class)->name('admin.dashboard');

        Route::get('/suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
        Route::post('/suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
        Route::get('/suppliers/{supplier}', [SupplierController::class, 'show'])->name('suppliers.show');
        Route::patch('/suppliers/{supplier}', [SupplierController::class, 'update'])->name('suppliers.update');
        Route::patch('/suppliers/{supplier}/status', [SupplierStatusController::class, 'update'])->name('suppliers.status.update');

        Route::get('/products', [ProductController::class, 'index'])->name('products.index');
        Route::get('/medicines', [MedicineController::class, 'index'])->name('medicines.index');
        Route::post('/medicines', [MedicineController::class, 'store'])->name('medicines.store');
        Route::get('/vacunas', [VaccineController::class, 'index'])->name('vaccines.index');
        Route::post('/vacunas', [VaccineController::class, 'store'])->name('vaccines.store');
        Route::get('/vacunas/{vaccine}', [VaccineController::class, 'show'])->name('vaccines.show');
        Route::patch('/vacunas/{vaccine}', [VaccineController::class, 'update'])->name('vaccines.update');
        Route::patch('/vacunas/{vaccine}/estado', [VaccineStatusController::class, 'update'])->name('vaccines.status.update');
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
        Route::get('/products/{product}', [ProductController::class, 'show'])->name('products.show');
        Route::patch('/products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::patch('/products/{product}/status', [ProductStatusController::class, 'update'])->name('products.status.update');

        Route::get('/stock-locations', [StockLocationController::class, 'index'])->name('stock-locations.index');
        Route::post('/stock-locations', [StockLocationController::class, 'store'])->name('stock-locations.store');
        Route::get('/stock-locations/{stockLocation}', [StockLocationController::class, 'show'])->name('stock-locations.show');
        Route::patch('/stock-locations/{stockLocation}', [StockLocationController::class, 'update'])->name('stock-locations.update');
        Route::patch('/stock-locations/{stockLocation}/status', [StockLocationStatusController::class, 'update'])->name('stock-locations.status.update');

        Route::get('/inventario/productos-permitidos', [InventoryReadController::class, 'allowedProducts'])->name('inventory.allowed-products.index');
        Route::post('/inventario/saldos/{stockBalance}/regularizaciones', [StockRegularizationController::class, 'store'])->name('inventory.regularizations.store');

        Route::prefix('inventory')->name('inventory.')->group(function (): void {
            Route::get('/balances', [InventoryReadController::class, 'balances'])->name('balances.index');
            Route::patch('/balances/{stockBalance}/minimum-stock', [InventoryReadController::class, 'minimum'])->name('balances.minimum');
            Route::get('/movements', [InventoryReadController::class, 'movements'])->name('movements.index');
            Route::get('/movements/{inventoryMovement}', [InventoryReadController::class, 'movement'])->name('movements.show');
            Route::post('/receipts', [InventoryMovementController::class, 'receive'])->name('receipts.store');
            Route::post('/issues', [InventoryMovementController::class, 'issue'])->name('issues.store');
            Route::post('/losses', [InventoryMovementController::class, 'loss'])->name('losses.store');
            Route::post('/adjustments', [InventoryMovementController::class, 'adjust'])->name('adjustments.store');
            Route::post('/transfers', [InventoryMovementController::class, 'transfer'])->name('transfers.store');
            Route::post('/movements/{inventoryMovement}/reversals', [InventoryMovementController::class, 'reverse'])->name('movements.reversals.store');
        });
    });

    Route::get('/report-exports/{reportExport}/download', [ReportExportController::class, 'download'])
        ->middleware(ReportDownloadAccess::class)->name('report-exports.download');
    Route::get('/exportaciones-reportes/{reportExport}/descarga', [ReportExportController::class, 'download'])->middleware(ReportDownloadAccess::class)->name('report-exports.download.es');
});
