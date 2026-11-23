<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Admin\AdminAppearanceController;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\User;
use App\Services\Loyalty\LoyaltyWebAppService;
use App\Services\Panel\PanelSettingsService;
use App\Services\Telegram\WebAppAuthService;
use App\Services\Wallet\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/** Private data API for the Telegram user's profile WebApp. */
class WebAppProfileController extends Controller
{
    public function __construct(
        private readonly WebAppAuthService $auth,
        private readonly WalletService $wallets,
        private readonly PanelSettingsService $settings,
    ) {}

    public function show(): View
    {
        $overrides = $this->settings->freshOverrides();
        $theme = (string) ($overrides['webapp_theme'] ?? 'auto');
        if (! in_array($theme, array_merge(array_keys(AdminAppearanceController::THEMES), ['auto']), true)) {
            $theme = 'auto';
        }

        return view('webapp.profile', [
            'theme' => $theme,
            'themeSwitch' => (string) ($overrides['webapp_theme_switch'] ?? '1') === '1',
        ]);
    }

    public function landing(): View
    {
        return view('webapp.landing', [
            'appName' => $this->settings->appName(),
            'primaryAdminId' => $this->settings->adminIds()[0] ?? '',
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $viewer = $this->auth->viewer($request, 'users', allowAdmin: false);
        if ($viewer === null || $viewer['via'] !== 'telegram') {
            return $this->json(['ok' => false, 'auth' => false, 'error' => 'هویت شما تأیید نشد. وب‌اپ را از داخل تلگرام باز کنید.'], 401);
        }

        $chatId = $viewer['chat_id'];
        $user = User::query()->where('chat_id', $chatId)->first();
        if ($user === null) {
            return $this->json(['ok' => false, 'error' => 'ابتدا ربات را استارت کنید.'], 404);
        }

        if ($request->input('action') === 'wallet_history') {
            $page = max(1, min(1000, (int) $request->input('page', 1)));
            $history = $this->wallets->history($chatId, 15, $page);

            return $this->json([
                'ok' => true,
                'page' => $history->currentPage(),
                'pages' => $history->lastPage(),
                'total' => $history->total(),
                'transactions' => $history->getCollection()->map(fn ($transaction): array => $this->transactionData($transaction))->values()->all(),
            ]);
        }

        $clients = Client::query()
            ->where(fn ($query) => $query->where('chat_id', $chatId)->orWhere('user_id', $user->getKey()))
            ->orderByDesc('created_at')
            ->get(['id', 'username', 'count_of_devices', 'created_at']);

        $avatar = trim((string) ($user->avatar ?? ''));
        if ($avatar === '' || strlen($avatar) > 500 || preg_match('~^https?://[^\s"\'<>]+$~i', $avatar) !== 1) {
            $avatar = '';
        }

        return $this->json([
            'ok' => true,
            'app_name' => $this->settings->appName(),
            'user' => [
                'name' => (string) ($user->name ?? ''),
                'chat_id' => $chatId,
                'telegram_id' => (string) ($user->telegram_id ?? ''),
                'created_at' => $user->created_at?->format('Y-m-d H:i'),
                'avatar' => $avatar,
            ],
            'wallet' => [
                'exists' => $this->wallets->find($chatId) !== null,
                'balance' => $this->wallets->balance($chatId),
            ],
            'clients' => $clients->map(fn (Client $client): array => [
                'id' => (string) $client->getKey(),
                'username' => (string) ($client->username ?? ''),
                'count_of_devices' => (int) ($client->count_of_devices ?: 1),
                'created_at' => $client->created_at?->format('Y-m-d H:i'),
            ])->values()->all(),
            'loyalty_enabled' => LoyaltyWebAppService::enabled(),
        ]);
    }

    public function createWallet(Request $request): JsonResponse
    {
        $viewer = $this->auth->viewer($request, 'users', allowAdmin: false);
        if ($viewer === null || $viewer['via'] !== 'telegram') {
            return $this->json(['ok' => false, 'auth' => false, 'error' => 'هویت شما تأیید نشد. وب‌اپ را از داخل تلگرام باز کنید.'], 401);
        }

        $chatId = $viewer['chat_id'];
        try {
            $wallet = DB::transaction(function () use ($chatId) {
                $user = User::query()->where('chat_id', $chatId)->lockForUpdate()->first();
                if ($user === null) {
                    return null;
                }

                return $this->wallets->find($chatId) ?? $this->wallets->create($chatId, 0) ?? $this->wallets->find($chatId);
            });
        } catch (\Throwable $exception) {
            Log::warning('Telegram WebApp wallet creation failed.', ['chat_id' => $chatId, 'exception' => class_basename($exception)]);

            return $this->json(['ok' => false, 'error' => 'ساخت کیف پول انجام نشد؛ لطفاً دوباره تلاش کنید.'], 500);
        }

        if ($wallet === null) {
            return $this->json(['ok' => false, 'error' => 'کاربر پیدا نشد.'], 404);
        }

        return $this->json(['ok' => true, 'balance' => $wallet->balanceAmount()]);
    }

    private function transactionData($transaction): array
    {
        return [
            'amount' => (int) $transaction->amount,
            'operation' => $transaction->operation->value,
            'operation_label' => $transaction->operation->label(),
            'type' => $transaction->type->label(),
            'status' => $transaction->status->label(),
            'status_value' => $transaction->status->value,
            'created_at' => $transaction->created_at?->format('Y-m-d H:i'),
        ];
    }

    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'no-store');
    }
}
