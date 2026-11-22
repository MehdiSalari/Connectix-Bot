<?php

use App\Http\Middleware\AuthenticateAdmin;
use App\Http\Middleware\EnsureAdminPermission;
use App\Http\Middleware\EnsureAdminRole;
use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\ProtectSetup;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifyTelegramWebhook;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The public site is published through a Cloudflare tunnel:
        // cloudflared connects from the loopback interface and forwards the
        // client's real address and the original scheme in X-Forwarded-*.
        // Only loopback is trusted, so a direct LAN client cannot spoof
        // either one - and without this the app believes every request is
        // plain http, which broke admin login (redirects to http:// drop the
        // Secure session cookie) and collapsed every rate limit onto one ip.
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);

        // The Telegram webhook is a server-to-server POST authenticated by the
        // X-Telegram-Bot-Api-Secret-Token header, so a CSRF token cannot exist.
        // The bank SMS gateway is another server-to-server POST: legacy had no
        // shared secret, so this one accepts the gateway as legacy did, while a
        // configured BANK_SMS_SECRET is required when the operator sets one.
        $middleware->validateCsrfTokens(except: [
            'telegram/*',
            'bank/*',
            // The online-gateway IPN (NOWPayments POSTs to
            // /pay/gateway/callback) is server-to-server and authenticates
            // with the secret order token, so a CSRF token cannot exist.
            'pay/gateway/*',
            // Telegram WebApp endpoints authenticate end users with signed
            // initData; admin-session fallback is protected by strict same-origin.
            'api/client_details.php',
            'api/delete_plan.php',
            'api/loyalty.php',
            'api/profile.php',
            'api/profile_wallet.php',
        ]);

        /*
         * First-run detection. Legacy had no such thing: a half configured
         * deployment answered Telegram updates and threw a database error in the
         * PHP log. This is the one place the "is this installed?" question is
         * asked, and it is asked before the request reaches any application code,
         * so an uninstalled application sends the operator to /setup instead of
         * failing at runtime.
         *
         * It is prepended rather than appended so the installer itself never
         * depends on configuration it has not written yet.
         */
        $middleware->prepend(EnsureInstalled::class);

        // Prepended last so it sits outside the first-run guard: a redirect to
        // the installer and a JSON 503 from the guard need the same headers a
        // page does.
        $middleware->prepend(SecurityHeaders::class);

        $middleware->alias([
            'telegram.webhook' => VerifyTelegramWebhook::class,
            'admin.auth' => AuthenticateAdmin::class,
            'admin.role' => EnsureAdminRole::class,
            'admin.permission' => EnsureAdminPermission::class,
            'setup.protect' => ProtectSetup::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
