<?php

namespace Tests\Feature\Backups;

use App\Services\Backups\KeepRecentBackups;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Spatie\Backup\Config\Config as BackupConfig;
use Spatie\Backup\Events\BackupWasSuccessful;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;
use Tests\TestCase;
use ZipArchive;

final class RunLocalBackupTest extends TestCase
{
    private const FILENAME = '2026-12-19-05-00-00.zip';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        // Reproduce el árbol real en un directorio temporal y conserva las reglas de selección de producción.
        $this->root = sys_get_temp_dir().'/gam-backup-'.Str::uuid();
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->root));
        File::ensureDirectoryExists($this->root.'/storage/app/private');
        File::ensureDirectoryExists($this->root.'/storage/app/public');

        $relocate = fn (string $path): string => str_replace(storage_path(), $this->root.'/storage', $path);
        config([
            'filesystems.disks.backups.root' => $relocate(config('filesystems.disks.backups.root')),
            'backup.backup.temporary_directory' => $relocate(config('backup.backup.temporary_directory')),
            'backup.backup.source.files.include' => array_map($relocate, config('backup.backup.source.files.include')),
            'backup.backup.source.files.exclude' => array_map($relocate, config('backup.backup.source.files.exclude')),
            'backup.backup.source.files.relative_path' => $relocate(config('backup.backup.source.files.relative_path')),
            'auth.admin.email' => 'respaldo@gam.test',
            'mail.default' => 'array',
        ]);

        BackupConfig::rebind();
        $this->travelTo(Carbon::parse('2026-12-19 02:00:00', 'America/Montevideo'));
    }

    // Comprueba el dump real, los adjuntos, la retención por fecha UTC y el aviso de éxito.
    public function test_daily_backup_keeps_seven_archives_and_notifies_the_admin(): void
    {
        $disk = Storage::disk('backups');
        $attachments = [
            'private/vehicles/demo/fuel/recibo.pdf' => 'comprobante de combustible',
            'private/vehicles/demo/documents/seguro.pdf' => 'documento del vehículo',
            'private/vehicles/demo/maintenance/service/orden.pdf' => 'documento de mantenimiento',
            'public/adjunto.txt' => 'archivo público original',
        ];
        $excluded = [
            'storage/app/private/report-exports/2026/12/123/temporal.pdf',
            'storage/app/private/report-exports/2026/12/123/snapshot.json',
            'storage/logs/laravel.log',
            'storage/framework/cache/data/cache-probe',
            '.env.backup-test-fixture',
        ];

        // Crea los adjuntos, las exclusiones y siete copias antiguas con mtime en orden inverso.
        foreach ($attachments as $path => $contents) {
            $this->storeFixture('storage/app/'.$path, $contents);
        }
        foreach ($excluded as $path) {
            $this->storeFixture($path, 'no incluir');
        }
        for ($day = 12; $day <= 18; $day++) {
            $path = "GAM/2026-12-{$day}-05-00-00.zip";
            $this->storeArchive($path);
            $this->assertTrue(touch($disk->path($path), 1_700_000_020 - $day));
        }

        // Confirma un dato que pg_dump debe leer desde su propia conexión.
        Schema::create('backup_test_probe', function (Blueprint $table): void {
            $table->string('content');
        });
        $this->beforeApplicationDestroyed(fn () => Schema::dropIfExists('backup_test_probe'));
        DB::table('backup_test_probe')->insert(['content' => 'gam-dato-de-respaldo']);

        $this->assertBackupRun(0, 'Respaldo guardado: '.self::FILENAME.".\n");

        // Lee el ZIP publicado y confirma exactamente qué copia salió de la rotación.
        $this->assertCount(7, $disk->allFiles('GAM'));
        $disk->assertMissing('GAM/2026-12-12-05-00-00.zip');
        $archive = new ZipArchive;
        $this->assertTrue($archive->open($disk->path('GAM/'.self::FILENAME), ZipArchive::RDONLY));

        try {
            $dump = $archive->getFromName('db-dumps/postgresql-'.DB::connection()->getDatabaseName().'.sql');
            $this->assertIsString($dump);
            $this->assertStringContainsString('CREATE TABLE public.backup_test_probe', $dump);
            $this->assertStringContainsString('gam-dato-de-respaldo', $dump);
            foreach ($attachments as $path => $contents) {
                $this->assertSame($contents, $archive->getFromName($path));
            }
            foreach ([...$excluded, '2026-12-18-05-00-00.zip'] as $path) {
                $this->assertFalse($archive->locateName(basename($path), ZipArchive::FL_NODIR));
            }
        } finally {
            $archive->close();
        }

        $this->assertMail('GAM: respaldo realizado', "Se realizó el respaldo local de PostgreSQL y los adjuntos de GAM.\nArchivo: ".self::FILENAME.'.');
    }

    // Cambia los meses elegibles justo a medianoche de Montevideo, no a medianoche UTC.
    public function test_monthly_backups_roll_over_from_december_to_january_in_montevideo(): void
    {
        $disk = Storage::disk('backups');
        $october = 'GAM/2026-11-01-02-59-59.zip';
        $november = 'GAM/2026-12-01-02-59-59.zip';
        $recent = array_map(fn (int $day): string => "GAM/2026-12-{$day}-05-00-00.zip", range(24, 30));

        // Los ZIP con fecha UTC del día siguiente aún pueden corresponder al cierre local anterior.
        foreach (['GAM/2026-09-30-05-00-00.zip', 'GAM/2026-10-31-05-00-00.zip', $october,
            'GAM/2026-11-01-03-00-00.zip', $november, 'GAM/2026-12-01-03-00-00.zip', ...$recent] as $path) {
            $this->storeArchive($path);
        }

        // Antes y después de medianoche se ejecuta el mismo comando contra el mismo volumen.
        $decemberName = '2027-01-01-02-30-00.zip';
        $this->travelTo(Carbon::parse('2026-12-31 23:30:00', 'America/Montevideo'));
        $this->assertBackupRun(0, "Respaldo guardado: {$decemberName}.\n");
        $this->assertEqualsCanonicalizing([$october, $november, ...array_slice($recent, -6), 'GAM/'.$decemberName], $disk->allFiles('GAM'));

        $januaryName = '2027-01-01-03-30-00.zip';
        $this->travelTo(Carbon::parse('2027-01-01 00:30:00', 'America/Montevideo'));
        $this->assertBackupRun(0, "Respaldo guardado: {$januaryName}.\n");
        $this->assertEqualsCanonicalizing([$november, ...array_slice($recent, -5), 'GAM/'.$decemberName, 'GAM/'.$januaryName], $disk->allFiles('GAM'));
    }

    // Un mes sin respaldos no se reemplaza con un ZIP de un mes más antiguo.
    public function test_month_without_a_backup_does_not_extend_the_monthly_window(): void
    {
        $disk = Storage::disk('backups');
        $october = 'GAM/2026-10-31-05-00-00.zip';
        $recent = array_map(fn (int $day): string => "GAM/2026-12-{$day}-05-00-00.zip", range(13, 18));

        // Prepara octubre y septiembre, sin ningún ZIP en noviembre.
        foreach (['GAM/2026-09-30-05-00-00.zip', 'GAM/2026-10-01-05-00-00.zip', $october, ...$recent] as $path) {
            $this->storeArchive($path);
        }

        $this->assertBackupRun(0, 'Respaldo guardado: '.self::FILENAME.".\n");

        $this->assertEqualsCanonicalizing([$october, ...$recent, 'GAM/'.self::FILENAME], $disk->allFiles('GAM'));
    }

    // El ZIP que es reciente y mensual ocupa un solo lugar y se carga una sola vez al presupuesto.
    public function test_overlapping_archive_only_counts_once_toward_the_shared_budget(): void
    {
        config(['backup.maximum_storage_megabytes' => 1]);
        $disk = Storage::disk('backups');
        $october = 'GAM/2026-10-31-05-00-00.zip';
        $november = 'GAM/2026-11-30-05-00-00.zip';
        $recent = array_map(fn (int $day): string => "GAM/2026-12-{$day}-05-00-00.zip", range(14, 19));

        // El total cabe en un MiB solo si noviembre se cuenta una vez.
        $this->storeArchive($october, 110 * 1024);
        $this->storeArchive($november, 200 * 1024);
        foreach ($recent as $path) {
            $this->storeArchive($path, 100 * 1024);
        }
        $paths = [$october, $november, ...$recent];
        $size = array_sum(array_map(fn (string $path): int => $disk->size($path), $paths));
        $this->assertLessThanOrEqual(1024 * 1024, $size);
        $this->assertGreaterThan(1024 * 1024, $size + $disk->size($november));

        app(KeepRecentBackups::class)->deleteOldBackups($disk, 'GAM/'.self::FILENAME);

        $this->assertEqualsCanonicalizing($paths, $disk->allFiles('GAM'));
    }

    // Para cumplir el tope se borran primero los ZIP no seleccionados, luego los solo mensuales y por último los recientes.
    public function test_storage_budget_prunes_outside_windows_before_monthly_only_then_recent_backups(): void
    {
        config(['backup.maximum_storage_megabytes' => 1]);
        $disk = Storage::disk('backups');
        $outside = ['GAM/2026-09-30-05-00-00.zip', 'GAM/2026-11-15-05-00-00.zip'];
        $monthly = ['GAM/2026-10-31-05-00-00.zip', 'GAM/2026-11-30-05-00-00.zip'];
        $recent = array_map(fn (int $day): string => "GAM/2026-12-{$day}-05-00-00.zip", range(13, 18));
        $published = 'GAM/'.self::FILENAME;

        // Los dos primeros niveles no bastan para llegar a un MiB; salen también los dos recientes más antiguos.
        foreach ([...$outside, ...$monthly] as $path) {
            $this->storeArchive($path, 80 * 1024);
        }
        foreach ($recent as $path) {
            $this->storeArchive($path, 150 * 1024);
        }
        $this->storeArchive($published, 400 * 1024);

        // Observa el orden de borrado y ejecuta cada eliminación sobre el volumen real de prueba.
        $deleted = [];
        $observedDisk = Mockery::mock(FilesystemAdapter::class);
        $observedDisk->shouldReceive('path')->with('GAM')->andReturn($disk->path('GAM'));
        $observedDisk->shouldReceive('delete')->andReturnUsing(function (string $path) use ($disk, &$deleted): bool {
            $deleted[] = $path;

            return $disk->delete($path);
        });
        app(KeepRecentBackups::class)->deleteOldBackups($observedDisk, $published);

        $this->assertSame([...$outside, ...$monthly, ...array_slice($recent, 0, 2)], $deleted);
        $this->assertEqualsCanonicalizing([...array_slice($recent, 2), $published], $disk->allFiles('GAM'));
        $this->assertLessThanOrEqual(1024 * 1024, array_sum(array_map(fn (string $path): int => $disk->size($path), $disk->allFiles('GAM'))));
    }

    // Fija el ZIP recién publicado aunque ya exceda el presupuesto y haya un ZIP con fecha posterior.
    public function test_cleanup_pins_the_new_archive_and_leaves_unrelated_files_untouched(): void
    {
        config(['backup.maximum_storage_megabytes' => 1]);
        $disk = Storage::disk('backups');
        $this->storeArchive('GAM/2026-12-18-05-00-00.zip');
        $this->storeArchive('GAM/2026-12-20-05-00-00.zip');
        $unrelated = [
            'GAM/manual.zip',
            'GAM/2026-02-30-05-00-00.zip',
            'GAM/notes.txt',
            'GAM/imported/2026-12-17-05-00-00.zip',
        ];
        foreach ($unrelated as $path) {
            $disk->put($path, 'no eliminar');
        }
        $this->storeFixture('storage/app/private/large.bin', (new Randomizer(new Mt19937(42)))->getBytes(1100 * 1024));

        $this->assertBackupRun(0, 'Respaldo guardado: '.self::FILENAME.".\n");

        $this->assertEqualsCanonicalizing([...$unrelated, 'GAM/'.self::FILENAME], $disk->allFiles('GAM'));
        $this->assertGreaterThan(1024 * 1024, $disk->size('GAM/'.self::FILENAME));
        foreach ($unrelated as $path) {
            $this->assertSame('no eliminar', $disk->get($path));
        }
        $this->assertMail('GAM: respaldo realizado', "Se realizó el respaldo local de PostgreSQL y los adjuntos de GAM.\nArchivo: ".self::FILENAME.'.');
    }

    // Rechaza un ZIP temporal ilegible o sin dump PostgreSQL utilizable, sin hacer retención.
    #[TestWith(['unreadable', 'No se pudo verificar el archivo ZIP del respaldo.'])]
    #[TestWith(['missing', 'El ZIP del respaldo no contiene un dump PostgreSQL no vacío.'])]
    #[TestWith(['empty', 'El ZIP del respaldo no contiene un dump PostgreSQL no vacío.'])]
    public function test_invalid_staged_archive_is_never_published(string $damage, string $error): void
    {
        config(['backup.maximum_storage_megabytes' => 1]);
        $disk = Storage::disk('backups');
        $previous = 'GAM/2026-12-18-05-00-00.zip';
        $this->storeArchive($previous, 1100 * 1024);
        $original = $disk->get($previous);

        // Interviene después de la copia de Spatie, que ya ejecutó el pg_dump real.
        Event::listen(BackupWasSuccessful::class, function () use ($damage, $disk): void {
            $path = $disk->path('.incoming/'.self::FILENAME);
            if ($damage === 'unreadable') {
                File::put($path, 'no es un ZIP');

                return;
            }

            $archive = new ZipArchive;
            $this->assertTrue($archive->open($path, ZipArchive::OVERWRITE));
            $archive->addFromString('private/adjunto.txt', 'el adjunto no reemplaza el dump');
            $archive->addFromString('db-dumps/postgresql-other.sql', 'otro dump no reemplaza el requerido');
            if ($damage === 'empty') {
                $archive->addFromString('db-dumps/postgresql-'.DB::connection()->getDatabaseName().'.sql', '');
            }
            $this->assertTrue($archive->close());
        });

        $this->assertBackupRun(1, "Falló el respaldo local de GAM. {$error}\n");

        $this->assertSame([$previous], $disk->allFiles('GAM'));
        $this->assertSame($original, $disk->get($previous));
        $this->assertSame([], $disk->allFiles('.incoming'));
        $this->assertFailureMail();
    }

    // Un alias a un archivo fuera de los adjuntos no permite que se publique su contenido.
    public function test_link_to_an_external_file_rejects_the_backup_without_rotation(): void
    {
        $disk = Storage::disk('backups');
        $previous = 'GAM/2026-12-18-05-00-00.zip';
        $this->storeArchive($previous);
        $original = $disk->get($previous);
        $this->storeFixture('.env.backup-test-fixture', 'valor ficticio fuera de los adjuntos');
        $this->assertTrue(symlink($this->root.'/.env.backup-test-fixture', $this->root.'/storage/app/public/alias.txt'));

        $this->assertBackupRun(1, "Falló el respaldo local de GAM. Hay un enlace de adjuntos que apunta fuera de los directorios permitidos.\n");

        $this->assertSame([$previous], $disk->allFiles('GAM'));
        $this->assertSame($original, $disk->get($previous));
        $this->assertSame([], $disk->allFiles('.incoming'));
        $this->assertFailureMail();
    }

    // Una segunda invocación no publica, rota ni avisa si el bloqueo del volumen está ocupado.
    public function test_held_volume_lock_skips_the_command_without_side_effects(): void
    {
        $disk = Storage::disk('backups');
        $previous = 'GAM/2026-12-18-05-00-00.zip';
        $this->storeArchive($previous);
        $original = $disk->get($previous);
        $lock = fopen($disk->path('.backup.lock'), 'c');
        $this->assertIsResource($lock);

        try {
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $this->assertBackupRun(0, "Hay un respaldo de GAM en ejecución.\n");
        } finally {
            fclose($lock);
        }

        $this->assertSame([$previous], $disk->allFiles('GAM'));
        $this->assertSame($original, $disk->get($previous));
        $this->assertSame([], $disk->allFiles('.incoming'));
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
    }

    // Un fallo al enviar el aviso se registra sin borrar un ZIP válido ni cambiar el éxito del respaldo.
    public function test_notification_failure_reports_the_error_and_keeps_the_published_archive(): void
    {
        Exceptions::fake();
        Event::listen(MessageSending::class, fn () => throw new TransportException('fallo simulado de correo'));
        $disk = Storage::disk('backups');

        $this->assertBackupRun(0, 'Respaldo guardado: '.self::FILENAME.".\nEl correo del respaldo de GAM no se pudo enviar.\n");

        $this->assertSame(['GAM/'.self::FILENAME], $disk->allFiles('GAM'));
        $archive = new ZipArchive;
        $this->assertTrue($archive->open($disk->path('GAM/'.self::FILENAME), ZipArchive::RDONLY));
        $archive->close();
        Exceptions::assertReported(TransportException::class);
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
    }

    // Conserva la copia anterior y avisa al administrador cuando falta espacio para el respaldo.
    public function test_insufficient_space_leaves_previous_backup_intact(): void
    {
        config(['backup.minimum_free_megabytes' => 1_000_000_000]);
        $disk = Storage::disk('backups');
        $previous = 'GAM/2026-12-18-05-00-00.zip';
        $this->storeArchive($previous);
        $original = $disk->get($previous);

        $this->assertBackupRun(1, "Falló el respaldo local de GAM. Espacio libre insuficiente para crear el respaldo de GAM con el margen configurado.\n");

        $this->assertSame([$previous], $disk->allFiles('GAM'));
        $this->assertSame($original, $disk->get($previous));
        $this->assertSame([], $disk->allFiles('.incoming'));
        $this->assertFailureMail();
    }

    private function assertBackupRun(int $exitCode, string $stdout): void
    {
        $command = new CommandTester(Artisan::all()['app:backup-local']);
        $this->assertSame($exitCode, $command->execute([], ['interactive' => false, 'capture_stderr_separately' => true]));
        $this->assertSame($stdout, $command->getDisplay(true));
        $this->assertSame('', $command->getErrorOutput(true));
    }

    private function storeFixture(string $path, string $contents): void
    {
        $path = $this->root.'/'.$path;
        File::ensureDirectoryExists(dirname($path));
        File::put($path, $contents);
    }

    private function storeArchive(string $path, int $bytes = 10): void
    {
        $disk = Storage::disk('backups');
        $disk->makeDirectory(dirname($path));
        $archive = new ZipArchive;
        $this->assertTrue($archive->open($disk->path($path), ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $archive->addFromString('dump.sql', str_repeat('x', $bytes));
        $archive->setCompressionName('dump.sql', ZipArchive::CM_STORE);
        $archive->close();
    }

    private function assertFailureMail(): void
    {
        $this->assertMail('GAM: fallo del respaldo local', 'El respaldo local de GAM falló. Revisá el registro del Scheduler para ver el motivo.');
    }

    private function assertMail(string $subject, string $body): void
    {
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $mail = $transport->messages()->sole()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $mail);
        $this->assertSame($subject, $mail->getSubject());
        $this->assertSame('respaldo@gam.test', $mail->getTo()[0]->getAddress());
        $this->assertSame($body, $mail->getTextBody());
    }
}
