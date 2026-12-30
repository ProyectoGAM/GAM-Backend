<?php

use App\Models\Deliveries\Delivery;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// El primer barrido es a medianoche; los siguientes recuperan repartos vencidos.
Schedule::command('repartos:cerrar-vencidos')->everyFiveMinutes()->timezone(Delivery::CLOSING_TIMEZONE)
    ->onOneServer()->withoutOverlapping(15)->runInBackground();

$cleanupSchedule = Schedule::command('app:cleanup-expired-report-exports');
match (config('reporting.cleanup_schedule', 'hourly')) {
    'daily' => $cleanupSchedule->daily(),
    'weekly' => $cleanupSchedule->weekly(),
    default => $cleanupSchedule->hourly(),
};
$cleanupSchedule->withoutOverlapping()->onOneServer();

Schedule::command('alimentacion:consumir')->dailyAt('00:00')->timezone('America/Montevideo')->withoutOverlapping()->onOneServer();
Schedule::command('alimentacion:evaluar-cobertura')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();
Schedule::command('alimentacion:evaluar-revision-manual')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();
Schedule::command('manejo:evaluar-sanidad')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();
Schedule::command('manejo:evaluar-tareas')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();
Schedule::command('lotes:evaluar-recolecciones-diarias')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();
Schedule::command('galpones:evaluar-capacidad')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();
Schedule::command('inventario:evaluar-minimos')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();
Schedule::command('inventario:evaluar-stock-huevos')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();
Schedule::command('vehiculos:evaluar-intervenciones')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();
Schedule::command('vehiculos:evaluar-documentos')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();
Schedule::command('app:recover-pending-report-exports')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
