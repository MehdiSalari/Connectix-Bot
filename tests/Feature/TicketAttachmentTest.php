<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Support\TicketAttachmentService;
use App\Services\User\UserStateService;
use App\Telegram\Handlers\TicketHandler;
use App\Telegram\TelegramUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class TicketAttachmentTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = '553';

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-token']);
        Http::preventStrayRequests();
        Storage::fake('local');
    }

    private function ticket(string $owner = self::OWNER): Ticket
    {
        return Ticket::query()->create([
            'ticket_number' => 'TK-'.str_pad((string) (Ticket::query()->count() + 1), 6, '0', STR_PAD_LEFT),
            'chat_id' => $owner,
            'subject' => 'Attachment test',
            'department' => 'پشتیبانی عمومی',
            'status' => 'OPEN',
            'priority' => 'MEDIUM',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function storedPdf(): array
    {
        $metadata = $this->app->make(TicketAttachmentService::class)->storeUpload(
            UploadedFile::fake()->createWithContent('report.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF"),
        );

        return $metadata;
    }

    public function test_telegram_document_is_downloaded_validated_and_saved_on_private_disk(): void
    {
        $pdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF";
        Http::fake([
            'https://api.telegram.org/bottest-token/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'documents/report.pdf']]),
            'https://api.telegram.org/file/bottest-token/documents/report.pdf' => Http::response($pdf),
        ]);

        $metadata = $this->app->make(TicketAttachmentService::class)->ingestTelegram([
            'document' => ['file_id' => 'tg-file-1', 'file_name' => 'report.pdf', 'file_size' => strlen($pdf)],
        ]);

        $this->assertSame('document', $metadata['type']);
        $this->assertSame('application/pdf', $metadata['mime']);
        $this->assertSame('report.pdf', $metadata['name']);
        Storage::disk('local')->assertExists($metadata['path']);
        $this->assertStringNotContainsString('test-token', $metadata['path']);
    }

    public function test_telegram_photo_and_voice_are_ingested_with_their_media_types(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j8XcAAAAASUVORK5CYII=');
        $ogg = "OggS\x00\x02\x00\x00\x00\x00\x00\x00\x00\x00".str_repeat("\x00", 32);
        Http::fake([
            'https://api.telegram.org/bottest-token/getFile' => Http::sequence()
                ->push(['ok' => true, 'result' => ['file_path' => 'photos/image.png']])
                ->push(['ok' => true, 'result' => ['file_path' => 'voice/note.ogg']]),
            'https://api.telegram.org/file/bottest-token/photos/image.png' => Http::response($png),
            'https://api.telegram.org/file/bottest-token/voice/note.ogg' => Http::response($ogg),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 99]]),
        ]);

        $service = $this->app->make(TicketAttachmentService::class);
        $photo = $service->ingestTelegram(['photo' => [['file_id' => 'photo-file']]]);
        $voice = $service->ingestTelegram(['voice' => ['file_id' => 'voice-file']]);

        $this->assertSame('photo', $photo['type']);
        $this->assertSame('image/png', $photo['mime']);
        $this->assertSame('voice', $voice['type']);
        $this->assertContains($voice['mime'], ['audio/ogg', 'application/ogg']);
        Storage::disk('local')->assertExists($photo['path']);
        Storage::disk('local')->assertExists($voice['path']);
        $service->relay('10', $photo);
        $service->relay('10', $voice);
        $urls = array_map(fn ($pair): string => $pair[0]->url(), Http::recorded()->all());
        $this->assertContains('https://api.telegram.org/bottest-token/sendPhoto', $urls);
        $this->assertContains('https://api.telegram.org/bottest-token/sendVoice', $urls);
    }

    public function test_telegram_file_path_traversal_and_unsupported_content_are_rejected(): void
    {
        Http::fake([
            'https://api.telegram.org/bottest-token/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => '../config.php']]),
        ]);
        try {
            $this->app->make(TicketAttachmentService::class)->ingestTelegram([
                'document' => ['file_id' => 'tg-file-2', 'file_name' => 'x.pdf'],
            ]);
            $this->fail('Traversal path must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('مسیر فایل', $exception->getMessage());
        }

        Http::fake([
            'https://api.telegram.org/bottest-token/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'documents/payload.bin']]),
            'https://api.telegram.org/file/bottest-token/documents/payload.bin' => Http::response("MZ\x00\x01executable"),
        ]);
        $this->expectException(RuntimeException::class);
        $this->app->make(TicketAttachmentService::class)->ingestTelegram([
            'document' => ['file_id' => 'tg-file-3', 'file_name' => 'payload.exe'],
        ]);
    }

    public function test_oversized_telegram_media_and_unsupported_panel_uploads_are_rejected_before_storage(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['file_path' => 'documents/large.pdf']])]);
        try {
            $this->app->make(TicketAttachmentService::class)->ingestTelegram([
                'document' => ['file_id' => 'too-large', 'file_size' => TicketAttachmentService::MAX_TELEGRAM_BYTES + 1],
            ]);
            $this->fail('Oversized Telegram media must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('حجم پیوست', $exception->getMessage());
        }
        $this->assertFalse(collect(Http::recorded())->contains(fn ($pair): bool => str_contains($pair[0]->url(), '/getFile')));

        try {
            $this->app->make(TicketAttachmentService::class)->storeUpload(
                UploadedFile::fake()->createWithContent('script.php', '<?php echo "no";'),
            );
            $this->fail('Unsupported panel MIME must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('نوع فایل', $exception->getMessage());
        }
        $this->assertSame([], Storage::disk('local')->allFiles('ticket-attachments'));
    }

    public function test_uploaded_filename_is_sanitized_before_storage_and_download(): void
    {
        $metadata = $this->app->make(TicketAttachmentService::class)->storeUpload(
            UploadedFile::fake()->createWithContent("..\\..\\evil\r\nX-Injected: yes.pdf", "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF"),
        );

        $this->assertStringNotContainsString('/', $metadata['name']);
        $this->assertStringNotContainsString('\\', $metadata['name']);
        $this->assertStringNotContainsString("\r", $metadata['name']);
        $this->assertStringNotContainsString("\n", $metadata['name']);
    }

    public function test_staff_can_download_an_attachment_but_message_ticket_mismatch_is_hidden(): void
    {
        $admin = Admin::query()->create([
            'email' => 'staff@example.test', 'password' => 'secret-pass', 'token' => 'panel-token',
            'chat_id' => '10', 'role' => AdminRole::Editor,
        ]);
        $ticket = $this->ticket();
        $metadata = $this->storedPdf();
        $message = $ticket->messages()->create([
            'sender_type' => 'USER', 'sender_id' => self::OWNER, 'sender_name' => 'Owner',
            'message' => 'See attached', 'attachment' => json_encode($metadata), 'is_read' => false, 'created_at' => now(),
        ]);
        $other = $this->ticket('777');

        $response = $this->actingAs($admin, 'admin')
            ->get(route('admin.tickets.attachment', [$ticket, $message]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Content-Disposition');
        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF", $response->streamedContent());

        $this->actingAs($admin, 'admin')
            ->get(route('admin.tickets.attachment', [$other, $message]))
            ->assertNotFound();
    }

    public function test_legacy_v8_telegram_file_id_is_materialized_on_authenticated_download(): void
    {
        $admin = Admin::query()->create([
            'email' => 'legacy-staff@example.test', 'password' => 'secret-pass', 'token' => 'panel-token',
            'chat_id' => '10', 'role' => AdminRole::Editor,
        ]);
        $ticket = $this->ticket();
        $message = $ticket->messages()->create([
            'sender_type' => 'USER', 'sender_id' => self::OWNER, 'sender_name' => 'Owner',
            'message' => 'Legacy photo', 'attachment' => json_encode(['type' => 'photo', 'file_id' => 'legacy-photo-id']),
            'is_read' => false, 'created_at' => now(),
        ]);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j8XcAAAAASUVORK5CYII=');
        Http::fake([
            'https://api.telegram.org/bottest-token/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/legacy.png']]),
            'https://api.telegram.org/file/bottest-token/photos/legacy.png' => Http::response($png),
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.tickets.attachment', [$ticket, $message]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        $metadata = $this->app->make(TicketAttachmentService::class)->metadata($message->fresh()->attachment);
        $this->assertSame('photo', $metadata['type']);
        Storage::disk('local')->assertExists($metadata['path']);
    }

    public function test_only_the_ticket_owner_with_valid_webapp_identity_can_download(): void
    {
        $ticket = $this->ticket();
        $metadata = $this->storedPdf();
        $message = $ticket->messages()->create([
            'sender_type' => 'USER', 'sender_id' => self::OWNER, 'sender_name' => 'Owner',
            'message' => 'See attached', 'attachment' => json_encode($metadata), 'is_read' => false, 'created_at' => now(),
        ]);

        $this->post(route('api.webapp.ticket-attachment', [$ticket, $message]), [])->assertForbidden();
        $this->post(route('api.webapp.ticket-attachment', [$ticket, $message]), ['initData' => $this->initData(777)])->assertForbidden();
        $this->post(route('api.webapp.ticket-attachment', [$ticket, $message]), ['initData' => $this->initData((int) self::OWNER)])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition');
    }

    public function test_metadata_cannot_turn_a_database_value_into_an_arbitrary_file_path(): void
    {
        $ticket = $this->ticket();
        $message = $ticket->messages()->create([
            'sender_type' => 'USER', 'message' => 'bad path',
            'attachment' => json_encode(['disk' => 'local', 'path' => 'ticket-attachments/../../.env', 'type' => 'document', 'mime' => 'text/plain', 'name' => '.env']),
            'is_read' => false, 'created_at' => now(),
        ]);
        $admin = Admin::query()->create([
            'email' => 'admin@example.test', 'password' => 'secret-pass', 'token' => 'panel-token', 'chat_id' => '10', 'role' => AdminRole::Admin,
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.tickets.attachment', [$ticket, $message]))
            ->assertNotFound();
    }

    public function test_admin_upload_is_stored_privately_and_relayed_to_the_ticket_owner(): void
    {
        config(['connectix_bot.admin_ids' => ['10']]);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 99]])]);
        $admin = Admin::query()->create([
            'email' => 'reply-admin@example.test', 'password' => 'secret-pass', 'token' => 'panel-token',
            'chat_id' => '10', 'role' => AdminRole::Admin,
        ]);
        $ticket = $this->ticket();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.tickets.reply', $ticket), [
                'message' => 'فایل بررسی شد',
                'attachment' => UploadedFile::fake()->createWithContent('review.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF"),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $message = $ticket->messages()->firstOrFail();
        $metadata = $this->app->make(TicketAttachmentService::class)->metadata($message->attachment);
        $this->assertSame('document', $metadata['type']);
        Storage::disk('local')->assertExists($metadata['path']);
        $this->assertTrue(collect(Http::recorded())->contains(fn ($pair): bool => str_contains($pair[0]->url(), '/sendDocument')),
            implode(' | ', array_map(fn ($pair): string => $pair[0]->url(), Http::recorded()->all())));
    }

    public function test_ticket_handler_ingests_document_media_and_relays_it_to_staff(): void
    {
        config(['connectix_bot.admin_ids' => ['10']]);
        Http::fake([
            'https://api.telegram.org/bottest-token/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'documents/problem.pdf']]),
            'https://api.telegram.org/file/bottest-token/documents/problem.pdf' => Http::response("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF"),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 99]]),
        ]);
        $user = User::query()->create(['chat_id' => self::OWNER, 'telegram_id' => self::OWNER, 'name' => 'Owner', 'test' => false]);
        $this->app->make(UserStateService::class)->set($user, ['action' => 'ticket_new']);
        $update = TelegramUpdate::fromArray([
            'update_id' => 22,
            'message' => [
                'message_id' => 23,
                'from' => ['id' => (int) self::OWNER, 'first_name' => 'Owner'],
                'chat' => ['id' => (int) self::OWNER, 'type' => 'private'],
                'caption' => 'گزارش خطا',
                'document' => ['file_id' => 'telegram-doc-id', 'file_name' => 'problem.pdf', 'file_size' => 38],
            ],
        ]);
        $handler = $this->app->make(TicketHandler::class);

        $this->assertTrue($handler->supports($update, $user));
        $handler->handle($update, $user);

        $ticket = Ticket::query()->firstOrFail();
        $message = $ticket->messages()->firstOrFail();
        $this->assertSame('گزارش خطا', $message->message);
        $this->assertSame('document', $this->app->make(TicketAttachmentService::class)->metadata($message->attachment)['type']);
        $this->assertTrue(collect(Http::recorded())->contains(fn ($pair): bool => str_contains($pair[0]->url(), '/sendDocument')),
            implode(' | ', array_map(fn ($pair): string => $pair[0]->url(), Http::recorded()->all())));
    }

    public function test_unsolicited_media_is_not_claimed_or_downloaded(): void
    {
        $user = User::query()->create(['chat_id' => self::OWNER, 'telegram_id' => self::OWNER, 'name' => 'Owner', 'test' => false]);
        $update = TelegramUpdate::fromArray(['message' => [
            'from' => ['id' => (int) self::OWNER],
            'chat' => ['id' => (int) self::OWNER, 'type' => 'private'],
            'document' => ['file_id' => 'unsolicited-file'],
        ]]);
        $handler = $this->app->make(TicketHandler::class);

        $this->assertFalse($handler->supports($update, $user));
        $this->assertSame([], Http::recorded()->all());
        $this->assertSame([], Storage::disk('local')->allFiles('ticket-attachments'));
    }

    public function test_non_admin_cannot_download_media_while_an_admin_reply_state_is_armed(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
        $user = User::query()->create(['chat_id' => self::OWNER, 'telegram_id' => self::OWNER, 'name' => 'Owner', 'test' => false]);
        $this->app->make(UserStateService::class)->set($user, ['action' => 'admin_reply', 'ticket_id' => 1]);
        $update = TelegramUpdate::fromArray(['message' => [
            'from' => ['id' => (int) self::OWNER],
            'chat' => ['id' => (int) self::OWNER, 'type' => 'private'],
            'document' => ['file_id' => 'forbidden-file'],
        ]]);
        $handler = $this->app->make(TicketHandler::class);

        $this->assertTrue($handler->supports($update, $user));
        $handler->handle($update, $user);

        $this->assertFalse(collect(Http::recorded())->contains(fn ($pair): bool => str_contains($pair[0]->url(), '/getFile')));
        $this->assertSame([], Storage::disk('local')->allFiles('ticket-attachments'));
    }

    private function initData(int $userId): string
    {
        $fields = [
            'auth_date' => (string) time(),
            'user' => json_encode(['id' => $userId, 'first_name' => 'Test'], JSON_UNESCAPED_SLASHES),
        ];
        ksort($fields);
        $check = implode("\n", array_map(fn ($key, $value): string => $key.'='.$value, array_keys($fields), array_values($fields)));
        $secret = hash_hmac('sha256', 'test-token', 'WebAppData', true);
        $fields['hash'] = hash_hmac('sha256', $check, $secret);

        return http_build_query($fields);
    }
}
