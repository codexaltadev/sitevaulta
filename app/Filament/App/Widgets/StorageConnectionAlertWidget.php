<?php

namespace App\Filament\App\Widgets;

use App\Filament\App\Resources\StorageConnections\StorageConnectionResource;
use App\Models\StorageConnection;
use App\Models\Workspace;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

/**
 * Tells the workspace, above everything else, that a backup storage refuses uploads, so its backups are failing.
 */
class StorageConnectionAlertWidget extends Widget
{
    protected string $view = 'filament.app.widgets.storage-connection-alert-widget';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 0;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return self::brokenStorages()->isNotEmpty();
    }

    /**
     * @return Collection<int, StorageConnection>
     */
    public static function brokenStorages(): Collection
    {
        /** @var Workspace|null $workspace */
        $workspace = Filament::getTenant();

        if (! $workspace) {
            return collect();
        }

        return StorageConnection::query()
            ->where('workspace_id', $workspace->id)
            ->where('health_status', 'error')
            ->orderBy('name')
            ->get(['id', 'name', 'last_error']);
    }

    /**
     * @return array{storages: list<array{name: string, error: ?string, url: string}>}
     */
    protected function getViewData(): array
    {
        return [
            'storages' => self::brokenStorages()
                ->map(fn (StorageConnection $storage): array => [
                    'name' => $storage->name,
                    'error' => $storage->last_error,
                    'url' => StorageConnectionResource::getUrl('edit', ['record' => $storage]),
                ])
                ->values()
                ->all(),
        ];
    }
}
