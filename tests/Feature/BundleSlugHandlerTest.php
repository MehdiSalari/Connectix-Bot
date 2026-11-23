<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Bundle;
use App\Models\Client;
use App\Models\User;
use App\Services\Panels\BundleService;
use App\Services\Telegram\TelegramService;
use App\Services\User\UserStateService;
use App\Telegram\Handlers\BundleSlugHandler;
use App\Telegram\TelegramUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BundleSlugHandlerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Bundle $bundle;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-token']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);

        $this->user = User::query()->create([
            'chat_id' => '555',
            'telegram_id' => '555',
            'name' => 'Owner',
        ]);
        $this->bundle = Bundle::query()->create([
            'token' => str_repeat('a', 32),
            'username' => 'bundle-user',
            'chat_id' => '555',
            'plan_id' => 1,
            'primary_panel_id' => 1,
            'plan_title' => 'Gold',
            'total_bytes' => 1000,
            'expire_ts' => now()->addDay()->timestamp,
            'devices' => 2,
            'status' => 'active',
        ]);
        Client::query()->create([
            'id' => 'BN'.$this->bundle->id,
            'username' => 'bundle-user',
            'chat_id' => '555',
            'user_id' => $this->user->id,
            'created_at' => now(),
        ]);
    }

    private function update(string $text): TelegramUpdate
    {
        return TelegramUpdate::fromArray([
            'message' => [
                'message_id' => 20,
                'chat' => ['id' => 555, 'type' => 'private'],
                'from' => ['id' => 555],
                'text' => $text,
            ],
        ]);
    }

    private function begin(): void
    {
        app(UserStateService::class)->set($this->user, [
            'action' => 'bundle_slug',
            'step' => 'slug',
            'client_id' => 'BN'.$this->bundle->id,
        ]);
    }

    public function test_owner_slug_input_updates_bundle_and_clears_pending_state(): void
    {
        $this->begin();
        $handler = new BundleSlugHandler(app(BundleService::class), app(TelegramService::class), app(UserStateService::class));
        $update = $this->update('my-service');

        $this->assertTrue($handler->supports($update, $this->user));
        $handler->handle($update, $this->user);

        $this->assertDatabaseHas('bundles', [
            'id' => $this->bundle->id,
            'slug' => 'my-service',
        ]);
        $this->assertNotNull($this->bundle->fresh()->slug_changed_at);
        $this->assertNull(app(UserStateService::class)->get($this->user));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/sendMessage')
            && str_contains((string) ($request['text'] ?? ''), 'my-service-'));
    }

    public function test_invalid_slug_keeps_the_owner_in_the_input_step(): void
    {
        $this->begin();
        $handler = new BundleSlugHandler(app(BundleService::class), app(TelegramService::class), app(UserStateService::class));
        $handler->handle($this->update('INVALID SLUG'), $this->user);

        $this->assertNull($this->bundle->fresh()->slug);
        $this->assertSame('bundle_slug', app(UserStateService::class)->get($this->user)['action'] ?? null);
    }

    public function test_recent_slug_change_is_rate_limited_and_clears_the_pending_step(): void
    {
        $this->bundle->forceFill(['slug_changed_at' => now()->subSeconds(30)])->save();
        $this->begin();
        $handler = new BundleSlugHandler(app(BundleService::class), app(TelegramService::class), app(UserStateService::class));
        $handler->handle($this->update('another-service'), $this->user);

        $this->assertNull($this->bundle->fresh()->slug);
        $this->assertNull(app(UserStateService::class)->get($this->user));
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['text'] ?? ''), 'به‌تازگی تغییر داده‌اید'));
    }

    public function test_bundle_owned_by_another_chat_cannot_be_changed(): void
    {
        $this->bundle->forceFill(['chat_id' => '999'])->save();
        $this->begin();
        $handler = new BundleSlugHandler(app(BundleService::class), app(TelegramService::class), app(UserStateService::class));
        $handler->handle($this->update('my-service'), $this->user);

        $this->assertNull($this->bundle->fresh()->slug);
        $this->assertNull(app(UserStateService::class)->get($this->user));
    }
}
