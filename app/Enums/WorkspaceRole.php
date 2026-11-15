<?php

namespace App\Enums;

enum WorkspaceRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Operator = 'operator';
    case Viewer = 'viewer';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner (Full Access & Billing)',
            self::Admin => 'Admin (Manage Sites, Storage & Policies)',
            self::Operator => 'Operator (Run Backups & Download)',
            self::Viewer => 'Viewer (Read-Only Reports & Status)',
        };
    }

    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $case) => [$case->value => $case->label()])
            ->all();
    }

    /**
     * Create, edit and delete websites, connections, policies, monitors, status pages and the rest.
     */
    public function canManageResources(): bool
    {
        return in_array($this, [self::Owner, self::Admin], true);
    }

    /**
     * Run backups now, download backups, run checks and send test alerts.
     */
    public function canOperate(): bool
    {
        return $this !== self::Viewer;
    }

    public function canManageTeam(): bool
    {
        return in_array($this, [self::Owner, self::Admin], true);
    }

    public function canManageBilling(): bool
    {
        return $this === self::Owner;
    }

    /**
     * Roles this role may give to, change or take away from other members: an Admin never touches Owners or Admins.
     *
     * @return list<self>
     */
    public function assignableRoles(): array
    {
        return match ($this) {
            self::Owner => self::cases(),
            self::Admin => [self::Operator, self::Viewer],
            default => [],
        };
    }

    /**
     * @return array<string, string>
     */
    public function assignableRoleOptions(): array
    {
        return collect($this->assignableRoles())
            ->mapWithKeys(fn (self $role): array => [$role->value => $role->label()])
            ->all();
    }
}
