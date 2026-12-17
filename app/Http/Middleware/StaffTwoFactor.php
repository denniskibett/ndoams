<?php

namespace App\Http\Middleware;

use App\Support\TwoFactor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff (every role except "user") sign in in two steps (App\Support\TwoFactor): no authenticator yet means set it
 * up first; set up means enter a code once per sign-in, on every page behind sign-in. Never blocks logout, the
 * two-step pages, password reset or email verification (so there is no redirect loop).
 */
class StaffTwoFactor
{
    private const OPEN = ['two-factor.*', 'logout', 'login', 'password.*', 'verification.*'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! TwoFactor::active() || $request->routeIs(...self::OPEN) || ! TwoFactor::isStaff($user)
            || ! $this->signedInPage($request) || $request->session()->get(TwoFactor::SESSION)) {
            return $next($request);
        }
        $on = TwoFactor::enabled($user);
        $to = route($on ? 'two-factor.challenge' : 'two-factor.setup');
        if ($request->expectsJson()) {
            return response()->json(['message' => $on ? 'Enter your two-step sign-in code first.' : 'Set up two-step sign-in first.', 'redirect' => $to], 403);
        }
        $request->isMethod('GET') && $request->session()->put('url.intended', $request->fullUrl());

        return redirect()->to($to);
    }

    /** Pages behind sign-in (the public home page stays open to a signed-in staff member). */
    private function signedInPage(Request $request): bool
    {
        $route = $request->route();

        return $route && collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && ($m === 'auth' || str_starts_with($m, 'auth:')));
    }
}
