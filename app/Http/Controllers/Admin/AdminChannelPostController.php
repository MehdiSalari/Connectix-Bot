<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Exceptions\TelegramApiException;
use App\Http\Controllers\Controller;
use App\Services\Telegram\ChannelPostService;
use App\Services\Telegram\GlassButtonsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AdminChannelPostController extends Controller
{
    private const MAX_PHOTO_BYTES = 10 * 1024 * 1024;

    public function __construct(private readonly ChannelPostService $posts) {}

    public function index(): View
    {
        return view('admin.channel-posts.index', [
            'active' => 'channel-posts',
            'title' => 'ارسال پست به کانال',
            'channels' => $this->posts->channels(),
            'history' => $this->posts->history(),
            'rows' => [[['text' => '', 'url' => '', 'color' => 'primary']]],
        ]);
    }

    public function addChannel(Request $request): RedirectResponse
    {
        $data = $request->validate(['chat' => ['required', 'string', 'max:255']]);
        $chat = ChannelPostService::normalizeChat($data['chat']);
        if ($chat === null) {
            return back()->with('error', 'آدرس کانال معتبر نیست.');
        }
        $verified = $this->posts->verify($chat);
        if (! $verified['ok']) {
            return back()->with('error', $verified['msg']);
        }
        $this->posts->addChannel($chat, $verified['title']);

        return back()->with('success', 'کانال «'.$verified['title'].'» اضافه و دسترسی ارسال تأیید شد.');
    }

    public function removeChannel(Request $request): RedirectResponse
    {
        $data = $request->validate(['chat' => ['required', 'string', 'max:255']]);
        $chat = ChannelPostService::normalizeChat($data['chat']);
        if ($chat === null) {
            return back()->with('error', 'آدرس کانال معتبر نیست.');
        }
        $this->posts->removeChannel($chat);

        return back()->with('success', 'کانال از فهرست حذف شد.');
    }

    public function send(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'chat' => ['nullable', 'string', 'max:255'],
            'chat_manual' => ['nullable', 'string', 'max:255'],
            'text' => ['nullable', 'string'],
            'photo_url' => ['nullable', 'url:http,https', 'max:2048'],
            'photo' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'rows' => ['nullable', 'array', 'max:12'],
            'silent' => ['sometimes', 'boolean'],
            'protect' => ['sometimes', 'boolean'],
            'no_preview' => ['sometimes', 'boolean'],
            'pin' => ['sometimes', 'boolean'],
        ]);
        $chat = ChannelPostService::normalizeChat(($data['chat_manual'] ?? '') !== '' ? $data['chat_manual'] : ($data['chat'] ?? ''));
        if ($chat === null) {
            return back()->withInput()->with('error', 'آدرس کانال معتبر نیست.');
        }
        $rows = app(GlassButtonsService::class)->normalizeRows($data['rows'] ?? []);
        $options = array_merge($data, ['chat' => $chat, 'rows' => $rows]);
        $photo = $request->file('photo');
        $temporaryPath = null;
        if ($photo instanceof UploadedFile) {
            if (! $photo->isValid() || $photo->getSize() > self::MAX_PHOTO_BYTES || ! in_array(strtolower((string) $photo->getMimeType()), ['image/jpeg', 'image/png', 'image/webp'], true)) {
                return back()->withInput()->with('error', 'فقط تصویر معتبر JPG، PNG یا WebP تا ۱۰ مگابایت مجاز است.');
            }
            $directory = storage_path('app/channel-posts');
            File::ensureDirectoryExists($directory);
            $extension = strtolower($photo->getClientOriginalExtension());
            $temporaryPath = $photo->move($directory, Str::random(32).'.'.$extension)->getPathname();
            $options['photo_path'] = $temporaryPath;
            $options['photo_mime'] = $photo->getMimeType();
        }
        try {
            $result = $this->posts->post($options);
        } catch (TelegramApiException $e) {
            return back()->withInput()->with('error', 'ارسال ناموفق بود: '.($e->description() ?? $e->getMessage()));
        } finally {
            if ($temporaryPath !== null) {
                File::delete($temporaryPath);
            }
        }

        return back()->with($result['ok'] ? 'success' : 'error', $result['msg'])
            ->with('channel_post_link', $result['link'] ?? null);
    }

    public function preview(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'text' => ['nullable', 'string'],
            'photo_url' => ['nullable', 'url:http,https', 'max:2048'],
            'photo' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'rows' => ['nullable', 'array', 'max:12'],
            'silent' => ['sometimes', 'boolean'],
            'protect' => ['sometimes', 'boolean'],
            'no_preview' => ['sometimes', 'boolean'],
        ]);
        $adminChat = auth('admin')->user()?->chat_id;
        if (blank($adminChat)) {
            return back()->withInput()->with('error', 'آیدی تلگرام ادمین در تنظیمات ثبت نشده است.');
        }
        $options = array_merge($data, ['rows' => app(GlassButtonsService::class)->normalizeRows($data['rows'] ?? [])]);
        $photo = $request->file('photo');
        $temporaryPath = null;
        if ($photo instanceof UploadedFile) {
            if (! $photo->isValid() || $photo->getSize() > self::MAX_PHOTO_BYTES || ! in_array(strtolower((string) $photo->getMimeType()), ['image/jpeg', 'image/png', 'image/webp'], true)) {
                return back()->withInput()->with('error', 'فقط تصویر معتبر JPG، PNG یا WebP تا ۱۰ مگابایت مجاز است.');
            }
            $directory = storage_path('app/channel-posts');
            File::ensureDirectoryExists($directory);
            $temporaryPath = $photo->move($directory, Str::random(32).'.'.strtolower($photo->getClientOriginalExtension()))->getPathname();
            $options['photo_path'] = $temporaryPath;
        }
        try {
            $result = $this->posts->preview((string) $adminChat, $options);
        } catch (TelegramApiException $e) {
            return back()->withInput()->with('error', 'ارسال نمونه ناموفق بود: '.($e->description() ?? $e->getMessage()));
        } finally {
            if ($temporaryPath !== null) {
                File::delete($temporaryPath);
            }
        }

        return back()->with($result['ok'] ? 'success' : 'error', $result['ok'] ? 'نمونه پست برای شما در تلگرام ارسال شد.' : $result['msg']);
    }
}
