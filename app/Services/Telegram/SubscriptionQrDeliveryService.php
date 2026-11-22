<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Log;
use Throwable;

/** Delivers subscription QR images locally and falls back to the private link. */
class SubscriptionQrDeliveryService
{
    public function __construct(private readonly TelegramService $telegram) {}

    /** Returns true for QR, false for a delivered text fallback, null if both failed. */
    public function send(int|string $chatId, string $link): ?bool
    {
        if ($link === '') {
            return false;
        }

        $path = null;

        try {
            $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'connectix-qr-'.bin2hex(random_bytes(8)).'.png';
            QrCodeService::toPngFile($link, $path);
            $this->telegram->sendPhotoFile($chatId, $path, [
                'caption' => '📱 برای اتصال سریع، این کد QR را در اپلیکیشن VPN خود اسکن کنید.',
            ]);

            return true;
        } catch (Throwable $exception) {
            Log::warning('Subscription QR delivery failed; falling back to text link.', [
                'exception' => $exception::class,
            ]);

            try {
                $this->telegram->sendMessage($chatId, "📱 لینک اشتراک شما:\n<code>".e($link).'</code>', [
                    'parse_mode' => 'HTML',
                ]);
            } catch (Throwable) {
                return null;
            }

            return false;
        } finally {
            if ($path !== null && is_file($path)) {
                @unlink($path);
            }
        }
    }
}
