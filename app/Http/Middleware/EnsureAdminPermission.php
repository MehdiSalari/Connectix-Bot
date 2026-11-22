<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Panel\AdminPermissionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminPermission
{
    public function handle(Request $request, Closure $next): Response
    {
        $routeName = $request->route()?->getName();

        // Logout must always be available, even to an account whose grants
        // were narrowed to the dashboard only.
        if ($routeName === 'admin.logout') {
            return $next($request);
        }

        $permission = AdminPermissionService::permissionForRoute($routeName);
        $admin = $request->user('admin');

        if ($permission === null || ! AdminPermissionService::can($admin, $permission)) {
            abort(403);
        }

        return $next($request);
    }
}
