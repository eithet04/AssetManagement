<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authorizes requests using dynamic RBAC permission slugs (OR logic across listed slugs).
 * Example: `permission:consumables.view,consumables.manage`
 */
class EnsureUserHasPermission
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        abort_unless(
            $user !== null
                && $user->is_active
                && $user->role !== null
                && ($permissions === [] || $user->hasAnyPermission($permissions)),
            Response::HTTP_FORBIDDEN,
        );

        return $next($request);
    }
}
