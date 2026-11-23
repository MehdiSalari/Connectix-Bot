<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Broadcast\BroadcastService;
use App\Services\Panel\PanelSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The broadcast page: compose a message, optionally attach media, and stream
 * the fan-out over Server-Sent Events exactly like the legacy
 * broadcast/broadcast_progress.php did.
 *
 * Test mode delivers only to the admin's own chat id so a reseller can check
 * the copy and media once before releasing it to every user.
 */
class AdminBroadcastController extends Controller
{
    /**
     * What a broadcast may attach: the sniffed content type has to be an image
     * or an MP4, the extension has to be one Telegram will render, and the file
     * has to stay under ten megabytes.
     *
     * `application/mp4` sits beside `video/mp4` because that is what Symfony's
     * extension table reports for an .mp4 name, while finfo on the bytes of a
     * real upload says `video/mp4`. Both are legitimate spellings of the same
     * container, and accepting either keeps the rule honest on every platform.
     */
    private const MEDIA_RULES = [
        'nullable',
        'prohibited_unless:type,SEND',
        'file',
        'mimes:jpg,jpeg,png,gif,webp,mp4',
        'mimetypes:image/jpeg,image/png,image/gif,image/webp,video/mp4,application/mp4',
        'max:10240',
    ];

    public function __construct(
        private readonly BroadcastService $broadcast,
    ) {}

    public function show(): View
    {
        $progress = $this->broadcast->progressJob();

        return view('admin.broadcast.index', [
            'appName' => app(PanelSettingsService::class)->appName(),
            'running' => ($progress['status'] ?? 'IDLE') === 'RUNNING',
            'sent' => $progress['current'] ?? 0,
            'progress' => $progress,
            'progressUrl' => isset($progress['id']) ? route('admin.broadcast.progress', ['id' => $progress['id']]) : null,
            'history' => $this->broadcast->history(),
        ]);
    }

    /**
     * Validate and either send a test message or start a real broadcast.
     *
     * Media bytes are stored privately; the durable job and recipient snapshot
     * are committed to the database before the progress stream starts.
     */
    public function start(Request $request): JsonResponse
    {
        $request->mergeIfMissing(['type' => 'SEND']);
        $data = $request->validate([
            'message' => ['nullable', 'required_if:type,SEND', 'string', 'max:4096'],
            'test' => ['sometimes', 'boolean'],
            'media' => self::MEDIA_RULES,
            'type' => ['nullable', 'in:SEND,FORWARD,COPY'],
            'from_chat_id' => ['nullable', 'string', 'max:255'],
            'message_id' => ['nullable', 'string', 'max:255'],
            'pin' => ['sometimes', 'boolean'],
            'segment' => ['nullable', 'in:all,buyers,non_buyers,inactive_days,test_users,joined_between'],
            'segment_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'segment_from' => ['nullable', 'date_format:Y-m-d'],
            'segment_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:segment_from'],
        ]);

        /** @var Admin $admin */
        $admin = $request->user('admin');

        $media = null;

        $upload = $request->file('media');

        if ($upload instanceof UploadedFile && $upload->isValid()) {
            // The name is the server's own: the client's filename would decide
            // the extension of whatever lands in storage.
            $name = Str::random(24).'.'.($upload->guessExtension() ?? 'bin');

            $media = $this->broadcast->mediaStoragePath().'/'.$name;

            $upload->move($this->broadcast->mediaStoragePath(), $name);
        }

        if ($request->boolean('test')) {
            if (($data['type'] ?? 'SEND') !== 'SEND') {
                try {
                    $response = $this->broadcast->sendCopyTest(
                        (string) ($data['type'] ?? 'COPY'),
                        (string) ($data['from_chat_id'] ?? ''),
                        (string) ($data['message_id'] ?? ''),
                        (string) $admin->chat_id,
                    );

                    return response()->json(['success' => true, 'test' => true, 'message' => 'تست با موفقیت ارسال شد!', 'description' => '']);
                } catch (\Throwable $exception) {
                    return response()->json(['success' => false, 'test' => true, 'message' => 'خطا در ارسال تست', 'description' => $exception->getMessage()]);
                }
            }
            [$ok, $error] = $this->broadcast->sendTest(
                (string) $data['message'],
                $media,
                (string) $admin->chat_id,
            );

            return response()->json([
                'success' => $ok,
                'test' => true,
                'message' => $ok ? 'تست با موفقیت ارسال شد!' : 'خطا در ارسال تست',
                'description' => $error,
            ]);
        }

        $type = (string) ($data['type'] ?? 'SEND');
        $job = $this->broadcast->createJob($type, $data['message'] ?? null, (string) $admin->id, [
            'media' => $media,
            'from_chat_id' => $data['from_chat_id'] ?? null,
            'message_id' => $data['message_id'] ?? null,
            'pin' => $request->boolean('pin'),
            'segment' => $data['segment'] ?? 'all',
            'segment_params' => ['days' => $data['segment_days'] ?? 30, 'from' => $data['segment_from'] ?? '', 'to' => $data['segment_to'] ?? ''],
            'notify_chat_id' => (string) $admin->chat_id,
        ]);

        if (empty($job['success'])) {
            if ($media !== null && File::exists($media)) {
                File::delete($media);
            }

            return response()->json(['ok' => false, 'message' => $job['message'] ?? 'ارسال شروع نشد', 'running_id' => $job['running_id'] ?? null], 409);
        }

        $request->session()->put('broadcast_job_tokens.'.$job['id'], $job['token']);

        return response()->json([
            'ok' => true,
            'id' => $job['id'],
            'total' => $job['total'],
            'progress_url' => route('admin.broadcast.progress', ['id' => $job['id']]),
        ]);
    }

    /**
     * The Server-Sent Events stream that runs or watches the durable job.
     *
     * Each recipient produces a `log` event, the loop emits empty `progress`
     * events, and the final `done` event carries the totals. The stream ends
     * with the job cleaned up, so a refresh of the page is ready for the next
     * run.
     */
    public function progress(Request $request): StreamedResponse
    {
        // SameSite does not protect a plain GET, and this stream is the thing
        // that runs the fan-out: a page on another origin must be refused
        // before the loop starts. The header is absent on older browsers, where
        // the admin-role check on the route and the session cookie are what
        // remain.
        $fetchSite = $request->header('Sec-Fetch-Site');

        if ($fetchSite !== null && $fetchSite !== 'same-origin' && $fetchSite !== 'none') {
            abort(403);
        }

        $jobId = $request->integer('id');
        if ($jobId < 1) {
            abort(422);
        }
        $token = $request->session()->pull('broadcast_job_tokens.'.$jobId);

        return response()->stream(function () use ($jobId, $token): void {
            $this->streamHeaders();
            $onProgress = function (string $chatId, bool $ok, string $error, int $done, int $total): void {
                $this->event([
                    'type' => 'log',
                    'chat_id' => $this->mask($chatId),
                    'status' => $ok ? 'success' : 'error',
                    'message' => $ok ? 'ارسال شد' : ($error !== '' ? $error : 'خطا'),
                ]);
                $this->event(['type' => 'progress', 'done' => $done, 'total' => $total]);
            };

            @ignore_user_abort(true);
            @set_time_limit(0);
            if (is_string($token) && $token !== '') {
                $result = $this->broadcast->processJob($jobId, $token, $onProgress);
            } else {
                // A refreshed page is a watcher, not a competing worker. It
                // takes over only after the persisted heartbeat is stale.
                while (true) {
                    $progress = $this->broadcast->progressJob($jobId);
                    if (! in_array($progress['status'] ?? '', ['RUNNING', 'PREPARING'], true)) {
                        $result = $progress;
                        break;
                    }
                    if (! empty($progress['stalled'])) {
                        $result = $this->broadcast->processJob($jobId, null, $onProgress);
                        break;
                    }
                    $this->event(['type' => 'progress', 'done' => $progress['current'] ?? 0, 'total' => $progress['total'] ?? 0]);
                    sleep(1);
                }
            }
            $this->event(['type' => 'done', 'status' => $result['status'] ?? 'UNKNOWN', 'total' => $result['total'] ?? 0]);
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function stop(): JsonResponse
    {
        return response()->json(['success' => $this->broadcast->requestStop()]);
    }

    public function schedule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source_chat_id' => ['required', 'string', 'max:255'],
            'source_message_id' => ['required', 'string', 'max:255'],
            'scheduled_at' => ['required', 'date', 'after:now'],
        ]);
        /** @var Admin $admin */
        $admin = $request->user('admin');
        $id = $this->broadcast->scheduleCopy($admin->chat_id, $data['source_chat_id'], $data['source_message_id'], new \DateTimeImmutable($data['scheduled_at']));

        return response()->json(['success' => true, 'scheduled_id' => $id]);
    }

    public function segmentCount(Request $request): JsonResponse
    {
        $data = $request->validate([
            'segment' => ['nullable', 'in:all,buyers,non_buyers,inactive_days,test_users,joined_between'],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $segment = (string) ($data['segment'] ?? 'all');
        $params = ['days' => $data['days'] ?? 30, 'from' => $data['from'] ?? '', 'to' => $data['to'] ?? ''];

        return response()->json(['count' => $this->broadcast->countSegmentTargets($segment, $params), 'label' => $segment]);
    }

    // -----------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------

    private function streamHeaders(): void
    {
        if (function_exists('ob_end_flush')) {
            @ob_end_flush();
        }

        if (function_exists('ob_implicit_flush')) {
            @ob_implicit_flush(true);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function event(array $payload): void
    {
        echo 'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE)."\n\n";

        if (function_exists('flush')) {
            @flush();
        }
    }

    /**
     * Obscure everything but the last three digits, like the legacy browser
     * log did when it truncated ids. The full id stays available through the
     * `with_secret` query flag.
     */
    private function mask(string $chatId): string
    {
        $length = strlen($chatId);

        return $length > 4
            ? str_repeat('*', $length - 3).substr($chatId, -3)
            : $chatId;
    }
}
