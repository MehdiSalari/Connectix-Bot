<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Exceptions\TelegramApiException;
use App\Models\Admin;
use App\Models\BotButton;
use App\Models\BotEmoji;
use App\Models\EmojiPackImported;
use App\Models\PanelSetting;
use App\Models\User;
use App\Services\Bot\EmojiAssignmentService;
use App\Services\Bot\EmojiService;
use App\Services\Crypto\CryptoPayService;
use App\Services\Panel\PanelSettingsService;
use App\Services\Telegram\AdminGuard;
use App\Services\Telegram\ChannelMembershipService;
use App\Services\Telegram\TelegramGateway;
use App\Services\Telegram\TelegramService;
use App\Services\User\UserService;
use App\Telegram\HandlerRegistry;
use App\Telegram\TelegramUpdate;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmojiAssignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-token', 'connectix_bot.admin_ids' => ['100']]);
        Cache::flush();
        Http::preventStrayRequests();
        User::query()->create(['chat_id' => '100', 'name' => 'Bot admin']);
    }

    private function service(): EmojiAssignmentService
    {
        return new EmojiAssignmentService(
            app(TelegramService::class),
            app(PanelSettingsService::class),
            app(EmojiService::class),
        );
    }

    public function test_begin_incoming_assignment_and_poll_apply_the_custom_emoji(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response([
            'ok' => true,
            'result' => ['message_id' => 77],
        ])]);
        BotEmoji::query()->create(['emoji_key' => 'success', 'name' => 'Success', 'section' => 'messages', 'emoji_char' => '✅']);

        $service = $this->service();
        $begun = $service->begin('key:success');
        $this->assertTrue($begun['ok']);
        $this->assertNotEmpty($begun['token']);
        $this->assertNotNull($service->pending());

        $handled = $service->handleIncoming('100', [
            'text' => 'A😀B',
            'entities' => [[
                'type' => 'custom_emoji',
                'offset' => 1,
                'length' => 2,
                'custom_emoji_id' => '1234567890123456789',
            ]],
        ]);

        $this->assertTrue($handled);
        $this->assertSame('1234567890123456789', BotEmoji::query()->where('emoji_key', 'success')->value('custom_emoji_id'));
        $this->assertSame(['ready' => true, 'id' => '1234567890123456789', 'char' => '😀'], $service->poll($begun['token']));
        $this->assertSame(['ready' => false, 'gone' => true], $service->poll($begun['token']));
    }

    public function test_only_one_assignment_can_wait_and_cancel_releases_it(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 5]])]);
        BotEmoji::query()->create(['emoji_key' => 'first', 'name' => 'First', 'section' => 'custom', 'emoji_char' => '⭐']);
        BotEmoji::query()->create(['emoji_key' => 'second', 'name' => 'Second', 'section' => 'custom', 'emoji_char' => '🌟']);

        $service = $this->service();
        $this->assertTrue($service->begin('key:first')['ok']);
        $this->assertFalse($service->begin('key:second')['ok']);
        $this->assertTrue($service->cancel()['ok']);
        $this->assertTrue($service->begin('key:second')['ok']);
    }

    public function test_non_custom_message_keeps_pending_assignment_waiting(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 8]])]);
        BotEmoji::query()->create(['emoji_key' => 'plain', 'name' => 'Plain', 'section' => 'custom', 'emoji_char' => '⭐']);
        $service = $this->service();
        $begun = $service->begin('key:plain');
        $this->assertTrue($begun['ok']);

        $this->assertFalse($service->handleIncoming('100', ['text' => 'این یک پیام عادی است.']));
        $this->assertNotNull($service->pending());
        $this->assertSame('emoji_assign', json_decode((string) User::query()->where('chat_id', '100')->value('action'), true)['action']);
        $this->assertTrue($service->handleIncoming('100', [
            'text' => '⭐',
            'entities' => [['type' => 'custom_emoji', 'offset' => 0, 'length' => 1, 'custom_emoji_id' => '444']],
        ]));
        $this->assertNull($service->pending());
        $this->assertSame('', User::query()->where('chat_id', '100')->value('action'));
        $this->assertTrue($service->poll($begun['token'])['ready']);
        $this->assertSame('', User::query()->where('chat_id', '100')->value('action'));
    }

    public function test_begin_requires_the_primary_admin_to_have_started_the_bot(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 8]])]);
        BotEmoji::query()->create(['emoji_key' => 'needs_start', 'name' => 'Needs start', 'section' => 'custom', 'emoji_char' => '⭐']);
        User::query()->where('chat_id', '100')->delete();

        $result = $this->service()->begin('key:needs_start');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('/start', $result['message']);
        Http::assertNothingSent();
    }

    public function test_pending_assignment_can_be_recovered_from_users_action_after_cache_loss(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 8]])]);
        BotEmoji::query()->create(['emoji_key' => 'recover', 'name' => 'Recover', 'section' => 'custom', 'emoji_char' => '⭐']);
        $service = $this->service();
        $this->assertTrue($service->begin('key:recover')['ok']);
        Cache::forget('connectix:emoji-assignment:pending');

        $this->assertSame('key:recover', $service->pending()['target']);
        Cache::forget('connectix:emoji-assignment:pending');
        $this->assertSame(['ready' => false, 'waiting' => true], $service->poll((string) json_decode((string) User::query()->where('chat_id', '100')->value('action'), true)['token']));
        $this->assertTrue($service->cancel()['ok']);
        $this->assertSame('', User::query()->where('chat_id', '100')->value('action'));
    }

    public function test_whole_text_assignment_converts_custom_emoji_and_recovers_poll_result_from_user_action(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 31]])]);
        $service = $this->service();
        $begun = $service->beginText('msg:welcome_text');
        $this->assertTrue($begun['ok']);

        $this->assertTrue($service->handleIncoming('100', [
            'text' => 'Hi 😀!',
            'entities' => [['type' => 'custom_emoji', 'offset' => 3, 'length' => 2, 'custom_emoji_id' => '987654321']],
        ]));
        $this->assertSame('Hi {emoji:987654321:😀}!', PanelSetting::query()->where('setting_key', 'messages.welcome_text')->value('setting_value'));
        $this->assertSame('', User::query()->where('chat_id', '100')->value('action'));

        Cache::forget('connectix:emoji-assignment:inbox:'.$begun['token']);
        $this->assertSame([
            'ready' => true,
            'text' => 'Hi {emoji:987654321:😀}!',
            'saved' => true,
            'too_long' => false,
            'length' => 23,
            'limit' => 4000,
        ], $service->poll($begun['token']));
        $this->assertSame('', User::query()->where('chat_id', '100')->value('action'));
    }

    public function test_whole_text_inbox_mode_replaces_field_text_without_auto_saving_and_rejects_over_limit(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 32]])]);
        $service = $this->service();
        $begun = $service->beginText('none');
        $this->assertTrue($begun['ok']);
        $this->assertTrue($service->handleIncoming('100', ['text' => 'متن جدید با ⭐']));
        $result = $service->poll($begun['token']);
        $this->assertTrue($result['ready']);
        $this->assertSame('متن جدید با ⭐', $result['text']);
        $this->assertFalse($result['saved']);

        $tooLong = $service->beginText('cplan:text_ask_gb');
        $this->assertTrue($tooLong['ok']);
        $this->assertTrue($service->handleIncoming('100', ['text' => str_repeat('x', 1001)]));
        $this->assertTrue($service->poll($tooLong['token'])['too_long']);
    }

    public function test_html_text_mode_preserves_supported_formatting_and_escapes_plain_text(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 33]])]);
        $service = $this->service();
        $begun = $service->beginText('pcfg:text');
        $this->assertTrue($begun['ok']);
        $this->assertTrue($service->handleIncoming('100', [
            'text' => 'Hi 😀 <world>',
            'entities' => [
                ['type' => 'bold', 'offset' => 0, 'length' => 5],
                ['type' => 'custom_emoji', 'offset' => 3, 'length' => 2, 'custom_emoji_id' => '777'],
            ],
        ]));
        $result = $service->poll($begun['token']);
        $this->assertSame('<b>Hi {emoji:777:😀}</b> &lt;world&gt;', $result['text']);
    }

    public function test_crypto_message_text_assignment_is_allowlisted_and_updates_the_crypto_flow_template(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 34]])]);
        $service = $this->service();
        $begun = $service->beginText('crypto:menu_title');
        $this->assertTrue($begun['ok']);
        $this->assertTrue($service->handleIncoming('100', [
            'text' => 'New crypto 😀',
            'entities' => [['type' => 'custom_emoji', 'offset' => 11, 'length' => 2, 'custom_emoji_id' => '888']],
        ]));
        $this->assertTrue($service->poll($begun['token'])['ready']);
        $this->assertSame('New crypto {emoji:888:😀}', app(CryptoPayService::class)->msg('menu_title'));
        $this->assertFalse($service->beginText('crypto:not_a_message')['ok']);
    }

    public function test_begin_refuses_to_overwrite_an_existing_bot_conversation_action(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 8]])]);
        BotEmoji::query()->create(['emoji_key' => 'busy', 'name' => 'Busy', 'section' => 'custom', 'emoji_char' => '⭐']);
        User::query()->where('chat_id', '100')->update(['action' => json_encode(['action' => 'buy', 'step' => 'plan'])]);

        $result = $this->service()->begin('key:busy');

        $this->assertFalse($result['ok']);
        $this->assertSame('buy', json_decode((string) User::query()->where('chat_id', '100')->value('action'), true)['action']);
        Http::assertNothingSent();
    }

    public function test_failed_telegram_prompt_does_not_leave_a_stale_pending_request(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response([
            'ok' => false, 'error_code' => 400, 'description' => 'chat not found',
        ], 200)]);
        BotEmoji::query()->create(['emoji_key' => 'no_chat', 'name' => 'No chat', 'section' => 'custom', 'emoji_char' => '⭐']);

        try {
            $this->service()->begin('key:no_chat');
            $this->fail('A rejected Telegram prompt must throw.');
        } catch (TelegramApiException) {
            $this->assertNull($this->service()->pending());
        }
    }

    public function test_incoming_custom_emoji_resolves_and_imports_the_full_telegram_pack(): void
    {
        Http::fake([
            'https://api.telegram.org/bottest-token/getCustomEmojiStickers' => Http::response([
                'ok' => true,
                'result' => [['set_name' => 'premium_pack']],
            ]),
            'https://api.telegram.org/bottest-token/getStickerSet' => Http::response([
                'ok' => true,
                'result' => [
                    'title' => 'Premium Pack',
                    'stickers' => [
                        ['custom_emoji_id' => '111', 'emoji' => '😀'],
                        ['custom_emoji_id' => '222', 'emoji' => '✨'],
                        ['emoji' => '📦'],
                    ],
                ],
            ]),
            'https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        $handled = $this->service()->handleIncoming('100', [
            'text' => '😀✨',
            'entities' => [
                ['type' => 'custom_emoji', 'offset' => 0, 'length' => 2, 'custom_emoji_id' => '111'],
                ['type' => 'custom_emoji', 'offset' => 2, 'length' => 1, 'custom_emoji_id' => '222'],
            ],
        ]);

        $this->assertTrue($handled);
        $this->assertSame(2, EmojiPackImported::query()->where('set_name', 'premium_pack')->count());
        $this->assertDatabaseHas('emoji_packs_imported', ['custom_emoji_id' => '111', 'emoji_char' => '😀']);
        $this->assertDatabaseHas('emoji_packs_imported', ['custom_emoji_id' => '222', 'emoji_char' => '✨']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'getCustomEmojiStickers'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'getStickerSet'));
    }

    public function test_custom_emoji_lookup_is_chunked_to_telegram_limit_of_two_hundred_ids(): void
    {
        Http::fake([
            'https://api.telegram.org/bottest-token/getCustomEmojiStickers' => Http::response(['ok' => true, 'result' => []]),
        ]);
        $ids = array_map(static fn (int $id): string => (string) (100000 + $id), range(1, 201));

        $result = $this->service()->importPacksFromEmojiIds($ids);

        $this->assertFalse($result['ok']);
        $requests = Http::recorded(fn ($request): bool => str_contains($request->url(), 'getCustomEmojiStickers'));
        $this->assertCount(2, $requests);
        foreach ($requests as [$request]) {
            $this->assertLessThanOrEqual(200, count($request['custom_emoji_ids']));
        }
    }

    public function test_clear_removes_only_the_premium_id_and_unknown_target_is_rejected(): void
    {
        BotEmoji::query()->create(['emoji_key' => 'clear_me', 'name' => 'Clear', 'section' => 'custom', 'emoji_char' => '⭐', 'custom_emoji_id' => '123']);
        $service = $this->service();

        $this->assertTrue($service->clear('clear_me'));
        $this->assertSame('', BotEmoji::query()->where('emoji_key', 'clear_me')->value('custom_emoji_id'));
        $this->assertFalse($service->clear('missing'));
        $this->assertFalse($service->begin('key:missing')['ok']);
    }

    public function test_assignment_can_target_a_keyboard_button_and_start_emoji(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 4]])]);
        BotButton::query()->create(['button_key' => 'menu_buy', 'default_label' => 'خرید', 'current_label' => 'خرید', 'custom_emoji_id' => '', 'emoji' => '🛒']);
        $service = $this->service();

        $buttonRequest = $service->begin('button:menu_buy');
        $this->assertTrue($buttonRequest['ok']);
        $this->assertTrue($service->handleIncoming('100', [
            'text' => '⭐',
            'entities' => [['type' => 'custom_emoji', 'offset' => 0, 'length' => 1, 'custom_emoji_id' => '777']],
        ]));
        $this->assertTrue($service->poll($buttonRequest['token'])['ready']);
        $this->assertSame('777', BotButton::query()->where('button_key', 'menu_buy')->value('custom_emoji_id'));

        $startRequest = $service->begin('start');
        $this->assertTrue($startRequest['ok']);
        $this->assertTrue($service->handleIncoming('100', [
            'text' => '👋',
            'entities' => [['type' => 'custom_emoji', 'offset' => 0, 'length' => 2, 'custom_emoji_id' => '888']],
        ]));
        $this->assertTrue($service->poll($startRequest['token'])['ready']);
        $this->assertSame('888', PanelSetting::query()->where('setting_key', 'start_emoji_custom_emoji_id')->value('setting_value'));

        $this->assertTrue($service->clearTarget('button:menu_buy'));
        $this->assertSame('', BotButton::query()->where('button_key', 'menu_buy')->value('custom_emoji_id'));
        $this->assertTrue($service->clearTarget('start'));
        $this->assertSame('', PanelSetting::query()->where('setting_key', 'start_emoji_custom_emoji_id')->value('setting_value'));
    }

    public function test_inbox_wait_delivers_an_emoji_id_once_to_the_panel(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 12]])]);
        $service = $this->service();
        $wait = $service->beginInbox();
        $this->assertTrue($wait['ok']);

        $this->assertTrue($service->handleIncoming('100', [
            'text' => '⭐',
            'entities' => [['type' => 'custom_emoji', 'offset' => 0, 'length' => 1, 'custom_emoji_id' => '987654321']],
        ]));
        $this->assertSame(['ready' => true, 'id' => '987654321', 'char' => '⭐'], $service->poll($wait['token']));
        $this->assertSame(['ready' => false, 'gone' => true], $service->poll($wait['token']));
    }

    public function test_clearing_the_inbox_target_cancels_the_pending_wait(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 13]])]);
        $service = $this->service();
        $this->assertTrue($service->beginInbox()['ok']);

        $this->assertTrue($service->clearTarget('inbox'));
        $this->assertNull($service->pending());
        $this->assertSame('', User::query()->where('chat_id', '100')->value('action'));
    }

    public function test_telegram_gateway_routes_primary_admin_custom_emoji_messages_to_assignment_service(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
        $gateway = new TelegramGateway(
            app(TelegramService::class),
            app(UserService::class),
            app(ChannelMembershipService::class),
            new HandlerRegistry(app(Container::class), []),
            app(PanelSettingsService::class),
            AdminGuard::fromConfig(),
        );

        $gateway->handle(TelegramUpdate::fromArray([
            'update_id' => 99,
            'message' => [
                'message_id' => 1,
                'from' => ['id' => 100],
                'chat' => ['id' => 100, 'type' => 'private'],
                'text' => '⭐',
                'entities' => [['type' => 'custom_emoji', 'offset' => 0, 'length' => 1, 'custom_emoji_id' => '999']],
            ],
        ]));

        Http::assertSent(fn ($request) => str_contains($request->url(), 'sendMessage')
            && str_contains((string) $request['text'], '999'));
    }

    public function test_assignment_panel_endpoints_require_an_admin_and_begin_returns_a_poll_token(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 2]])]);
        BotEmoji::query()->create(['emoji_key' => 'panel_key', 'name' => 'Panel key', 'section' => 'custom', 'emoji_char' => '⭐']);
        $admin = Admin::query()->create([
            'email' => 'emoji-admin@example.test', 'password' => 'secret-pass', 'token' => 'emoji-token',
            'chat_id' => '100', 'role' => AdminRole::Admin, 'is_primary' => true,
        ]);

        $this->postJson(route('admin.emojis.assignment.begin'), ['target' => 'key:panel_key'])->assertUnauthorized();
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.emojis.assignment.begin'), ['target' => 'key:panel_key'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('pending.target', 'key:panel_key');
    }

    public function test_primary_admin_can_start_and_cancel_the_generic_inbox_through_panel_routes(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 21]])]);
        $admin = Admin::query()->create([
            'email' => 'emoji-primary-inbox@example.test', 'password' => 'secret-pass', 'token' => 'emoji-primary-inbox-token',
            'chat_id' => '100', 'role' => AdminRole::Admin, 'is_primary' => true,
        ]);
        $this->actingAs($admin, 'admin');

        $wait = $this->postJson(route('admin.emojis.assignment.wait'))->assertOk()->assertJsonPath('ok', true);
        $token = $wait->json('token');
        $this->postJson(route('admin.emojis.assignment.status'))->assertOk()->assertJsonPath('pending.target', 'inbox');
        $this->postJson(route('admin.emojis.assignment.poll'), ['token' => $token])->assertOk()->assertJsonPath('waiting', true);
        $this->postJson(route('admin.emojis.assignment.cancel'))->assertOk()->assertJsonPath('pending', null);
        $this->postJson(route('admin.emojis.assignment.poll'), ['token' => $token])->assertOk()->assertJsonPath('gone', true);

        $text = $this->postJson(route('admin.emojis.assignment.wait'), ['mode' => 'text', 'save' => 'msg:welcome_text'])
            ->assertOk()->assertJsonPath('ok', true);
        $this->assertStringStartsWith('text:', User::query()->where('chat_id', '100')->value('action') ? json_decode((string) User::query()->where('chat_id', '100')->value('action'), true)['target'] : '');
        $this->postJson(route('admin.emojis.assignment.cancel'))->assertOk();
    }

    public function test_non_primary_admin_cannot_use_emoji_assignment_endpoints(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 3]])]);
        BotEmoji::query()->create(['emoji_key' => 'locked', 'name' => 'Locked', 'section' => 'custom', 'emoji_char' => '⭐']);
        $admin = Admin::query()->create([
            'email' => 'emoji-limited@example.test', 'password' => 'secret-pass', 'token' => 'emoji-limited-token',
            'chat_id' => '100', 'role' => AdminRole::Admin, 'permissions' => json_encode(['dashboard', 'emojis', 'buttons', 'features']),
        ]);
        $this->actingAs($admin, 'admin');

        $this->postJson(route('admin.emojis.assignment.poll'), ['token' => str_repeat('A', 32)])
            ->assertForbidden();
        $this->postJson(route('admin.emojis.assignment.status'))->assertForbidden();
        $this->postJson(route('admin.emojis.assignment.cancel'))->assertForbidden();
        $this->postJson(route('admin.emojis.assignment.preview'), ['custom_emoji_id' => '123', 'emoji_char' => '⭐'])
            ->assertForbidden();
        $this->postJson(route('admin.emojis.assignment.begin'), ['target' => 'key:locked'])->assertForbidden();
        $this->postJson(route('admin.emojis.assignment.begin'), ['target' => 'button:buy'])->assertForbidden();
        $this->postJson(route('admin.emojis.assignment.begin'), ['target' => 'start'])->assertForbidden();
        $this->postJson(route('admin.emojis.assignment.wait'), ['mode' => 'text', 'save' => 'msg:welcome_text'])->assertForbidden();
        $this->postJson(route('admin.emojis.assignment.clear'), ['emoji_key' => 'locked'])->assertForbidden();
    }

    public function test_non_primary_admin_cannot_import_a_telegram_pack(): void
    {
        $admin = Admin::query()->create([
            'email' => 'emoji-import-limited@example.test', 'password' => 'secret-pass', 'token' => 'emoji-import-limited-token',
            'chat_id' => '100', 'role' => AdminRole::Admin, 'permissions' => json_encode(['dashboard', 'emojis']),
        ]);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.emojis.import-telegram'), ['custom_emoji_ids' => ['123']])
            ->assertForbidden();
    }

    public function test_pack_import_form_is_rendered_once_outside_the_pack_rows(): void
    {
        $admin = Admin::query()->create([
            'email' => 'emoji-packs@example.test', 'password' => 'secret-pass', 'token' => 'emoji-packs-token',
            'chat_id' => '100', 'role' => AdminRole::Admin, 'is_primary' => true,
        ]);
        EmojiPackImported::query()->create(['set_name' => 'Pack One', 'custom_emoji_id' => '555', 'emoji_char' => '⭐', 'imported_at' => now()]);

        $response = $this->actingAs($admin, 'admin')->get(route('admin.emojis.index', ['section' => 'packs']))->assertOk();
        $this->assertSame(1, substr_count($response->getContent(), 'id="emoji-import-telegram-ids"'));
    }
}
