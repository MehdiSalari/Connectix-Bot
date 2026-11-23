<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Telegram\AdminGuard;
use App\Services\User\UserStateService;
use App\Telegram\Handlers\BroadcastHandler;
use App\Telegram\Handlers\MainMenuHandler;
use App\Telegram\TelegramUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramBroadcastHandlerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-token', 'connectix_bot.admin_ids' => ['10'], 'connectix_bot.broadcast.delay_us' => 0]);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 99]], 200)]);
    }

    private function admin(): User
    {
        return User::query()->create(['chat_id' => '10', 'telegram_id' => '10', 'name' => 'Admin', 'created_at' => now()]);
    }

    private function handler(): BroadcastHandler
    {
        return app(BroadcastHandler::class);
    }

    private function callbackUpdate(User $user, string $data, int $updateId = 1, string $chatType = 'private'): TelegramUpdate
    {
        return TelegramUpdate::fromArray(['update_id' => $updateId, 'callback_query' => [
            'id' => 'cb-'.$updateId, 'from' => ['id' => $user->chat_id], 'data' => $data,
            'message' => ['message_id' => 70, 'chat' => ['id' => $user->chat_id, 'type' => $chatType]],
        ]]);
    }

    private function content(User $user, int $messageId = 81): TelegramUpdate
    {
        return TelegramUpdate::fromArray(['update_id' => 2, 'message' => [
            'message_id' => $messageId, 'from' => ['id' => 10],
            'chat' => ['id' => $user->chat_id, 'type' => 'private'], 'photo' => [['file_id' => 'photo-id']],
        ]]);
    }

    public function test_admin_can_receive_any_message_type_and_preview_exact_source_message(): void
    {
        $admin = $this->admin();
        $this->handler()->handle($this->callbackUpdate($admin, 'admin_broadcast'), $admin);
        $this->handler()->handle($this->content($admin), $admin);

        $this->assertSame('broadcast_preview', app(UserStateService::class)->getValue($admin, 'action'));
        $this->assertSame('81', app(UserStateService::class)->getValue($admin, 'src_message_id'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/copyMessage') && $request['message_id'] === 81);
    }

    public function test_test_send_copies_only_to_the_admin(): void
    {
        $admin = $this->admin();
        app(UserStateService::class)->set($admin, ['action' => 'broadcast_preview', 'src_chat_id' => '10', 'src_message_id' => '81']);
        $this->handler()->handle($this->callbackUpdate($admin, 'broadcast_test'), $admin);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/copyMessage') && (string) $request['chat_id'] === '10');
        $this->assertSame(0, DB::table('broadcast_logs')->count());
    }

    public function test_admin_broadcast_composer_is_private_chat_only(): void
    {
        $admin = $this->admin();
        $this->handler()->handle($this->callbackUpdate($admin, 'admin_broadcast', 1, 'group'), $admin);

        $this->assertNull(app(UserStateService::class)->get($admin));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/copyMessage'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/sendMessage') && str_contains((string) ($request['text'] ?? ''), 'ارسال همگانی'));
    }

    public function test_non_admin_cannot_start_the_broadcast_composer_even_if_handler_is_called_directly(): void
    {
        $user = User::query()->create(['chat_id' => '20', 'telegram_id' => '20', 'name' => 'User', 'created_at' => now()]);
        $this->handler()->handle($this->callbackUpdate($user, 'admin_broadcast'), $user);

        $this->assertNull(app(UserStateService::class)->get($user));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/copyMessage'));
    }

    public function test_failed_test_copy_is_reported_as_failure_not_success(): void
    {
        // Replace the setUp wildcard fake so it cannot swallow this specific
        // non-ok copyMessage response before the failure scenario is reached.
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.telegram.org/bottest-token/copyMessage' => Http::response(['ok' => false, 'description' => 'copy failed'], 400),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $admin = $this->admin();
        app(UserStateService::class)->set($admin, ['action' => 'broadcast_preview', 'src_chat_id' => '10', 'src_message_id' => '81']);
        $this->handler()->handle($this->callbackUpdate($admin, 'broadcast_test'), $admin);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/sendMessage') && str_contains((string) ($request['text'] ?? ''), 'ارسال آزمایشی انجام نشد'));
        $this->assertSame(0, DB::table('broadcast_logs')->count());
    }

    public function test_cancel_from_preview_clears_the_pending_composer_state(): void
    {
        $admin = $this->admin();
        app(UserStateService::class)->set($admin, ['action' => 'broadcast_preview', 'src_chat_id' => '10', 'src_message_id' => '81']);
        app(MainMenuHandler::class)->handle($this->callbackUpdate($admin, 'main_menu'), $admin);

        $this->assertNull(app(UserStateService::class)->get($admin));
    }

    public function test_confirm_creates_and_processes_one_durable_copy_job(): void
    {
        User::query()->create(['chat_id' => '20', 'telegram_id' => '20', 'name' => 'Target', 'created_at' => now()]);
        $admin = $this->admin();
        app(UserStateService::class)->set($admin, ['action' => 'broadcast_preview', 'src_chat_id' => '10', 'src_message_id' => '81']);
        $update = $this->callbackUpdate($admin, 'broadcast_confirm');
        $this->handler()->handle($update, $admin);
        $this->handler()->handle($update, $admin);

        $this->assertSame(1, DB::table('broadcast_logs')->count());
        $this->assertSame('RUNNING', DB::table('broadcast_logs')->value('status'));
        $this->app->terminate();
        $this->assertSame('COMPLETED', DB::table('broadcast_logs')->value('status'));
        $this->assertSame(2, DB::table('broadcast_logs')->value('success_count'));
        $this->assertSame(0, app(UserStateService::class)->get($admin) ? 1 : 0);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/copyMessage'));
    }

    public function test_quick_and_custom_schedule_use_the_database_schedule_service(): void
    {
        $admin = $this->admin();
        app(UserStateService::class)->set($admin, ['action' => 'broadcast_preview', 'src_chat_id' => '10', 'src_message_id' => '81']);
        $this->handler()->handle($this->callbackUpdate($admin, 'broadcast_sched_5'), $admin);
        $this->assertSame(1, DB::table('scheduled_broadcasts')->count());
        $this->assertSame('PENDING', DB::table('scheduled_broadcasts')->value('status'));

        app(UserStateService::class)->set($admin, ['action' => 'broadcast_preview', 'src_chat_id' => '10', 'src_message_id' => '82']);
        $this->handler()->handle($this->callbackUpdate($admin, 'broadcast_sched_custom'), $admin);
        $this->assertSame('broadcast_awaiting_datetime', app(UserStateService::class)->getValue($admin, 'action'));
        $this->handler()->handle(TelegramUpdate::fromArray(['update_id' => 4, 'message' => [
            'message_id' => 83, 'from' => ['id' => 10], 'chat' => ['id' => '10', 'type' => 'private'], 'text' => '1405-10-01 18:30',
        ]]), $admin);
        $this->assertSame(2, DB::table('scheduled_broadcasts')->count());
        $this->assertNull(app(UserStateService::class)->get($admin));
    }

    public function test_non_admin_cannot_enter_or_drive_the_broadcast_flow(): void
    {
        app()->instance(AdminGuard::class, new AdminGuard(['10']));
        $user = User::query()->create(['chat_id' => '20', 'telegram_id' => '20', 'name' => 'User', 'created_at' => now()]);
        $this->assertFalse($this->handler()->supports($this->callbackUpdate($user, 'admin_broadcast'), $user));
        $this->assertFalse($this->handler()->supports($this->callbackUpdate($user, 'broadcast_confirm'), $user));
    }
}
