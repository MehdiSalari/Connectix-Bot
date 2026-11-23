<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Panel\PanelSettingsService;
use App\Services\Telegram\AdminGuard;
use App\Services\Telegram\ChannelMembershipService;
use App\Services\Telegram\TelegramGateway;
use App\Services\Telegram\TelegramService;
use App\Services\User\UserService;
use App\Telegram\Contracts\UpdateHandler;
use App\Telegram\HandlerRegistry;
use App\Telegram\Handlers\StartHandler;
use App\Telegram\TelegramUpdate;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The dispatch pipeline, in the order legacy applied it: bot active, channel
 * gate, user sync, handler.
 */
class TelegramGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Without a token TelegramService refuses to issue a request at all, so
        // the HTTP fakes below would never see anything.
        config(['connectix_bot.telegram.token' => 'test-token']);

        // The handler doubles share one counter across the suite.
        HandlingHandler::$calls = 0;

        // A pattern that silently fails to match would otherwise be answered
        // with an empty 200 and hide the real cause of a broken test.
        Http::preventStrayRequests();
    }

    /**
     * Register every HTTP stub the gateway can reach, in one call.
     *
     * Http::fake() merges stubs instead of replacing them and resolves the
     * first match wins, so registering a generic Bot API stub in setUp() and a
     * specific one later would let the generic shadow it. Each test therefore
     * declares the whole set exactly once.
     *
     * @param  array<string, mixed>  $telegramOverrides  Must come first so a
     *                                                   specific pattern wins.
     */
    private function fakeHttp(array $telegramOverrides = [], bool $withProfile = true): void
    {
        $stubs = $telegramOverrides;

        $stubs['https://t.me/*'] = $withProfile
            ? Http::response(
                '<html><head><meta property="og:image" content="https://t.me/i/userpic/320/ali.jpg">'
                .'</head><body><div class="tgme_page_title"><span dir="auto">Ali R</span></div></body></html>',
                200,
            )
            : Http::response('<html></html>', 200);

        // The catch-all must not overwrite a test that speaks for the whole
        // Bot API, e.g. the one that simulates an outage.
        if (! array_key_exists('https://api.telegram.org/*', $stubs)) {
            $stubs['https://api.telegram.org/*'] = Http::response(['ok' => true, 'result' => true], 200);
        }

        // v8 bot branding/channel configuration is local; only Telegram API
        // calls are stubbed here.
        config([
            'connectix_bot.app_name' => 'Acme',
            'connectix_bot.channel_telegram' => '@acme_channel',
            'connectix_bot.telegram_channel_id' => '-100123',
        ]);

        Http::fake($stubs);
    }

    /**
     * @param  array<int, class-string<UpdateHandler>>  $handlers
     */
    private function gateway(array $handlers = []): TelegramGateway
    {
        $registry = new HandlerRegistry($this->app->make(Container::class), $handlers);

        return new TelegramGateway(
            $this->app->make(TelegramService::class),
            $this->app->make(UserService::class),
            $this->app->make(ChannelMembershipService::class),
            $registry,
            $this->app->make(PanelSettingsService::class),
            $this->app->make(AdminGuard::class),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function startUpdate(int $chatId = 555): array
    {
        return [
            'update_id' => 1,
            'message' => [
                'message_id' => 1,
                'from' => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'Ali'],
                'chat' => ['id' => $chatId, 'first_name' => 'Ali', 'username' => 'ali'],
                'text' => '/start',
            ],
        ];
    }

    public function test_it_creates_the_user_and_wallet_on_first_contact(): void
    {
        config(['connectix_bot.active' => true, 'connectix_bot.force_channel_join' => false]);
        $this->fakeHttp();

        $this->gateway([AlwaysHandles::class])->handle(TelegramUpdate::fromArray($this->startUpdate()));

        $user = User::query()->where('chat_id', '555')->first();

        $this->assertNotNull($user);
        $this->assertSame('ali', $user->telegram_id);
        $this->assertSame('Ali R', $user->name, 'the display name must come from the scraped profile');
        $this->assertSame('https://t.me/i/userpic/320/ali.jpg', $user->avatar);
        $this->assertDatabaseHas('wallets', ['chat_id' => '555', 'balance' => '0']);
    }

    public function test_it_dispatches_to_the_first_supporting_handler(): void
    {
        config(['connectix_bot.active' => true, 'connectix_bot.force_channel_join' => false]);
        $this->fakeHttp();

        $this->gateway([NeverHandles::class, AlwaysHandles::class])
            ->handle(TelegramUpdate::fromArray($this->startUpdate()));

        $this->assertSame(1, HandlingHandler::$calls, 'only the first matching handler may run');
    }

    /**
     * A mid-flow update must keep its state: legacy cleared only inside the
     * `/start` and menu branches (bot.php:104/390/400), never in the code
     * path every update travelled through.
     */
    public function test_it_keeps_the_conversation_state_across_updates(): void
    {
        config(['connectix_bot.active' => true, 'connectix_bot.force_channel_join' => false]);

        $this->fakeHttp();

        $user = User::query()->create(['chat_id' => '555']);
        $user->forceFill(['action' => json_encode(['action' => 'buy', 'plan' => '99'])])->save();

        $this->gateway([AlwaysHandles::class])->handle(TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => [
                'message_id' => 1,
                'from' => ['id' => 555, 'is_bot' => false, 'first_name' => 'Ali'],
                'chat' => ['id' => 555, 'first_name' => 'Ali', 'username' => 'ali'],
                'text' => '4321',
            ],
        ]));

        $this->assertDatabaseHas('users', [
            'chat_id' => '555',
            'action' => json_encode(['action' => 'buy', 'plan' => '99']),
        ]);
    }

    /**
     * The clear still happens where legacy put it: inside the `/start`
     * branch itself (bot.php:104), before the welcome message goes out.
     */
    public function test_the_start_branch_clears_the_conversation_state(): void
    {
        config(['connectix_bot.active' => true, 'connectix_bot.force_channel_join' => false]);

        $this->fakeHttp();

        $user = User::query()->create(['chat_id' => '555']);
        $user->forceFill(['action' => json_encode(['action' => 'buy', 'plan' => '99'])])->save();

        $this->gateway([StartHandler::class])->handle(TelegramUpdate::fromArray($this->startUpdate()));

        $this->assertDatabaseHas('users', ['chat_id' => '555', 'action' => null]);
    }

    public function test_an_inactive_bot_refuses_the_user(): void
    {
        config(['connectix_bot.active' => false, 'connectix_bot.force_channel_join' => false]);
        $this->fakeHttp();

        $this->gateway([AlwaysHandles::class])->handle(TelegramUpdate::fromArray($this->startUpdate()));

        $this->assertSame(0, HandlingHandler::$calls);
        $this->assertDatabaseMissing('users', ['chat_id' => '555']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'sendMessage')
            && $request['text'] === 'ربات موقتاً غیرفعال است 💤');
    }

    /**
     * The switch mutes users, not the people who flip it: legacy checked
     * `!$isBotActive && !$isAdminRequest` at bot.php:81-83, so an
     * administrator could always reach the bot after turning it off.
     */
    public function test_an_admin_is_served_while_the_bot_is_inactive(): void
    {
        config(['connectix_bot.active' => false, 'connectix_bot.force_channel_join' => false]);
        config(['connectix_bot.admin_ids' => ['555']]);
        $this->fakeHttp();

        $this->gateway([AlwaysHandles::class])->handle(TelegramUpdate::fromArray($this->startUpdate()));

        $this->assertSame(1, HandlingHandler::$calls);
        $this->assertDatabaseHas('users', ['chat_id' => '555']);
    }

    /**
     * The same bypass must not leak to everyone else: a stranger stays
     * refused even when the id list is configured.
     */
    public function test_a_non_admin_is_still_refused_when_the_bot_is_inactive(): void
    {
        config(['connectix_bot.active' => false, 'connectix_bot.force_channel_join' => false]);
        config(['connectix_bot.admin_ids' => ['999']]);
        $this->fakeHttp();

        $this->gateway([AlwaysHandles::class])->handle(TelegramUpdate::fromArray($this->startUpdate()));

        $this->assertSame(0, HandlingHandler::$calls);
        $this->assertDatabaseMissing('users', ['chat_id' => '555']);
    }

    public function test_the_channel_gate_blocks_a_user_who_has_not_joined(): void
    {
        config(['connectix_bot.active' => true, 'connectix_bot.force_channel_join' => true]);
        config(['connectix_bot.telegram_channel_id' => '-100123']);

        $this->fakeHttp([
            'https://api.telegram.org/*getChatMember*' => Http::response([
                'ok' => true,
                'result' => ['status' => 'left'],
            ], 200),
        ], withProfile: false);

        $this->gateway([AlwaysHandles::class])->handle(TelegramUpdate::fromArray($this->startUpdate()));

        $this->assertSame(0, HandlingHandler::$calls);
        $this->assertDatabaseMissing('users', ['chat_id' => '555']);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'sendMessage')
            && str_contains($request['text'], 'عضو کانال اطلاع رسانی شوید'));

        Http::assertSent(fn ($request) => str_contains($request->url(), 'sendMessage')
            && str_contains((string) $request['reply_markup'], '✅ | بررسی عضویت')
            && str_contains((string) $request['reply_markup'], 'main_menu')
            && str_contains((string) $request['reply_markup'], '🔗 | عضویت در کانال'));
    }

    public function test_the_channel_gate_lets_a_member_through(): void
    {
        config(['connectix_bot.active' => true, 'connectix_bot.force_channel_join' => true]);
        config(['connectix_bot.telegram_channel_id' => '-100123']);

        $this->fakeHttp([
            'https://api.telegram.org/*getChatMember*' => Http::response([
                'ok' => true,
                'result' => ['status' => 'member'],
            ], 200),
        ], withProfile: false);

        $this->gateway([AlwaysHandles::class])->handle(TelegramUpdate::fromArray($this->startUpdate()));

        $this->assertTrue(
            User::query()->where('chat_id', '555')->exists(),
            'the gate must let the user through to the sync step'
        );
        $this->assertSame(1, HandlingHandler::$calls);
    }

    public function test_the_channel_gate_lets_a_restricted_user_through_when_telegram_says_they_are_still_a_member(): void
    {
        config(['connectix_bot.active' => true, 'connectix_bot.force_channel_join' => true]);
        config(['connectix_bot.telegram_channel_id' => '-100123']);

        $this->fakeHttp([
            'https://api.telegram.org/*getChatMember*' => Http::response([
                'ok' => true,
                'result' => ['status' => 'restricted', 'is_member' => true],
            ], 200),
        ], withProfile: false);

        $this->gateway([AlwaysHandles::class])->handle(TelegramUpdate::fromArray($this->startUpdate()));

        $this->assertDatabaseHas('users', ['chat_id' => '555']);
        $this->assertSame(1, HandlingHandler::$calls);
    }

    public function test_the_channel_gate_still_blocks_a_restricted_user_who_is_not_a_member(): void
    {
        config(['connectix_bot.active' => true, 'connectix_bot.force_channel_join' => true]);
        config(['connectix_bot.telegram_channel_id' => '-100123']);

        $this->fakeHttp([
            'https://api.telegram.org/*getChatMember*' => Http::response([
                'ok' => true,
                'result' => ['status' => 'restricted', 'is_member' => false],
            ], 200),
        ], withProfile: false);

        $this->gateway([AlwaysHandles::class])->handle(TelegramUpdate::fromArray($this->startUpdate()));

        $this->assertDatabaseMissing('users', ['chat_id' => '555']);
        $this->assertSame(0, HandlingHandler::$calls);
    }

    /**
     * A Telegram outage must not lock every user out of the bot.
     */
    public function test_the_channel_gate_fails_open_when_telegram_is_unreachable(): void
    {
        config(['connectix_bot.active' => true, 'connectix_bot.force_channel_join' => true]);
        config(['connectix_bot.telegram_channel_id' => '-100123']);

        $this->fakeHttp([
            'https://api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'boom'], 500),
        ], withProfile: false);

        $this->gateway([AlwaysHandles::class])->handle(TelegramUpdate::fromArray($this->startUpdate()));

        $this->assertSame(1, HandlingHandler::$calls);
    }

    public function test_an_unclaimed_update_answers_the_callback_so_the_button_stops_spinning(): void
    {
        config(['connectix_bot.active' => true, 'connectix_bot.force_channel_join' => false]);
        $this->fakeHttp();

        $update = TelegramUpdate::fromArray([
            'update_id' => 2,
            'callback_query' => [
                'id' => 'cb-1',
                'from' => ['id' => 555, 'is_bot' => false],
                'message' => ['message_id' => 3, 'chat' => ['id' => 555]],
                'data' => 'nothing_handles_this',
            ],
        ]);

        $this->gateway()->handle($update);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'answerCallbackQuery')
            && $request['callback_query_id'] === 'cb-1');
    }

    public function test_unknown_private_text_installs_the_legacy_replacement_keyboard_once_and_shows_a_hint(): void
    {
        config(['connectix_bot.active' => true, 'connectix_bot.force_channel_join' => false]);
        $this->fakeHttp();
        $update = TelegramUpdate::fromArray([
            'update_id' => 4,
            'message' => [
                'message_id' => 10,
                'from' => ['id' => 555, 'is_bot' => false, 'first_name' => 'Ali'],
                'chat' => ['id' => 555, 'type' => 'private', 'first_name' => 'Ali', 'username' => 'ali'],
                'text' => 'Old keyboard button',
            ],
        ]);

        $this->gateway()->handle($update);
        $this->gateway()->handle(TelegramUpdate::fromArray(array_replace_recursive($update->toArray(), ['update_id' => 5])));

        $this->assertDatabaseHas('reply_kb_state', ['chat_id' => '555']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'sendMessage')
            && is_array($request->data()['reply_markup'] ?? null)
            && isset($request->data()['reply_markup']['keyboard'][0][0]['text'])
            && $request->data()['reply_markup']['keyboard'][0][0]['text'] === 'شروع مجدد');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'sendMessage')
            && str_contains((string) $request['text'], 'دستور یا دکمه انتخاب‌شده معتبر نیست'));
        $keyboardMessages = Http::recorded()->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'sendMessage')
            && is_array($pair[0]->data()['reply_markup'] ?? null)
            && isset($pair[0]->data()['reply_markup']['keyboard']));
        $this->assertCount(1, $keyboardMessages);
    }

    public function test_a_throwing_handler_is_contained_and_the_user_is_told(): void
    {
        config(['connectix_bot.active' => true, 'connectix_bot.force_channel_join' => false]);
        $this->fakeHttp();

        $this->gateway([ExplodingHandler::class])->handle(TelegramUpdate::fromArray($this->startUpdate()));

        Http::assertSent(fn ($request) => str_contains($request->url(), 'sendMessage')
            && str_contains($request['text'], 'خطایی رخ داد'));
    }

    public function test_an_update_without_a_chat_is_ignored(): void
    {
        config(['connectix_bot.active' => true, 'connectix_bot.force_channel_join' => false]);
        $this->fakeHttp();

        $this->gateway([AlwaysHandles::class])->handle(TelegramUpdate::fromArray(['update_id' => 3]));

        $this->assertSame(0, HandlingHandler::$calls);
        Http::assertNothingSent();
    }

    public function test_the_admin_guard_matches_the_legacy_string_comparison(): void
    {
        config(['connectix_bot.admin_ids' => ['100', '200']]);

        $guard = AdminGuard::fromConfig();

        $this->assertTrue($guard->isAdmin(100));
        $this->assertTrue($guard->isAdmin('200'));
        $this->assertFalse($guard->isAdmin(300));
        $this->assertFalse($guard->isAdmin(null));
    }
}

/**
 * Shared counter for the test doubles below.
 */
abstract class HandlingHandler implements UpdateHandler
{
    public static int $calls = 0;

    public function handle(TelegramUpdate $update, User $user): void
    {
        static::$calls++;
    }
}

class AlwaysHandles extends HandlingHandler
{
    public function supports(TelegramUpdate $update, User $user): bool
    {
        return true;
    }
}

class NeverHandles extends HandlingHandler
{
    public function supports(TelegramUpdate $update, User $user): bool
    {
        return false;
    }
}

class ExplodingHandler extends HandlingHandler
{
    public function supports(TelegramUpdate $update, User $user): bool
    {
        return true;
    }

    public function handle(TelegramUpdate $update, User $user): void
    {
        throw new \RuntimeException('handler exploded');
    }
}
