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
    private const MAXIMUM_DAILY_COPIES = 7;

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
                $archives[$directory.'/'.$filename] = ['date' => $date, 'bytes' => $entry->getSize()];
            }
        }

        if (! isset($archives[$published])) {
            throw new RuntimeException('No se encontró la copia recién guardada durante la limpieza.');
        }

        ksort($archives, SORT_STRING);
        $daily = $this->selectDaily($archives, $published);
        $monthly = $this->selectMonthly($archives, $archives[$published]['date']);
        $selected = $daily + $monthly;

        foreach (array_keys(array_diff_key($archives, $selected)) as $path) {
            $this->deleteArchive($disk, $path);
        }

        $remainingBytes = array_sum(array_column($selected, 'bytes'));
        $maximumBytes = config('backup.maximum_storage_megabytes') * 1024 * 1024;

        foreach (array_diff_key($monthly, $daily) + $daily as $path => $archive) {
            if ($remainingBytes <= $maximumBytes) {
                return;
            }

            if ($path === $published) {
                continue;
            }

            $this->deleteArchive($disk, $path);
            $remainingBytes -= $archive['bytes'];
        }
    }

    /**
     * @param  array<string, array{date: DateTimeImmutable, bytes: int}>  $archives
     * @return array<string, array{date: DateTimeImmutable, bytes: int}>
     */
    private function selectDaily(array $archives, string $published): array
    {
        $daily = array_slice($archives, -self::MAXIMUM_DAILY_COPIES, preserve_keys: true);

        if (! isset($daily[$published])) {
            array_shift($daily);
            $daily = array_intersect_key($archives, $daily + [$published => $archives[$published]]);
        }

        return $daily;
    }

    /**
     * @param  array<string, array{date: DateTimeImmutable, bytes: int}>  $archives
     * @return array<string, array{date: DateTimeImmutable, bytes: int}>
     */
    private function selectMonthly(array $archives, DateTimeImmutable $publishedAt): array
    {
        $local = new DateTimeZone('America/Montevideo');
        $currentMonth = $publishedAt->setTimezone($local)->modify('first day of this month');
        $latestByMonth = [
            $currentMonth->modify('-2 months')->format('Y-m') => null,
            $currentMonth->modify('-1 month')->format('Y-m') => null,
        ];

        foreach ($archives as $path => $archive) {
            $month = $archive['date']->setTimezone($local)->format('Y-m');

            if (array_key_exists($month, $latestByMonth)) {
                $latestByMonth[$month] = $path;
            }
        }

        return array_intersect_key($archives, array_flip(array_filter($latestByMonth)));
    }

    private function deleteArchive(FilesystemAdapter $disk, string $path): void
    {
        if (! $disk->delete($path)) {
            throw new RuntimeException('No se pudo eliminar una copia antigua de GAM.');
        }
    }
}
