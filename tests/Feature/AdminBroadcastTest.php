<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\User;
use App\Services\Broadcast\BroadcastService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Durable broadcast jobs, recipient snapshots, recovery and the progress
 * stream that observes the database-owned worker.
 */
class AdminBroadcastTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'connectix_bot.telegram.token' => 'test-token',
            'connectix_bot.app_name' => 'Acme VPN',
            'connectix_bot.broadcast.delay_us' => 0,
        ]);

        Http::preventStrayRequests();

        File::ensureDirectoryExists(storage_path('app/private/broadcast-media'));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/private/broadcast-media'));

        parent::tearDown();
    }

    private function admin(): Admin
    {
        return Admin::query()->create([
            'email' => 'admin@acme.test',
            'password' => 'secret-pass',
            'token' => 'panel-token-a',
            'chat_id' => '10',
            'role' => AdminRole::Admin,
        ]);
    }

    private function makeUser(string $chatId): User
    {
        return User::query()->create([
            'chat_id' => $chatId,
            'telegram_id' => 'u_'.$chatId,
            'name' => 'User '.$chatId,
            'created_at' => now(),
        ]);
    }

    private function broadcast(): BroadcastService
    {
        return app(BroadcastService::class);
    }

    public function test_it_sends_to_every_user_and_cleans_up(): void
    {
        $this->makeUser('553');
        $this->makeUser('554');

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200),
        ]);

        $service = $this->broadcast();
        $job = $service->createJob('SEND', 'سلام به همه', '10');
        $this->assertTrue($job['success']);
        $this->assertSame(2, $job['total']);
        $this->assertSame(2, DB::table('broadcast_recipients')->where('broadcast_id', $job['id'])->count());

        $progress = [];

        $result = $service->processJob($job['id'], $job['token'], function (string $chatId, bool $ok, string $error, int $done, int $total) use (&$progress): void {
            $progress[] = [$chatId, $ok, $done, $total];
        });

        $this->assertCount(2, $progress);
        $this->assertSame([['553', true, 1, 2], ['554', true, 2, 2]], $progress);

        Http::assertSentCount(2);
        $this->assertSame('COMPLETED', $result['status']);
        $this->assertSame('COMPLETED', DB::table('broadcast_logs')->where('id', $job['id'])->value('status'));
        $this->assertSame(0, DB::table('broadcast_recipients')->where('broadcast_id', $job['id'])->count());
    }

    public function test_test_mode_sends_only_to_the_admin(): void
    {
        $this->makeUser('553');
        $this->makeUser('554');

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200),
        ]);

        [$ok] = $this->broadcast()->sendTest('پیام', null, '10');
        $this->assertTrue($ok);
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request) => $request['chat_id'] === '10');
    }

    public function test_the_test_button_delivers_immediately_without_a_job(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200),
        ]);

        $this->postingStart(['message' => 'پیش‌نمایش پیام', 'test' => '1'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('test', true)
            ->assertJsonPath('message', 'تست با موفقیت ارسال شد!');

        // The test send is immediate and never creates a durable broadcast job.
        $this->assertSame(0, DB::table('broadcast_logs')->count());

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request) => $request['chat_id'] === '10'
            && $request['text'] === 'پیش‌نمایش پیام');
    }

    public function test_a_failed_test_send_reports_the_telegram_error(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response([
                'ok' => false,
                'error_code' => 400,
                'description' => 'Bad Request: chat not found',
            ], 400),
        ]);

        $this->postingStart(['message' => 'پیش‌نمایش', 'test' => '1'])
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'خطا در ارسال تست')
            ->assertJsonPath('description', 'Bad Request: chat not found');

        $this->assertSame(0, DB::table('broadcast_logs')->count());
    }

    public function test_a_test_send_deletes_its_media(): void
    {
        // A real `ftyp` box so finfo reports video/mp4, like a real upload.
        $video = UploadedFile::fake()->createWithContent(
            'preview.mp4',
            "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08free"
        );

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200),
        ]);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.broadcast.start'), [
                'message' => 'پیش‌نمایش ویدیو',
                'media' => $video,
                'test' => '1',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertCount(0, glob(storage_path('app/private/broadcast-media/*')) ?: []);
    }

    public function test_a_flood_controlled_recipient_is_retried(): void
    {
        config([
            'connectix_bot.broadcast.flood_retry_after_cap' => 0,
            'connectix_bot.broadcast.flood_retries' => 1,
        ]);

        $this->makeUser('553');

        Http::fake([
            'https://api.telegram.org/*' => Http::sequence()
                ->push([
                    'ok' => false,
                    'error_code' => 429,
                    'description' => 'Too Many Requests: retry after 3',
                    'parameters' => ['retry_after' => 3],
                ], 429)
                ->push(['ok' => true, 'result' => []], 200),
        ]);

        $service = $this->broadcast();
        $job = $service->createJob('SEND', 'پیام', '10');
        $results = [];
        $service->processJob($job['id'], $job['token'], function (string $chatId, bool $ok, string $error) use (&$results): void {
            $results[] = [$chatId, $ok, $error];
        });

        // The 429 did not cost the recipient: it was retried and delivered.
        $this->assertSame([['553', true, '']], $results);
        Http::assertSentCount(2);
    }

    public function test_a_flood_control_beyond_the_retry_budget_is_reported(): void
    {
        config([
            'connectix_bot.broadcast.flood_retry_after_cap' => 0,
            'connectix_bot.broadcast.flood_retries' => 1,
        ]);

        $this->makeUser('553');

        Http::fake([
            'https://api.telegram.org/*' => Http::response([
                'ok' => false,
                'error_code' => 429,
                'description' => 'Too Many Requests: retry after 30',
                'parameters' => ['retry_after' => 30],
            ], 429),
        ]);

        $service = $this->broadcast();
        $job = $service->createJob('SEND', 'پیام', '10');
        $results = [];
        $service->processJob($job['id'], $job['token'], function (string $chatId, bool $ok, string $error) use (&$results): void {
            $results[] = [$chatId, $ok, $error];
        });

        $this->assertSame([['553', false, 'Too Many Requests: retry after 30']], $results);
        Http::assertSentCount(2);
    }

    public function test_a_failed_recipient_does_not_stop_the_loop(): void
    {
        $this->makeUser('553');
        $this->makeUser('554');

        Http::fake([
            'https://api.telegram.org/*' => Http::sequence()
                ->push(['ok' => true, 'result' => []], 200)
                ->push(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 200),
        ]);

        $service = $this->broadcast();
        $job = $service->createJob('SEND', 'پیام', '10');
        $results = [];
        $service->processJob($job['id'], $job['token'], function (string $chatId, bool $ok, string $error) use (&$results): void {
            $results[] = [$chatId, $ok, $error];
        });

        $this->assertSame([
            ['553', true, ''],
            ['554', false, 'Forbidden: bot was blocked by the user'],
        ], $results);

        $this->assertSame(2, (int) DB::table('broadcast_logs')->where('id', $job['id'])->value('blocked_count') + (int) DB::table('broadcast_logs')->where('id', $job['id'])->value('success_count'));
    }

    public function test_a_resumed_run_skips_already_sent_recipients(): void
    {
        $this->makeUser('553');
        $this->makeUser('554');
        $this->makeUser('555');

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200),
        ]);

        $service = $this->broadcast();
        $job = $service->createJob('SEND', 'پیام', '10');
        DB::table('broadcast_logs')->where('id', $job['id'])->update(['cursor_idx' => 2, 'success_count' => 2]);
        $sent = [];
        $service->processJob($job['id'], $job['token'], function (string $chatId, bool $ok) use (&$sent): void {
            $sent[] = $chatId;
        });

        // The first two recipients were already done; only the third is sent.
        $this->assertSame(['555'], $sent);
        Http::assertSentCount(1);
    }

    public function test_the_start_endpoint_persists_the_job_and_returns_the_progress_url(): void
    {
        $this->makeUser('553');
        $response = $this->postingStart(['message' => 'آگهی فروش'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('total', 1);

        $job = DB::table('broadcast_logs')->latest('id')->first();
        $this->assertNotNull($job);
        $this->assertSame('RUNNING', $job->status);
        $this->assertSame('all', $job->segment);
        $this->assertSame(1, (int) $job->total_count);
        $this->assertStringContainsString('/admin/broadcast/progress?id=', $response->json('progress_url'));
    }

    public function test_the_start_endpoint_requires_a_message(): void
    {
        $this->postingStart(['message' => ''])
            ->assertSessionHasErrors('message');

        $this->assertSame(0, DB::table('broadcast_logs')->count());
    }

    public function test_media_upload_is_parked_next_to_the_job(): void
    {
        $this->makeUser('553');

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200),
        ]);

        // A real `ftyp` box so finfo reports video/mp4, exactly like a real
        // upload would, and the fan-out picks sendVideo over sendDocument.
        $video = UploadedFile::fake()->createWithContent(
            'promo.mp4',
            "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08free"
        );

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.broadcast.start'), [
                'message' => 'ویدیو تبلیغاتی',
                'media' => $video,
            ])
            ->assertOk();

        $job = DB::table('broadcast_logs')->latest('id')->first();

        $this->assertNotNull($job);
        $payload = json_decode((string) $job->payload, true);
        $this->assertNotNull($payload['media']);
        $this->assertFileExists($payload['media']);

        $this->broadcast()->processJob((int) $job->id, (string) $job->worker_token);

        $urls = Http::recorded()
            ->map(static fn (array $pair): string => $pair[0]->url())
            ->all();

        $this->assertContains('https://api.telegram.org/bottest-token/sendVideo', $urls);
    }

    public function test_the_progress_stream_reports_each_recipient_and_finishes(): void
    {
        $this->makeUser('553');
        $this->makeUser('554');

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200),
        ]);

        $admin = $this->admin();
        $job = $this->broadcast()->createJob('SEND', 'سلام', (string) $admin->id, ['notify_chat_id' => '10']);
        $this->broadcast()->processJob($job['id'], $job['token']);

        $response = $this->actingAs($admin, 'admin')
            ->get(route('admin.broadcast.progress', ['id' => $job['id']]))
            ->assertOk();

        $this->assertStringContainsString(
            'text/event-stream',
            (string) $response->headers->get('content-type'),
        );
    }

    public function test_database_job_snapshots_segment_and_processes_recipients_once(): void
    {
        $this->makeUser('553');
        $this->makeUser('554');
        $this->makeUser('555');
        DB::table('users')->where('chat_id', '555')->update(['test' => true]);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 99]], 200)]);

        $job = $this->broadcast()->createJob('SEND', 'سلام', '1', ['segment' => 'test_users']);
        $this->assertTrue($job['success']);
        $this->assertSame(1, $job['total']);
        $this->assertSame(1, DB::table('broadcast_recipients')->where('broadcast_id', $job['id'])->count());

        $result = $this->broadcast()->processJob($job['id'], $job['token']);
        $this->assertSame('COMPLETED', $result['status']);
        $this->assertSame(1, $result['success_count']);
        $this->assertSame('COMPLETED', DB::table('broadcast_logs')->where('id', $job['id'])->value('status'));
        $this->assertSame(0, DB::table('broadcast_recipients')->where('broadcast_id', $job['id'])->count());
        Http::assertSentCount(1);
    }

    public function test_a_stale_database_job_is_recovered_from_its_saved_cursor(): void
    {
        $this->makeUser('553');
        $this->makeUser('554');
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 99]], 200)]);
        $job = $this->broadcast()->createJob('SEND', 'سلام', '1');
        DB::table('broadcast_logs')->where('id', $job['id'])->update([
            'cursor_idx' => 1, 'success_count' => 1, 'heartbeat_at' => now()->subMinutes(5), 'worker_token' => 'dead-worker',
        ]);

        $this->assertSame(1, $this->broadcast()->resumeStale());
        $row = DB::table('broadcast_logs')->where('id', $job['id'])->first();
        $this->assertSame('COMPLETED', $row->status);
        $this->assertSame(2, (int) $row->success_count);
        Http::assertSentCount(1);
    }

    public function test_admin_page_reconnects_to_an_existing_broadcast(): void
    {
        $this->makeUser('553');
        $admin = $this->admin();
        $job = $this->broadcast()->createJob('SEND', 'سلام', (string) $admin->id);
        $response = $this->actingAs($admin, 'admin')
            ->get(route('admin.broadcast.show'))
            ->assertOk();

        $this->assertStringContainsString('broadcast\\/progress', $response->getContent());
    }

    public function test_stop_request_is_observed_before_next_recipient(): void
    {
        $this->makeUser('553');
        $job = $this->broadcast()->createJob('SEND', 'سلام', '1');
        $this->assertTrue($this->broadcast()->requestStop());
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200)]);
        $result = $this->broadcast()->processJob($job['id'], $job['token']);
        $this->assertSame('STOPPED', $result['status']);
        Http::assertNothingSent();
    }

    public function test_stop_request_closes_a_stale_worker_without_waiting_for_the_next_cron_tick(): void
    {
        $this->makeUser('553');
        $job = $this->broadcast()->createJob('SEND', 'سلام', '1');
        DB::table('broadcast_logs')->where('id', $job['id'])->update(['heartbeat_at' => now()->subMinutes(5)]);

        $this->assertTrue($this->broadcast()->requestStop());
        $this->assertSame('STOPPED', DB::table('broadcast_logs')->where('id', $job['id'])->value('status'));
    }

    public function test_scheduled_copy_is_claimed_and_dispatched_by_lifecycle_tick(): void
    {
        $this->makeUser('553');
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200)]);
        $scheduledId = $this->broadcast()->scheduleCopy('10', '-100123', '55', now()->addMinute());
        DB::table('scheduled_broadcasts')->where('id', $scheduledId)->update(['scheduled_at' => now()->subMinute()]);

        $result = $this->broadcast()->runLifecycleTick();
        $this->assertSame(1, $result['scheduled']);
        $this->assertSame('DONE', DB::table('scheduled_broadcasts')->where('id', $scheduledId)->value('status'));
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/copyMessage'));
    }

    public function test_scheduled_job_creation_rolls_back_if_the_schedule_link_cannot_be_saved(): void
    {
        $this->makeUser('553');
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200)]);
        $scheduledId = $this->broadcast()->scheduleCopy('10', '-100123', '55', now()->addMinute());
        DB::table('scheduled_broadcasts')->where('id', $scheduledId)->update(['scheduled_at' => now()->subMinute()]);

        DB::listen(static function (QueryExecuted $query): void {
            $sql = strtolower($query->sql);
            if (str_starts_with(ltrim($sql), 'update')
                && str_contains($sql, 'scheduled_broadcasts')
                && preg_match('/\bset\s+[`"]?broadcast_log_id[`"]?/i', $sql)) {
                throw new \RuntimeException('Simulated failure after job creation but before its schedule link is committed.');
            }
        });

        $this->broadcast()->runLifecycleTick();

        $this->assertSame('FAILED', DB::table('scheduled_broadcasts')->where('id', $scheduledId)->value('status'));
        $this->assertSame(0, DB::table('broadcast_logs')->count(), 'The unlinked job must roll back with the schedule transaction.');
        $this->assertSame(0, DB::table('broadcast_recipients')->count());
        Http::assertNotSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/copyMessage'));
    }

    public function test_copy_and_forward_jobs_use_their_matching_telegram_methods_and_pin_copy_results(): void
    {
        $this->makeUser('553');
        Http::fake([
            'https://api.telegram.org/*' => Http::sequence()
                ->push(['ok' => true, 'result' => ['message_id' => 77]], 200)
                ->push(['ok' => true, 'result' => ['message_id' => 78]], 200)
                ->push(['ok' => true, 'result' => true], 200),
        ]);

        $copy = $this->broadcast()->createJob('COPY', null, '1', ['from_chat_id' => '-100123', 'message_id' => '5', 'pin' => true]);
        $this->assertTrue($copy['success']);
        $this->assertSame('COMPLETED', $this->broadcast()->processJob($copy['id'], $copy['token'])['status']);

        $forward = $this->broadcast()->createJob('FORWARD', null, '1', ['from_chat_id' => '-100123', 'message_id' => '6']);
        $this->assertTrue($forward['success']);
        $this->assertSame('COMPLETED', $this->broadcast()->processJob($forward['id'], $forward['token'])['status']);

        $urls = Http::recorded()->map(static fn (array $pair): string => $pair[0]->url())->all();
        $this->assertContains('https://api.telegram.org/bottest-token/copyMessage', $urls);
        $this->assertContains('https://api.telegram.org/bottest-token/forwardMessage', $urls);
        $this->assertContains('https://api.telegram.org/bottest-token/pinChatMessage', $urls);
    }

    public function test_segment_count_endpoint_uses_the_same_targeting_as_job_snapshot(): void
    {
        $this->makeUser('553');
        $this->makeUser('554');
        DB::table('users')->where('chat_id', '554')->update(['test' => true]);
        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.broadcast.segment-count', ['segment' => 'test_users']))
            ->assertOk()
            ->assertJsonPath('count', 1);
    }

    private function postingStart(array $payload)
    {
        return $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.broadcast.start'), $payload);
    }
}
