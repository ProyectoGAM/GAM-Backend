<?php

namespace Tests\Feature\Backups;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Backup\Config\Config as BackupConfig;
use Symfony\Component\Mime\Email;
use Tests\TestCase;
use ZipArchive;

final class RunLocalBackupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Aísla los archivos, la configuración y el transporte de correo de cada prueba.
        $root = storage_path('framework/testing/backup-'.Str::uuid());
        File::ensureDirectoryExists($root.'/app/private/report-exports');
        File::ensureDirectoryExists($root.'/app/public');
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($root));

        config([
            'filesystems.disks.backups.root' => $root.'/backups',
            'backup.backup.temporary_directory' => $root.'/backups/.work',
            'backup.backup.source.files.include' => [$root.'/app/private', $root.'/app/public'],
            'backup.backup.source.files.exclude' => [$root.'/app/private/report-exports'],
            'backup.backup.source.files.relative_path' => $root.'/app',
            'auth.admin.email' => 'respaldo@gam.test',
            'mail.default' => 'array',
        ]);

        BackupConfig::rebind();
    }

    // Comprueba el dump real, los adjuntos, la retención por cantidad y el aviso de éxito.
    public function test_daily_backup_keeps_seven_archives_and_notifies_the_admin(): void
    {
        $disk = Storage::disk('backups');
        $source = config('backup.backup.source.files.relative_path');

        // Genera archivos de origen y siete respaldos anteriores en el volumen aislado.
        File::put($source.'/app-data.env', 'no incluir configuración');
        File::put($source.'/private/report-exports/temporal.pdf', 'exportación temporal');
        File::ensureDirectoryExists($source.'/private/vehicles/demo/fuel');
        File::put($source.'/private/vehicles/demo/fuel/recibo.pdf', 'adjunto original');
        File::put($source.'/public/adjunto.txt', 'archivo público original');

        $this->travelTo(Carbon::parse('2026-12-19 05:00:00', 'UTC'));
        for ($day = 12; $day <= 18; $day++) {
            $this->storeArchive("GAM/2026-12-{$day}-05-00-00.zip");
        }

        // Incluye un dato confirmado que pg_dump debe leer desde su propia conexión.
        Schema::create('backup_test_probe', function (Blueprint $table): void {
            $table->string('content');
        });
        $this->beforeApplicationDestroyed(fn () => Schema::dropIfExists('backup_test_probe'));
        DB::table('backup_test_probe')->insert(['content' => 'gam-dato-de-respaldo']);

        $this->artisan('app:backup-local')->assertSuccessful();

        // Verifica el contenido del ZIP publicado y el destino del aviso.
        $filename = '2026-12-19-05-00-00.zip';
        $this->assertCount(7, $disk->allFiles('GAM'));
        $disk->assertMissing('GAM/2026-12-12-05-00-00.zip');
        $archive = new ZipArchive;
        $this->assertTrue($archive->open($disk->path('GAM/'.$filename), ZipArchive::RDONLY));

        try {
            $dump = $archive->getFromName('db-dumps/postgresql-'.DB::connection()->getDatabaseName().'.sql');
            $this->assertIsString($dump);
            $this->assertStringContainsString('CREATE TABLE public.backup_test_probe', $dump);
            $this->assertStringContainsString('gam-dato-de-respaldo', $dump);
            $this->assertSame('adjunto original', $archive->getFromName('private/vehicles/demo/fuel/recibo.pdf'));
            $this->assertSame('archivo público original', $archive->getFromName('public/adjunto.txt'));
            $this->assertFalse($archive->locateName('temporal.pdf', ZipArchive::FL_NODIR));
            $this->assertFalse($archive->locateName('app-data.env', ZipArchive::FL_NODIR));
        } finally {
            $archive->close();
        }

        $mail = $this->sentMail();
        $this->assertSame('GAM: respaldo realizado', $mail->getSubject());
        $this->assertSame('respaldo@gam.test', $mail->getTo()[0]->getAddress());
        $this->assertStringContainsString($filename, $mail->getTextBody() ?? '');
    }

    // Conserva el respaldo más reciente aunque por sí solo supere el tope de retención.
    public function test_cleanup_respects_the_space_budget_without_deleting_the_latest_archive(): void
    {
        config(['backup.maximum_storage_megabytes' => 1]);
        $this->storeArchive('GAM/2026-12-17-05-00-00.zip');
        $this->storeArchive('GAM/2026-12-18-05-00-00.zip', 1100 * 1024);

        $this->artisan('backup:clean')->assertSuccessful();

        $this->assertSame(['GAM/2026-12-18-05-00-00.zip'], Storage::disk('backups')->allFiles('GAM'));
    }

    // Conserva la copia anterior y avisa al administrador cuando falta espacio para el respaldo.
    public function test_insufficient_space_leaves_previous_backup_intact(): void
    {
        config(['backup.minimum_free_megabytes' => 1_000_000_000]);
        $filename = 'GAM/2026-12-18-05-00-00.zip';
        $this->storeArchive($filename);

        $this->artisan('app:backup-local')
            ->expectsOutputToContain('Espacio libre insuficiente')
            ->assertFailed();

        $this->assertSame([$filename], Storage::disk('backups')->allFiles('GAM'));
        $this->assertSame('GAM: fallo del respaldo local', $this->sentMail()->getSubject());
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

    private function sentMail(): Email
    {
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $mail = $transport->messages()->sole()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $mail);

        return $mail;
    }
}
