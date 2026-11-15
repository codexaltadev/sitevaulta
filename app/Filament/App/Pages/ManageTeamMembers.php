<?php

namespace App\Filament\App\Pages;

use App\Enums\WorkspaceRole;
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
use Illuminate\Support\Facades\Hash;
use UnitEnum;

class ManageTeamMembers extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Workspace & Billing';

    protected static ?string $navigationLabel = 'Team Members & Roles';

    protected static ?string $title = 'Workspace Team Members & Access Control';

    protected static ?string $slug = 'team-members';

    protected static ?int $navigationSort = 20;

    public static function canAccess(): bool
    {
        return WorkspacePermissions::currentRole()?->canManageTeam() ?? false;
    }

    /**
     * Whether the signed-in user may change or remove this member: never the workspace owner or themselves,
     * and an Admin only Operators and Viewers.
     */
    public static function canManageMember(User $member): bool
    {
        /** @var Workspace $workspace */
        $workspace = Filament::getTenant();
        $actorRole = WorkspacePermissions::currentRole();
        $memberRole = WorkspacePermissions::roleOf($member, $workspace);

        return $actorRole !== null
            && $memberRole !== null
            && $member->id !== $workspace->owner_id
            && $member->id !== auth()->id()
            && in_array($memberRole, $actorRole->assignableRoles(), true);
    }

    /**
     * @return array<string, string>
     */
    private static function assignableRoleOptions(): array
    {
        return WorkspacePermissions::currentRole()?->assignableRoleOptions() ?? [];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('inviteMember')
                ->label('Add Team Member')
                ->icon(Heroicon::OutlinedUserPlus)
                ->schema([
                    TextInput::make('name')
                        ->label('Member Name')
                        ->required()
                        ->maxLength(120),
                    TextInput::make('email')
                        ->label('Email Address')
                        ->email()
                        ->required()
                        ->maxLength(191),
                    TextInput::make('password')
                        ->label('Initial Password (if new account)')
                        ->password()
                        ->revealable()
                        ->default('password123'),
                    Select::make('role')
                        ->label('Workspace Role')
                        ->options(fn (): array => self::assignableRoleOptions())
                        ->in(fn (): array => array_keys(self::assignableRoleOptions()))
                        ->default(WorkspaceRole::Operator->value)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    /** @var Workspace $workspace */
                    $workspace = Filament::getTenant();

                    if (! array_key_exists($data['role'], self::assignableRoleOptions())) {
                        Notification::make()->title('You cannot give that role.')->danger()->send();

                        return;
                    }

                    // Adding someone who is already here would silently change their role: use "Change role" for that.
                    $existingMember = $workspace->members()->where('email', strtolower(trim($data['email'])))->exists();

                    if ($existingMember) {
                        Notification::make()
                            ->title('This person is already a member of the workspace.')
                            ->body('Use "Change role" in the list to give them a different role.')
                            ->warning()
                            ->send();

                        return;
                    }
                    $sub = $workspace->currentSubscription;
                    $maxMembers = $sub ? $sub->effectiveLimit('max_team_members') : 1;

                    if ($workspace->members()->count() >= $maxMembers) {
                        Notification::make()
                            ->title("Your current plan allows up to {$maxMembers} team member(s). Please upgrade your plan to add more.")
                            ->danger()
                            ->send();

                        return;
                    }

                    $user = User::firstOrCreate(
                        ['email' => strtolower(trim($data['email']))],
                        [
                            'name' => $data['name'],
                            'password' => Hash::make($data['password'] ?: 'password123'),
                            'email_verified_at' => now(),
                        ]
                    );

                    $workspace->members()->syncWithoutDetaching([
                        $user->id => ['role' => $data['role']],
                    ]);

                    AuditLogService::log(
                        event: 'workspace.member.added',
                        auditable: $user,
                        metadata: ['role' => $data['role']],
                        workspaceId: $workspace->id
                    );

                    Notification::make()
                        ->title("Team member {$user->email} added as {$data['role']}.")
                        ->success()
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
            // Only users.* plus named membership columns: a bare join lets the membership row's id overwrite the user's id.
            ->query(User::query()
                ->join('workspace_user', 'workspace_user.user_id', '=', 'users.id')
                ->where('workspace_user.workspace_id', $workspace->id)
                ->select('users.*', 'workspace_user.role as workspace_role', 'workspace_user.created_at as joined_at'))
            ->columns([
                TextColumn::make('name')
                    ->label('Name')
                    ->searchable(),
                TextColumn::make('email')
                    ->label('Email')
                    ->searchable(),
                TextColumn::make('workspace_role')
                    ->label('Workspace Role')
                    ->badge(),
                TextColumn::make('joined_at')
                    ->label('Joined')
                    ->dateTime(),
            ])
            ->recordActions([
                Action::make('changeRole')
                    ->label('Change role')
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->visible(fn (User $record): bool => self::canManageMember($record))
                    ->fillForm(fn (User $record): array => ['role' => $record->getAttribute('workspace_role')])
                    ->schema([
                        Select::make('role')
                            ->label('Workspace Role')
                            ->options(fn (): array => self::assignableRoleOptions())
                            ->in(fn (): array => array_keys(self::assignableRoleOptions()))
                            ->required(),
                    ])
                    ->action(function (User $record, array $data) use ($workspace): void {
                        if (! self::canManageMember($record) || ! array_key_exists($data['role'], self::assignableRoleOptions())) {
                            Notification::make()->title('You cannot change this member\'s role.')->danger()->send();

                            return;
                        }

                        $workspace->members()->updateExistingPivot($record->id, ['role' => $data['role']]);

                        AuditLogService::log(
                            event: 'workspace.member.role_changed',
                            auditable: $record,
                            metadata: ['role' => $data['role']],
                            workspaceId: $workspace->id
                        );

                        Notification::make()
                            ->title("{$record->email} is now {$data['role']}.")
                            ->success()
                            ->send();
                    }),

                Action::make('remove')
                    ->label('Remove')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (User $record): bool => self::canManageMember($record))
                    ->action(function (User $record) use ($workspace): void {
                        if (! self::canManageMember($record)) {
                            Notification::make()->title('You cannot remove this member.')->danger()->send();

                            return;
                        }

                        $workspace->members()->detach($record->id);

                        AuditLogService::log(
                            event: 'workspace.member.removed',
                            auditable: $record,
                            metadata: [],
                            workspaceId: $workspace->id
                        );
                        Notification::make()
                            ->title('Team member removed from workspace.')
                            ->success()
                            ->send();
                    }),
            ]);
    }
}
