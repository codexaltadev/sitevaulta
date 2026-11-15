<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request in with "Authorization: Bearer svk_…" for an active workspace API key.
 * The key is then available as $request->attributes->get('apiKey').
 */
class AuthenticateWorkspaceApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $apiKey = ApiKey::findActiveByToken((string) $request->bearerToken());

        if ($apiKey === null) {
            return response()->json(['message' => 'Missing, unknown or revoked API key.'], 401);
        }

        if ($apiKey->workspace === null || $apiKey->workspace->is_suspended) {
            return response()->json(['message' => 'This workspace is suspended.'], 403);
        }

        // At most one write a minute per key, so a busy integration does not write on every request.
        if ($apiKey->last_used_at === null || $apiKey->last_used_at->lt(now()->subMinute())) {
            $apiKey->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $request->attributes->set('apiKey', $apiKey);

        return $next($request);
    }
}
