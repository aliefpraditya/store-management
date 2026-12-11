<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\SessionTerminator;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out an account that was switched off while it was still logged in (a session or "remember me" cookie
 * outlives the switch), so deactivating a user takes effect on their very next request, in any store or in the
 * central pages. Sign-in already refuses inactive accounts.
 */
class EnsureUserIsActive
{
    public function __construct(private readonly SessionTerminator $sessionTerminator) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user === null || $user->is_active) {
            return $next($request);
        }

        $this->sessionTerminator->end($request);

        return redirect()->route('login');
    }
}
