<?php

use App\Services\Backups\KeepRecentBackups;
use Spatie\Backup\Notifications\Notifiable;
use Spatie\Backup\Notifications\Notifications as BackupNotifications;
use Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumAgeInDays;
use Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumStorageInMegabytes;

$maximumStorageMegabytes = filter_var(env('BACKUP_MAX_STORAGE_MB'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1024;
$minimumFreeMegabytes = filter_var(env('BACKUP_MIN_FREE_MB'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 512;

return [
    'backup' => [
        'name' => 'GAM',
        'source' => [
            'files' => [
                'include' => [storage_path('app/private'), storage_path('app/public')],
                'exclude' => [storage_path('app/private/report-exports')],
                'relative_path' => storage_path('app'),
            ],
            'databases' => ['pgsql'],
        ],
        'destination' => ['disks' => ['backups']],
        'temporary_directory' => storage_path('app/backups/.work'),
        'verify_backup' => true,
    ],

    'notifications' => [
        'notifications' => [
            BackupNotifications\BackupHasFailedNotification::class => [],
            BackupNotifications\BackupWasSuccessfulNotification::class => [],
            BackupNotifications\CleanupHasFailedNotification::class => [],
            BackupNotifications\CleanupWasSuccessfulNotification::class => [],
            BackupNotifications\HealthyBackupWasFoundNotification::class => [],
            BackupNotifications\UnhealthyBackupWasFoundNotification::class => [],
        ],
        'notifiable' => Notifiable::class,
    ],

    'monitor_backups' => [
        [
            'name' => 'GAM',
            'disks' => ['backups'],
            'health_checks' => [
                MaximumAgeInDays::class => 1,
                MaximumStorageInMegabytes::class => $maximumStorageMegabytes,
            ],
        ],
    ],

    'cleanup' => ['strategy' => KeepRecentBackups::class],
    'maximum_storage_megabytes' => $maximumStorageMegabytes,
    'minimum_free_megabytes' => $minimumFreeMegabytes,
];
