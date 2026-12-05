<?php

namespace Tests\Feature\ReportingAndAnalytics;

use App\Actions\ReportingAndAnalytics\DownloadReportExportAction;
use App\DTO\ReportingAndAnalytics\ReportResultData;
use App\Enums\ReportingAndAnalytics\ReportExportStatus;
use App\Jobs\ReportingAndAnalytics\GenerateReportExport;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockLocation;
use App\Models\ReportingAndAnalytics\ReportExport;
use App\Models\ReportingAndAnalytics\ReportPreset;
use App\Models\SuppliersAndCatalogs\Product;
use App\Models\User;
use App\Services\ReportingAndAnalytics\ReportQueryNormalizer;
use App\Services\ReportingAndAnalytics\ReportSnapshotStore;
use App\Services\ReportingAndAnalytics\ReportSourceRegistry;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class ReportingEndpointTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_download_distinguishes_missing_file_from_expired_retention_and_audits_expiration(): void
    {
        Storage::fake('local');
        $owner = $this->userWithPermissions(['can_view_reports', 'can_view_inventory']);
        Sanctum::actingAs($owner, ['*']);
        $export = $this->completedExport($owner);
        $url = '/api/v1/exportaciones-reportes/'.$export->id.'/descarga';
        Storage::disk('local')->delete($export->path);
        $this->getJson($url)->assertConflict();
        $this->assertSame(ReportExportStatus::Completed, $export->fresh()->status);
        $this->assertDatabaseMissing('activity_log', ['event' => 'report_export_expired', 'subject_id' => $export->id]);

        $export->update(['expires_at' => now()->subMinute()]);
        $this->getJson($url)->assertConflict();
        $this->assertSame(ReportExportStatus::Expired, $export->fresh()->status);
        $this->assertSame(1, ReportExport::query()->whereKey($export->id)->where('status', 'expired')->count());
        $this->assertDatabaseHas('activity_log', ['event' => 'report_export_expired', 'subject_id' => $export->id]);
    }

    public function test_recovery_command_queues_only_stale_pending_unexpired_exports(): void
    {
        $this->freezeTime();
        Queue::fake();
        $stale = ReportExport::factory()->create(['created_at' => now()->subMinutes(2)]);
        ReportExport::factory()->create(['created_at' => now()->subSeconds(30)]);
        ReportExport::factory()->create(['created_at' => now()->subMinutes(2), 'expires_at' => now()->subSecond()]);
        ReportExport::factory()->create([
            'created_at' => now()->subMinutes(2), 'status' => ReportExportStatus::Completed,
        ]);

        $this->artisan('app:recover-pending-report-exports')->assertSuccessful();
        Queue::assertPushed(GenerateReportExport::class, 1);
        Queue::assertPushedOn('reporting', GenerateReportExport::class, fn (GenerateReportExport $job) =>
            $job->reportExportId === $stale->id && $job->connection === 'redis' && $job->afterCommit === true);
    }

    public function test_report_lists_are_paginated_validated_and_scoped_to_the_owner(): void
    {
        $owner = $this->userWithPermissions(['can_view_reports', 'can_manage_report_presets', 'can_view_inventory']);
        $other = User::factory()->create();
        $pending = ReportExport::factory()->for($owner)->create();
        ReportExport::factory()->for($owner)->create(['status' => ReportExportStatus::Failed]);
        ReportExport::factory()->for($other)->create();
        $alpha = ReportPreset::factory()->for($owner)->create(['name' => 'Alpha']);
        ReportPreset::factory()->for($owner)->create(['name' => 'Zulu']);
        ReportPreset::factory()->for($other)->create(['name' => 'Aardvark']);

        Sanctum::actingAs($owner, ['*']);
        $exports = '/api/v1/exportaciones-reportes';
        $presets = '/api/v1/configuraciones-reportes';
        $this->getJson($exports.'?status=pending&per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $pending->id);
        $this->getJson($exports.'?status=unknown')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->getJson($presets.'?per_page=1&page=1')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $alpha->id);
        $this->getJson($presets.'?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    }

    public function test_report_options_publish_allowed_values_and_reject_unknown_sources(): void
    {
        Sanctum::actingAs($this->userWithPermissions(['can_view_reports', 'can_view_inventory']), ['*']);
        $product = Product::factory()->create(['name' => 'Coverage option A']);
        Product::factory()->create(['name' => 'Unrelated inventory item']);
        $options = '/api/v1/reportes/inventory.movements/opciones';
        $this->getJson($options.'?field=type')->assertOk()
            ->assertJsonFragment(['value' => 'receipt', 'label' => 'receipt']);
        $this->getJson($options.'?field=product_id&search=Coverage%20option')->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.value', $product->id);
        $this->getJson($options.'?field=unknown')->assertUnprocessable()->assertJsonValidationErrors('field');
        $this->getJson('/api/v1/reportes/unknown.source/opciones?field=type')->assertNotFound();
    }

    // Flujo: lista únicamente las fuentes para las que el usuario tiene permiso funcional.
    public function test_sources_require_reports_and_source_permissions(): void
    {
        // Preparación: autentica un usuario con permiso general y de inventario.
        Sanctum::actingAs($this->userWithPermissions(['can_view_reports', 'can_view_inventory']), ['*']);

        // Acción: consulta el catálogo público de fuentes.
        $response = $this->getJson('/api/v1/reports/sources');

        // Verificación: confirma que la fuente real de inventario está publicada.
        $response->assertOk()->assertJsonPath('data.0.key', 'inventory.stock-balances');
    }

    // Flujo: valida una consulta inválida sin ejecutar SQL de la fuente.
    public function test_preview_rejects_non_allowlisted_columns(): void
    {
        // Preparación: autentica un usuario con permisos de consulta.
        Sanctum::actingAs($this->userWithPermissions(['can_view_reports', 'can_view_inventory']), ['*']);

        // Acción: solicita una columna interna que no está en el contrato.
        $response = $this->postJson('/api/v1/reports/inventory.stock-balances/previews', [
            'columns' => ['stock_balances.password'],
        ]);

        // Verificación: confirma un problema de validación en español.
        $response->assertUnprocessable()->assertJsonPath('type', 'https://httpstatuses.com/422');
    }

    // Flujo: acepta la paginación pública sin convertirla al vocabulario interno antes de normalizar.
    public function test_preview_accepts_public_pagination_keys(): void
    {
        // Preparación: autentica un usuario con permisos de consulta de inventario.
        Sanctum::actingAs($this->userWithPermissions(['can_view_reports', 'can_view_inventory']), ['*']);

        // Acción: envía la consulta con las claves públicas usadas por el frontend.
        $response = $this->postJson('/api/v1/reports/inventory.stock-balances/previews', [
            'groupings' => ['product'],
            'metrics' => ['available_stock'],
            'page' => 1,
            'per_page' => 50,
        ]);

        // Verificación: confirma que la consulta llega al normalizador y produce resultado.
        $response->assertOk()->assertJsonPath('data.pagination.current_page', 1);
    }

    // Flujo: agrupa saldos sin una métrica explícita; verifica que suma por dimensión.
    public function test_grouping_adds_a_metric_and_aggregates_rows(): void
    {
        // Preparación: crea dos saldos del mismo producto en ubicaciones distintas.
        Sanctum::actingAs($this->userWithPermissions(['can_view_reports', 'can_view_inventory']), ['*']);
        $product = Product::factory()->create(['name' => 'Maíz agrupado']);
        StockBalance::factory()->for($product, 'product')->for(StockLocation::factory(), 'stockLocation')->create([
            'on_hand_quantity' => '3.000000',
        ]);
        StockBalance::factory()->for($product, 'product')->for(StockLocation::factory(), 'stockLocation')->create([
            'on_hand_quantity' => '7.000000',
        ]);

        // Acción: agrupa por producto sin marcar ninguna métrica en la solicitud.
        $response = $this->postJson('/api/v1/reports/inventory.stock-balances/previews', [
            'groupings' => ['product'],
        ]);

        // Verificación: devuelve una sola fila con la suma del stock disponible.
        $response->assertOk()
            ->assertJsonPath('data.columns.2', 'available_stock')
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.rows.0.product', 'Maíz agrupado')
            ->assertJsonPath('data.rows.0.available_stock', '10.000000');
    }

    // Flujo: agrupa los movimientos por día y tipo, como el indicador de inventario.
    public function test_preview_groups_movements_by_day_without_missing_sort_alias(): void
    {
        // Preparación: autentica un usuario con permisos de consulta de reportes e inventario.
        Sanctum::actingAs($this->userWithPermissions(['can_view_reports', 'can_view_inventory']), ['*']);

        // Acción: solicita la agrupación usada por el indicador de movimientos.
        $response = $this->postJson('/api/v1/reports/inventory.movements/previews', [
            'groupings' => ['day', 'type'],
            'metrics' => ['movement_count'],
            'page' => 1,
            'per_page' => 100,
        ]);

        // Verificación: el orden por defecto usa la primera agrupación sin lanzar una excepción.
        $response->assertOk()
            ->assertJsonPath('data.columns.0', 'day')
            ->assertJsonPath('data.columns.1', 'type')
            ->assertJsonPath('data.columns.2', 'movement_count');
    }

    // Flujo: crea un preset y verifica que solo el propietario pueda consultarlo.
    public function test_presets_are_private_to_the_authenticated_user(): void
    {
        // Preparación: autentica al propietario con permisos de presets e inventario.
        $owner = $this->userWithPermissions(['can_manage_report_presets', 'can_view_reports', 'can_view_inventory']);
        Sanctum::actingAs($owner, ['*']);

        // Acción: crea una configuración válida para la fuente de saldos.
        $created = $this->postJson('/api/v1/report-presets', [
            'name' => 'Stock mensual',
            'source_key' => 'inventory.stock-balances',
            'configuration' => [
                'groupings' => ['product'],
                'metrics' => ['available_stock'],
                'page' => 2,
                'per_page' => 25,
            ],
        ])->assertCreated();

        // Verificación: confirma el preset y su normalización de unidad.
        $created->assertJsonPath('data.configuration.groupings.1', 'base_unit');
        $preset = ReportPreset::query()->firstOrFail();

        // Acción: autentica a otro usuario e intenta leer el preset ajeno.
        Sanctum::actingAs($this->userWithPermissions(['can_manage_report_presets']), ['*']);
        $this->getJson('/api/v1/report-presets/'.$preset->getKey())->assertForbidden();
    }

    // Flujo: solicita una exportación y verifica idempotencia, cola y auditoría inicial.
    public function test_export_request_is_idempotent_and_queued(): void
    {
        // Preparación: autentica al solicitante y evita ejecutar el worker durante la prueba.
        $actor = $this->userWithPermissions(['can_view_reports', 'can_export_reports', 'can_view_inventory']);
        Sanctum::actingAs($actor, ['*']);
        Queue::fake();
        $key = (string) Str::uuid();
        $payload = ['format' => 'xlsx', 'groupings' => ['product'], 'metrics' => ['available_stock']];

        // Acción 1: solicita la generación del archivo.
        $first = $this->postJson('/api/v1/reports/inventory.stock-balances/exports', $payload, [
            'Idempotency-Key' => $key,
        ])->assertAccepted();

        // Acción 2: repite la solicitud con la misma clave y contenido.
        $second = $this->postJson('/api/v1/reports/inventory.stock-balances/exports', $payload, [
            'Idempotency-Key' => $key,
        ])->assertAccepted();

        // Verificación: confirma un único registro, un único job y la misma operación.
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertDatabaseCount('report_exports', 1);
        Queue::assertPushed(GenerateReportExport::class, 1);
        $this->assertDatabaseHas('activity_log', ['event' => 'report_export_requested']);
    }

    // Flujo: descarga un archivo completado con un Bearer token real.
    public function test_completed_exports_download_with_bearer_token(): void
    {
        // Preparación: registra un archivo completado en el disco privado.
        Storage::fake('local');
        $owner = $this->userWithPermissions(['can_view_reports', 'can_view_inventory']);
        $export = $this->completedExport($owner);
        $token = $owner->createToken('download-test')->plainTextToken;

        // Acción 1: descarga el archivo usando la autenticación Sanctum.
        $this->withToken($token)->get('/api/v1/report-exports/'.$export->getKey().'/download')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=test.xlsx');
    }

    // Flujo: descarga un archivo completado mediante una firma temporal sin autenticación.
    public function test_completed_exports_download_with_temporary_signature(): void
    {
        // Preparación: registra un archivo completado en el disco privado.
        Storage::fake('local');
        $export = $this->completedExport(User::factory()->create());

        // Acción: genera y consume el enlace temporal sin una sesión autenticada.
        $signedUrl = URL::temporarySignedRoute(
            'api.v1.report-exports.download',
            now()->addMinutes(5),
            ['reportExport' => $export->getKey(), 'share' => 1],
        );

        // Verificación: confirma que la firma habilita la misma descarga privada.
        $this->get($signedUrl)->assertOk()->assertHeader('Content-Disposition', 'attachment; filename=test.xlsx');
    }

    // Flujo: crea un enlace temporal que muestra el reporte como HTML sin autenticación.
    public function test_temporary_report_link_renders_html_report(): void
    {
        // Preparación: registra una exportación disponible y autentica al propietario con permiso para compartir.
        Storage::fake('local');
        $owner = $this->userWithPermissions(['can_share_reports', 'can_view_reports', 'can_view_inventory']);
        $export = $this->completedExport($owner);
        Sanctum::actingAs($owner, ['*']);

        // Acción 1: solicita el enlace temporal mediante el endpoint existente.
        $link = $this->postJson('/api/v1/report-exports/'.$export->getKey().'/temporary-links', [
            'expires_in' => 5,
        ])->assertCreated()->json('url');

        // Acción 2: consume el enlace como visitante anónimo.
        $this->app['auth']->forgetGuards();
        $response = $this->get($link);

        // Verificación: confirma que el enlace devuelve una vista HTML, no el archivo descargable.
        $response->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('Saldos de inventario')
            ->assertSee('test.xlsx');
    }

    // Flujo: aplica el formato de cantidades del inventario en la vista HTML compartida.
    public function test_shared_report_formats_quantity_values(): void
    {
        // Preparación: construye un resultado con cantidades en la escala de PostgreSQL.
        $source = app(ReportSourceRegistry::class)
            ->get('inventory.stock-balances')
            ->definition();
        $result = new ReportResultData(
            sourceKey: $source->key,
            definitionVersion: $source->definitionVersion,
            columns: ['available_quantity'],
            rows: [['available_quantity' => '48.000000'], ['available_quantity' => '95.650000']],
            aggregates: [],
            units: ['available_quantity' => 'base_unit'],
            currentPage: 1,
            perPage: 50,
            total: 2,
            lastPage: 1,
            generatedAt: now(),
        );
        $export = new ReportExport(['file_name' => 'test.xlsx', 'completed_at' => now()]);

        // Acción: renderiza la vista que consume el enlace temporal.
        $html = view('reporting.report-export', compact('export', 'source', 'result'))->render();

        // Verificación: conserva un decimal adicional al último decimal significativo.
        $this->assertStringContainsString('48.0', $html);
        $this->assertStringContainsString('95.650', $html);
        $this->assertStringNotContainsString('48.000000', $html);
        $this->assertStringNotContainsString('95.650000', $html);
    }

    // Flujo: comparte con cada duración ofrecida y conserva el archivo por todo el plazo solicitado.
    #[TestWith([30, '2026-10-13T12:30:00Z'])]
    #[TestWith([60, '2026-10-13T13:00:00Z'])]
    #[TestWith([360, '2026-10-13T18:00:00Z'])]
    #[TestWith([720, '2026-10-14T00:00:00Z'])]
    #[TestWith([1440, '2026-10-14T12:00:00Z'])]
    #[TestWith([10080, '2026-10-20T12:00:00Z'])]
    #[TestWith([43200, '2026-11-12T12:00:00Z'])]
    public function test_share_duration_is_honored_without_shortening_file_retention(int $minutes, string $expectedExpiry): void
    {
        // Preparación: congela la fecha y crea el archivo privado con vencimiento habitual de 24 horas.
        $this->travelTo(Carbon::parse('2026-10-13T12:00:00Z')->setTimezone(config('app.timezone')));
        Storage::fake('local');
        $owner = $this->userWithPermissions(['can_share_reports', 'can_view_reports', 'can_view_inventory']);
        $export = $this->completedExport($owner);
        Sanctum::actingAs($owner);

        // Acción: solicita la duración elegida mediante el contrato público.
        $response = $this->postJson('/api/v1/exportaciones-reportes/'.$export->id.'/enlaces-temporales', ['expires_in' => $minutes])->assertCreated();
        $this->assertSame(Carbon::parse($expectedExpiry)->timestamp, Carbon::parse($response->json('expires_at'))->timestamp);
        $expectedFileExpiry = $minutes <= 1440 ? '2026-10-14T12:00:00Z' : $expectedExpiry;
        $this->assertSame(Carbon::parse($expectedFileExpiry)->timestamp, $export->refresh()->expires_at->timestamp);
        $this->assertSame($export->expires_at->timestamp, Carbon::parse($response->json('file_expires_at'))->timestamp);
        $this->assertDatabaseHas('activity_log', ['event' => 'report_export_link_created', 'subject_id' => $export->id]);
    }

    // Flujo: un enlace largo conserva la instantánea; crear uno corto no revoca ni acorta el anterior.
    public function test_long_share_survives_cleanup_and_short_links_keep_their_own_expiration(): void
    {
        // Preparación: crea dos firmas para la misma exportación con duraciones distintas.
        $this->travelTo(Carbon::parse('2026-10-13T12:00:00Z')->setTimezone(config('app.timezone')));
        Storage::fake('local');
        $owner = $this->userWithPermissions(['can_share_reports', 'can_view_reports', 'can_view_inventory']);
        $export = $this->completedExport($owner);
        Sanctum::actingAs($owner);
        $longLink = $this->postJson('/api/v1/exportaciones-reportes/'.$export->id.'/enlaces-temporales', ['expires_in' => 43200])->assertCreated()->json('url');
        $shortLink = $this->postJson('/api/v1/exportaciones-reportes/'.$export->id.'/enlaces-temporales', ['expires_in' => 30])->assertCreated()->json('url');

        // Acción: ejecuta limpieza después del vencimiento original y consulta ambas firmas sin sesión.
        $this->travel(2)->days();
        $this->artisan('app:cleanup-expired-report-exports')->assertSuccessful();
        Storage::disk('local')->assertExists($export->path);
        $this->app['auth']->forgetGuards();
        $this->get($longLink)->assertOk()->assertSee('test.xlsx');
        $this->get($shortLink)->assertForbidden();
        $this->assertSame(ReportExportStatus::Completed, $export->refresh()->status);

        // Acción: vencidos los 30 días, la firma deja de funcionar y la limpieza elimina archivo e instantánea.
        $this->travel(29)->days();
        $this->get($longLink)->assertForbidden();
        $this->artisan('app:cleanup-expired-report-exports')->assertSuccessful();
        $this->assertSame(ReportExportStatus::Expired, $export->refresh()->status);
        $this->assertSame([], Storage::disk('local')->allFiles('report-exports'));
    }

    // Flujo: rechaza duraciones fuera del rango sin ampliar el archivo ni crear auditoría de enlace.
    #[TestWith([0])]
    #[TestWith([43201])]
    public function test_invalid_share_duration_returns_422_without_extending_retention(int $minutes): void
    {
        // Preparación: registra un archivo vigente y conserva su vencimiento original.
        $this->travelTo(Carbon::parse('2026-10-13T12:00:00Z')->setTimezone(config('app.timezone')));
        Storage::fake('local');
        $owner = $this->userWithPermissions(['can_share_reports', 'can_view_reports', 'can_view_inventory']);
        $export = $this->completedExport($owner);
        $expiry = $export->expires_at->timestamp;
        Sanctum::actingAs($owner);
        // Acción: envía un plazo inválido y comprueba que no mutó la exportación.
        $this->postJson('/api/v1/exportaciones-reportes/'.$export->id.'/enlaces-temporales', ['expires_in' => $minutes])->assertUnprocessable()->assertJsonValidationErrors('expires_in');
        $this->assertSame($expiry, $export->refresh()->expires_at->timestamp);
        $this->assertDatabaseMissing('activity_log', ['event' => 'report_export_link_created', 'subject_id' => $export->id]);
    }

    // Flujo: una exportación ya vencida no revive al solicitar un enlace largo.
    public function test_expired_export_cannot_be_extended(): void
    {
        // Preparación: conserva el archivo, pero vence su disponibilidad.
        $this->travelTo(Carbon::parse('2026-10-13T12:00:00Z')->setTimezone(config('app.timezone')));
        Storage::fake('local');
        $owner = $this->userWithPermissions(['can_share_reports', 'can_view_reports', 'can_view_inventory']);
        $export = $this->completedExport($owner);
        $export->update(['expires_at' => now()->subMinute()]);
        $expiry = $export->expires_at->timestamp;
        Sanctum::actingAs($owner);
        // Acción: rechaza la renovación y mantiene el vencimiento anterior.
        $this->postJson('/api/v1/exportaciones-reportes/'.$export->id.'/enlaces-temporales', ['expires_in' => 43200])->assertConflict();
        $this->assertSame($expiry, $export->refresh()->expires_at->timestamp);
    }

    // Flujo: una lectura anterior no marca vencido un archivo cuya disponibilidad ya se amplió.
    public function test_download_rechecks_current_retention_before_expiring_a_stale_model(): void
    {
        // Preparación: representa una consulta desactualizada sin modificar la vigencia real del archivo.
        Storage::fake('local');
        $export = $this->completedExport(User::factory()->create());
        $stale = $export->fresh();
        $stale->expires_at = now()->subMinute();
        // Acción: la descarga toma el bloqueo y conserva la ampliación vigente en la base.
        $response = app(DownloadReportExportAction::class)->execute($stale);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(ReportExportStatus::Completed, $export->refresh()->status);
        $this->assertDatabaseMissing('activity_log', ['event' => 'report_export_expired', 'subject_id' => $export->id]);
    }

    private function completedExport(User $owner): ReportExport
    {
        $export = ReportExport::factory()->for($owner)->create([
            'status' => ReportExportStatus::Completed,
            'path' => 'report-exports/test.xlsx',
            'file_name' => 'test.xlsx',
            'file_size' => 7,
            'completed_at' => now(),
        ]);
        Storage::disk('local')->put('report-exports/test.xlsx', 'content');
        // Congela el dataset de prueba para que el HTML no consulte datos posteriores.
        $source = app(ReportSourceRegistry::class)->get($export->source_key);
        $input = $export->query;
        unset($input['source_key'], $input['definition_version']);
        $query = app(ReportQueryNormalizer::class)->normalize($export->source_key, $input);
        app(ReportSnapshotStore::class)->create('report-exports', $source, $query, 100);

        return $export;
    }

    /** @param list<string> $permissions */
    private function userWithPermissions(array $permissions): User
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            $user->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }
}
