<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Logs out demo accounts once their seeded expiry has passed. Demo admins
 * are created with a random, expiring password (taste:demo:seed); expiry
 * is enforced here so an old demo login can never outlive the rehearsal.
 */
final class EnforceDemoAccountExpiry
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user instanceof User && $user->isExpiredDemoAccount()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->guest(route('sunrice.admin.login'))
                ->withErrors(['email' => 'This demo account has expired. Run php artisan taste:demo:seed in demo mode to create a new one.']);
        }

        return $next($request);
    }
}
