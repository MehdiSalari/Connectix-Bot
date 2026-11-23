<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Setup\InstallationService;
use App\Services\Setup\SetupUnlockService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Decides who may open the installer.
 *
 * Two different rules, because "is the installer open" and "may this person use
 * it" are not the same question:
 *
 *  - an application that is not installed yet has no admin to authenticate, so
 *    the wizard is open. There is nothing to protect yet, which is exactly the
 *    state the first-run flow exists for.
 *  - an installed application exposes the wizard only to its primary admin.
 *    Legacy `_guard.php` bound its temporary unlock to the primary/super admin;
 *    the rewrite keeps that authority boundary and answers 404 for everyone else.
 *
 * This is the "Setup must not allow creating a new Admin without authorization"
 * requirement: the admin step, which creates or updates an admins row, runs
 * behind this middleware.
 */
class ProtectSetup
{
    public function __construct(
        private readonly InstallationService $installation,
        private readonly SetupUnlockService $unlock,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->installation->isInstalled()) {
            // v8 grants this browser a one-hour key on the first setup POST so
            // progress polling and later steps continue after schema creation.
            if ($request->isMethod('post')) {
                $this->unlock->grantFresh($request);
            }

            return $next($request);
        }

        // The one request that follows a successful install is still the person
        // who installed it; the completion marker lets the final report render
        // after the temporary unlock has been removed.
        if ($request->routeIs('setup.done') && $this->justCompleted($request)) {
            return $next($request);
        }

        $unlock = $this->unlock->record($request);
        if ($unlock === null) {
            abort(404);
        }

        if ($unlock['mode'] === 'fresh') {
            return $next($request);
        }

        $admin = Auth::guard('admin')->user();

        if ($admin === null
            || ! $admin->isAdmin()
            || ! (bool) $admin->is_active
            || ! (bool) $admin->is_primary
            || (int) $admin->getKey() !== (int) ($unlock['admin_id'] ?? 0)
        ) {
            abort(404);
        }

        if ($request->isMethod('post') && ! $this->unlock->sameOrigin($request)) {
            abort(404);
        }

        return $next($request);
    }

    private function justCompleted(Request $request): bool
    {
        return $request->hasSession() && (bool) $request->session()->get('setup.completed', false);
    }
}
