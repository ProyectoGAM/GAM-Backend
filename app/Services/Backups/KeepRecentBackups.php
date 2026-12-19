<?php

namespace App\Services\Backups;

use RuntimeException;
use Spatie\Backup\BackupDestination\BackupCollection;
use Spatie\Backup\Tasks\Cleanup\CleanupStrategy;

final class KeepRecentBackups extends CleanupStrategy
{
    private const MAXIMUM_COPIES = 7;

    public function deleteOldBackups(BackupCollection $backups): void
    {
        $remainingCopies = $backups->count();
        $remainingBytes = $backups->size();
        $maximumBytes = config('backup.maximum_storage_megabytes') * 1024 * 1024;

        foreach ($backups->reverse() as $oldest) {
            if ($remainingCopies <= 1 || ($remainingCopies <= self::MAXIMUM_COPIES && $remainingBytes <= $maximumBytes)) {
                return;
            }

            $bytes = $oldest->sizeInBytes();
            $oldest->delete();

            if ($oldest->exists()) {
                throw new RuntimeException('No se pudo eliminar una copia antigua de GAM.');
            }

            $remainingCopies--;
            $remainingBytes -= $bytes;
        }
    }
}
