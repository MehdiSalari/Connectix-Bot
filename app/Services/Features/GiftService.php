<?php

declare(strict_types=1);

namespace App\Services\Features;

use App\Enums\WalletTransactionType;
use App\Exceptions\ConnectixApiException;
use App\Models\Client;
use App\Models\GiftAttempt;
use App\Models\GiftCode;
use App\Models\PanelSetting;
use App\Models\Reseller;
use App\Models\User;
use App\Services\Bot\EmojiService;
use App\Services\Connectix\ConnectixService;
use App\Services\Panel\PanelSettingsService;
use App\Services\Panels\Drivers\PanelDriverException;
use App\Services\Plan\PlanService;
use App\Services\Resellers\ResellerService;
use App\Services\Shop\FlashSaleAdminService;
use App\Services\Telegram\SubscriptionQrDeliveryService;
use App\Services\Telegram\TelegramService;
use App\Services\User\UserStateService;
use App\Services\Wallet\WalletService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Gift-card purchase, one-time redemption and campaign management. */
class GiftService
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const MAX_WRONG_PER_HOUR = 6;

    private const PER_PAGE = 8;

    public function __construct(
        private readonly PlanService $plans,
        private readonly ConnectixService $connectix,
        private readonly WalletService $wallets,
        private readonly ResellerService $resellers,
        private readonly TelegramService $telegram,
        private readonly SubscriptionQrDeliveryService $qrDelivery,
        private readonly PostConfigService $postConfig,
        private readonly PanelSettingsService $panelSettings,
        private readonly UserStateService $userState,
    ) {}

    /** @return array{enabled: bool, expire_days: int, intro_text: string, share_text: string, allow_message: bool, excluded: array<int, string>} */
    public function settings(): array
    {
        $raw = PanelSetting::query()->where('setting_key', 'gift_settings')->value('setting_value');
        $stored = is_string($raw) ? json_decode($raw, true) : null;
        $stored = is_array($stored) ? $stored : [];

        return [
            'enabled' => array_key_exists('enabled', $stored) ? (bool) $stored['enabled'] : true,
            'expire_days' => max(0, min(3650, (int) ($stored['expire_days'] ?? 365))),
            'intro_text' => mb_substr((string) ($stored['intro_text'] ?? ''), 0, 600),
            'share_text' => mb_substr((string) ($stored['share_text'] ?? ''), 0, 1200),
            'allow_message' => (bool) ($stored['allow_message'] ?? true),
            'excluded' => array_values(array_unique(array_map('strval', is_array($stored['excluded'] ?? null) ? $stored['excluded'] : []))),
        ];
    }

    public function enabled(): bool
    {
        return $this->settings()['enabled'];
    }

    public function saveSettings(array $input): void
    {
        $old = $this->settings();
        $excluded = empty($input['excluded_present']) ? $old['excluded'] : [];
        foreach ((array) ($input['excluded'] ?? []) as $planId) {
            $planId = trim((string) $planId);
            if ($planId !== '' && strlen($planId) <= 64) {
                $excluded[] = $planId;
            }
        }

        $settings = [
            'enabled' => ! empty($input['enabled']),
            'expire_days' => max(0, min(3650, (int) ($input['expire_days'] ?? 365))),
            'intro_text' => mb_substr(trim((string) ($input['intro_text'] ?? '')), 0, 600),
            'share_text' => mb_substr(trim((string) ($input['share_text'] ?? '')), 0, 1200),
            'allow_message' => ! empty($input['allow_message']),
            'excluded' => array_values(array_unique($excluded)),
        ];

        PanelSetting::query()->updateOrCreate(
            ['setting_key' => 'gift_settings'],
            ['setting_value' => json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function publicPlans(): array
    {
        $excluded = array_fill_keys($this->settings()['excluded'], true);

        return array_values(array_filter(
            $this->sellerPlans(),
            static fn (array $plan): bool => ($plan['type'] ?? '') === 'Premium'
                && ($plan['is_displayed_in_robot'] ?? false) == true
                && empty($plan['is_manual'])
                && empty($plan['is_cx_custom'])
                && ! isset($excluded[(string) ($plan['id'] ?? '')]),
        ));
    }

    /** @return array<int, array<string, mixed>> */
    public function adminPlans(): array
    {
        return array_values(array_filter(
            $this->sellerPlans(),
            static fn (array $plan): bool => ($plan['type'] ?? 'Premium') !== 'Free'
                && empty($plan['is_manual'])
                && empty($plan['is_cx_custom']),
        ));
    }

    /** @return array<int, array<string, mixed>> Seller API plans only; v8 GiftService never offered local-panel plans. */
    private function sellerPlans(): array
    {
        $payload = $this->plans->payload() ?? [];
        $plans = [];
        foreach ((array) ($payload['seller_plan_group'] ?? []) as $group) {
            foreach ((array) ($group['seller_plans'] ?? []) as $plan) {
                if (is_array($plan) && filled($plan['id'] ?? null)) {
                    $plans[] = $plan;
                }
            }
        }

        return $plans;
    }

    public function planTitle(array $plan): string
    {
        $title = (string) ($plan['title'] ?? $plan['name'] ?? '');
        $parsed = $this->plans->parsePlanTitle($title);
        $text = trim((string) ($parsed['text'] ?? ''));

        return $text !== '' && $text !== 'پلن نامشخص' ? $text : $title;
    }

    public function find(string $code): ?GiftCode
    {
        return GiftCode::query()->where('code', $code)->first();
    }

    public function findById(int $id): ?GiftCode
    {
        return $id > 0 ? GiftCode::query()->find($id) : null;
    }

    public function normalizeCode(string $raw): ?string
    {
        $raw = strtr($raw, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        $plain = preg_replace('/[^A-Z0-9]/', '', strtoupper($raw));
        if (! is_string($plain) || strlen($plain) !== 12 || ! str_starts_with($plain, 'AIRO')) {
            return null;
        }

        return 'AIRO-'.substr($plain, 4, 4).'-'.substr($plain, 8, 4);
    }

    public function statusLabel(GiftCode $gift): string
    {
        if ($gift->status === GiftCode::ACTIVE && $gift->isExpired()) {
            return 'منقضی';
        }

        return match ($gift->status) {
            GiftCode::ACTIVE => 'فعال',
            GiftCode::PROCESSING => 'در حال فعال‌سازی',
            GiftCode::MANUAL_REVIEW => 'بررسی دستی',
            GiftCode::REDEEMED => 'استفاده شده',
            GiftCode::CANCELLED => $gift->refunded_at !== null ? 'لغو و بازپرداخت‌شده' : 'لغو شده',
            default => $gift->status,
        };
    }

    /** @return array{text: string, reply_markup: string} */
    public function callback(User $user, string $query, string $requestKey): array
    {
        if (! $this->enabled() && $query !== 'cancelinput') {
            return $this->screen('🚫 بخش هدیه در حال حاضر توسط مدیریت غیرفعال شده است.', [$this->homeRow()]);
        }

        $parts = explode(':', $query, 3);
        $action = $parts[0] ?? '';
        $chatId = (string) $user->chat_id;

        return match ($action) {
            '' => $this->homeScreen(),
            'buy' => $this->groupsScreen(),
            'grp' => $this->plansScreen((string) ($parts[1] ?? ''), (int) ($parts[2] ?? 0), $chatId),
            'pick' => $this->confirmScreen($chatId, (string) ($parts[1] ?? '')),
            'pay' => $this->purchaseScreen($chatId, (string) ($parts[1] ?? ''), (int) ($parts[2] ?? 0), $requestKey),
            'mine' => $this->mineScreen($chatId),
            'cancel' => $this->cancelByBuyer($chatId, (int) ($parts[1] ?? 0)),
            'redeem' => $this->askCode($user),
            'claim' => $this->claim($user, (string) ($parts[1] ?? '')),
            'msg' => $this->askMessage($user, (int) ($parts[1] ?? 0)),
            'cancelinput' => $this->cancelInput($user),
            default => $this->homeScreen(),
        };
    }

    /** @return array{text: string, reply_markup: string} */
    private function homeScreen(): array
    {
        $settings = $this->settings();
        $intro = trim($settings['intro_text']) !== ''
            ? EmojiService::renderText($settings['intro_text'])
            : 'یک سرویس بخرید و به‌عنوان هدیه برای دوستتان بفرستید؛ یا اگر کد هدیه دارید، همین‌جا فعالش کنید.';
        $text = "🎁 <b>هدیه دادن سرویس</b>\n\n{$intro}";
        if ($settings['expire_days'] > 0) {
            $text .= "\n\n⏳ کد هدیه تا <b>{$settings['expire_days']} روز</b> بعد از خرید معتبر است.";
        }

        return $this->screen($text, [
            [
                ['text' => '🎁 | خرید هدیه برای دوست', 'callback_data' => 'gift_buy'],
                ['text' => '🔑 | دریافت هدیه', 'callback_data' => 'gift_redeem'],
            ],
            [['text' => '📦 | هدیه‌های من', 'callback_data' => 'gift_mine']],
            $this->homeRow(),
        ]);
    }

    /** @return array{text: string, reply_markup: string} */
    private function groupsScreen(): array
    {
        $groups = $this->plans->availableGroups();
        $rows = [];
        $line = [];
        foreach ($groups as $group) {
            $name = (string) ($group['name'] ?? '');
            if ($name === '' || $this->plansInGroup($name) === []) {
                continue;
            }
            $line[] = ['text' => $this->plans->parseType($name), 'callback_data' => 'gift_grp:'.$name.':0'];
            if (count($line) === 2) {
                $rows[] = $line;
                $line = [];
            }
        }
        if ($line !== []) {
            $rows[] = $line;
        }
        if ($rows === []) {
            return $this->screen('⚠️ فعلاً پلنی برای هدیه دادن موجود نیست.', [['text' => '↪️ | بازگشت', 'callback_data' => 'gift']]);
        }
        $rows[] = [['text' => '↪️ | بازگشت', 'callback_data' => 'gift']];

        return $this->screen("🎁 <b>خرید هدیه</b>\n\nنوع سرویس هدیه را انتخاب کنید 👇", $rows);
    }

    /** @return array<int, array<string, mixed>> */
    private function plansInGroup(string $group): array
    {
        return array_values(array_filter(
            $this->sellerPlans(),
            fn (array $plan): bool => $this->plans->planMatchesGroup($plan, $group)
                && ! in_array((string) ($plan['id'] ?? ''), $this->settings()['excluded'], true),
        ));
    }

    /** @return array{text: string, reply_markup: string} */
    private function plansScreen(string $group, int $page, string $chatId): array
    {
        $plans = $this->plansInGroup($group);
        if ($plans === []) {
            return $this->screen('⚠️ پلنی در این گروه یافت نشد.', [['text' => '↪️ | بازگشت', 'callback_data' => 'gift_buy']]);
        }
        $pages = (int) ceil(count($plans) / self::PER_PAGE);
        $page = max(0, min($pages - 1, $page));
        $rows = [];
        foreach (array_slice($plans, $page * self::PER_PAGE, self::PER_PAGE) as $plan) {
            $price = $this->priceFor($plan, $chatId);
            $rows[] = [[
                'text' => $this->planTitle($plan).' — '.number_format($price).' تومان',
                'callback_data' => 'gift_pick:'.$plan['id'],
            ]];
        }
        if ($pages > 1) {
            $nav = [];
            if ($page > 0) {
                $nav[] = ['text' => '◀️ قبلی', 'callback_data' => 'gift_grp:'.$group.':'.($page - 1)];
            }
            $nav[] = ['text' => ($page + 1).' / '.$pages, 'callback_data' => 'not'];
            if ($page < $pages - 1) {
                $nav[] = ['text' => 'بعدی ▶️', 'callback_data' => 'gift_grp:'.$group.':'.($page + 1)];
            }
            $rows[] = $nav;
        }
        $rows[] = [['text' => '↪️ | بازگشت', 'callback_data' => 'gift_buy']];

        return $this->screen('🎁 <b>'.e($this->plans->parseType($group))."</b>\n\nپلن هدیه را انتخاب کنید 👇", $rows);
    }

    /** @return array{text: string, reply_markup: string} */
    private function confirmScreen(string $chatId, string $planId): array
    {
        $plan = $this->publicPlan($planId);
        if ($plan === null) {
            return $this->screen('⚠️ این پلن برای هدیه در دسترس نیست.', [['text' => '↪️ | بازگشت', 'callback_data' => 'gift_buy']]);
        }
        $price = $this->priceFor($plan, $chatId);
        if ($price <= 0) {
            return $this->screen('⚠️ قیمت این پلن مشخص نیست.', [['text' => '↪️ | بازگشت', 'callback_data' => 'gift_buy']]);
        }
        $balance = $this->wallets->balance($chatId);
        $text = "🎁 <b>تأیید خرید هدیه</b>\n\n📦 پلن: <b>".e($this->planTitle($plan))."</b>\n💵 مبلغ: <b>".number_format($price)." تومان</b>\n💰 موجودی کیف پول شما: <b>".number_format($balance)." تومان</b>\n\nبا تأیید، مبلغ از کیف پول کم می‌شود و یک کد هدیه می‌گیرید که می‌توانید برای دوستتان بفرستید.";
        $rows = $balance >= $price
            ? [[['text' => '✅ | پرداخت از کیف پول', 'callback_data' => 'gift_pay:'.$planId.':'.$price]]]
            : [[['text' => '💰 | افزایش موجودی', 'callback_data' => 'wallet']]];
        $rows[] = [['text' => '↪️ | بازگشت', 'callback_data' => 'gift_buy']];
        if ($balance < $price) {
            $text .= "\n\n⚠️ موجودی کافی نیست. ابتدا کیف پول را شارژ کنید و دوباره برگردید.";
        }

        return $this->screen($text, $rows);
    }

    private function publicPlan(string $planId): ?array
    {
        foreach ($this->publicPlans() as $plan) {
            if ((string) ($plan['id'] ?? '') === $planId) {
                return $plan;
            }
        }

        return null;
    }

    private function priceFor(array $plan, string $chatId): int
    {
        $base = max(0, (int) str_replace(',', '', (string) ($plan['sell_price'] ?? 0)));
        $resellerPrice = $base;
        $reseller = Reseller::query()->where('chat_id', $chatId)->first();
        if ($reseller !== null && $reseller->isActive()) {
            $discount = $this->resellers->discountFor($reseller);
            $value = max(0, (float) ($discount['value'] ?? 0));
            $resellerPrice = ($discount['type'] ?? 'percent') === 'fixed'
                ? max(0, $base - (int) round($value))
                : max(0, (int) round($base * (1 - min(100, $value) / 100)));
        }
        $sale = FlashSaleAdminService::activeMap([(string) $plan['id']])[(string) $plan['id']] ?? null;
        [$salePrice] = FlashSaleAdminService::priceWithSale($base, $sale);

        return min($base, $resellerPrice, $salePrice);
    }

    /** @return array{text: string, reply_markup: string} */
    private function purchaseScreen(string $chatId, string $planId, int $shownPrice, string $requestKey): array
    {
        $plan = $this->publicPlan($planId);
        if ($plan === null) {
            return $this->screen('⚠️ این پلن برای هدیه در دسترس نیست.', [['text' => '↪️ | بازگشت', 'callback_data' => 'gift_buy']]);
        }
        $price = $this->priceFor($plan, $chatId);
        if ($price <= 0 || $price !== $shownPrice) {
            return $this->screen('⚠️ قیمت این پلن تغییر کرده است. لطفاً دوباره از ابتدا انتخاب کنید.', [['text' => '↪️ | بازگشت', 'callback_data' => 'gift_buy']]);
        }

        try {
            $gift = DB::transaction(function () use ($chatId, $plan, $price, $requestKey): GiftCode {
                $existing = GiftCode::query()->where('purchase_key', $requestKey)->lockForUpdate()->first();
                if ($existing !== null) {
                    return $existing;
                }

                $wallet = $this->wallets->decreaseIfAffordable($chatId, $price, WalletTransactionType::Gift);
                if ($wallet === null) {
                    throw new \DomainException('موجودی کیف پول کافی نیست یا درخواست قبلی در حال پردازش است.');
                }

                return $this->createCode($plan, $price, 'user', $chatId, null, $this->settings()['expire_days'], $requestKey);
            });
        } catch (\DomainException $exception) {
            return $this->screen('❌ '.$exception->getMessage(), [[['text' => '💰 | کیف پول', 'callback_data' => 'wallet']], $this->homeRow()]);
        } catch (QueryException $exception) {
            // A duplicate Telegram update can race before either request sees
            // the purchase key. The unique index guarantees only one debit.
            $gift = GiftCode::query()->where('purchase_key', $requestKey)->first();
            if ($gift === null) {
                Log::error('Gift purchase transaction failed.', ['chat_id' => $chatId, 'exception' => class_basename($exception)]);

                return $this->screen('❌ ساخت کد هدیه انجام نشد؛ مبلغی از کیف پول کم نشد. دوباره تلاش کنید.', [$this->homeRow()]);
            }
        }

        return $this->codeScreen($gift);
    }

    private function createCode(array $plan, int $price, string $source, ?string $buyer, ?string $note, int $expireDays, ?string $purchaseKey = null): GiftCode
    {
        $expires = $expireDays > 0 ? now('Asia/Tehran')->addDays(min(3650, $expireDays)) : null;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = $this->generateCode();
            if (GiftCode::query()->where('code', $code)->exists()) {
                continue;
            }

            return GiftCode::query()->create([
                'code' => $code,
                'purchase_key' => $purchaseKey,
                'plan_id' => (string) $plan['id'],
                'plan_title' => mb_substr($this->planTitle($plan), 0, 250),
                'price' => $price,
                'source' => $source,
                'buyer_chat_id' => $buyer,
                'note' => $note !== null ? mb_substr($note, 0, 250) : null,
                'status' => GiftCode::ACTIVE,
                'expires_at' => $expires,
            ]);
        }

        throw new \RuntimeException('A unique gift code could not be generated.');
    }

    private function generateCode(): string
    {
        $part = '';
        for ($index = 0; $index < 8; $index++) {
            $part .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return 'AIRO-'.substr($part, 0, 4).'-'.substr($part, 4, 4);
    }

    /** @return array{text: string, reply_markup: string} */
    private function codeScreen(GiftCode $gift): array
    {
        $rows = [];
        if ($this->settings()['allow_message'] && $gift->source === 'user' && $gift->status === GiftCode::ACTIVE) {
            $hasMessage = trim((string) $gift->message) !== '';
            $rows[] = [[
                'text' => $hasMessage ? '💌 | ویرایش پیام شخصی' : '💌 | افزودن پیام شخصی',
                'callback_data' => 'gift_msg:'.$gift->id,
            ]];
        }
        $rows[] = [['text' => '📦 | هدیه‌های من', 'callback_data' => 'gift_mine']];
        $rows[] = $this->homeRow();

        return $this->screen($this->codeMessage($gift), $rows);
    }

    private function codeMessage(GiftCode $gift): string
    {
        $expires = $gift->expires_at?->timezone('Asia/Tehran')->format('Y/m/d H:i') ?? '';
        $message = trim((string) $gift->message);
        $link = '';
        try {
            $botUsername = (string) (Cache::remember('telegram.bot_username', now()->addDay(), function (): string {
                return (string) (($this->telegram->getMe()['username'] ?? ''));
            }));
            if ($botUsername !== '') {
                $link = 'https://t.me/'.$botUsername.'?start=gift-'.$gift->code;
            }
        } catch (\Throwable) {
            // The code itself is sufficient when Telegram getMe is unavailable.
        }

        $template = trim($this->settings()['share_text']);
        if ($template !== '') {
            return strtr(EmojiService::renderText($template), [
                '{code}' => '<code>'.e($gift->code).'</code>',
                '{link}' => e($link),
                '{plan}' => e((string) $gift->plan_title),
                '{expires}' => e($expires),
                '{message}' => e($message),
            ]);
        }

        $text = "🎉 <b>کد هدیه شما آماده است!</b>\n\n🎁 پلن: <b>".e((string) $gift->plan_title)."</b>\n🔑 کد هدیه (برای کپی لمس کنید):\n<code>".e($gift->code).'</code>';
        if ($expires !== '') {
            $text .= "\n⏳ اعتبار تا: ".e($expires);
        }
        if ($message !== '') {
            $text .= "\n\n💌 پیام شما برای دوستتان:\n<i>".e($message).'</i>';
        }
        $text .= "\n\nدوستتان کافیست در ربات «هدیه دادن سرویس» ← «دریافت هدیه» را بزند و این کد را بفرستد";
        if ($link !== '') {
            $text .= "؛ یا مستقیم این لینک را باز کند:\n".e($link);
        }

        return $text;
    }

    /** @return array{text: string, reply_markup: string} */
    private function mineScreen(string $chatId): array
    {
        $gifts = GiftCode::query()->where('buyer_chat_id', $chatId)->where('source', 'user')->latest('id')->limit(10)->get();
        if ($gifts->isEmpty()) {
            return $this->screen("📦 <b>هدیه‌های من</b>\n\nهنوز هدیه‌ای نخریده‌اید.", [
                [['text' => '🎁 | خرید هدیه', 'callback_data' => 'gift_buy']],
                [['text' => '↪️ | بازگشت', 'callback_data' => 'gift']],
            ]);
        }
        $text = "📦 <b>هدیه‌های من</b> (۱۰ مورد آخر)\n";
        $rows = [];
        foreach ($gifts as $gift) {
            $label = $this->statusLabel($gift);
            $icon = $label === 'فعال' ? '🟢' : ($label === 'استفاده شده' ? '✅' : '⚪');
            $text .= "\n{$icon} <code>".e($gift->code).'</code> — '.e((string) $gift->plan_title)." — <b>{$label}</b>";
            if ($gift->status === GiftCode::ACTIVE && ! $gift->isExpired()) {
                if ($this->settings()['allow_message']) {
                    $rows[] = [[
                        'text' => '💌 | پیام '.$gift->code,
                        'callback_data' => 'gift_msg:'.$gift->id,
                    ]];
                }
                $rows[] = [[
                    'text' => '↩️ | لغو و بازگشت وجه '.$gift->code,
                    'callback_data' => 'gift_cancel:'.$gift->id,
                ]];
            }
        }
        $rows[] = [['text' => '↪️ | بازگشت', 'callback_data' => 'gift']];

        return $this->screen($text, $rows);
    }

    /** @return array{text: string, reply_markup: string} */
    private function cancelByBuyer(string $chatId, int $id): array
    {
        $gift = $this->findById($id);
        if ($gift === null || $gift->source !== 'user' || (string) $gift->buyer_chat_id !== $chatId) {
            return $this->screen('⛔ این کد هدیه متعلق به شما نیست.', [['text' => '↪️ | بازگشت', 'callback_data' => 'gift']]);
        }
        if ($gift->isExpired()) {
            return $this->screen('⌛ مهلت این هدیه تمام شده است و دیگر قابل لغو و بازپرداخت نیست.', [['text' => '📦 | هدیه‌های من', 'callback_data' => 'gift_mine']]);
        }
        [$ok, $message] = $this->cancelCode($id, true);

        return $this->screen(($ok ? '✅ ' : '⚠️ ').e($message), [
            [['text' => '📦 | هدیه‌های من', 'callback_data' => 'gift_mine']],
            $this->homeRow(),
        ]);
    }

    /** Cancel and optionally refund in one transaction; a concurrent claim cannot also win. @return array{0: bool, 1: string} */
    public function cancelCode(int $id, bool $refund): array
    {
        try {
            $gift = DB::transaction(function () use ($id, $refund): GiftCode {
                $locked = GiftCode::query()->lockForUpdate()->find($id);
                if ($locked === null) {
                    throw new \DomainException('کد پیدا نشد.');
                }
                if ($locked->status !== GiftCode::ACTIVE) {
                    throw new \DomainException('این کد قبلاً استفاده، لغو یا برای بررسی متوقف شده است.');
                }

                if ($refund && $locked->source === 'user' && $locked->price > 0) {
                    if (! filled($locked->buyer_chat_id)) {
                        throw new \DomainException('شناسه خریدار برای بازپرداخت ثبت نشده است.');
                    }
                    if ($this->wallets->find((string) $locked->buyer_chat_id) === null) {
                        $this->wallets->create((string) $locked->buyer_chat_id, 0);
                    }
                    $credited = $this->wallets->increase((string) $locked->buyer_chat_id, (int) $locked->price, WalletTransactionType::GiftRefund);
                    if ($credited === null) {
                        throw new \RuntimeException('بازگشت وجه به کیف پول انجام نشد.');
                    }
                }

                $locked->forceFill([
                    'status' => GiftCode::CANCELLED,
                    'refunded_at' => $refund && $locked->source === 'user' && $locked->price > 0 ? now() : null,
                ])->save();

                return $locked;
            });
        } catch (\DomainException $exception) {
            return [false, $exception->getMessage()];
        } catch (\Throwable $exception) {
            Log::error('Gift code cancellation failed.', ['gift_id' => $id, 'exception' => class_basename($exception)]);

            return [false, 'بازگشت وجه انجام نشد و کد همچنان فعال است؛ لطفاً دوباره تلاش کنید.'];
        }

        if ($refund && $gift->source === 'user' && filled($gift->buyer_chat_id) && $gift->price > 0) {
            $this->notify((string) $gift->buyer_chat_id, '↩️ کد هدیه <code>'.e($gift->code).'</code> لغو شد و '.number_format($gift->price).' تومان به کیف پول شما برگشت.', true);
        }

        return [true, $refund && $gift->source === 'user' && $gift->price > 0
            ? 'کد لغو شد و '.number_format($gift->price).' تومان به کیف پول برگشت داده شد.'
            : 'کد لغو شد.'];
    }

    /** Resolve an ambiguous remote create only after an operator has checked the panel. This never calls the panel API. @return array{0: bool, 1: string} */
    public function resolveManualReview(int $id, string $resolution, ?string $clientId = null): array
    {
        $redeemerChatId = null;
        $buyerChatId = null;
        try {
            $gift = DB::transaction(function () use ($id, $resolution, $clientId, &$redeemerChatId, &$buyerChatId): GiftCode {
                $locked = GiftCode::query()->lockForUpdate()->find($id);
                if ($locked === null || $locked->status !== GiftCode::MANUAL_REVIEW) {
                    throw new \DomainException('این کد در وضعیت بررسی دستی نیست یا قبلاً تعیین تکلیف شده است.');
                }
                $redeemerChatId = filled($locked->redeemed_by) ? (string) $locked->redeemed_by : null;
                $buyerChatId = filled($locked->buyer_chat_id) ? (string) $locked->buyer_chat_id : null;

                if ($resolution === 'complete') {
                    $resolvedClientId = trim((string) ($clientId ?: $locked->client_id));
                    if ($resolvedClientId === '') {
                        throw new \DomainException('برای تأیید ایجاد اکانت، شناسه اکانت مقصد الزامی است.');
                    }
                    $locked->forceFill([
                        'status' => GiftCode::REDEEMED,
                        'redeemed_at' => now(),
                        'client_id' => mb_substr($resolvedClientId, 0, 100),
                        'redeem_token' => null,
                        'provisioning_stage' => 'manual_delivery',
                        'provisioning_error' => 'Operator confirmed remote account exists; credentials require manual delivery.',
                        'processing_started_at' => null,
                    ])->save();

                    return $locked;
                }

                if ($resolution === 'release') {
                    $locked->forceFill([
                        'status' => GiftCode::ACTIVE,
                        'redeemed_by' => null,
                        'redeemed_at' => null,
                        'client_id' => null,
                        'redeem_token' => null,
                        'provisioning_stage' => 'none',
                        'provisioning_error' => null,
                        'processing_started_at' => null,
                    ])->save();

                    return $locked;
                }

                if ($resolution === 'refund') {
                    if ($locked->source !== 'user' || ! filled($locked->buyer_chat_id) || $locked->price <= 0 || $locked->refunded_at !== null) {
                        throw new \DomainException('این کد خرید کاربرِ قابل بازپرداخت نیست.');
                    }
                    if ($this->wallets->find((string) $locked->buyer_chat_id) === null) {
                        $this->wallets->create((string) $locked->buyer_chat_id, 0);
                    }
                    $credited = $this->wallets->increase((string) $locked->buyer_chat_id, (int) $locked->price, WalletTransactionType::GiftRefund);
                    if ($credited === null) {
                        throw new \RuntimeException('Wallet refund was not recorded.');
                    }
                    $locked->forceFill([
                        'status' => GiftCode::CANCELLED,
                        'refunded_at' => now(),
                        'redeem_token' => null,
                        'provisioning_stage' => 'manual_refund',
                        'provisioning_error' => 'Operator confirmed remote account does not exist; wallet refund completed.',
                        'processing_started_at' => null,
                    ])->save();

                    return $locked;
                }

                throw new \DomainException('نوع تعیین تکلیف نامعتبر است.');
            });
        } catch (\DomainException $exception) {
            return [false, $exception->getMessage()];
        } catch (\Throwable $exception) {
            Log::error('Gift manual-review resolution failed.', ['gift_id' => $id, 'exception' => class_basename($exception)]);

            return [false, 'تعیین تکلیف انجام نشد؛ وضعیت کد و کیف پول را دوباره بررسی کنید.'];
        }

        if ($resolution === 'complete' && $redeemerChatId !== null) {
            $this->notify($redeemerChatId, '✅ وضعیت هدیه بررسی شد و وجود اکانت تأیید شد. اطلاعات ورود توسط پشتیبانی برایتان ارسال می‌شود.', true);
        } elseif ($resolution === 'release' && $redeemerChatId !== null) {
            $this->notify($redeemerChatId, '✅ پس از بررسی پشتیبانی، کد هدیه <code>'.e($gift->code).'</code> آزاد شد و می‌توانید دوباره آن را دریافت کنید.', true);
        } elseif ($resolution === 'refund' && $buyerChatId !== null) {
            $this->notify($buyerChatId, '↩️ پس از بررسی پشتیبانی، کد هدیه <code>'.e($gift->code).'</code> لغو و مبلغ '.number_format($gift->price).' تومان به کیف پول شما بازگردانده شد.', true);
        }

        return [true, match ($resolution) {
            'complete' => 'وجود اکانت تأیید شد؛ تحویل اطلاعات باید به‌صورت دستی انجام شود.',
            'release' => 'کد آزاد شد و امکان تلاش مجدد برای گیرنده فراهم شد.',
            'refund' => 'کد لغو و مبلغ به کیف پول خریدار بازگردانده شد.',
            default => 'وضعیت به‌روزرسانی شد.',
        }];
    }

    /** @return array{text: string, reply_markup: string} */
    private function askMessage(User $user, int $id): array
    {
        $gift = $this->findById($id);
        if (! $this->settings()['allow_message'] || $gift === null || $gift->source !== 'user' || (string) $gift->buyer_chat_id !== (string) $user->chat_id) {
            return $this->screen('⛔ این کد هدیه متعلق به شما نیست.', [['text' => '↪️ | بازگشت', 'callback_data' => 'gift']]);
        }
        if ($gift->status !== GiftCode::ACTIVE || $gift->isExpired()) {
            return $this->screen('⚠️ فقط تا قبل از استفاده می‌توان پیام را تغییر داد.', [['text' => '📦 | هدیه‌های من', 'callback_data' => 'gift_mine']]);
        }
        $this->userState->set($user, ['action' => 'gift_msg', 'id' => (int) $gift->id]);
        $text = "💌 <b>پیام شخصی برای دوستتان</b>\n\nپیامی که هنگام دریافت هدیه به دوستتان نشان داده می‌شود را بنویسید (حداکثر ۲۰۰ کاراکتر، فقط متن).";
        if (filled($gift->message)) {
            $text .= "\n\nپیام فعلی: <i>".e($gift->message)."</i>\nبرای پاک‌کردن پیام، کلمهٔ «حذف» را بفرستید.";
        }

        return $this->screen($text, [[['text' => '❌ | انصراف', 'callback_data' => 'gift_cancelinput']]]);
    }

    /** @return array{text: string, reply_markup: string} */
    public function handleMessageInput(User $user, ?string $text): array
    {
        $state = $this->userState->get($user) ?? [];
        $gift = $this->findById((int) ($state['id'] ?? 0));
        if ($gift === null || (string) $gift->buyer_chat_id !== (string) $user->chat_id
            || $gift->source !== 'user' || $gift->status !== GiftCode::ACTIVE || $gift->isExpired()
            || ! $this->settings()['allow_message']) {
            $this->userState->clear($user);

            return $this->screen('این کد دیگر قابل ویرایش نیست.', [$this->homeRow()]);
        }
        $value = trim((string) $text);
        if ($value === '') {
            return $this->screen('لطفاً پیام را به‌صورت متن بفرستید.', [[['text' => '❌ | انصراف', 'callback_data' => 'gift_cancelinput']]]);
        }
        if (mb_strlen($value) > 200) {
            return $this->screen('پیام بلند است ('.mb_strlen($value).' کاراکتر). حداکثر ۲۰۰ کاراکتر.', [[['text' => '❌ | انصراف', 'callback_data' => 'gift_cancelinput']]]);
        }
        $newMessage = $value === 'حذف' ? null : $value;
        GiftCode::query()->whereKey($gift->id)->where('status', GiftCode::ACTIVE)->update(['message' => $newMessage]);
        $this->userState->clear($user);
        $gift->refresh();

        return $this->codeScreen($gift);
    }

    /** @return array{text: string, reply_markup: string} */
    private function askCode(User $user): array
    {
        $this->userState->set($user, ['action' => 'gift_code']);

        return $this->screen("🔑 <b>دریافت هدیه</b>\n\nکد هدیه را ارسال کنید (مثل <code>AIRO-AB12-CD34</code>) 👇", [[['text' => '❌ | انصراف', 'callback_data' => 'gift_cancelinput']]]);
    }

    private function cancelInput(User $user): array
    {
        $state = $this->userState->get($user) ?? [];
        if (in_array(($state['action'] ?? ''), ['gift_code', 'gift_msg'], true)) {
            $this->userState->clear($user);
        }

        return $this->homeScreen();
    }

    /** @return array{0: GiftCode|null, 1: string|null} */
    private function lookupForRedeem(string $chatId, string $rawCode): array
    {
        if ($this->tooManyWrong($chatId)) {
            return [null, '⛔ تعداد تلاش‌های ناموفق زیاد بود. یک ساعت دیگر دوباره امتحان کنید.'];
        }
        $code = $this->normalizeCode($rawCode);
        $gift = $code !== null ? $this->find($code) : null;
        if ($gift === null) {
            if (! $this->recordWrong($chatId)) {
                return [null, '⛔ تعداد تلاش‌های ناموفق زیاد بود. یک ساعت دیگر دوباره امتحان کنید.'];
            }

            return [null, '❌ این کد هدیه معتبر نیست. دوباره بررسی کنید.'];
        }
        if ($gift->status === GiftCode::REDEEMED) {
            return [null, (string) $gift->redeemed_by === $chatId
                ? '✅ این هدیه قبلاً برای شما فعال شده است؛ اطلاعات اکانت را در «اکانت‌های من» ببینید.'
                : '⚠️ این کد قبلاً استفاده شده است.'];
        }
        if ($gift->status === GiftCode::CANCELLED) {
            return [null, '⚠️ این کد لغو شده است.'];
        }
        if ($gift->status === GiftCode::MANUAL_REVIEW) {
            return [null, '⚠️ وضعیت این کد نیازمند بررسی پشتیبانی است؛ لطفاً با پشتیبانی تماس بگیرید.'];
        }
        if ($gift->status === GiftCode::PROCESSING) {
            return [null, '⏳ فعال‌سازی این هدیه در حال انجام است؛ لطفاً چند دقیقه صبر کنید و دوباره تلاش نکنید.'];
        }
        if ($gift->isExpired()) {
            return [null, '⌛ مهلت استفاده از این کد تمام شده است.'];
        }

        return [$gift, null];
    }

    private function tooManyWrong(string $chatId): bool
    {
        return GiftAttempt::query()->where('chat_id', $chatId)->where('attempted_at', '>=', now()->subHour())->count() >= self::MAX_WRONG_PER_HOUR;
    }

    private function recordWrong(string $chatId): bool
    {
        return DB::transaction(function () use ($chatId): bool {
            User::query()->where('chat_id', $chatId)->lockForUpdate()->first();
            $since = now()->subHour();
            if (GiftAttempt::query()->where('chat_id', $chatId)->where('attempted_at', '>=', $since)->count() >= self::MAX_WRONG_PER_HOUR) {
                return false;
            }
            GiftAttempt::query()->create(['chat_id' => $chatId, 'attempted_at' => now()]);
            GiftAttempt::query()->where('attempted_at', '<', now()->subDay())->delete();

            return true;
        });
    }

    /** @return array{text: string, reply_markup: string} */
    public function handleCodeInput(User $user, ?string $text): array
    {
        if (! $this->enabled()) {
            $this->userState->clear($user);

            return $this->screen('🚫 بخش هدیه در حال حاضر غیرفعال است.', [$this->homeRow()]);
        }
        if ($text === null || trim($text) === '') {
            return $this->screen('لطفاً کد هدیه را به‌صورت متن ارسال کنید.', [[['text' => '❌ | انصراف', 'callback_data' => 'gift_cancelinput']]]);
        }
        [$gift, $error] = $this->lookupForRedeem((string) $user->chat_id, $text);
        if ($error !== null) {
            return $this->screen($error, [[['text' => '❌ | انصراف', 'callback_data' => 'gift_cancelinput']]]);
        }
        $this->userState->clear($user);

        return $this->claimPreview($gift);
    }

    /** @return array{text: string, reply_markup: string} */
    public function handleDeepLink(User $user, string $rawCode): array
    {
        if (! $this->enabled()) {
            return $this->screen('🚫 بخش هدیه در حال حاضر غیرفعال است.', [$this->homeRow()]);
        }
        [$gift, $error] = $this->lookupForRedeem((string) $user->chat_id, $rawCode);
        if ($error !== null) {
            return $this->screen($error, [$this->homeRow()]);
        }

        return $this->claimPreview($gift);
    }

    /** @return array{text: string, reply_markup: string} */
    private function claimPreview(GiftCode $gift): array
    {
        $text = "🎁 <b>یک هدیه برای شما آماده است!</b>\n\n📦 سرویس: <b>".e((string) $gift->plan_title).'</b>';
        if (filled($gift->message)) {
            $text .= "\n\n💌 پیام فرستنده:\n<i>".e($gift->message).'</i>';
        }
        $text .= "\n\nبا زدن دکمهٔ زیر، یک اکانت جدید با این پلن برایتان ساخته می‌شود.";

        return $this->screen($text, [
            [['text' => '🎉 | دریافت هدیه', 'callback_data' => 'gift_claim:'.$gift->code]],
            [['text' => '❌ | انصراف', 'callback_data' => 'main_menu']],
        ]);
    }

    /** @return array{text: string, reply_markup: string} */
    private function claim(User $user, string $rawCode): array
    {
        [$gift, $error] = $this->lookupForRedeem((string) $user->chat_id, $rawCode);
        if ($error !== null) {
            return $this->screen($error, [[['text' => '📦 | اکانت‌های من', 'callback_data' => 'accounts']], $this->homeRow()]);
        }
        $plan = $this->planById((string) $gift->plan_id);
        if ($plan === null) {
            return $this->screen('⚠️ پلن این هدیه در حال حاضر در دسترس نیست. کد شما سوخت نشده؛ لطفاً با پشتیبانی تماس بگیرید.', [$this->homeRow()]);
        }

        $token = (string) Str::uuid();
        $claimed = DB::transaction(function () use ($gift, $user, $token): bool {
            $locked = GiftCode::query()->lockForUpdate()->find($gift->id);
            if ($locked === null || $locked->status !== GiftCode::ACTIVE || $locked->isExpired()) {
                return false;
            }
            $locked->forceFill([
                'status' => GiftCode::PROCESSING,
                'redeemed_by' => (string) $user->chat_id,
                'redeemed_at' => null,
                'redeem_token' => $token,
                'provisioning_stage' => 'creating',
                'provisioning_error' => null,
                'processing_started_at' => now(),
            ])->save();

            return true;
        });
        if (! $claimed) {
            return $this->screen('⚠️ این کد هم‌زمان استفاده یا لغو شده است.', [$this->homeRow()]);
        }

        try {
            $created = $this->connectix->createClient(
                name: (string) $user->name,
                chatId: (string) $user->chat_id,
                telegramUsername: (string) $user->telegram_id,
                planId: (string) $plan['id'],
                originPanelId: isset($plan['_panel_id']) ? (int) $plan['_panel_id'] : (isset($plan['panel_id']) ? (int) $plan['panel_id'] : null),
                planTitle: (string) ($plan['title'] ?? ''),
            );
        } catch (\Throwable $exception) {
            if ($this->isDefiniteCreateFailure($exception)) {
                GiftCode::query()->whereKey($gift->id)->where('status', GiftCode::PROCESSING)->where('redeem_token', $token)->update([
                    'status' => GiftCode::ACTIVE,
                    'redeemed_by' => null,
                    'redeemed_at' => null,
                    'redeem_token' => null,
                    'provisioning_stage' => 'none',
                    'provisioning_error' => $this->safeFailureReason($exception),
                    'processing_started_at' => null,
                ]);

                return $this->screen('❌ ساخت اکانت انجام نشد. کد شما سوخت نشده؛ چند دقیقه بعد دوباره تلاش کنید یا با پشتیبانی تماس بگیرید.', [$this->homeRow()]);
            }

            $this->markManualReview($gift, $token, $this->safeFailureReason($exception));

            return $this->screen('⚠️ نتیجه ساخت اکانت از پنل مقصد قطعی نبود. برای جلوگیری از ساخت اکانت تکراری، کد متوقف و به بررسی پشتیبانی منتقل شد. لطفاً دوباره تلاش نکنید.', [$this->homeRow()]);
        }

        $clientId = trim((string) ($created['client_id'] ?? ''));
        if ($clientId === '') {
            $this->markManualReview($gift, $token, 'Seller API accepted the gift account creation but returned no client_id.');

            return $this->screen('⚠️ پنل پاسخ ساخت اکانت را بدون شناسه برگرداند. کد برای بررسی دستی متوقف شد؛ لطفاً دوباره تلاش نکنید.', [$this->homeRow()]);
        }

        $saved = GiftCode::query()->whereKey($gift->id)->where('status', GiftCode::PROCESSING)->where('redeem_token', $token)->update([
            'client_id' => $clientId,
            'provisioning_stage' => 'client_created',
            'processing_started_at' => now(),
        ]);
        if ($saved !== 1) {
            Log::critical('Gift account was created but its client id could not be durably attached to the gift code.', ['gift_id' => $gift->id, 'client_id' => $clientId]);
            GiftCode::query()->whereKey($gift->id)->where('status', GiftCode::MANUAL_REVIEW)->where('redeem_token', $token)->update([
                'client_id' => $clientId,
                'provisioning_error' => 'Remote client was created after the claim lease moved to manual review. '.$clientId,
            ]);
            $this->markManualReview($gift, $token, 'Remote client was created but client_id could not be durably attached. '.$clientId);

            return $this->screen('⚠️ اکانت ساخته شد اما ثبت شناسه آن کامل نشد؛ کد برای بررسی دستی متوقف شده است.', [$this->homeRow()]);
        }

        $clientData = null;
        try {
            $clientData = $this->connectix->getClientData($clientId);
        } catch (\Throwable $exception) {
            Log::warning('Gift account exists but its detail read failed.', ['gift_id' => $gift->id, 'client_id' => $clientId, 'exception' => class_basename($exception)]);
        }

        $deliveryFailed = ! is_array($clientData) || empty($clientData['username']);
        try {
            if (! $deliveryFailed) {
                Client::query()->updateOrCreate(
                    ['id' => $clientId],
                    [
                        'count_of_devices' => (int) ($clientData['count_of_devices'] ?? 0),
                        'username' => (string) ($clientData['username'] ?? ''),
                        'password' => (string) ($clientData['password'] ?? ''),
                        'chat_id' => (string) $user->chat_id,
                        'user_id' => $user->id,
                        'created_at' => now(),
                    ],
                );
            }
        } catch (\Throwable $exception) {
            $deliveryFailed = true;
            Log::error('Gift account exists but the local client row could not be stored.', ['gift_id' => $gift->id, 'client_id' => $clientId, 'exception' => class_basename($exception)]);
        }

        $finalized = DB::transaction(function () use ($gift, $token, $clientId, $deliveryFailed): bool {
            $locked = GiftCode::query()->lockForUpdate()->find($gift->id);
            if ($locked === null || $locked->status !== GiftCode::PROCESSING || $locked->redeem_token !== $token || $locked->client_id !== $clientId) {
                return false;
            }
            $locked->forceFill([
                'status' => GiftCode::REDEEMED,
                'redeemed_at' => now(),
                'redeem_token' => null,
                'provisioning_stage' => $deliveryFailed ? 'manual_delivery' : 'completed',
                'provisioning_error' => $deliveryFailed ? 'Remote account exists; account details could not be read or stored. Manual delivery required.' : null,
                'processing_started_at' => null,
            ])->save();

            return true;
        });
        if (! $finalized) {
            $this->markManualReview($gift, $token, 'Remote client exists but gift redemption could not be finalized. '.$clientId);

            return $this->screen('⚠️ اکانت ساخته شده اما نهایی‌سازی کد نیازمند بررسی دستی است.', [$this->homeRow()]);
        }

        if ($deliveryFailed) {
            $this->notifyManualDelivery($gift, $clientId, (string) $user->chat_id);
        } else {
            $this->sendAccount($user, $plan, $clientId, $clientData);
        }

        if ($gift->source === 'user' && filled($gift->buyer_chat_id) && (string) $gift->buyer_chat_id !== (string) $user->chat_id) {
            $who = trim((string) $user->name);
            $this->notify((string) $gift->buyer_chat_id, '🎁 هدیه شما (<code>'.e($gift->code).'</code>) '.($who !== '' ? 'توسط <b>'.e($who).'</b> ' : '').'دریافت شد. 💚', true);
        }

        return $this->screen("🎉 هدیه شما فعال شد!\nاطلاعات اکانت در پیام بعدی ارسال شده است.", [
            [['text' => '📦 | اکانت‌های من', 'callback_data' => 'accounts']],
            $this->homeRow(),
        ]);
    }

    private function planById(string $planId): ?array
    {
        foreach ($this->adminPlans() as $plan) {
            if ((string) ($plan['id'] ?? '') === $planId) {
                return $plan;
            }
        }

        return null;
    }

    private function isDefiniteCreateFailure(\Throwable $exception): bool
    {
        if ($exception instanceof PanelDriverException) {
            return ! $exception->ambiguous;
        }
        if (! $exception instanceof ConnectixApiException) {
            return false;
        }
        $status = $exception->statusCode();
        if ($status === null) {
            return $exception->isProvenNotSent() || $exception->getPrevious() === null;
        }

        return $status >= 400 && $status < 500 && ! in_array($status, [408, 409, 425], true);
    }

    private function safeFailureReason(\Throwable $exception): string
    {
        if ($exception instanceof ConnectixApiException) {
            return 'Connectix API create failed; HTTP status '.($exception->statusCode() ?? 'unknown').'.';
        }
        if ($exception instanceof PanelDriverException) {
            return 'Local panel driver create failed; status '.($exception->getCode() ?: 'unknown').'.';
        }

        return 'External account creation ended with an ambiguous '.class_basename($exception).' exception.';
    }

    private function markManualReview(GiftCode $gift, string $token, string $reason): void
    {
        $changed = GiftCode::query()->whereKey($gift->id)->where('status', GiftCode::PROCESSING)->where('redeem_token', $token)->update([
            'status' => GiftCode::MANUAL_REVIEW,
            'provisioning_stage' => 'manual_review',
            'provisioning_error' => mb_substr($reason, 0, 4000),
            'processing_started_at' => null,
        ]);
        if ($changed === 1) {
            $gift->refresh();
            $this->notifyReview($gift, $reason);
        }
    }

    private function notifyReview(GiftCode $gift, string $reason): void
    {
        if (filled($gift->redeemed_by)) {
            $this->notify((string) $gift->redeemed_by, '⚠️ وضعیت فعال‌سازی هدیه <code>'.e($gift->code).'</code> قطعی نیست و برای جلوگیری از ساخت اکانت تکراری متوقف شده است. لطفاً دوباره تلاش نکنید و با پشتیبانی تماس بگیرید.', true);
        }
        $message = "⚠️ فعال‌سازی کد هدیه نیازمند بررسی دستی است.\nکد: <code>".e($gift->code)."</code>\nGift ID: <code>{$gift->id}</code>\nگیرنده: <code>".e((string) $gift->redeemed_by)."</code>\nClient: <code>".e((string) $gift->client_id)."</code>\nعلت: ".e(mb_substr($reason, 0, 700));
        foreach ($this->panelSettings->adminIds() as $adminId) {
            $this->notify((string) $adminId, $message, false);
        }
    }

    private function notifyManualDelivery(GiftCode $gift, string $clientId, string $chatId): void
    {
        $message = "⚠️ اکانت هدیه ساخته شد ولی اطلاعات آن خوانده/ذخیره نشد.\nGift: <code>{$gift->id}</code>\nClient: <code>".e($clientId)."</code>\nکاربر: <code>".e($chatId).'</code>';
        foreach ($this->panelSettings->adminIds() as $adminId) {
            $this->notify((string) $adminId, $message, false);
        }
        $this->notify($chatId, '✅ اکانت شما ساخته شد. اطلاعات آن به‌زودی توسط پشتیبانی برایتان ارسال می‌شود.', false);
    }

    private function sendAccount(User $user, array $plan, string $clientId, array $client): void
    {
        $username = (string) ($client['username'] ?? '');
        $password = (string) ($client['password'] ?? '');
        $planName = $this->planTitle($plan);
        if (! empty($client['plans'][0]['name'])) {
            $parsed = $this->plans->parsePlanTitle((string) $client['plans'][0]['name']);
            if (! empty($parsed['text']) && $parsed['text'] !== 'پلن نامشخص') {
                $planName = (string) $parsed['text'];
            }
        }
        $message = "✅ اکانت هدیه شما با موفقیت ایجاد شد.\n\n👤 نام کاربری: <code>".e($username)."</code>\n";
        if ($password !== '') {
            $message .= '🔑 رمز عبور: <code>'.e($password)."</code>\n";
        }
        $message .= '📦 پلن: '.e($planName);
        $subscription = (string) ($client['subscription_link'] ?? '');
        if ($subscription !== '') {
            $message .= "\n\n🔗 لینک سابسکریبشن: <code>".e($subscription).'</code>';
        }
        $this->notify((string) $user->chat_id, $message, true);
        if ($subscription !== '') {
            $this->qrDelivery->send((string) $user->chat_id, $subscription);
        }
        $this->postConfig->send((string) $user->chat_id, 'buy', ['username' => $username]);
    }

    private function notify(string $chatId, string $message, bool $keyboard = false): void
    {
        try {
            $params = ['parse_mode' => 'HTML'];
            if ($keyboard) {
                $params['reply_markup'] = json_encode(['inline_keyboard' => [
                    [['text' => '📦 | اکانت‌های من', 'callback_data' => 'accounts']],
                    [['text' => '🏡 | خانه', 'callback_data' => 'main_menu']],
                ]], JSON_UNESCAPED_UNICODE);
            }
            $this->telegram->sendMessage($chatId, $message, $params);
        } catch (\Throwable $exception) {
            Log::warning('Gift notification could not be delivered.', ['chat_id' => $chatId, 'exception' => class_basename($exception)]);
        }
    }

    public function reconcileStaleClaims(int $ageMinutes = 10, int $limit = 100): int
    {
        $cutoff = now()->subMinutes(max(5, $ageMinutes));
        $gifts = GiftCode::query()->where('status', GiftCode::PROCESSING)
            ->where('processing_started_at', '<=', $cutoff)
            ->orderBy('id')->limit(max(1, min(500, $limit)))->get();
        $count = 0;
        foreach ($gifts as $gift) {
            $changed = GiftCode::query()->whereKey($gift->id)->where('status', GiftCode::PROCESSING)
                ->where('processing_started_at', '<=', $cutoff)->update([
                    'status' => GiftCode::MANUAL_REVIEW,
                    'provisioning_stage' => 'manual_review',
                    'provisioning_error' => 'Redemption claim exceeded its lease; remote account state must be checked manually. No retry was sent.',
                    'processing_started_at' => null,
                ]);
            if ($changed === 1) {
                $gift->refresh();
                $this->notifyReview($gift, (string) $gift->provisioning_error);
                $count++;
            }
        }

        return $count;
    }

    /** @return array{0: bool, 1: string, 2: array<int, string>} */
    public function adminCreate(string $planId, int $count, string $note, int $expireDays): array
    {
        $plan = $this->planById($planId);
        if ($plan === null) {
            return [false, 'پلن پیدا نشد.', []];
        }
        $count = max(1, min(100, $count));
        $codes = [];
        try {
            DB::transaction(function () use ($plan, $count, $note, $expireDays, &$codes): void {
                for ($index = 0; $index < $count; $index++) {
                    $gift = $this->createCode($plan, 0, 'admin', null, $note !== '' ? $note : null, max(0, min(3650, $expireDays)));
                    $codes[] = $gift->code;
                }
            });
        } catch (\Throwable $exception) {
            Log::error('Admin gift-code issuance failed.', ['plan_id' => $planId, 'exception' => class_basename($exception)]);

            return [false, 'ساخت کد انجام نشد.', []];
        }

        return [true, count($codes).' کد ساخته شد.', $codes];
    }

    /** @return array{rows: Collection<int, GiftCode>, total: int} */
    public function adminList(string $status, string $search, int $limit = 100): array
    {
        $query = GiftCode::query();
        $now = now();
        if ($status === 'active') {
            $query->where('status', GiftCode::ACTIVE)->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
        } elseif ($status === 'expired') {
            $query->where('status', GiftCode::ACTIVE)->whereNotNull('expires_at')->where('expires_at', '<=', $now);
        } elseif (in_array($status, [GiftCode::REDEEMED, GiftCode::CANCELLED, GiftCode::PROCESSING, GiftCode::MANUAL_REVIEW], true)) {
            $query->where('status', $status);
        }
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('code', 'like', '%'.$search.'%')
                ->orWhere('buyer_chat_id', $search)->orWhere('redeemed_by', $search)->orWhere('note', 'like', '%'.$search.'%'));
        }
        $total = (clone $query)->count();

        return ['rows' => $query->latest('id')->limit(max(1, min(500, $limit)))->get(), 'total' => $total];
    }

    /** @return array{active: int, redeemed: int, cancelled: int, review: int, sold: int} */
    public function adminStats(): array
    {
        return [
            'active' => GiftCode::query()->where('status', GiftCode::ACTIVE)->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count(),
            'redeemed' => GiftCode::query()->where('status', GiftCode::REDEEMED)->count(),
            'cancelled' => GiftCode::query()->where('status', GiftCode::CANCELLED)->count(),
            'review' => GiftCode::query()->whereIn('status', [GiftCode::MANUAL_REVIEW, GiftCode::PROCESSING])->count(),
            'sold' => (int) GiftCode::query()->where('source', 'user')->whereNull('refunded_at')->sum('price'),
        ];
    }

    private function screen(string $text, array $rows): array
    {
        return [
            'text' => $text,
            'reply_markup' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE),
        ];
    }

    private function homeRow(): array
    {
        return [['text' => '🏡 | خانه', 'callback_data' => 'main_menu']];
    }
}
