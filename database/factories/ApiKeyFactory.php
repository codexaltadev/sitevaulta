<?php

namespace Database\Factories;

use App\Enums\WorkspaceRole;
use App\Models\ApiKey;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Keys whose plain token is unknown. Use ApiKey::issue() in a test that needs to send the token.
 *
 * @extends Factory<ApiKey>
 */
class ApiKeyFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $plainToken = ApiKey::TOKEN_PREFIX.Str::random(40);

        return [
            'workspace_id' => fn (): int => Workspace::create([
                'name' => fake()->company(),
                'slug' => fake()->unique()->slug(2),
                'owner_id' => User::factory()->create()->id,
            ])->id,
            'name' => 'Deploy script',
            'role' => WorkspaceRole::Viewer,
            'token_hash' => ApiKey::hashToken($plainToken),
            'token_prefix' => substr($plainToken, 0, 12),
        ];
    }

    public function revoked(): static
    {
        return $this->state(fn (): array => ['revoked_at' => now()]);
    }
}
