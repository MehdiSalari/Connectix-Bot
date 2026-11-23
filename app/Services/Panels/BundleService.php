<?php

declare(strict_types=1);

namespace App\Services\Panels;

use App\Models\Bundle;
use App\Models\BundleMember;
use App\Models\Client;
use App\Models\LocalPlan;
use App\Services\Panels\Drivers\PanelDriverException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Coordinates a local plan across its configured VPN panels. */
class BundleService
{
    private const GB = 1073741824;

    public function __construct(
        private readonly PanelNodeService $panels,
        private readonly PlanPanelService $planPanels,
    ) {}

    /** Create one remote account per configured panel and return BN{id}. */
    public function create(string $planId, string|int $chatId = '', ?int $paymentId = null): array
    {
        if ($paymentId !== null) {
            $existing = Bundle::query()->where('payment_id', $paymentId)->first();
            if ($existing !== null) {
                if ($existing->status === 'active') {
                    return ['client_id' => 'BN'.$existing->id];
                }
                if ($existing->status !== 'manual_review') {
                    $this->markReview($existing, null, 'create', 'پرداخت قبلاً Bundle ناتمام ایجاد کرده است؛ ارسال مجدد ممنوع است.');
                }

                throw new PanelDriverException(
                    'برای این پرداخت Bundle قبلی با وضعیت '.$existing->status.' وجود دارد؛ ابتدا آن را دستی بررسی کنید. شناسه سرویس: BN'.$existing->id,
                    409,
                    true,
                );
            }
        }

        if (preg_match('/^L(\d+)$/', $planId, $matches) !== 1) {
            throw new PanelDriverException('شناسه پلن چندپنلی معتبر نیست.', 404);
        }

        $plan = LocalPlan::query()->find((int) $matches[1]);
        $members = $plan ? $this->planPanels->members((int) $plan->id) : [];
        if ($plan === null || ! $plan->is_active || count($members) < 2) {
            throw new PanelDriverException('پلن چندپنلی پیدا نشد یا نگاشت معتبر ندارد.', 409);
        }

        foreach ($members as $member) {
            if (! $member['is_active']) {
                throw new PanelDriverException('تمام پنل‌های پلن چندپنلی باید فعال باشند.', 409);
            }
            $this->panels->accountDriver((int) $member['panel_id']);
        }

        $username = $this->newUsername();
        $title = $this->panels->planTitle($plan);
        $totalBytes = (int) round((float) $plan->traffic_gb * self::GB);
        $bundle = DB::transaction(function () use ($plan, $members, $username, $title, $totalBytes, $chatId, $paymentId): Bundle {
            $bundle = Bundle::query()->create([
                'token' => bin2hex(random_bytes(16)),
                'username' => $username,
                'chat_id' => (string) $chatId,
                'payment_id' => $paymentId,
                'plan_id' => $plan->id,
                'primary_panel_id' => $plan->panel_id,
                'plan_title' => $title,
                'total_bytes' => $totalBytes,
                'expire_ts' => (int) $plan->days > 0 ? now()->timestamp + (int) $plan->days * 86400 : 0,
                'devices' => $plan->devices,
                'status' => 'creating',
            ]);

            foreach ($members as $member) {
                $bundle->members()->create([
                    'panel_id' => $member['panel_id'],
                    'state' => 'pending',
                    'pending_operation' => 'create',
                ]);
            }

            return $bundle;
        });

        $created = 0;
        foreach ($bundle->members()->orderBy('id')->get() as $member) {
            $member->forceFill([
                'state' => 'creating',
                'pending_operation' => 'create',
                'operation_started_at' => now(),
                'operation_attempts' => $member->operation_attempts + 1,
                'operation_error' => null,
            ])->save();

            try {
                $remote = $this->panels->accountDriver((int) $member->panel_id)->create(
                    $username,
                    (int) $plan->days,
                    (float) $plan->traffic_gb,
                    (int) $plan->devices,
                    $title,
                );
            } catch (PanelDriverException $exception) {
                if (! $exception->ambiguous && $created === 0 && $this->discardUnprovisionedBundle($bundle)) {
                    // The first panel definitely rejected the request (or the
                    // request was proven not sent); no remote member exists,
                    // so the payment may safely enter the retry/refund path.
                    throw $exception;
                }
                $this->markReview($bundle, $member, 'create', $exception->getMessage());
                throw new PanelDriverException(
                    'ساخت سرویس چندپنلی به نتیجه قطعی نرسید؛ از ارسال مجدد خودکار جلوگیری شد. شناسه سرویس: BN'.$bundle->id,
                    $exception->getCode(),
                    true,
                    $exception->responseBody,
                );
            } catch (\Throwable $exception) {
                $this->markReview($bundle, $member, 'create', $exception->getMessage());
                throw new PanelDriverException(
                    'خطای پیش‌بینی‌نشده هنگام ساخت Bundle؛ بررسی دستی لازم است. شناسه سرویس: BN'.$bundle->id,
                    500,
                    true,
                );
            }

            if (! preg_match('/^[A-Za-z0-9_-]{1,120}$/', $remote)) {
                $this->markReview($bundle, $member, 'create', 'پنل شناسه معتبر برنگرداند.');
                throw new PanelDriverException('شناسه اکانت پنل قابل ذخیره نیست؛ بررسی دستی لازم است. شناسه سرویس: BN'.$bundle->id, 502, true);
            }

            $member->forceFill([
                'remote_key' => $remote,
                'state' => 'ok',
                'pending_operation' => null,
                'operation_started_at' => null,
                'operation_error' => null,
                'last_error' => null,
                'limit_bytes' => $totalBytes,
            ])->save();
            $created++;
        }

        if ($created !== $bundle->members()->count()) {
            $this->markReview($bundle, null, 'create', 'تمام اعضای Bundle ایجاد نشدند.');
            throw new PanelDriverException('ساخت تمام اعضای Bundle تأیید نشد؛ بررسی دستی لازم است.', 502, true);
        }

        $bundle->forceFill(['status' => 'active'])->save();

        return ['client_id' => 'BN'.$bundle->id];
    }

    /** Connectix-shaped account data. GET failures never trigger a mutation retry. */
    public function get(string $clientId): ?array
    {
        $id = self::bundleIdOf($clientId);
        $bundle = $id ? Bundle::query()->with('members')->find($id) : null;
        if ($bundle === null) {
            return null;
        }

        if ($bundle->status === 'creating') {
            $this->markReview($bundle, null, 'create', 'فرآیند ساخت Bundle بدون ثبت نتیجه نهایی متوقف شده است.');
            $bundle->refresh();
        }

        $used = 0;
        foreach ($bundle->members as $member) {
            if ($member->remote_key === null && $member->state !== 'gone') {
                $this->markReview($bundle, $member, 'create', 'عضو Bundle بدون شناسه remote باقی مانده است.');

                continue;
            }
            if ($member->state === 'gone') {
                continue;
            }
            try {
                $account = $this->panels->accountDriver((int) $member->panel_id)->get((string) $member->remote_key);
                if ($account === null) {
                    $this->markReview($bundle, $member, 'reconcile', 'اکانت روی پنل پیدا نشد؛ ساخت مجدد خودکار ممنوع است.');

                    continue;
                }
                $member->forceFill([
                    'used_bytes' => max(0, (int) ($account['used'] ?? 0)),
                    'sub_url' => mb_substr((string) ($account['sub'] ?? ''), 0, 600),
                    'state' => 'ok',
                    'last_error' => null,
                ])->save();
                $used += max(0, (int) ($account['used'] ?? 0));
            } catch (\Throwable $exception) {
                $member->forceFill(['last_error' => mb_substr($exception->getMessage(), 0, 240)])->save();
                $used += (int) $member->used_bytes;
            }
        }

        $status = (string) $bundle->status;
        if ($bundle->fresh()?->status === 'manual_review') {
            $status = 'manual_review';
        } elseif (! in_array($status, ['disabled', 'manual_review'], true)) {
            $status = $bundle->total_bytes > 0 && $used >= $bundle->total_bytes
                ? 'limited'
                : ($bundle->expire_ts > 0 && now()->timestamp > $bundle->expire_ts ? 'expired' : 'active');
        }
        $bundle->forceFill(['used_bytes' => $used, 'status' => $status, 'last_sync' => now()->timestamp])->save();

        $active = $status === 'active';
        $expiry = $bundle->expire_ts > 0 ? date('Y-m-d H:i:s', $bundle->expire_ts) : 'نامحدود';

        return [
            'id' => $clientId,
            'username' => (string) $bundle->username,
            'password' => '',
            'count_of_devices' => (int) $bundle->devices,
            'subscription_link' => $this->subscriptionUrl($bundle),
            'plans' => [[
                'name' => (string) $bundle->plan_title,
                'is_active' => $active ? 1 : 0,
                'is_in_queue' => 0,
                'expire_date' => $expiry,
                'total_used_traffic' => sprintf('%.2f GB', $used / self::GB),
                'activated_at' => optional($bundle->created_at)->format('Y-m-d H:i:s') ?? '',
                'created_at' => optional($bundle->created_at)->format('Y-m-d H:i:s') ?? '',
                'gift_days' => 0,
                'panel_status' => $status,
            ]],
        ];
    }

    public static function bundleIdOf(string $clientId): ?int
    {
        return preg_match('/^BN(\d+)$/', $clientId, $matches) === 1 ? (int) $matches[1] : null;
    }

    public function subscriptionUrl(Bundle $bundle): string
    {
        $key = $bundle->slug !== null && $bundle->slug !== ''
            ? $bundle->slug.'-'.substr((string) $bundle->token, 0, 10)
            : (string) $bundle->token;

        return route('bundle.subscription', ['key' => $key]);
    }

    /** Change the human-readable subscription address and rotate direct panel credentials. */
    public function setSlug(string $clientId, string $slug): array
    {
        $bundle = $this->findMutable($clientId);
        $slug = strtolower(trim($slug));
        $slug = $slug === '-' ? '' : $slug;
        if ($slug !== '' && preg_match('/^[a-z0-9][a-z0-9_-]{3,31}$/', $slug) !== 1) {
            throw new PanelDriverException('آدرس باید ۴ تا ۳۲ کاراکتر و شامل حروف کوچک انگلیسی، عدد، _ یا - باشد.', 422);
        }
        $bundle = DB::transaction(function () use ($bundle, $slug): Bundle {
            $locked = Bundle::query()->with('members')->lockForUpdate()->find($bundle->id);
            if ($locked === null || $locked->status === 'manual_review') {
                throw new PanelDriverException('این سرویس در بررسی دستی است و تغییر آدرس مجاز نیست.', 409, true);
            }
            if ($locked->slug_changed_at !== null && $locked->slug_changed_at->greaterThan(now()->subSeconds(120))) {
                throw new PanelDriverException('آدرس را به‌تازگی تغییر داده‌اید؛ چند دقیقه بعد دوباره تلاش کنید.', 429);
            }
            if ($slug !== '' && Bundle::query()->where('id', '<>', $locked->id)->where(function ($query) use ($slug): void {
                $query->where('slug', $slug)->orWhere('token', $slug);
            })->exists()) {
                throw new PanelDriverException('این آدرس اشتراک قبلاً استفاده شده است؛ یکی دیگر انتخاب کنید.', 409);
            }

            $locked->forceFill([
                'slug' => $slug !== '' ? $slug : null,
                'slug_changed_at' => now(),
                'cache_at' => 0,
            ])->save();

            return $locked;
        });
        $rotated = 0;
        $unsupported = 0;
        foreach ($bundle->members as $member) {
            if ($member->remote_key === null || $member->state !== 'ok') {
                continue;
            }
            $member = $this->claimMemberOperation($bundle, $member, 'revoke_sub', 'rotating');
            try {
                $driver = $this->panels->accountDriver((int) $member->panel_id);
                $didRotate = $driver->revokeSub((string) $member->remote_key);
                $sub = $didRotate ? (string) (($driver->get((string) $member->remote_key)['sub'] ?? '')) : (string) $member->sub_url;
            } catch (PanelDriverException $exception) {
                $this->markReview($bundle, $member, 'revoke_sub', $exception->getMessage());
                throw new PanelDriverException('چرخش لینک پنل به نتیجه قطعی نرسید؛ Bundle به بررسی دستی منتقل شد.', 502, true);
            } catch (\Throwable $exception) {
                $this->markReview($bundle, $member, 'revoke_sub', $exception->getMessage());
                throw new PanelDriverException('چرخش لینک پنل به نتیجه قطعی نرسید؛ Bundle به بررسی دستی منتقل شد.', 502, true);
            }

            if ($didRotate) {
                $rotated++;
            } else {
                $unsupported++;
            }
            $member->forceFill([
                'sub_url' => mb_substr($sub, 0, 600),
                'pending_operation' => null,
                'operation_started_at' => null,
                'operation_error' => null,
                'state' => 'ok',
            ])->save();
        }
        $bundle->forceFill(['cache_at' => 0])->save();

        return ['url' => $this->subscriptionUrl($bundle->fresh()), 'rotated' => $rotated, 'unsupported' => $unsupported];
    }

    /** Add a panel to an existing bundle. A failed/ambiguous create is never retried automatically. */
    public function addMember(string $clientId, int $panelId): array
    {
        $bundle = $this->findMutable($clientId);
        $panel = $this->panels->getPanel($panelId);
        if ($panel === null || ! ($panel['is_active'] ?? false)) {
            throw new PanelDriverException('پنل مقصد پیدا نشد یا غیرفعال است.', 409);
        }

        $this->panels->accountDriver($panelId);
        $member = DB::transaction(function () use ($bundle, $panelId): BundleMember {
            $locked = Bundle::query()->lockForUpdate()->find($bundle->id);
            if ($locked === null || $locked->status === 'manual_review') {
                throw new PanelDriverException('Bundle برای تغییر عضو قابل استفاده نیست.', 409, true);
            }
            if ($locked->members()->where('panel_id', $panelId)->exists()) {
                throw new PanelDriverException('این پنل از قبل عضو Bundle است.', 409);
            }

            return $locked->members()->create(['panel_id' => $panelId, 'state' => 'pending']);
        });

        $this->createPendingMember($bundle->fresh(), $member);
        $bundle->forceFill(['cache_at' => 0])->save();

        return ['ok' => true, 'member_id' => (int) $member->id];
    }

    /** Remove a member only after its remote account is confirmed deleted or absent. */
    public function removeMember(string $clientId, int $panelId): array
    {
        $bundle = $this->findMutable($clientId);
        $members = $bundle->members;
        $member = $members->firstWhere('panel_id', $panelId);
        if ($member === null) {
            throw new PanelDriverException('این پنل عضو Bundle نیست.', 404);
        }
        if ($members->count() <= 1) {
            throw new PanelDriverException('هر Bundle باید حداقل یک عضو داشته باشد.', 409);
        }

        if ($member->remote_key !== null) {
            $driver = $this->panels->accountDriver($panelId);
            try {
                $account = $driver->get((string) $member->remote_key);
            } catch (\Throwable $exception) {
                throw new PanelDriverException('وضعیت اکانت پنل قابل بررسی نیست؛ عضو حذف نشد.', 503, false);
            }
            if ($account !== null) {
                $member = $this->claimMemberOperation($bundle, $member, 'delete', 'deleting');
                try {
                    $driver->delete((string) $member->remote_key);
                } catch (\Throwable $exception) {
                    $this->markReview($bundle, $member, 'delete', $exception->getMessage());
                    throw new PanelDriverException('حذف اکانت پنل قطعی نیست؛ Bundle برای بررسی دستی متوقف شد.', 502, true);
                }
            }
        } elseif ($member->pending_operation !== null || $member->state === 'creating') {
            $this->markReview($bundle, $member, 'delete', 'عضو در حال ایجاد یا دارای عملیات ثبت‌نشده است؛ حذف امن نیست.');
            throw new PanelDriverException('وضعیت ایجاد عضو مشخص نیست؛ بررسی دستی لازم است.', 409, true);
        }

        $member->delete();
        $bundle->forceFill(['cache_at' => 0])->save();

        return ['ok' => true];
    }

    /** Explicit operator reconciliation; manual_review bundles are intentionally excluded. */
    public function syncNow(string $clientId): bool
    {
        $bundleId = self::bundleIdOf($clientId);
        if ($bundleId === null) {
            throw new PanelDriverException('شناسه Bundle معتبر نیست.', 404);
        }
        $bundle = Bundle::query()->find($bundleId);
        if ($bundle === null) {
            throw new PanelDriverException('Bundle پیدا نشد.', 404);
        }
        if ($bundle->status === 'manual_review') {
            throw new PanelDriverException('Bundle در بررسی دستی است؛ همگام‌سازی خودکار مجاز نیست.', 409, true);
        }

        return $this->syncBundle($bundleId);
    }

    private function createPendingMember(Bundle $bundle, BundleMember $member): void
    {
        $claimed = DB::transaction(function () use ($bundle, $member): BundleMember {
            $lockedBundle = Bundle::query()->lockForUpdate()->find($bundle->id);
            $lockedMember = BundleMember::query()->lockForUpdate()->find($member->id);
            if ($lockedBundle === null || $lockedMember === null || $lockedBundle->status === 'manual_review') {
                throw new PanelDriverException('Bundle/عضو برای ایجاد قابل استفاده نیست.', 409, true);
            }
            if ($lockedMember->remote_key !== null || $lockedMember->pending_operation !== null || $lockedMember->state !== 'pending') {
                throw new PanelDriverException('عضو قبلاً پردازش شده یا وضعیت آن مبهم است.', 409, true);
            }
            $lockedMember->forceFill([
                'state' => 'creating', 'pending_operation' => 'create', 'operation_started_at' => now(),
                'operation_attempts' => $lockedMember->operation_attempts + 1, 'operation_error' => null,
            ])->save();

            return $lockedMember;
        });

        try {
            $days = $bundle->expire_ts > 0 ? max(1, (int) ceil(($bundle->expire_ts - now()->timestamp) / 86400)) : 0;
            $remainingBytes = max(0, (int) $bundle->total_bytes - (int) $bundle->used_bytes);
            $remote = $this->panels->accountDriver((int) $claimed->panel_id)->create(
                (string) $bundle->username,
                $days,
                (float) $remainingBytes / self::GB,
                (int) $bundle->devices,
                (string) $bundle->plan_title,
            );
            if (! preg_match('/^[A-Za-z0-9_-]{1,120}$/', $remote)) {
                throw new PanelDriverException('پنل شناسه معتبر برنگرداند.', 502, true);
            }
            $claimed->forceFill([
                'remote_key' => $remote, 'state' => 'ok', 'pending_operation' => null,
                'operation_started_at' => null, 'operation_error' => null,
                'last_error' => null,
                'limit_bytes' => $remainingBytes,
            ])->save();
        } catch (PanelDriverException $exception) {
            if (! $exception->ambiguous) {
                // A definite rejection means this newly-added member was not
                // created remotely. Remove its pending local row so an admin
                // can safely add it again after correcting the panel config.
                $claimed->delete();
                throw $exception;
            }
            $this->markReview($bundle, $claimed, 'create', $exception->getMessage());
            throw new PanelDriverException('ایجاد عضو Bundle به نتیجه قطعی نرسید؛ ارسال مجدد خودکار ممنوع است.', 502, true);
        } catch (\Throwable $exception) {
            $this->markReview($bundle, $claimed, 'create', $exception->getMessage());
            throw new PanelDriverException('ایجاد عضو Bundle به نتیجه قطعی نرسید؛ ارسال مجدد خودکار ممنوع است.', 502, true);
        }
    }

    /** Serve a private merged subscription using the bundle's unguessable token. */
    public function subscriptionResponse(string $key): Response
    {
        $bundle = null;
        if (preg_match('/^[a-f0-9]{32}$/', $key) === 1) {
            $bundle = Bundle::query()->with('members')->where('token', $key)->first();
        } elseif (preg_match('/^([a-z0-9][a-z0-9_-]{3,31})-([a-f0-9]{10})$/', $key, $matches) === 1) {
            $candidate = Bundle::query()->with('members')->where('slug', $matches[1])->first();
            if ($candidate !== null && hash_equals(substr((string) $candidate->token, 0, 10), $matches[2])) {
                $bundle = $candidate;
            }
        }
        if ($bundle === null) {
            return response('Not found', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $body = '';
        $used = (int) $bundle->used_bytes;
        if ($bundle->status === 'manual_review') {
            $body = (string) ($bundle->cache_body ?? '');
        } elseif ($bundle->status === 'active') {
            $ttl = max(10, min(3600, (int) config('connectix_bot.bundle_cache_ttl', 60)));
            if ($bundle->cache_body !== null && $bundle->cache_body !== '' && $bundle->cache_at > now()->timestamp - $ttl) {
                $body = (string) $bundle->cache_body;
            } else {
                $labels = $this->planPanels->rows((int) $bundle->plan_id);
                $configs = [];
                $successfulPanels = 0;
                $expectedPanels = $bundle->members->filter(static fn (BundleMember $member): bool => $member->remote_key !== null && $member->state !== 'gone')->count();
                foreach ($bundle->members as $member) {
                    if ($member->remote_key === null || $member->state === 'gone') {
                        continue;
                    }
                    $subUrl = (string) $member->sub_url;
                    if ($subUrl === '') {
                        try {
                            $account = $this->panels->accountDriver((int) $member->panel_id)->get((string) $member->remote_key);
                            $subUrl = (string) ($account['sub'] ?? '');
                            if ($subUrl !== '') {
                                $member->forceFill(['sub_url' => mb_substr($subUrl, 0, 600)])->save();
                            }
                        } catch (\Throwable) {
                            continue;
                        }
                    }
                    if (! filter_var($subUrl, FILTER_VALIDATE_URL) || ! in_array(strtolower((string) parse_url($subUrl, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                        continue;
                    }
                    $panelConfig = $this->panels->getPanel((int) $member->panel_id);
                    if ($panelConfig === null || ! ($panelConfig['is_active'] ?? false) || ! $this->isAllowedSubscriptionHost($subUrl, $panelConfig)) {
                        continue;
                    }
                    try {
                        $response = Http::connectTimeout(4)->timeout(8)->withoutRedirecting()->withUserAgent('v2rayN/6.42')->get($subUrl);
                    } catch (\Throwable) {
                        continue;
                    }
                    if (! $response->successful()) {
                        continue;
                    }
                    $raw = trim($response->body());
                    $decoded = base64_decode(strtr($raw, '-_', '+/'), true);
                    $text = $decoded !== false && str_contains($decoded, '://') ? $decoded : $raw;
                    $lines = [];
                    foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
                        $line = trim($line);
                        if ($line !== '' && preg_match('#^(vless|vmess|trojan|ss|ssr|hysteria2?|hy2|tuic|wireguard|socks5?)://#i', $line)) {
                            $lines[] = $line;
                        }
                    }
                    if ($lines === []) {
                        continue;
                    }
                    $successfulPanels++;
                    $label = trim((string) ($labels[(int) $member->panel_id] ?? ''));
                    if ($label === '') {
                        $label = (string) $panelConfig['name'];
                    }
                    foreach ($lines as $index => $line) {
                        $configs[] = $this->renameConfig($line, count($lines) > 1 ? $label.' '.($index + 1) : $label);
                    }
                    $userinfo = (string) $response->header('subscription-userinfo', '');
                    if (preg_match_all('/(?:upload|download)=(\d+)/i', $userinfo, $matches) > 0) {
                        $memberUsed = array_sum(array_map('intval', $matches[1]));
                        $member->forceFill(['used_bytes' => $memberUsed])->save();
                    }
                }

                $used = (int) $bundle->members()->sum('used_bytes');
                if ($configs !== [] && $successfulPanels === $expectedPanels) {
                    $body = base64_encode(implode("\n", $configs));
                    $bundle->forceFill(['cache_body' => $body, 'cache_at' => now()->timestamp, 'used_bytes' => $used])->save();
                } else {
                    $body = (string) ($bundle->cache_body ?? '');
                }
            }
        }

        $title = (string) config('connectix_bot.app_name', 'Connectix Bot');

        return response($body, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
            'subscription-userinfo' => 'upload=0; download='.$used.'; total='.(int) $bundle->total_bytes.'; expire='.(int) $bundle->expire_ts,
            'profile-update-interval' => '1',
            'profile-title' => 'base64:'.base64_encode($title),
        ]);
    }

    private function renameConfig(string $line, string $label): string
    {
        if (stripos($line, 'vmess://') === 0) {
            $json = base64_decode(substr($line, 8), true);
            $data = $json === false ? null : json_decode($json, true);
            if (is_array($data)) {
                $data['ps'] = $label;

                return 'vmess://'.base64_encode((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }

            return $line;
        }
        $position = strpos($line, '#');
        $base = $position === false ? $line : substr($line, 0, $position);

        return $base.'#'.rawurlencode($label);
    }

    /** Only fetch upstream URLs on the panel or its explicitly configured subscription host. */
    private function isAllowedSubscriptionHost(string $url, array $panel): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }
        $allowed = [strtolower((string) parse_url((string) ($panel['base_url'] ?? ''), PHP_URL_HOST))];
        $subBase = (string) (($panel['extra']['sub_base'] ?? ''));
        if ($subBase !== '') {
            $allowed[] = strtolower((string) parse_url($subBase, PHP_URL_HOST));
        }

        return in_array($host, array_filter($allowed), true);
    }

    /** Renew every member. A partial remote renewal is frozen for manual review. */
    public function renew(string $clientId, string $planId): array
    {
        $id = self::bundleIdOf($clientId);
        $bundle = $id ? Bundle::query()->with('members')->find($id) : null;
        if ($bundle === null) {
            throw new PanelDriverException('سرویس چندپنلی پیدا نشد.', 404);
        }
        if ($bundle->status === 'manual_review') {
            throw new PanelDriverException('این سرویس در بررسی دستی است و تمدید خودکار آن مجاز نیست.', 409);
        }
        if (preg_match('/^L(\d+)$/', $planId, $matches) !== 1) {
            throw new PanelDriverException('پلن تمدید معتبر نیست.', 404);
        }
        $plan = LocalPlan::query()->find((int) $matches[1]);
        if ($plan === null || ! $plan->is_active) {
            throw new PanelDriverException('پلن تمدید پیدا نشد یا غیرفعال است.', 404);
        }

        $actual = $bundle->members->pluck('panel_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        if (count($actual) < 2 || ! in_array((int) $plan->panel_id, $actual, true)) {
            throw new PanelDriverException('پلن تمدید باید به یکی از پنل‌های عضو سرویس تعلق داشته باشد.', 409);
        }

        $title = $this->panels->planTitle($plan);
        $succeeded = 0;
        foreach ($bundle->members as $member) {
            if ($member->remote_key === null || $member->state === 'manual_review') {
                $this->markReview($bundle, $member, 'renew', 'عضو Bundle شناسه معتبر ندارد یا نیازمند بررسی دستی است.');
                throw new PanelDriverException('تمدید تمام اعضای Bundle قابل تأیید نیست؛ بررسی دستی لازم است.', 409, true);
            }
            $member = $this->claimMemberOperation($bundle, $member, 'renew', 'renewing');
            try {
                $this->panels->accountDriver((int) $member->panel_id)->renew(
                    (string) $member->remote_key,
                    (int) $plan->days,
                    (float) $plan->traffic_gb,
                    (int) $plan->devices,
                    $title,
                );
            } catch (\Throwable $exception) {
                if ($succeeded === 0 && $exception instanceof PanelDriverException && ! $exception->ambiguous) {
                    $member->forceFill([
                        'state' => 'ok', 'pending_operation' => null,
                        'operation_started_at' => null,
                        'operation_error' => mb_substr($exception->getMessage(), 0, 2000),
                        'last_error' => mb_substr($exception->getMessage(), 0, 240),
                    ])->save();

                    throw $exception;
                }
                $this->markReview($bundle, $member, 'renew', $exception->getMessage());
                throw new PanelDriverException(
                    'تمدید چندپنلی به‌صورت کامل تأیید نشد؛ از تکرار درخواست جلوگیری شد. شناسه سرویس: '.$clientId,
                    $exception instanceof PanelDriverException ? $exception->getCode() : 500,
                    true,
                );
            }
            $member->forceFill([
                'state' => 'ok', 'pending_operation' => null, 'operation_started_at' => null,
                'operation_error' => null, 'last_error' => null, 'used_bytes' => 0,
                'limit_bytes' => (int) round((float) $plan->traffic_gb * self::GB), 'is_off' => false,
            ])->save();
            $succeeded++;
        }

        $base = max(now()->timestamp, (int) $bundle->expire_ts);
        $bundle->forceFill([
            'plan_id' => $plan->id,
            'plan_title' => $title,
            'total_bytes' => (int) round((float) $plan->traffic_gb * self::GB),
            'expire_ts' => (int) $plan->days > 0 ? $base + (int) $plan->days * 86400 : 0,
            'devices' => $plan->devices,
            'used_bytes' => 0,
            'status' => 'active',
            'cache_at' => 0,
        ])->save();

        return ['ok' => true, 'members_renewed' => $succeeded];
    }

    /** Delete all remote members before removing the local Bundle record. */
    public function delete(string $clientId): array
    {
        $id = self::bundleIdOf($clientId);
        $bundle = $id ? Bundle::query()->with('members')->find($id) : null;
        if ($bundle === null) {
            return ['ok' => true, 'already_deleted' => true];
        }
        if ($bundle->status === 'manual_review') {
            throw new PanelDriverException('این سرویس در بررسی دستی است؛ حذف خودکار متوقف شد.', 409, true);
        }

        $unknownMembers = $bundle->members->filter(static fn (BundleMember $member): bool => $member->remote_key === null && ($member->state !== 'gone' || $member->pending_operation !== null)
        );
        if ($unknownMembers->isNotEmpty()) {
            $unknown = $unknownMembers->first();
            $this->markReview($bundle, $unknown, (string) ($unknown->pending_operation ?? 'delete'), 'عضو بدون شناسه remote باقی مانده است؛ ممکن است ساخت پنل پیش از ثبت شناسه انجام شده باشد. حذف محلی برای جلوگیری از orphan متوقف شد.');
            throw new PanelDriverException('وضعیت remote یکی از اعضا مشخص نیست؛ Bundle برای بررسی دستی حفظ شد.', 409, true);
        }

        foreach ($bundle->members as $member) {
            if ($member->remote_key === null) {
                continue;
            }
            try {
                $driver = $this->panels->accountDriver((int) $member->panel_id);
                $exists = $driver->get((string) $member->remote_key);
            } catch (\Throwable $exception) {
                $member->forceFill(['last_error' => mb_substr($exception->getMessage(), 0, 240)])->save();
                throw new PanelDriverException('خواندن وضعیت عضو Bundle ممکن نشد؛ هیچ درخواست حذفی ارسال نشد.', 503);
            }
            if ($exists === null) {
                $member->forceFill(['state' => 'gone'])->save();

                continue;
            }
            try {
                $member = $this->claimMemberOperation($bundle, $member, 'delete', 'deleting');
                $driver->delete((string) $member->remote_key);
                $member->forceFill(['state' => 'gone', 'pending_operation' => null, 'operation_started_at' => null])->save();
            } catch (PanelDriverException $exception) {
                if (! $exception->ambiguous && $exception->getCode() === 409) {
                    throw $exception;
                }
                $this->markReview($bundle, $member, 'delete', $exception->getMessage());
                throw new PanelDriverException('حذف همه اعضای Bundle تأیید نشد؛ سرویس برای بررسی دستی حفظ شد.', 502, true);
            } catch (\Throwable $exception) {
                $this->markReview($bundle, $member, 'delete', $exception->getMessage());
                throw new PanelDriverException('حذف همه اعضای Bundle تأیید نشد؛ سرویس برای بررسی دستی حفظ شد.', 502, true);
            }
        }

        DB::transaction(function () use ($bundle): void {
            $locked = Bundle::query()->lockForUpdate()->find($bundle->id);
            if ($locked !== null) {
                $locked->members()->delete();
                $locked->delete();
            }
        });

        return ['ok' => true];
    }

    /** Set the desired power state on every member; partial writes require review. */
    public function setEnabled(string $clientId, bool $enabled): array
    {
        $bundle = $this->findMutable($clientId);
        $done = 0;
        foreach ($bundle->members as $member) {
            if ($member->remote_key === null) {
                $this->markReview($bundle, $member, 'set_enabled', 'عضو بدون شناسه remote وجود دارد.');
                throw new PanelDriverException('همه اعضای Bundle قابل تغییر نیستند؛ بررسی دستی لازم است.', 409, true);
            }
            $member = $this->claimMemberOperation($bundle, $member, 'set_enabled', 'updating');
            try {
                $this->panels->accountDriver((int) $member->panel_id)->setEnabled((string) $member->remote_key, $enabled);
            } catch (\Throwable $exception) {
                $this->markReview($bundle, $member, 'set_enabled', $exception->getMessage());
                throw new PanelDriverException('تغییر وضعیت تمام اعضای Bundle تأیید نشد؛ بررسی دستی لازم است.', 502, true);
            }
            $member->forceFill(['is_off' => ! $enabled, 'state' => 'ok', 'pending_operation' => null, 'operation_started_at' => null, 'operation_error' => null])->save();
            $done++;
        }
        $bundle->forceFill(['status' => $enabled ? 'active' : 'disabled', 'cache_at' => 0])->save();

        return ['ok' => true, 'members_updated' => $done];
    }

    /** Reset traffic on every panel; do not report success for a partial reset. */
    public function resetTraffic(string $clientId): array
    {
        $bundle = $this->findMutable($clientId);
        $done = 0;
        foreach ($bundle->members as $member) {
            if ($member->remote_key === null) {
                $this->markReview($bundle, $member, 'reset_traffic', 'عضو بدون شناسه remote وجود دارد.');
                throw new PanelDriverException('ریست تمام اعضای Bundle ممکن نیست؛ بررسی دستی لازم است.', 409, true);
            }
            $member = $this->claimMemberOperation($bundle, $member, 'reset_traffic', 'updating');
            try {
                $this->panels->accountDriver((int) $member->panel_id)->resetTraffic((string) $member->remote_key);
            } catch (\Throwable $exception) {
                $this->markReview($bundle, $member, 'reset_traffic', $exception->getMessage());
                throw new PanelDriverException('ریست ترافیک تمام اعضای Bundle تأیید نشد؛ بررسی دستی لازم است.', 502, true);
            }
            $member->forceFill(['used_bytes' => 0, 'pending_operation' => null, 'operation_started_at' => null, 'operation_error' => null])->save();
            $done++;
        }
        $bundle->forceFill(['used_bytes' => 0, 'status' => $bundle->status === 'limited' ? 'active' : $bundle->status, 'cache_at' => 0])->save();

        return ['ok' => true, 'members_reset' => $done];
    }

    /** Increase the pooled entitlement, then reconcile every member cap immediately. */
    public function addTraffic(string $clientId, int $bytes): array
    {
        if ($bytes < 1) {
            throw new PanelDriverException('حجم اضافه معتبر نیست.', 422);
        }

        $bundle = $this->findMutable($clientId);
        if (! in_array($bundle->status, ['active', 'limited'], true) || (int) $bundle->total_bytes <= 0) {
            throw new PanelDriverException('این Bundle فعال یا دارای محدودیت ترافیک قابل افزایش نیست.', 409);
        }

        // Refresh usage before changing the pool. A partial GET snapshot must
        // never be used to calculate a member's new remote cap.
        if (! $this->syncBundle((int) $bundle->id)) {
            throw new PanelDriverException('وضعیت همه اعضای Bundle خوانده نشد؛ خرید حجم انجام نشد.', 503);
        }

        DB::transaction(function () use ($bundle, $bytes): void {
            $locked = Bundle::query()->lockForUpdate()->find($bundle->id);
            if ($locked === null || ! in_array($locked->status, ['active', 'limited'], true) || (int) $locked->total_bytes <= 0) {
                throw new PanelDriverException('وضعیت Bundle هنگام خرید تغییر کرده است.', 409);
            }

            $locked->forceFill([
                'total_bytes' => (int) $locked->total_bytes + $bytes,
                'status' => 'active',
                'cache_at' => 0,
            ])->save();
        });

        // A failed/partial post-update reconciliation is not safe to refund:
        // one or more panel caps may already have been changed.
        if (! $this->syncBundle((int) $bundle->id)) {
            $fresh = Bundle::query()->with('members')->find((int) $bundle->id);
            if ($fresh !== null && $fresh->status !== 'manual_review') {
                $this->markReview($fresh, null, 'add_traffic', 'افزایش سهمیه ثبت شد اما همگام‌سازی همه سقف‌های پنل تأیید نشد.');
            }

            throw new PanelDriverException('افزایش حجم Bundle کامل تأیید نشد؛ سرویس برای بررسی دستی متوقف شد.', 502, true);
        }

        $fresh = Bundle::query()->with('members')->find((int) $bundle->id);
        $remaining = max(0, (int) $fresh->total_bytes - (int) $fresh->used_bytes);
        foreach ($fresh->members as $member) {
            $desired = min((int) $fresh->total_bytes, (int) $member->used_bytes + $remaining);
            if ($member->remote_key === null || $member->state !== 'ok' || (int) $member->limit_bytes < $desired) {
                $this->markReview($fresh, $member, 'add_traffic', 'سقف جدید تمام اعضای Bundle روی پنل تأیید نشد.');

                throw new PanelDriverException('افزایش حجم همه اعضای Bundle تأیید نشد؛ بررسی دستی لازم است.', 502, true);
            }
        }

        return ['ok' => true, 'total_bytes' => (int) $fresh->total_bytes];
    }

    /** Extend every existing member by the same number of days. */
    public function extendDays(string $clientId, int $days): array
    {
        $bundle = $this->findMutable($clientId);
        if ($days < 1 || $days > 3650) {
            throw new PanelDriverException('تعداد روز تمدید باید بین ۱ تا ۳۶۵۰ باشد.', 422);
        }
        $done = 0;
        foreach ($bundle->members as $member) {
            if ($member->remote_key === null) {
                $this->markReview($bundle, $member, 'extend_days', 'عضو Bundle شناسه remote ندارد.');
                throw new PanelDriverException('تمدید همه اعضای Bundle ممکن نیست؛ بررسی دستی لازم است.', 409, true);
            }
            $member = $this->claimMemberOperation($bundle, $member, 'extend_days', 'renewing');
            try {
                $this->panels->accountDriver((int) $member->panel_id)->renew(
                    (string) $member->remote_key,
                    $days,
                    (float) $bundle->total_bytes / self::GB,
                    (int) $bundle->devices,
                    (string) $bundle->plan_title,
                );
            } catch (\Throwable $exception) {
                $this->markReview($bundle, $member, 'extend_days', $exception->getMessage());
                throw new PanelDriverException('تمدید همه اعضای Bundle تأیید نشد؛ بررسی دستی لازم است.', 502, true);
            }
            $member->forceFill(['pending_operation' => null, 'operation_started_at' => null, 'operation_error' => null, 'state' => 'ok'])->save();
            $done++;
        }

        $base = max(now()->timestamp, (int) $bundle->expire_ts);
        $bundle->forceFill(['expire_ts' => $base + $days * 86400, 'status' => $bundle->status === 'disabled' ? 'disabled' : 'active', 'cache_at' => 0])->save();

        return ['ok' => true, 'members_extended' => $done];
    }

    public function updateOwner(string $clientId, string|int $chatId): array
    {
        $bundle = $this->findMutable($clientId);
        $bundle->forceFill(['chat_id' => (string) $chatId])->save();
        Client::query()->whereKey($clientId)->update(['chat_id' => (string) $chatId]);

        return ['ok' => true];
    }

    private function findMutable(string $clientId): Bundle
    {
        $id = self::bundleIdOf($clientId);
        $bundle = $id ? Bundle::query()->with('members')->find($id) : null;
        if ($bundle === null) {
            throw new PanelDriverException('سرویس چندپنلی پیدا نشد.', 404);
        }
        if ($bundle->status === 'manual_review') {
            throw new PanelDriverException('این سرویس در بررسی دستی است و عملیات خودکار روی آن مجاز نیست.', 409, true);
        }

        return $bundle;
    }

    private function claimMemberOperation(Bundle $bundle, BundleMember $member, string $operation, string $state): BundleMember
    {
        $result = DB::transaction(function () use ($bundle, $member, $operation, $state): array {
            $lockedBundle = Bundle::query()->lockForUpdate()->find($bundle->id);
            $lockedMember = BundleMember::query()->lockForUpdate()->find($member->id);
            if ($lockedBundle === null || $lockedMember === null || $lockedBundle->status === 'manual_review') {
                return ['error' => 'سرویس یا عضو Bundle قابل تغییر نیست؛ بررسی دستی لازم است.', 'ambiguous' => true];
            }
            if ($lockedMember->pending_operation !== null) {
                $started = $lockedMember->operation_started_at?->timestamp ?? 0;
                if ($started > now()->timestamp - 120) {
                    return ['error' => 'عملیات دیگری روی این عضو در حال اجرا است؛ درخواست تکراری متوقف شد.', 'ambiguous' => false];
                }
                $lockedBundle->forceFill(['status' => 'manual_review'])->save();
                $lockedMember->forceFill([
                    'state' => 'manual_review',
                    'operation_error' => 'عملیات قبلی بیش از دو دقیقه بدون نتیجه مانده است؛ retry خودکار ممنوع است.',
                ])->save();

                return ['error' => 'عملیات قبلی عضو Bundle نتیجه قطعی ندارد؛ بررسی دستی لازم است.', 'ambiguous' => true];
            }
            if ($lockedMember->remote_key === null || in_array($lockedMember->state, ['manual_review', 'missing', 'gone'], true)) {
                $lockedBundle->forceFill(['status' => 'manual_review'])->save();
                $lockedMember->forceFill([
                    'state' => 'manual_review',
                    'operation_error' => 'عضو Bundle شناسه یا وضعیت remote قابل اتکا ندارد.',
                ])->save();

                return ['error' => 'عضو Bundle برای عملیات خارجی ایمن نیست؛ بررسی دستی لازم است.', 'ambiguous' => true];
            }

            $lockedMember->forceFill([
                'state' => $state,
                'pending_operation' => $operation,
                'operation_started_at' => now(),
                'operation_attempts' => $lockedMember->operation_attempts + 1,
                'operation_error' => null,
            ])->save();

            return ['member' => $lockedMember->refresh()];
        });

        if (isset($result['error'])) {
            throw new PanelDriverException($result['error'], 409, (bool) $result['ambiguous']);
        }

        return $result['member'];
    }

    /** Periodic GET reconciliation and pooled-limit enforcement; never recreates missing members. */
    public function syncDue(int $limit = 50): int
    {
        // A process can die after a remote mutation but before persisting its
        // result. Freeze every stale member operation even when no later
        // request happens to claim that same member again.
        BundleMember::query()
            ->whereNotNull('pending_operation')
            ->whereHas('bundle', static fn ($query) => $query->where('status', '<>', 'manual_review'))
            ->where(function ($query): void {
                $query->whereNull('operation_started_at')
                    ->orWhere('operation_started_at', '<', now()->subMinutes(2));
            })
            ->orderBy('id')
            ->limit(max(1, min(500, $limit)))
            ->get()
            ->each(function (BundleMember $member): void {
                $bundle = Bundle::query()->find((int) $member->bundle_id);
                if ($bundle !== null) {
                    $this->markReview($bundle, $member, (string) $member->pending_operation, 'عملیات خارجی بیش از دو دقیقه بدون ثبت نتیجه مانده است؛ احتمال اجرای عملیات روی پنل وجود دارد و تکرار خودکار ممنوع است.');
                }
            });

        Bundle::query()
            ->where('status', 'creating')
            ->where('created_at', '<', now()->subMinutes(2))
            ->limit(max(1, min(200, $limit)))
            ->get()
            ->each(fn (Bundle $bundle) => $this->markReview($bundle, null, 'create', 'ساخت Bundle بیش از دو دقیقه بدون نتیجه نهایی مانده است.'));

        $ids = Bundle::query()
            ->whereIn('status', ['active', 'limited', 'disabled'])
            ->where('last_sync', '<', now()->timestamp - 60)
            ->orderBy('last_sync')
            ->limit(max(1, min(200, $limit)))
            ->pluck('id');

        $synced = 0;
        foreach ($ids as $id) {
            if ($this->syncBundle((int) $id)) {
                $synced++;
            }
        }

        return $synced;
    }

    /** Reconcile near-limit bundles on the v8 hot cadence (about every 20 seconds). */
    public function syncHotDue(int $limit = 30): int
    {
        $ids = Bundle::query()
            ->where('status', 'active')
            ->where('total_bytes', '>', 0)
            ->where('last_sync', '<', now()->timestamp - 20)
            ->whereRaw('(total_bytes - used_bytes) <= CASE WHEN total_bytes * 0.15 > ? THEN total_bytes * 0.15 ELSE ? END', [2 * self::GB, 2 * self::GB])
            ->orderBy('last_sync')
            ->limit(max(1, min(100, $limit)))
            ->pluck('id');

        $synced = 0;
        foreach ($ids as $id) {
            if ($this->syncBundle((int) $id)) {
                $synced++;
            }
        }

        return $synced;
    }

    public function syncBundle(int $bundleId): bool
    {
        $lock = Cache::lock('connectix.bundle.sync.'.$bundleId, 55);
        if (! $lock->get()) {
            return false;
        }

        try {
            $bundle = Bundle::query()->with('members')->find($bundleId);
            if ($bundle === null || $bundle->status === 'manual_review') {
                return false;
            }
            if ($bundle->status === 'creating') {
                $this->markReview($bundle, null, 'create', 'فرآیند ساخت Bundle بدون ثبت نتیجه نهایی متوقف شده است.');

                return false;
            }

            $used = 0;
            $readFailed = false;
            foreach ($bundle->members as $member) {
                if ($member->remote_key === null && $member->state !== 'gone') {
                    $this->markReview($bundle, $member, 'reconcile', 'عضو Bundle بدون شناسه remote باقی مانده است.');

                    return false;
                }
                if ($member->state === 'gone') {
                    continue;
                }
                try {
                    $account = $this->panels->accountDriver((int) $member->panel_id)->get((string) $member->remote_key);
                    if ($account === null) {
                        $this->markReview($bundle, $member, 'reconcile', 'اکانت روی پنل پیدا نشد؛ ساخت مجدد خودکار ممنوع است.');

                        return false;
                    }
                    $member->forceFill([
                        'used_bytes' => max(0, (int) ($account['used'] ?? 0)),
                        'sub_url' => mb_substr((string) ($account['sub'] ?? $member->sub_url ?? ''), 0, 600),
                        'state' => 'ok',
                        'last_error' => null,
                    ])->save();
                    $used += max(0, (int) ($account['used'] ?? 0));
                } catch (\Throwable $exception) {
                    $member->forceFill(['last_error' => mb_substr($exception->getMessage(), 0, 240)])->save();
                    $used += (int) $member->used_bytes;
                    $readFailed = true;
                }
            }

            // Do not recalculate pooled limits or power state from a partial
            // snapshot. GET can be retried on the next cadence; mutation cannot.
            if ($readFailed) {
                return false;
            }

            $status = (string) $bundle->status;
            if ($status !== 'disabled') {
                $status = $bundle->total_bytes > 0 && $used >= $bundle->total_bytes
                    ? 'limited'
                    : ($bundle->expire_ts > 0 && now()->timestamp > $bundle->expire_ts ? 'expired' : 'active');
            }

            if ($status === 'active' && $bundle->total_bytes > 0) {
                $remaining = max(0, (int) $bundle->total_bytes - $used);
                foreach ($bundle->members as $member) {
                    if ($member->remote_key === null || $member->state !== 'ok') {
                        continue;
                    }
                    $desiredLimit = min((int) $bundle->total_bytes, (int) $member->used_bytes + $remaining);
                    $hot = $remaining <= max(2147483648, (int) ($bundle->total_bytes * 0.15));
                    $tolerance = $hot ? 20 * 1048576 : max(200 * 1048576, (int) ($bundle->total_bytes * 0.05));
                    if ((int) $member->limit_bytes > 0 && abs($desiredLimit - (int) $member->limit_bytes) < $tolerance) {
                        continue;
                    }
                    try {
                        $member = $this->claimMemberOperation($bundle, $member, 'set_limit', 'limiting');
                        $this->panels->accountDriver((int) $member->panel_id)->setLimit((string) $member->remote_key, $desiredLimit);
                        $member->forceFill(['state' => 'ok', 'limit_bytes' => $desiredLimit, 'last_error' => null, 'pending_operation' => null, 'operation_started_at' => null])->save();
                    } catch (PanelDriverException $exception) {
                        if ($exception->ambiguous) {
                            $this->markReview($bundle, $member, 'set_limit', $exception->getMessage());

                            return false;
                        }
                        // Definite rejection: clear the claim so a later GET
                        // reconciliation can safely try the desired limit.
                        $member->forceFill([
                            'state' => 'ok', 'pending_operation' => null,
                            'operation_started_at' => null,
                            'last_error' => mb_substr($exception->getMessage(), 0, 240),
                        ])->save();
                    } catch (\Throwable $exception) {
                        $this->markReview($bundle, $member, 'set_limit', $exception->getMessage());

                        return false;
                    }
                }
            }

            if (in_array($status, ['active', 'limited', 'disabled'], true)) {
                $wantOff = $status !== 'active';
                foreach ($bundle->members as $member) {
                    if ($member->remote_key === null || $member->state === 'gone' || (bool) $member->is_off === $wantOff) {
                        continue;
                    }
                    try {
                        $member = $this->claimMemberOperation($bundle, $member, 'set_enabled', 'updating');
                        $this->panels->accountDriver((int) $member->panel_id)->setEnabled((string) $member->remote_key, ! $wantOff);
                        $member->forceFill(['state' => 'ok', 'is_off' => $wantOff, 'last_error' => null, 'pending_operation' => null, 'operation_started_at' => null])->save();
                    } catch (PanelDriverException $exception) {
                        if ($exception->ambiguous) {
                            $this->markReview($bundle, $member, 'set_enabled', $exception->getMessage());

                            return false;
                        }
                        $member->forceFill([
                            'state' => 'ok', 'pending_operation' => null,
                            'operation_started_at' => null,
                            'last_error' => mb_substr($exception->getMessage(), 0, 240),
                        ])->save();
                    } catch (\Throwable $exception) {
                        $this->markReview($bundle, $member, 'set_enabled', $exception->getMessage());

                        return false;
                    }
                }
            }

            $bundle->forceFill([
                'used_bytes' => $used,
                'status' => $status,
                'last_sync' => now()->timestamp,
                'cache_at' => $status !== $bundle->status ? 0 : $bundle->cache_at,
            ])->save();

            return true;
        } finally {
            $lock->release();
        }
    }

    private function newUsername(): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $username = 'u'.Str::lower(Str::random(8));
            if (! Client::query()->where('username', $username)->exists() && ! Bundle::query()->where('username', $username)->exists()) {
                return $username;
            }
        }

        throw new PanelDriverException('تولید نام کاربری یکتا برای Bundle ممکن نشد.', 409);
    }

    /** Remove only a bundle whose first create was definitely rejected. */
    private function discardUnprovisionedBundle(Bundle $bundle): bool
    {
        return DB::transaction(function () use ($bundle): bool {
            $locked = Bundle::query()->lockForUpdate()->find($bundle->id);
            if ($locked === null) {
                return true;
            }
            if ($locked->members()->whereNotNull('remote_key')->exists()) {
                return false;
            }

            $locked->members()->delete();
            $locked->delete();

            return true;
        });
    }

    private function markReview(Bundle $bundle, ?BundleMember $member, string $operation, string $reason): void
    {
        DB::transaction(function () use ($bundle, $member, $operation, $reason): void {
            $locked = Bundle::query()->lockForUpdate()->find($bundle->id);
            if ($locked === null) {
                return;
            }
            $locked->forceFill(['status' => 'manual_review'])->save();
            if ($member !== null) {
                $row = BundleMember::query()->lockForUpdate()->find($member->id);
                $row?->forceFill([
                    'state' => 'manual_review',
                    'pending_operation' => $operation,
                    'operation_error' => mb_substr($reason, 0, 2000),
                    'last_error' => mb_substr($reason, 0, 240),
                ])->save();
            }
        });
    }
}
