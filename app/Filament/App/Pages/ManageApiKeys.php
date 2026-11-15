<?php

namespace App\Filament\App\Pages;

use App\Enums\WorkspaceRole;
use App\Models\ApiKey;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Security\AuditLogService;
use App\Services\Security\WorkspacePermissions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Workspace API keys for /api/v1. Owners and Admins create and revoke them; a key's token is shown once.
 */
class ManageApiKeys extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = 'Workspace & Billing';

    protected static ?string $navigationLabel = 'API Keys';

    protected static ?string $title = 'API Keys';

    protected static ?string $slug = 'api-keys';

    protected static ?int $navigationSort = 21;

    public static function canAccess(): bool
    {
        return WorkspacePermissions::currentRole()?->canManageResources() ?? false;
    }

    public function getSubheading(): ?string
    {
        return 'Let your own scripts list, create, pause and resume monitors. Send the key as "Authorization: Bearer <key>" to '.url('/api/v1/monitors').'.';
    }

    /**
     * @return array<string, string>
     */
    public static function roleOptions(): array
    {
        return collect(ApiKey::ASSIGNABLE_ROLES)
            ->mapWithKeys(fn (WorkspaceRole $role): array => [$role->value => match ($role) {
                WorkspaceRole::Admin => 'Admin: read, create, pause and resume monitors',
                WorkspaceRole::Operator => 'Operator: read (more actions later)',
                default => 'Viewer: read only',
            }])
            ->all();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createApiKey')
                ->label('Create API key')
                ->icon(Heroicon::OutlinedPlus)
                ->schema([
                    TextInput::make('name')
                        ->label('Name')
                        ->placeholder('Deploy pipeline')
                        ->helperText('Where the key is used, so you know which one to revoke later.')
                        ->required()
                        ->maxLength(80),
                    Select::make('role')
                        ->label('What the key may do')
                        ->options(self::roleOptions())
                        ->default(WorkspaceRole::Viewer->value)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    /** @var Workspace $workspace */
                    $workspace = Filament::getTenant();
                    $user = auth()->user();

                    [$apiKey, $plainToken] = ApiKey::issue(
                        $workspace,
                        $data['name'],
                        WorkspaceRole::from($data['role']),
                        $user instanceof User ? $user : null,
                    );

                    AuditLogService::log(
                        event: 'api_key.created',
                        auditable: $apiKey,
                        metadata: ['name' => $apiKey->name, 'role' => $apiKey->role->value],
                        workspaceId: $workspace->id
                    );

                    Notification::make()
                        ->title('API key created: copy it now')
                        ->body("{$plainToken}\n\nThis is the only time it is shown. Store it somewhere safe.")
                        ->success()
                        ->persistent()
                        ->send();
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        /** @var Workspace $workspace */
        $workspace = Filament::getTenant();

        return $table
            ->query(ApiKey::query()->where('workspace_id', $workspace->id)->active()->with('createdBy'))
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading('No API keys yet')
            ->emptyStateDescription('Create one to use the SiteVaulta API from your own scripts.')
            ->columns([
                TextColumn::make('name')
                    ->label('Name')
                    ->searchable(),
                TextColumn::make('role')
                    ->label('Access')
                    ->formatStateUsing(fn (WorkspaceRole $state): string => ucfirst($state->value))
                    ->badge(),
                TextColumn::make('token_prefix')
                    ->label('Key')
                    ->formatStateUsing(fn (string $state): string => "{$state}…")
                    ->fontFamily('mono'),
                TextColumn::make('last_used_at')
                    ->label('Last used')
                    ->since()
                    ->placeholder('Never'),
                TextColumn::make('createdBy.name')
                    ->label('Created by')
                    ->placeholder('—'),
                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime(),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->label('Revoke')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Scripts using this key stop working immediately. This cannot be undone.')
                    ->action(function (ApiKey $record) use ($workspace): void {
                        $record->update(['revoked_at' => now()]);

                        AuditLogService::log(
                            event: 'api_key.revoked',
                            auditable: $record,
                            metadata: ['name' => $record->name],
                            workspaceId: $workspace->id
                        );

                        Notification::make()->title("API key \"{$record->name}\" revoked.")->success()->send();
                    }),
            ]);
    }
}
