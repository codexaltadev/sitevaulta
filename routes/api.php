<?php

use App\Http\Controllers\Api\V1\MonitorController;
use App\Http\Controllers\Api\V1\PreDeployWebhookController;
use App\Http\Middleware\AuthenticateWorkspaceApiKey;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('/websites/{websiteUuid}/trigger-backup', [PreDeployWebhookController::class, 'trigger'])
        ->name('api.v1.websites.trigger-backup');

    // Public API, authenticated with a workspace API key: "Authorization: Bearer svk_…".
    Route::middleware([AuthenticateWorkspaceApiKey::class, 'throttle:workspace-api'])
        ->name('api.v1.')
        ->group(function (): void {
            Route::get('/monitors', [MonitorController::class, 'index'])->name('monitors.index');
            Route::post('/monitors', [MonitorController::class, 'store'])->name('monitors.store');
            Route::get('/monitors/{monitorUuid}', [MonitorController::class, 'show'])->name('monitors.show');
            Route::post('/monitors/{monitorUuid}/pause', [MonitorController::class, 'pause'])->name('monitors.pause');
            Route::post('/monitors/{monitorUuid}/resume', [MonitorController::class, 'resume'])->name('monitors.resume');
        });
});
