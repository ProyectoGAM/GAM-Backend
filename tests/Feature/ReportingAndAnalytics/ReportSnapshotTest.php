<?php

namespace Tests\Feature\ReportingAndAnalytics;

use App\Enums\ReportingAndAnalytics\ReportExportStatus;
use App\Exceptions\ReportingAndAnalytics\ReportConflict;
use App\Exceptions\ReportingAndAnalytics\ReportQueryValidationException;
use App\Jobs\ReportingAndAnalytics\GenerateReportExport;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\InventoryMovementLine;
use App\Models\Lots\EggCollection;
use App\Models\Lots\Flock;
use App\Models\ReportingAndAnalytics\ReportExport;
use App\Models\User;
use App\Services\ReportingAndAnalytics\ReportExportWriter;
use App\Services\ReportingAndAnalytics\ReportQueryNormalizer;
use App\Services\ReportingAndAnalytics\ReportSnapshotStore;
use App\Services\ReportingAndAnalytics\ReportSourceRegistry;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\SimpleExcel\SimpleExcelReader;
use Tests\TestCase;

final class ReportSnapshotTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_inventory_export_writes_filtered_rows_and_ignores_replayed_completed_jobs(): void
    {
        Storage::fake('local');
        $owner = $this->owner();
        foreach (['can_view_inventory', 'can_export_reports'] as $permission) {
            $owner->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $movement = InventoryMovement::factory()->create(['occurred_at' => '2026-10-20 12:00:00']);
        $line = InventoryMovementLine::factory()->create(['inventory_movement_id' => $movement->id]);
        InventoryMovementLine::factory()->create();
        $query = app(ReportQueryNormalizer::class)->normalize('inventory.movements', [
            'columns' => ['physical_delta'],
            'filters' => [['field' => 'product_id', 'operator' => 'in', 'value' => [(string) $line->product_id]]],
            'from' => '2026-10-20', 'to' => '2026-10-21',
        ]);
        $this->assertSame(['physical_delta', 'base_unit'], $query->columns);
        $this->assertSame([$line->product_id], $query->filters[0]['value']);
        $export = ReportExport::factory()->for($owner)->create([
            'source_key' => $query->sourceKey, 'definition_version' => $query->definitionVersion, 'query' => $query->toArray(),
        ]);

        $job = new GenerateReportExport($export->id);
        $this->assertSame(['reporting', 'report-export:'.$export->id], $job->tags());
        app()->call($job->handle(...));
        $export->refresh();
        $this->assertSame(ReportExportStatus::Completed, $export->status);
        Storage::disk('local')->assertExists($export->path);
        $rows = SimpleExcelReader::create(Storage::disk('local')->path($export->path))->getRows()->all();
        $this->assertCount(1, $rows);
        $this->assertContains('kg', array_values($rows[0]));
        $before = $export->getRawOriginal('completed_at');
        $this->travel(1)->minutes();
        app()->call($job->handle(...));
        $job->failed(new \RuntimeException('Late failure'));
        $this->assertSame($before, $export->fresh()->getRawOriginal('completed_at'));
        $this->assertSame(ReportExportStatus::Completed, $export->fresh()->status);
    }

    public function test_export_failure_persists_safe_message_and_does_not_retry_expired_export(): void
    {
        Storage::fake('local');
        $owner = $this->owner();
        $owner->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate('can_export_reports', 'web'));
        $query = app(ReportQueryNormalizer::class)->normalize('lots.egg-production', ['columns' => ['quantity']]);
        $expired = ReportExport::factory()->for($owner)->create([
            'source_key' => $query->sourceKey, 'definition_version' => $query->definitionVersion,
            'query' => $query->toArray(), 'expires_at' => now()->subMinute(),
        ]);
        $expiredJob = new GenerateReportExport($expired->id);
        app()->call($expiredJob->handle(...));
        app()->call($expiredJob->handle(...));
        $this->assertSame(ReportExportStatus::Expired, $expired->fresh()->status);
        $this->assertSame([], Storage::disk('local')->allFiles());

        $failed = ReportExport::factory()->for($owner)->create();
        (new GenerateReportExport($failed->id))->failed(new \RuntimeException('Internal storage location'));
        $failed->refresh();
        $this->assertSame(ReportExportStatus::Failed, $failed->status);
        $this->assertSame('generation_failed', $failed->failure_code);
        $this->assertNotNull($failed->failed_at);
        $this->assertStringNotContainsString('Internal storage location', $failed->failure_message);
        $this->assertDatabaseHas('activity_log', ['event' => 'report_export_failed', 'subject_id' => $failed->id]);
    }

    public function test_inventory_report_filters_grouped_rows_before_aggregation(): void
    {
        $movement = InventoryMovement::factory()->create();
        $line = InventoryMovementLine::factory()->create(['inventory_movement_id' => $movement->id]);
        $excluded = InventoryMovementLine::factory()->create();
        $query = app(ReportQueryNormalizer::class)->normalize('inventory.movements', [
            'groupings' => ['type'], 'metrics' => ['movement_count'], 'page' => '1',
            'filters' => [
                ['field' => 'product_id', 'operator' => 'eq', 'value' => (string) $line->product_id],
                ['field' => 'stock_location_id', 'operator' => 'neq', 'value' => $excluded->stock_location_id],
                ['field' => 'product_id', 'operator' => 'not_in', 'value' => [$excluded->product_id]],
            ],
        ]);
        $source = app(ReportSourceRegistry::class)->get('inventory.movements');
        $rows = $source->rows($query)->all();
        $this->assertCount(1, $rows);
        $this->assertSame($movement->type->value, $rows[0]['type']);
        $this->assertSame(1, (int) $rows[0]['movement_count']);
    }

    public function test_pdf_row_limit_fails_the_job_without_leaving_partial_artifacts(): void
    {
        Storage::fake('local');
        config(['reporting.pdf_max_rows' => 1]);
        $owner = $this->owner();
        $owner->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate('can_export_reports', 'web'));
        $flock = Flock::factory()->create();
        EggCollection::factory()->count(2)->for($flock)->create();
        $query = app(ReportQueryNormalizer::class)->normalize('lots.egg-production', ['columns' => ['quantity']]);
        $export = ReportExport::factory()->for($owner)->create([
            'source_key' => $query->sourceKey, 'definition_version' => $query->definitionVersion,
            'query' => $query->toArray(), 'format' => 'pdf',
        ]);

        app()->call((new GenerateReportExport($export->id))->handle(...));
        $export->refresh();
        $this->assertSame(ReportExportStatus::Failed, $export->status);
        $this->assertStringContainsString('1 filas', $export->failure_message);
        $this->assertNull($export->path);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[TestWith(['missing', ModelNotFoundException::class, ReportExport::class])]
    #[TestWith(['removed_owner', ModelNotFoundException::class, 'solicitante'])]
    #[TestWith(['changed_unit', \RuntimeException::class, 'UP del solicitante'])]
    #[TestWith(['changed_definition', \RuntimeException::class, 'fuente de reporte'])]
    public function test_export_checks_stored_prerequisites_before_processing(string $case, string $exception, string $message): void
    {
        Storage::fake('local');
        $owner = $case === 'changed_unit' ? User::factory()->devicePin()->create() : $this->owner();
        $owner->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate('can_export_reports', 'web'));
        $query = app(ReportQueryNormalizer::class)->normalize('lots.egg-production', ['columns' => ['quantity']]);
        $export = ReportExport::factory()->for($owner)->create([
            'source_key' => $query->sourceKey,
            'definition_version' => $case === 'changed_definition' ? '0.0' : $query->definitionVersion,
            'query' => $query->toArray(),
        ]);
        if ($case === 'removed_owner') {
            $owner->delete();
        }
        $job = new GenerateReportExport($case === 'missing' ? $export->id + 1 : $export->id);
        try {
            app()->call($job->handle(...));
            $this->fail('Expected the job to reject the stored prerequisites.');
        } catch (\Exception $error) {
            $this->assertInstanceOf($exception, $error);
            $this->assertStringContainsString($message, $error->getMessage());
            $this->assertSame(ReportExportStatus::Pending, $export->fresh()->status);
            $this->assertSame([], Storage::disk('local')->allFiles());
        }
    }

    #[TestWith([['columns' => ['date', 'date']], 'columns'])]
    #[TestWith([['date_preset' => 'previous_year'], 'date_preset'])]
    #[TestWith([['per_page' => 101], 'per_page'])]
    #[TestWith([['page' => 0], 'page'])]
    #[TestWith([['from' => '2026-02-30'], 'from'])]
    #[TestWith([['from' => 'not-a-date'], 'from'])]
    #[TestWith([['from' => 20261020], 'from'])]
    #[TestWith([['from' => '2026-10-21', 'to' => '2026-10-20'], 'to'])]
    #[TestWith([['from' => '2024-10-21', 'to' => '2026-10-20'], 'to'])]
    #[TestWith([['sort' => [], 'sorts' => []], 'sorts'])]
    #[TestWith([['unknown' => true], 'consulta'])]
    #[TestWith([['filters' => ['field' => 'type']], 'filters'])]
    #[TestWith([['filters' => [['field' => 'type']]], 'filters.0'])]
    #[TestWith([['filters' => [['field' => 'type', 'operator' => 'in', 'value' => []]]], 'filters.0.value'])]
    #[TestWith([['filters' => [['field' => 'type', 'operator' => 'eq', 'value' => 'UNKNOWN']]], 'filters.0.value'])]
    #[TestWith([['filters' => [['field' => 'type', 'operator' => 'eq', 'value' => 'receipt', 'extra' => true]]], 'filters.0'])]
    #[TestWith([['filters' => [['field' => 'unknown', 'operator' => 'eq', 'value' => 1]]], 'filters.0.field'])]
    #[TestWith([['filters' => [['field' => 'type', 'operator' => 'gt', 'value' => 'receipt']]], 'filters.0.operator'])]
    #[TestWith([['sorts' => ['field' => 'date']], 'sorts'])]
    #[TestWith([['sorts' => [['field' => 'date', 'direction' => 'up']]], 'sorts.0'])]
    #[TestWith([['sorts' => [['field' => 'date', 'direction' => 'asc', 'extra' => true]]], 'sorts.0'])]
    #[TestWith([['sorts' => [['field' => 'product_id', 'direction' => 'asc']]], 'sorts.0.field'])]
    #[TestWith([['groupings' => ['type'], 'sorts' => [['field' => 'date', 'direction' => 'asc']]], 'sorts'])]
    #[TestWith([['columns' => 'date'], 'columns'])]
    #[TestWith([['columns' => [1]], 'columns'])]
    #[TestWith([['groupings' => ['day', 'week', 'month', 'type', 'product', 'stock_location', 'production_unit', 'base_unit', 'type', 'week', 'day']], 'groupings'])]
    public function test_inventory_query_rejects_invalid_inputs_at_the_correct_key(array $input, string $key): void
    {
        try {
            app(ReportQueryNormalizer::class)->normalize('inventory.movements', $input);
            $this->fail("Expected validation error for {$key}");
        } catch (ReportQueryValidationException $exception) {
            $this->assertSame([$key], array_keys($exception->errors()));
        }
    }

    // Flujo: XLSX y HTML conservan la misma instantánea aunque cambie la producción.
    public function test_export_headers_content_snapshot_and_signed_pagination(): void
    {
        // Preparación: crea más de una página de postura y una exportación autorizada.
        Storage::fake('local');
        $owner = $this->owner();
        $flock = Flock::factory()->create();
        EggCollection::factory()->count(105)->for($flock)->create(['quantity' => 2]);
        $source = app(ReportSourceRegistry::class)->get('lots.egg-production');
        $query = app(ReportQueryNormalizer::class)->normalize($source->definition()->key, ['columns' => ['quantity']]);
        $export = ReportExport::factory()->for($owner)->create(['source_key' => $query->sourceKey, 'definition_version' => $query->definitionVersion, 'query' => $query->toArray()]);
        // Acción: genera un archivo completo con encabezados del cliente.
        $file = app(ReportExportWriter::class)->write($export, $source, $query);
        $export->update([...$file, 'status' => ReportExportStatus::Completed, 'completed_at' => now()]);
        $rows = SimpleExcelReader::create(Storage::disk('local')->path($file['path']))->getRows()->all();
        $this->assertCount(105, $rows);
        $this->assertSame(['Huevos'], array_keys($rows[0]));
        $this->assertSame(2, $rows[0]['Huevos']);
        // Mutación: cambia datos después de generar; la instantánea no incorpora esos datos.
        EggCollection::factory()->for($flock)->create(['quantity' => 999]);
        $snapshot = app(ReportSnapshotStore::class)->page($export, 2);
        $this->assertCount(5, $snapshot['result']->rows);
        $this->assertSame(105, $snapshot['result']->total);
        // Acción: comparte y navega a la segunda página mediante firma nueva.
        Sanctum::actingAs($owner);
        $link = $this->postJson('/api/v1/exportaciones-reportes/'.$export->id.'/enlaces-temporales')->assertCreated()->json('url');
        $this->app['auth']->forgetGuards();
        $response = $this->get($link)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertSee('105 filas')->assertDontSee('999');
        preg_match('/href="([^"]+)">Siguiente/', $response->getContent(), $matches);
        $next = html_entity_decode($matches[1], ENT_QUOTES);
        $this->get($next)->assertOk()->assertSee('Página 2 de 2');
        // Acción: alterar el parámetro firmado invalida el enlace.
        $this->get(str_replace('page=2', 'page=3', $next))->assertForbidden();
    }

    // Flujo: el límite nunca produce una planilla recortada como exportación completada.
    public function test_pdf_limit_rejects_excess_and_removes_temporary_files(): void
    {
        // Preparación: configura un límite pequeño y registra un resultado mayor.
        Storage::fake('local');
        config(['reporting.pdf_max_rows' => 1]);
        $flock = Flock::factory()->create();
        EggCollection::factory()->count(2)->for($flock)->create();
        $source = app(ReportSourceRegistry::class)->get('lots.egg-production');
        $query = app(ReportQueryNormalizer::class)->normalize($source->definition()->key, []);
        $export = ReportExport::factory()->create(['format' => 'pdf']);
        // Acción: intenta exportar; el escritor rechaza el exceso y limpia todos los artefactos.
        try {
            app(ReportExportWriter::class)->write($export, $source, $query);
            $this->fail('El límite debía rechazar la exportación.');
        } catch (ReportConflict $exception) {
            $this->assertStringContainsString('límite de 1 filas', $exception->getMessage());
        }
        $this->assertSame([], Storage::disk('local')->allFiles('report-exports'));
    }

    // Flujo: retirar el permiso funcional impide nuevas descargas y comparticiones privadas.
    public function test_source_permission_is_rechecked_on_download_and_share(): void
    {
        // Preparación: conserva permiso general, sin permiso de la fuente.
        $owner = User::factory()->create();
        foreach (['can_view_reports', 'can_share_reports'] as $permission) {
            $owner->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $export = ReportExport::factory()->for($owner)->create(['status' => ReportExportStatus::Completed, 'source_key' => 'lots.egg-production']);
        Sanctum::actingAs($owner);
        // Acción: ambos endpoints comprueban el permiso del módulo propietario.
        $this->get('/api/v1/exportaciones-reportes/'.$export->id.'/descarga')->assertForbidden();
        $this->postJson('/api/v1/exportaciones-reportes/'.$export->id.'/enlaces-temporales')->assertForbidden();
    }

    private function owner(): User
    {
        $owner = User::factory()->create();
        foreach (['can_view_reports', 'can_share_reports', 'can_view_egg_collections'] as $permission) {
            $owner->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $owner;
    }
}
