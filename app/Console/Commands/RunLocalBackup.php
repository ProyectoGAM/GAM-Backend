<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Backup\Config\Config as BackupConfig;
use Spatie\Backup\Tasks\Backup\BackupJob;
use Spatie\Backup\Tasks\Backup\BackupJobFactory;
use Throwable;
use ZipArchive;

final class RunLocalBackup extends Command
{
    private const STAGING_DIRECTORY = '.incoming';

    protected $signature = 'app:backup-local';

    protected $description = 'Respalda PostgreSQL y los adjuntos de GAM en el volumen local';

    public function handle(): int
    {
        try {
            $disk = Storage::disk('backups');
            File::ensureDirectoryExists($disk->path(''), 0700);
            $lock = fopen($disk->path('.backup.lock'), 'c');

            if ($lock === false) {
                throw new RuntimeException('No se pudo abrir el archivo de bloqueo de los respaldos.');
            }

            try {
                if (! flock($lock, LOCK_EX | LOCK_NB)) {
                    $this->warn('Hay un respaldo de GAM en ejecución.');

                    return self::SUCCESS;
                }

                $filename = $this->createBackup($disk);
                $cleanupSucceeded = $this->cleanOldBackups();
            } finally {
                fclose($lock);
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Falló el respaldo local de GAM. '.$exception->getMessage());
            $this->notifyAdmin('GAM: fallo del respaldo local', 'El respaldo local de GAM falló. Revisá el registro del Scheduler para ver el motivo.');

            return self::FAILURE;
        }

        $message = "Se realizó el respaldo local de PostgreSQL y los adjuntos de GAM.\nArchivo: {$filename}.";

        if (! $cleanupSucceeded) {
            $this->error('El respaldo se guardó. Falló la limpieza de las copias antiguas.');
            $message .= "\nLa limpieza de copias antiguas falló. Revisá el registro del Scheduler.";
        }

        $this->info("Respaldo guardado: {$filename}.");
        $this->notifyAdmin('GAM: respaldo realizado', $message);

        return $cleanupSucceeded ? self::SUCCESS : self::FAILURE;
    }

    private function createBackup(FilesystemAdapter $disk): string
    {
        $config = app(BackupConfig::class);
        $filename = now()->utc()->format(BackupJob::FILENAME_FORMAT);
        $destination = $config->backup->name.'/'.$filename;

        if ($disk->exists($destination)) {
            throw new RuntimeException('Ya existe un respaldo con la misma marca de tiempo.');
        }

        $disk->deleteDirectory(self::STAGING_DIRECTORY);
        $disk->deleteDirectory('.work');

        $job = BackupJobFactory::createFromConfig($config)
            ->setDestinationPath(self::STAGING_DIRECTORY)
            ->setFilename($filename)
            ->disableSignals();

        $this->ensureFreeSpace($disk, $job);

        try {
            $job->run();

            $staged = self::STAGING_DIRECTORY.'/'.$filename;
            $archive = new ZipArchive;

            if ($archive->open($disk->path($staged), ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
                throw new RuntimeException('No se pudo verificar el archivo ZIP del respaldo.');
            }

            $archive->close();

            if (! $disk->move($staged, $destination)) {
                throw new RuntimeException('No se pudo guardar el respaldo verificado.');
            }

            return $filename;
        } finally {
            try {
                $disk->deleteDirectory(self::STAGING_DIRECTORY);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    private function cleanOldBackups(): bool
    {
        try {
            return $this->call('backup:clean') === self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    private function ensureFreeSpace(FilesystemAdapter $disk, BackupJob $job): void
    {
        $databaseBytes = (int) DB::connection('pgsql')->scalar('select pg_database_size(current_database())');
        $attachmentsBytes = 0;

        foreach ($job->filesToBeBackedUp() as $path) {
            if (is_file($path)) {
                $attachmentsBytes += File::size($path);
            }
        }

        // La estimación reserva espacio para el dump y dos ZIP durante la escritura.
        $minimumFreeBytes = config('backup.minimum_free_megabytes') * 1024 * 1024;
        $requiredBytes = $minimumFreeBytes + $databaseBytes + 2 * ($databaseBytes + $attachmentsBytes);
        $freeBytes = disk_free_space($disk->path(''));

        if ($freeBytes === false || $freeBytes < $requiredBytes) {
            throw new RuntimeException('Espacio libre insuficiente para crear el respaldo de GAM con el margen configurado.');
        }
    }

    private function notifyAdmin(string $subject, string $body): void
    {
        $email = config('auth.admin.email');

        if (! is_string($email) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Log::warning('El aviso de respaldo de GAM requiere un ADMIN_EMAIL válido.');

            return;
        }

        try {
            Mail::raw($body, fn (Message $message) => $message->to($email)->subject($subject));
        } catch (Throwable $exception) {
            report($exception);
            $this->warn('El correo del respaldo de GAM no se pudo enviar.');
        }
    }
}
