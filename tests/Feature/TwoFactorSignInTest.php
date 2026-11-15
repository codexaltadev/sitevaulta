<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Website;
use App\Models\Workspace;
use App\Services\Settings\WorkspaceSettingsService;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TwoFactorSignInTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Website::factory()->create()->workspace;
        $this->member = User::factory()->create(['password' => 'correct-horse-battery']);
        $this->workspace->members()->attach($this->member->id, ['role' => 'operator']);
        Filament::setCurrentPanel('app');
    }

    public function test_a_user_with_an_authenticator_app_is_signed_in_only_after_entering_its_code(): void
    {
        $appAuthentication = AppAuthentication::make();
        $this->member->saveAppAuthenticationSecret($appAuthentication->generateSecret());

        $login = Livewire::test(Login::class)
            ->fillForm(['email' => $this->member->email, 'password' => 'correct-horse-battery'])
            ->call('authenticate');

        $this->assertGuest();

        $login->set('data.multiFactor.app.code', '000000')->call('authenticate')->assertHasErrors();
        $this->assertGuest();

        $login->set('data.multiFactor.app.code', $appAuthentication->getCurrentCode($this->member))->call('authenticate');
        $this->assertAuthenticatedAs($this->member);
    }

    public function test_a_member_of_a_workspace_that_requires_two_factor_sign_in_is_sent_to_set_it_up(): void
    {
        WorkspaceSettingsService::set($this->workspace, 'security', 'require_2fa', true, 'boolean');

        $this->actingAs($this->member)
            ->get("/app/{$this->workspace->slug}")
            ->assertRedirect(Filament::getPanel('app')->route('auth.multi-factor-authentication.set-up-required'));
    }

    public function test_a_member_of_a_workspace_that_does_not_require_it_is_not_asked(): void
    {
        $this->actingAs($this->member)
            ->get("/app/{$this->workspace->slug}/websites")
            ->assertOk();
    }

    public function test_a_member_who_already_set_it_up_is_let_through_when_it_is_required(): void
    {
        WorkspaceSettingsService::set($this->workspace, 'security', 'require_2fa', true, 'boolean');
        $this->member->saveAppAuthenticationSecret(AppAuthentication::make()->generateSecret());

        $this->actingAs($this->member)
            ->get("/app/{$this->workspace->slug}/websites")
            ->assertOk();
    }
}
