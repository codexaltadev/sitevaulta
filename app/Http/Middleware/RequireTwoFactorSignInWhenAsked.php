<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

/**
 * Filament's "set up two-factor sign-in first" gate, applied only to users who must use it
 * (platform-wide enforcement, or a workspace that requires it of its members). Everyone else passes.
 */
class RequireTwoFactorSignInWhenAsked extends EnsureMultiFactorAuthenticationIsEnabled
{
    public function handle(Request $request, Closure $next): mixed
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User || ! $user->isRequiredToUseTwoFactorSignIn()) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
