<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/** Coupe immédiatement l'accès d'un compte désactivé, même avec une session ou un jeton encore valide. */
class CompteActif
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || $user->actif) {
            return $next($request);
        }

        if ($user->currentAccessToken() instanceof PersonalAccessToken) {
            $user->currentAccessToken()->delete();
        } else {
            Auth::guard('web')->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }
        if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
            abort(401, 'Votre compte a été désactivé.');
        }

        return redirect()->route('login')->withErrors(['email' => 'Votre compte a été désactivé.']);
    }
}
