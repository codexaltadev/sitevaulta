<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Work queues
    |--------------------------------------------------------------------------
    |
    | Long work gets its own queue with its own workers, so a two-hour backup or
    | a four-minute scan cannot hold up a password reset or a 2FA code: those go
    | on the default queue, which nothing slow ever touches.
    |
    | Every queue named here MUST have a worker consuming it, or its jobs sit
    | untouched. deploy/supervisor/sitevaulta.conf defines one worker program per
    | queue, and tests/Feature/QueueWorkerCoverageTest.php fails if a queue is
    | added here without a worker to drain it.
    |
    | Monitoring keeps its own separate queue, configured in config/monitoring.php.
    |
    */

    'queues' => [
        'backups' => env('SITEVAULTA_BACKUPS_QUEUE', 'backups'),
        'restores' => env('SITEVAULTA_RESTORES_QUEUE', 'restores'),
        'scans' => env('SITEVAULTA_SCANS_QUEUE', 'scans'),
    ],

];
