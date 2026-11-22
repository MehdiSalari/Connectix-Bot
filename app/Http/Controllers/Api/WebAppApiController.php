<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\User;
use App\Services\Connectix\ConnectixService;
use App\Services\Loyalty\LoyaltyWebAppService;
use App\Services\Telegram\WebAppAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class WebAppApiController extends Controller
{
    public function __construct(
        private readonly WebAppAuthService $auth,
        private readonly ConnectixService $connectix,
    ) {}

    public function clientDetails(Request $request): JsonResponse
    {
        $clientId = $request->input('client_id');
        if ((! is_string($clientId) && ! is_int($clientId)) || strlen((string) $clientId) > 100
            || preg_match('/^[A-Za-z0-9_-]+$/', (string) $clientId) !== 1) {
            return $this->json(['error' => 'Bad request'], 400);
        }
        $clientId = (string) $clientId;

        $viewer = $this->auth->viewer($request, 'users');
        if ($viewer === null) {
            return $this->json(['error' => 'Unauthorized'], 401);
        }

        $local = Client::query()->whereKey($clientId)->first();
        if ($viewer['via'] === 'telegram' && ! $this->auth->ownsClient($clientId, $viewer['chat_id'])) {
            return $this->json(['error' => 'Forbidden'], 403);
        }
        if ($viewer['via'] === 'admin' && $local === null) {
            return $this->json(['error' => 'Not found'], 404);
        }

        $client = null;
        $reason = null;
        try {
            $client = $this->connectix->getClientData($clientId);
        } catch (Throwable $exception) {
            // Provider messages may contain response fragments; log only the
            // exception class and keep the response generic.
            Log::warning('WebApp client details lookup failed.', [
                'client_id' => $clientId,
                'exception' => class_basename($exception),
            ]);
            $reason = 'lookup_failed';
        }

        if (is_array($client)) {
            if ($local !== null) {
                $refresh = [];
                if (array_key_exists('expire_date', $client)) {
                    $expireDate = $client['expire_date'];
                    $refresh['expire_date'] = is_string($expireDate) && trim($expireDate) !== '' ? trim($expireDate) : null;
                }
                if (isset($client['plans']) && is_array($client['plans'])) {
                    $refresh['plan_status'] = Client::planStatusFromPlans($client['plans']);
                }
                if ($refresh !== []) {
                    $local->forceFill($refresh)->save();
                }
            }

            return $this->json(['client' => $client]);
        }

        if ($local === null) {
            return $this->json(['error' => 'Client not found', 'reason' => $reason ?? 'lookup_failed'], 404);
        }

        return $this->json([
            'client' => [
                'id' => $local->getKey(),
                'name' => (string) $local->username,
                'username' => (string) $local->username,
                'password' => (string) ($local->password ?? ''),
                'count_of_devices' => (int) ($local->count_of_devices ?: 1),
                'plans' => [],
                'offline' => true,
            ],
            'reason' => $reason ?? 'lookup_failed',
        ]);
    }

    public function deletePlan(Request $request): JsonResponse
    {
        $clientId = $request->input('client_id');
        if ((! is_string($clientId) && ! is_int($clientId)) || strlen((string) $clientId) > 100
            || preg_match('/^[A-Za-z0-9_-]+$/', (string) $clientId) !== 1) {
            return $this->json(['success' => false, 'message' => 'پارامترهای درخواست ناقص است'], 400);
        }
        $clientId = (string) $clientId;

        $viewer = $this->auth->viewer($request, 'users');
        if ($viewer === null) {
            return $this->json(['success' => false, 'message' => 'هویت شما تأیید نشد. وب‌اپ را از داخل تلگرام باز کنید.'], 401);
        }

        if ($viewer['via'] === 'telegram') {
            $chatId = $viewer['chat_id'];
        } else {
            $chatId = (string) $request->input('chat_id', '');
            if (preg_match('/^-?\d{1,20}$/', $chatId) !== 1) {
                return $this->json(['success' => false, 'message' => 'پارامترهای درخواست ناقص است'], 400);
            }
        }

        $client = Client::query()
            ->whereKey($clientId)
            ->where(fn ($query) => $query
                ->where('chat_id', $chatId)
                ->orWhereHas('user', fn ($user) => $user->where('chat_id', $chatId)))
            ->first();
        if ($client === null) {
            return $this->json([
                'success' => false,
                'status_code' => 403,
                'message' => 'دسترسی غیرمجاز: این سرویس متعلق به حساب کاربری شما نیست',
            ], 403);
        }

        try {
            $this->connectix->deleteClient($clientId);
        } catch (Throwable $exception) {
            Log::warning('WebApp client deletion was rejected.', [
                'client_id' => $clientId,
                'exception' => class_basename($exception),
            ]);

            return $this->json([
                'success' => false,
                'status_code' => 502,
                'message' => 'حذف اکانت از پنل انجام نشد؛ اطلاعات محلی تغییری نکرد.',
            ], 502);
        }

        $client->delete();

        return $this->json([
            'success' => true,
            'status_code' => 200,
            'message' => 'پلن با موفقیت از حساب کاربری شما حذف شد',
        ]);
    }

    public function loyalty(Request $request, LoyaltyWebAppService $loyalty): JsonResponse
    {
        $viewer = $this->auth->viewer($request, 'users', allowAdmin: false);
        if ($viewer === null || $viewer['via'] !== 'telegram') {
            return $this->json(['ok' => false, 'error' => 'هویت شما تأیید نشد. وب‌اپ را از داخل تلگرام باز کنید.', 'auth' => false], 401);
        }

        $chatId = $viewer['chat_id'];
        if (! User::query()->where('chat_id', $chatId)->exists()) {
            return $this->json(['ok' => false, 'error' => 'ابتدا ربات را استارت کنید.'], 404);
        }

        if (! LoyaltyWebAppService::enabled()) {
            return $this->json(['ok' => true, 'enabled' => false]);
        }

        $action = $request->input('action', 'summary');
        $action = is_string($action) ? $action : 'summary';
        if ($action !== 'summary' && ! Cache::add('loyalty:webapp:'.$chatId, true, 2)) {
            return $this->json(['ok' => false, 'error' => 'لطفاً چند ثانیه صبر کنید.'], 429);
        }

        if ($action === 'daily') {
            $result = $loyalty->claimDaily($chatId);

            return $this->json($result, ! empty($result['ok']) ? 200 : 422);
        }

        if ($action === 'redeem') {
            $rewardId = filter_var($request->input('reward_id'), FILTER_VALIDATE_INT);
            if ($rewardId === false || $rewardId <= 0) {
                return $this->json(['ok' => false, 'error' => 'جایزه معتبر نیست.'], 400);
            }
            $result = $loyalty->redeem($chatId, $rewardId);

            return $this->json($result, ! empty($result['ok']) ? 200 : (! empty($result['pending']) ? 202 : 422));
        }

        return $this->json($loyalty->summary($chatId));
    }

    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'no-store');
    }
}
