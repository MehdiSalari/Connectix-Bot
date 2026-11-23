<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Models\TicketMessage;
use App\Services\Telegram\TelegramService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Private ticket media storage, validation, Telegram relay and streaming. */
class TicketAttachmentService
{
    public const MAX_TELEGRAM_BYTES = 20 * 1024 * 1024;

    public const MAX_PANEL_BYTES = 10 * 1024 * 1024;

    private const DISK = 'local';

    private const DIRECTORY = 'ticket-attachments';

    private const MIME_EXTENSIONS = [
        'image/jpeg' => ['jpg', 'photo'],
        'image/png' => ['png', 'photo'],
        'image/webp' => ['webp', 'photo'],
        'audio/ogg' => ['ogg', 'voice'],
        'application/ogg' => ['ogg', 'voice'],
        'audio/mpeg' => ['mp3', 'voice'],
        'audio/mp4' => ['m4a', 'voice'],
        'application/pdf' => ['pdf', 'document'],
        'text/plain' => ['txt', 'document'],
        'text/csv' => ['csv', 'document'],
        'application/rtf' => ['rtf', 'document'],
        'text/rtf' => ['rtf', 'document'],
    ];

    public function __construct(private readonly TelegramService $telegram) {}

    /** @return array{disk:string,path:string,type:string,mime:string,name:string,size:int,telegram_file_id?:string} */
    public function ingestTelegram(array $message): array
    {
        $file = null;
        $type = '';
        $name = '';
        if (is_array($message['photo'] ?? null) && $message['photo'] !== []) {
            $file = end($message['photo']);
            $type = 'photo';
            $name = 'photo';
        } elseif (is_array($message['voice'] ?? null)) {
            $file = $message['voice'];
            $type = 'voice';
            $name = 'voice';
        } elseif (is_array($message['document'] ?? null)) {
            $file = $message['document'];
            $type = 'document';
            $name = (string) ($file['file_name'] ?? 'document');
        }

        if (! is_array($file) || blank($file['file_id'] ?? null)) {
            throw new RuntimeException('پیوست تلگرام معتبر نیست.');
        }

        return $this->downloadTelegramFile((string) $file['file_id'], $type, $name, (int) ($file['file_size'] ?? 0));
    }

    /** Resolve an attachment label without exposing the stored path or Telegram id. */
    public function descriptor(?string $raw): ?array
    {
        $metadata = $this->metadata($raw);
        if ($metadata !== null) {
            return $metadata;
        }
        $legacy = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($legacy) || ! in_array($legacy['type'] ?? null, ['photo', 'voice'], true)
            || ! is_string($legacy['file_id'] ?? null) || $legacy['file_id'] === ''
            || strlen($legacy['file_id']) > 1024 || preg_match('/^[A-Za-z0-9_=-]+$/', $legacy['file_id']) !== 1) {
            return null;
        }

        return [
            'type' => $legacy['type'],
            'name' => $legacy['type'] === 'photo' ? 'photo' : 'voice',
            'legacy_file_id' => $legacy['file_id'],
        ];
    }

    /** Materialize a v8 Telegram file_id lazily on first authenticated download. */
    public function materialize(TicketMessage $message): ?array
    {
        $metadata = $this->metadata($message->attachment);
        if ($metadata !== null) {
            return $metadata;
        }
        $legacy = $this->descriptor($message->attachment);
        if ($legacy === null || empty($legacy['legacy_file_id'])) {
            return null;
        }

        $legacyRaw = $message->attachment;
        $metadata = $this->downloadTelegramFile($legacy['legacy_file_id'], $legacy['type'], $legacy['name']);
        $encoded = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            $updated = TicketMessage::query()
                ->whereKey($message->getKey())
                ->where('attachment', $legacyRaw)
                ->update(['attachment' => $encoded]);
        } catch (\Throwable $exception) {
            $this->delete($encoded);
            throw $exception;
        }
        if ($updated === 1) {
            return $metadata;
        }

        // Another request may have materialized the same legacy file first.
        $this->delete($encoded);
        $freshMessage = TicketMessage::query()->find($message->getKey());
        if ($freshMessage === null) {
            return null;
        }

        return $this->metadata($freshMessage->attachment);
    }

    /** @return array{disk:string,path:string,type:string,mime:string,name:string,size:int,telegram_file_id?:string} */
    private function downloadTelegramFile(string $fileId, string $type, string $name, int $declaredSize = 0): array
    {
        if ($declaredSize > self::MAX_TELEGRAM_BYTES) {
            throw new RuntimeException('حجم پیوست بیشتر از حد مجاز تلگرام است.');
        }

        $info = $this->telegram->result('getFile', ['file_id' => $fileId]);
        $remotePath = (string) ($info['file_path'] ?? '');
        if ($remotePath === '' || str_contains($remotePath, '..') || str_contains($remotePath, '\\')
            || preg_match('~\A[A-Za-z0-9_./-]+\z~', $remotePath) !== 1 || str_starts_with($remotePath, '/')) {
            throw new RuntimeException('مسیر فایل تلگرام معتبر نیست.');
        }

        $token = (string) config('connectix_bot.telegram.token', '');
        if ($token === '') {
            throw new RuntimeException('دریافت پیوست در دسترس نیست.');
        }
        $download = tempnam(sys_get_temp_dir(), 'connectix-ticket-download-');
        if ($download === false) {
            throw new RuntimeException('دریافت پیوست در دسترس نیست.');
        }
        try {
            $response = Http::connectTimeout(10)->timeout(60)
                ->withOptions([
                    'sink' => $download,
                    'allow_redirects' => false,
                    'progress' => static function (int $downloadTotal, int $downloadedBytes): void {
                        if ($downloadTotal > self::MAX_TELEGRAM_BYTES || $downloadedBytes > self::MAX_TELEGRAM_BYTES) {
                            throw new RuntimeException('حجم پیوست بیشتر از حد مجاز است.');
                        }
                    },
                ])
                ->get('https://api.telegram.org/file/bot'.$token.'/'.$remotePath);
        } catch (\Throwable) {
            @unlink($download);
            throw new RuntimeException('دریافت پیوست از تلگرام ناموفق بود.');
        }
        try {
            if (! $response->successful()) {
                throw new RuntimeException('دریافت پیوست از تلگرام ناموفق بود.');
            }
            $size = filesize($download);
            // Http::fake does not always honor Guzzle's sink option; use its
            // in-memory body only in tests when no bytes reached the sink.
            $bytes = $size > 0 ? file_get_contents($download) : $response->body();
            if (! is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_TELEGRAM_BYTES) {
                throw new RuntimeException('حجم پیوست بیشتر از حد مجاز است.');
            }
        } finally {
            @unlink($download);
        }

        $metadata = $this->storeBytes($bytes, $type, $name);
        $metadata['telegram_file_id'] = $fileId;

        return $metadata;
    }

    /** @return array{disk:string,path:string,type:string,mime:string,name:string,size:int} */
    public function storeUpload(UploadedFile $file): array
    {
        if (! $file->isValid() || $file->getSize() === false || $file->getSize() > self::MAX_PANEL_BYTES) {
            throw new RuntimeException('آپلود فایل ناموفق بود یا حجم آن بیشتر از ۱۰ مگابایت است.');
        }

        $realPath = $file->getRealPath();
        if (! is_string($realPath) || ! is_file($realPath)) {
            throw new RuntimeException('فایل آپلودشده در دسترس نیست.');
        }
        $bytes = file_get_contents($realPath);
        if (! is_string($bytes) || strlen($bytes) > self::MAX_PANEL_BYTES) {
            throw new RuntimeException('خواندن فایل آپلودشده ناموفق بود.');
        }

        return $this->storeBytes($bytes, 'auto', $file->getClientOriginalName());
    }

    /** @return array{disk:string,path:string,type:string,mime:string,name:string,size:int} */
    private function storeBytes(string $bytes, string $expectedType, string $originalName): array
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_TELEGRAM_BYTES) {
            throw new RuntimeException('حجم پیوست نامعتبر است.');
        }

        $temp = tempnam(sys_get_temp_dir(), 'connectix-ticket-');
        if ($temp === false) {
            throw new RuntimeException('ذخیره پیوست ممکن نیست.');
        }
        try {
            file_put_contents($temp, $bytes, LOCK_EX);
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime = (string) $finfo->file($temp);
        } finally {
            @unlink($temp);
        }

        // Some finfo/libmagic builds label Telegram's OGG/Opus voice stream
        // as generic octet-stream; require the Ogg container signature.
        if ($expectedType === 'voice' && $mime === 'application/octet-stream' && str_starts_with($bytes, 'OggS')) {
            $mime = 'application/ogg';
        }

        $definition = self::MIME_EXTENSIONS[$mime] ?? null;
        if ($definition === null || ($expectedType !== 'auto' && $expectedType !== 'document' && $definition[1] !== $expectedType)) {
            throw new RuntimeException('نوع فایل پیوست پشتیبانی نمی‌شود.');
        }

        [$extension, $detectedType] = $definition;
        $type = $expectedType === 'document' ? 'document' : $detectedType;
        $path = self::DIRECTORY.'/'.Str::uuid().'.'.$extension;
        if (! Storage::disk(self::DISK)->put($path, $bytes)) {
            throw new RuntimeException('ذخیره پیوست ناموفق بود.');
        }

        $safeName = basename(str_replace('\\', '/', $originalName));
        $safeName = preg_replace('/[^\pL\pN._ -]+/u', '_', $safeName) ?: 'attachment';
        $safeName = trim(mb_substr($safeName, 0, 120), '. ');
        if ($safeName === '') {
            $safeName = 'attachment';
        }
        if (! str_ends_with(strtolower($safeName), '.'.$extension)) {
            $safeName .= '.'.$extension;
        }

        return ['disk' => self::DISK, 'path' => $path, 'type' => $type, 'mime' => $mime, 'name' => $safeName, 'size' => strlen($bytes)];
    }

    /** Decode and strictly validate metadata from ticket_messages. */
    public function metadata(?string $raw): ?array
    {
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($data) || ($data['disk'] ?? null) !== self::DISK
            || ! is_string($data['path'] ?? null) || ! $this->validPath($data['path'])
            || ! in_array($data['type'] ?? null, ['photo', 'voice', 'document'], true)
            || ! in_array($data['mime'] ?? null, array_keys(self::MIME_EXTENSIONS), true)
            || ($data['type'] !== 'document' && self::MIME_EXTENSIONS[$data['mime']][1] !== $data['type'])) {
            return null;
        }

        $data['name'] = $this->safeFilename((string) ($data['name'] ?? 'attachment'));
        $data['size'] = max(0, (int) ($data['size'] ?? 0));

        return $data;
    }

    public function absolutePath(array $metadata): ?string
    {
        $data = $this->metadata(json_encode($metadata));
        if ($data === null) {
            return null;
        }
        $root = realpath(Storage::disk(self::DISK)->path(''));
        $path = realpath(Storage::disk(self::DISK)->path($data['path']));
        if ($root === false || $path === false || ! str_starts_with($path, $root.DIRECTORY_SEPARATOR) || ! is_file($path)) {
            return null;
        }

        return $path;
    }

    public function relay(int|string $chatId, array $metadata, string $caption = ''): void
    {
        $path = $this->absolutePath($metadata);
        if ($path === null) {
            throw new RuntimeException('پیوست برای ارسال در دسترس نیست.');
        }
        $method = match ($metadata['type']) {
            'photo' => ['sendPhoto', 'photo'],
            'voice' => ['sendVoice', 'voice'],
            default => ['sendDocument', 'document'],
        };
        $this->telegram->sendMultipart(
            $method[0],
            $chatId,
            $method[1],
            $path,
            $caption !== '' ? ['caption' => mb_substr($caption, 0, 900)] : [],
            $metadata['name'],
        );
    }

    public function delete(?string $raw): void
    {
        $metadata = $this->metadata($raw);
        if ($metadata !== null) {
            Storage::disk(self::DISK)->delete($metadata['path']);
        }
    }

    public function validPath(string $path): bool
    {
        return str_starts_with($path, self::DIRECTORY.'/')
            && ! str_contains($path, '..')
            && preg_match('~\Aticket-attachments/[a-f0-9-]{36}\.(?:jpg|png|webp|ogg|mp3|m4a|pdf|txt|csv|rtf)\z~i', $path) === 1;
    }

    public function safeFilename(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^\pL\pN._ -]+/u', '_', $name) ?: 'attachment';

        return trim(mb_substr($name, 0, 120), '. ') ?: 'attachment';
    }
}
