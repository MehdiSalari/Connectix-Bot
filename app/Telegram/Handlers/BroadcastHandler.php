<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Models\User;
use App\Services\Broadcast\BroadcastService;
use App\Services\Telegram\AdminGuard;
use App\Services\Telegram\TelegramService;
use App\Services\User\UserStateService;
use App\Support\JalaliCalendar;
use App\Telegram\Contracts\UpdateHandler;
use App\Telegram\TelegramUpdate;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Telegram-bot caller for the durable database-backed broadcast lifecycle. */
final class BroadcastHandler implements UpdateHandler
{
    private const PREVIEW_KEYBOARD = [
        'inline_keyboard' => [
            [['text' => '🧪 ارسال تست به من', 'callback_data' => 'broadcast_test']],
            [['text' => '🕒 زمان‌بندی ارسال', 'callback_data' => 'broadcast_schedule']],
            [['text' => '🚀 ارسال فوری به همه کاربران', 'callback_data' => 'broadcast_confirm']],
            [['text' => '❌ لغو', 'callback_data' => 'main_menu']],
        ],
    ];

    public function __construct(
        private readonly TelegramService $telegram,
        private readonly AdminGuard $admins,
        private readonly UserStateService $state,
        private readonly BroadcastService $broadcast,
    ) {}

    public function supports(TelegramUpdate $update, User $user): bool
    {
        if (! $this->admins->isAdmin($update->fromUserId())) {
            return false;
        }

        $callback = $update->callbackData();
        $action = $this->state->getValue($user, 'action');

        return in_array($callback, [
            'admin_broadcast', 'broadcast_test', 'broadcast_schedule', 'broadcast_sched_5',
            'broadcast_sched_30', 'broadcast_sched_60', 'broadcast_sched_custom',
            'broadcast_back_preview', 'broadcast_confirm',
        ], true)
            || ($update->message() !== null && in_array($action, ['broadcast_awaiting_content', 'broadcast_awaiting_datetime'], true));
    }

    public function handle(TelegramUpdate $update, User $user): void
    {
        if (! $this->admins->isAdmin($update->fromUserId())) {
            return;
        }

        $chatId = (string) $user->chat_id;
        $callback = (string) $update->callbackData();

        // The preview contains admin-only campaign content. Never expose it in
        // a group even when the callback sender is an administrator.
        if ($update->chatType() !== 'private') {
            if ($update->callbackData() !== null) {
                $this->telegram->answerCallbackQueryQuietly(
                    $update->callbackId(),
                    'مدیریت ارسال همگانی فقط در گفتگوی خصوصی با ربات مجاز است.',
                    true,
                );
            }

            return;
        }

        if ($update->callbackData() !== null) {
            $this->telegram->answerCallbackQueryQuietly($update->callbackId(), '');
        }

        if ($callback === 'admin_broadcast') {
            $this->state->set($user, ['action' => 'broadcast_awaiting_content']);
            $this->telegram->sendMessage($chatId,
                "📢 <b>ارسال پیام همگانی</b>\n\nهر نوع پیام، عکس، ویدیو، فایل، صدا یا محتوای دیگری را ارسال کنید. همان پیام با قالب اصلی برای کاربران کپی می‌شود.\n\nسپس می‌توانید تست بفرستید، زمان‌بندی کنید یا ارسال فوری را تأیید کنید.",
                ['parse_mode' => 'HTML', 'reply_markup' => $this->markup(['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'main_menu']]]])]);

            return;
        }

        if ($update->message() !== null) {
            $this->handleMessage($update, $user, $chatId);

            return;
        }

        $source = $this->source($user);
        if ($callback === 'broadcast_test') {
            if ($source === null) {
                $this->alert($update, 'پیامی برای تست یافت نشد.');

                return;
            }
            try {
                $response = $this->broadcast->sendCopyTest('COPY', $source['chat'], $source['message'], $chatId);
                if (! ($response['ok'] ?? false)) {
                    throw new \RuntimeException('Telegram did not accept the test copy.');
                }
                $this->telegram->sendMessage($chatId, '✅ پیام تستی برای شما ارسال شد.');
            } catch (Throwable) {
                $this->telegram->sendMessage($chatId, '❌ ارسال آزمایشی انجام نشد؛ محتوای پیام یا دسترسی ربات را بررسی کنید.');
            }

            return;
        }

        if ($callback === 'broadcast_schedule') {
            $this->telegram->sendMessage($chatId, '🕒 <b>زمان‌بندی ارسال همگانی</b>\n\nیکی از گزینه‌های زیر را انتخاب کنید یا زمان دلخواه بفرستید.', [
                'parse_mode' => 'HTML', 'reply_markup' => $this->markup(['inline_keyboard' => [
                    [['text' => '⏱ ۵ دقیقه دیگر', 'callback_data' => 'broadcast_sched_5'], ['text' => '⏱ ۳۰ دقیقه دیگر', 'callback_data' => 'broadcast_sched_30']],
                    [['text' => '⏱ ۱ ساعت دیگر', 'callback_data' => 'broadcast_sched_60']],
                    [['text' => '📅 زمان دلخواه', 'callback_data' => 'broadcast_sched_custom']],
                    [['text' => '🔙 بازگشت', 'callback_data' => 'broadcast_back_preview']],
                ]])]);

            return;
        }

        if ($callback === 'broadcast_back_preview') {
            if ($source !== null) {
                try {
                    $this->telegram->call('copyMessage', ['chat_id' => $chatId, 'from_chat_id' => $source['chat'], 'message_id' => $source['message'], 'reply_markup' => $this->markup(self::PREVIEW_KEYBOARD)]);
                } catch (Throwable) {
                    $this->telegram->sendMessage($chatId, '❌ پیش‌نمایش دوباره بارگذاری نشد؛ لطفاً پیام را مجدداً ارسال کنید.');
                }
            } else {
                $this->alert($update, 'پیامی یافت نشد.');
            }

            return;
        }

        if ($callback === 'broadcast_sched_custom') {
            if ($source === null) {
                $this->alert($update, 'پیامی یافت نشد. دوباره از ابتدا شروع کنید.');

                return;
            }
            $this->state->set($user, ['action' => 'broadcast_awaiting_datetime', 'src_chat_id' => $source['chat'], 'src_message_id' => $source['message']]);
            $this->telegram->sendMessage($chatId, "📅 زمان مورد نظر را به تاریخ شمسی و به همین شکل ارسال کنید:\n<code>1404-07-10 18:30</code>", ['parse_mode' => 'HTML']);

            return;
        }

        if (in_array($callback, ['broadcast_sched_5', 'broadcast_sched_30', 'broadcast_sched_60'], true)) {
            if ($source === null) {
                $this->alert($update, 'پیامی یافت نشد. دوباره از ابتدا شروع کنید.');

                return;
            }
            $minutes = ['broadcast_sched_5' => 5, 'broadcast_sched_30' => 30, 'broadcast_sched_60' => 60][$callback];
            $scheduledAt = now('Asia/Tehran')->addMinutes($minutes);
            $this->broadcast->scheduleCopy($chatId, $source['chat'], $source['message'], $scheduledAt);
            $this->state->clear($user);
            $this->telegram->sendMessage($chatId, '✅ ارسال همگانی برای '.$this->jalaliLabel($scheduledAt).' زمان‌بندی شد.');

            return;
        }

        if ($callback === 'broadcast_confirm') {
            if ($source === null) {
                $this->alert($update, 'پیامی یافت نشد. دوباره از ابتدا شروع کنید.');

                return;
            }
            $job = $this->broadcast->createJob('COPY', null, $chatId, [
                'from_chat_id' => $source['chat'], 'message_id' => $source['message'], 'notify_chat_id' => $chatId,
            ]);
            if (empty($job['success'])) {
                $this->telegram->sendMessage($chatId, '❌ ارسال همگانی شروع نشد: '.($job['message'] ?? 'خطای نامشخص'));

                return;
            }
            $this->state->clear($user);
            $this->telegram->sendMessage($chatId, '🚀 ارسال همگانی در حال انجام است...\nپس از پایان، گزارش نهایی برای شما ارسال می‌شود.');
            $jobId = (int) $job['id'];
            $token = (string) $job['token'];
            app()->terminating(function () use ($jobId, $token): void {
                try {
                    $this->broadcast->processJob($jobId, $token);
                } catch (Throwable $exception) {
                    Log::error('Telegram bot broadcast worker failed after webhook response.', [
                        'broadcast_id' => $jobId,
                        'exception' => $exception::class,
                    ]);
                }
            });
        }
    }

    private function handleMessage(TelegramUpdate $update, User $user, string $chatId): void
    {
        $state = $this->state->get($user) ?? [];
        if (($state['action'] ?? '') === 'broadcast_awaiting_content') {
            $message = $update->message() ?? [];
            $messageId = $message['message_id'] ?? null;
            if (! is_numeric($messageId) || (string) ($message['chat']['id'] ?? '') !== $chatId) {
                $this->telegram->sendMessage($chatId, '⚠️ پیام معتبر تلگرام دریافت نشد. دوباره ارسال کنید.');

                return;
            }
            $this->state->set($user, ['action' => 'broadcast_preview', 'src_chat_id' => $chatId, 'src_message_id' => (string) $messageId]);
            $this->telegram->sendMessage($chatId, '☝️ این پیش‌نمایش دقیق همان چیزی است که کاربران دریافت خواهند کرد:');
            try {
                $this->telegram->call('copyMessage', ['chat_id' => $chatId, 'from_chat_id' => $chatId, 'message_id' => (int) $messageId, 'reply_markup' => $this->markup(self::PREVIEW_KEYBOARD)]);
            } catch (Throwable) {
                $this->state->clear($user);
                $this->telegram->sendMessage($chatId, '❌ این پیام قابل پیش‌نمایش نیست. لطفاً محتوای دیگری ارسال کنید.');
            }

            return;
        }

        if (($state['action'] ?? '') !== 'broadcast_awaiting_datetime') {
            return;
        }
        $raw = trim((string) $update->text());
        if (! preg_match('/^(\d{4})[\/-](\d{1,2})[\/-](\d{1,2})\s+(\d{1,2}):(\d{2})$/u', $raw, $m)) {
            $this->telegram->sendMessage($chatId, "⚠️ فرمت زمان نامعتبر است. به شکل زیر ارسال کنید:\n<code>1404-07-10 18:30</code>", ['parse_mode' => 'HTML']);

            return;
        }
        try {
            $gregorian = JalaliCalendar::toGregorian((int) $m[1], (int) $m[2], (int) $m[3]);
            $date = DateTimeImmutable::createFromFormat('!Y-n-j G:i', $gregorian['year'].'-'.$gregorian['month'].'-'.$gregorian['day']." {$m[4]}:$m[5]", new \DateTimeZone('Asia/Tehran'));
            $errors = DateTimeImmutable::getLastErrors();
            if (! $date || ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) || $date <= now('Asia/Tehran')->toDateTimeImmutable()) {
                throw new \InvalidArgumentException;
            }
            $sourceChat = (string) ($state['src_chat_id'] ?? '');
            $sourceMessage = (string) ($state['src_message_id'] ?? '');
            if ($sourceChat === '' || ! ctype_digit($sourceMessage)) {
                throw new \InvalidArgumentException;
            }
            $this->broadcast->scheduleCopy($chatId, $sourceChat, $sourceMessage, $date);
            $this->state->clear($user);
            $this->telegram->sendMessage($chatId, '✅ ارسال همگانی برای '.$this->jalaliLabel($date).' زمان‌بندی شد.');
        } catch (Throwable) {
            $this->telegram->sendMessage($chatId, '⚠️ زمان وارد شده معتبر نیست یا در گذشته است. دوباره تلاش کنید.');
        }
    }

    /** @return array{chat:string,message:string}|null */
    private function source(User $user): ?array
    {
        $state = $this->state->get($user) ?? [];
        if (($state['action'] ?? '') !== 'broadcast_preview' || blank($state['src_chat_id'] ?? null) || ! ctype_digit((string) ($state['src_message_id'] ?? ''))) {
            return null;
        }

        return ['chat' => (string) $state['src_chat_id'], 'message' => (string) $state['src_message_id']];
    }

    private function markup(array $keyboard): string
    {
        return json_encode($keyboard, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    private function jalaliLabel(DateTimeInterface $date): string
    {
        $jalali = JalaliCalendar::fromGregorian((int) $date->format('Y'), (int) $date->format('n'), (int) $date->format('j'));

        return sprintf('%04d-%02d-%02d ساعت %s', $jalali['year'], $jalali['month'], $jalali['day'], $date->format('H:i'));
    }

    private function alert(TelegramUpdate $update, string $message): void
    {
        $this->telegram->sendMessage((string) $update->chatId(), $message);
    }
}
