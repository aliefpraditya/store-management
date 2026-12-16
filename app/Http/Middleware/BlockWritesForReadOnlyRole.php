<?php

namespace App\Http\Middleware;

use App\Models\Role;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses every request that would change data when the user's role in the store is read-only (`roles.is_read_only`, such as
 * Accounting). Runs after {@see EnsureUserCanAccessStore}, which finds the role. A read-only role may still ask for an Excel
 * file (a POST, since the file is made in the background) and clear its own list of downloads.
 */
class BlockWritesForReadOnlyRole
{
    /** Routes that are not reading by their verb but change nothing of the store: asking for a file, and tidying one's own downloads. */
    private const ALLOWED_ROUTE_NAME = 'tenant.report-exports.destroy';

    private const ALLOWED_ROUTE_SUFFIX = '.export';

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Role|null $role */
        $role = $request->attributes->get(EnsureUserCanAccessStore::ROLE_ATTRIBUTE);

        if ($role?->is_read_only !== true || $request->isMethodSafe() || $this->isAllowed($request)) {
            return $next($request);
        }

        $message = "Peran {$role->label} hanya bisa melihat dan mengunduh. Data tidak bisa diubah.";

        return $request->expectsJson() ? response()->json(['message' => $message], Response::HTTP_FORBIDDEN) : back()->with('error', $message);
    }

    private function isAllowed(Request $request): bool
    {
        $routeName = (string) $request->route()?->getName();

        return $routeName === self::ALLOWED_ROUTE_NAME || str_ends_with($routeName, self::ALLOWED_ROUTE_SUFFIX);
    }
}
