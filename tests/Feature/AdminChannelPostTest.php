<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Services\Panel\AdminPermissionService;
use App\Services\Telegram\ChannelPostService;
use App\Services\Telegram\GlassButtonsService;
use App\Services\Telegram\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminChannelPostTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-token']);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $method = basename(parse_url($request->url(), PHP_URL_PATH));
            $result = match ($method) {
                'getChat' => ['id' => -100123456789, 'type' => 'channel', 'title' => 'News'],
                'getMe' => ['id' => 999, 'is_bot' => true],
                'getChatMember' => ['status' => 'administrator', 'can_post_messages' => true],
                'sendMessage', 'sendPhoto' => ['message_id' => 42, 'chat' => ['id' => -100123456789]],
                'pinChatMessage' => true,
                default => [],
            };

            return Http::response(['ok' => true, 'result' => $result], 200);
        });
    }

    private function admin(AdminRole $role = AdminRole::Admin, ?array $permissions = null): Admin
    {
        return Admin::query()->create([
            'email' => $role->value.'-channel-'.uniqid().'@example.test',
            'password' => 'secret-pass',
            'token' => 'admin-token',
            'chat_id' => '1234567890',
            'role' => $role,
            'permissions' => $permissions === null ? null : json_encode($permissions),
        ]);
    }

    public function test_channel_address_normalization_matches_v8(): void
    {
        $this->assertSame('@MyChannel', ChannelPostService::normalizeChat('https://t.me/MyChannel'));
        $this->assertSame('-1001234567890', ChannelPostService::normalizeChat('-1001234567890'));
        $this->assertNull(ChannelPostService::normalizeChat('https://example.com/channel'));
    }

    public function test_editor_can_read_only_when_channel_post_permission_is_granted(): void
    {
        $editor = $this->admin(AdminRole::Editor, ['dashboard', 'channel_post']);
        $this->actingAs($editor, 'admin')
            ->get(route('admin.channel-posts.index'))
            ->assertOk()
            ->assertSee('تاریخچه ارسال‌ها')
            ->assertSee('ارسال پست به کانال');
        $this->post(route('admin.channel-posts.channels.store'), ['chat' => '@MyChannel'])->assertForbidden();

        $withoutGrant = $this->admin(AdminRole::Editor, ['dashboard']);
        $this->actingAs($withoutGrant, 'admin')->get(route('admin.channel-posts.index'))->assertForbidden();
        $this->assertSame('channel_post', AdminPermissionService::permissionForRoute('admin.channel-posts.send'));
    }

    public function test_channel_is_verified_and_saved_then_can_be_removed(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.channel-posts.channels.store'), ['chat' => 't.me/MyChannel'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame([['chat' => '@MyChannel', 'title' => 'News']], app(ChannelPostService::class)->channels());
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/getChatMember'));

        $this->post(route('admin.channel-posts.channels.destroy'), ['chat' => '@MyChannel'])->assertRedirect();
        $this->assertSame([], app(ChannelPostService::class)->channels());
    }

    public function test_channel_verification_rejects_an_admin_without_post_right(): void
    {
        $telegram = \Mockery::mock(TelegramService::class);
        $telegram->shouldReceive('call')->once()->with('getChat', ['chat_id' => '@MyChannel'])
            ->andReturn(['ok' => true, 'result' => ['id' => -100123456789, 'type' => 'channel', 'title' => 'News']]);
        $telegram->shouldReceive('getMe')->once()->andReturn(['id' => 999, 'is_bot' => true]);
        $telegram->shouldReceive('call')->once()->with('getChatMember', ['chat_id' => '@MyChannel', 'user_id' => 999])
            ->andReturn(['ok' => true, 'result' => ['status' => 'administrator', 'can_post_messages' => false]]);

        $verified = (new ChannelPostService($telegram, new GlassButtonsService))->verify('@MyChannel');

        $this->assertFalse($verified['ok']);
        $this->assertStringContainsString('ارسال پیام', $verified['msg']);
    }

    public function test_text_post_applies_options_pins_and_records_history(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.channel-posts.send'), [
                'chat' => '-100123456789',
                'text' => 'Hello channel',
                'silent' => '1',
                'protect' => '1',
                'no_preview' => '1',
                'pin' => '1',
                'rows' => [[['text' => 'Open', 'url' => 'https://example.com', 'color' => 'success']]],
            ])
            ->assertRedirect()
            ->assertSessionHas('success')
            ->assertSessionHas('channel_post_link', 'https://t.me/c/123456789/42');

        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/sendMessage')) {
                return false;
            }
            $data = $request->data();

            return ($data['disable_notification'] ?? false) === true
                && ($data['protect_content'] ?? false) === true
                && ($data['link_preview_options']['is_disabled'] ?? false) === true
                && ($data['reply_markup']['inline_keyboard'][0][0]['style'] ?? null) === 'success';
        });
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/pinChatMessage'));
        $this->assertSame('Hello channel', app(ChannelPostService::class)->history()[0]['preview']);
    }

    public function test_photo_upload_is_sent_as_photo_and_invalid_image_is_rejected(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.channel-posts.send'), [
                'chat' => '@MyChannel',
                'text' => 'Photo caption',
                'protect' => '1',
                'rows' => [[['text' => 'Open', 'url' => 'https://example.com', 'color' => 'danger']]],
                'photo' => UploadedFile::fake()->image('post.jpg'),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/sendPhoto')) {
                return false;
            }
            $parts = $request->data();
            $data = collect($parts)->mapWithKeys(fn (array $part) => [$part['name'] => $part['contents']])->all();
            $markup = is_string($data['reply_markup'] ?? null) ? json_decode($data['reply_markup'], true) : [];

            return ($data['protect_content'] ?? false) === true
                && ($markup['inline_keyboard'][0][0]['style'] ?? null) === 'danger';
        });

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.channel-posts.send'), [
                'chat' => '@MyChannel',
                'photo' => UploadedFile::fake()->create('bad.php', 2, 'application/x-php'),
            ])
            ->assertSessionHasErrors('photo');
    }

    public function test_preview_sends_to_current_admin_and_does_not_pin(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.channel-posts.preview'), ['text' => 'Preview'])
            ->assertRedirect()
            ->assertSessionHas('success');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage') && ($request->data()['chat_id'] ?? null) === '1234567890');
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/pinChatMessage'));
    }

    public function test_visible_text_limits_are_enforced_before_telegram_call(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.channel-posts.send'), ['chat' => '@MyChannel', 'text' => str_repeat('x', 4097)])
            ->assertSessionHas('error');

        Http::assertNothingSent();
    }
}
