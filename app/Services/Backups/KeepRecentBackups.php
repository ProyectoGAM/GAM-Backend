<?php

namespace App\Services\Backups;

use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use Illuminate\Filesystem\FilesystemAdapter;
use RuntimeException;
use Spatie\Backup\Tasks\Backup\BackupJob;

final class KeepRecentBackups
{
    private const MAXIMUM_COPIES = 7;

    public function deleteOldBackups(FilesystemAdapter $disk, string $published): void
    {
        $directory = dirname($published);
        $archives = [];
        $utc = new DateTimeZone('UTC');

        foreach (new FilesystemIterator($disk->path($directory)) as $entry) {
            if ($entry->isLink() || ! $entry->isFile()) {
                continue;
            }

            $filename = $entry->getFilename();
            $date = DateTimeImmutable::createFromFormat('!'.BackupJob::FILENAME_FORMAT, $filename, $utc);

            if ($date !== false && $date->format(BackupJob::FILENAME_FORMAT) === $filename) {
                $archives[$directory.'/'.$filename] = $entry->getSize();
            }
        }

        if (! isset($archives[$published])) {
            throw new RuntimeException('No se encontró la copia recién guardada durante la limpieza.');
        }

        ksort($archives, SORT_STRING);
        $remainingCopies = count($archives);
        $remainingBytes = array_sum($archives);
        $maximumBytes = config('backup.maximum_storage_megabytes') * 1024 * 1024;

        foreach ($archives as $path => $bytes) {
            if ($remainingCopies <= self::MAXIMUM_COPIES && $remainingBytes <= $maximumBytes) {
                return;
            }

            if ($path === $published) {
                continue;
            }

            if (! $disk->delete($path)) {
                throw new RuntimeException('No se pudo eliminar una copia antigua de GAM.');
            }

            $remainingCopies--;
            $remainingBytes -= $bytes;
        }
    }
}
