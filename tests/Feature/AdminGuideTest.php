<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\GuideItem;
use App\Services\Guide\GuideContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The guide manager: standard platform videos and links, custom entries, and
 * the upload rules legacy enforced (mp4, at most 10 MB, otherwise a link).
 */
class AdminGuideTest extends TestCase
{
    use RefreshDatabase;

    private string $tmpPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpPath = 'storage/app/_test_guides_'.uniqid();

        config([
            'connectix_bot.app_name' => 'Acme VPN',
            'connectix_bot.guides.path' => $this->tmpPath.'/guide',
            'connectix_bot.guides.custom_path' => $this->tmpPath.'/guide/custom',
        ]);

        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path($this->tmpPath));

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

    private function guideDir(): string
    {
        return base_path($this->tmpPath.'/guide');
    }

    private function customDir(): string
    {
        return base_path($this->tmpPath.'/guide/custom');
    }

    public function test_the_guide_page_lists_platforms_and_custom_items(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.guides.index'))
            ->assertOk()
            ->assertSee('android')
            ->assertSee('windows')
            ->assertSee('آموزش اختصاصی')
            ->assertSee('آموزش اتصال در اندروید')
            ->assertSee('چطور اشتراکم را تمدید کنم؟');
    }

    public function test_uploading_a_video_writes_mp4_and_drops_a_previous_link(): void
    {
        File::ensureDirectoryExists($this->guideDir());
        File::put($this->guideDir().'/android.txt', 'https://example.com');

        $video = UploadedFile::fake()->create('android.mp4', 1024, 'video/mp4');

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.guides.store'), ['guide_android_video' => $video])
            ->assertRedirect();

        $this->assertFileExists($this->guideDir().'/android.mp4');
        $this->assertFileDoesNotExist($this->guideDir().'/android.txt');
    }

    public function test_an_oversized_video_is_refused(): void
    {
        File::ensureDirectoryExists($this->guideDir());

        $video = UploadedFile::fake()->create('android.mp4', 11 * 1024, 'video/mp4');

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.guides.store'), ['guide_android_video' => $video])
            ->assertRedirect()
            ->assertSessionHas('guide_errors');

        $this->assertFileDoesNotExist($this->guideDir().'/android.mp4');
    }

    public function test_a_link_replaces_the_video_for_a_platform(): void
    {
        File::ensureDirectoryExists($this->guideDir());
        File::put($this->guideDir().'/use.mp4', 'fake-video-bytes');

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.guides.store'), ['guide_use_link' => 'https://example.com/use'])
            ->assertRedirect();

        $this->assertFileDoesNotExist($this->guideDir().'/use.mp4');
        $this->assertFileExists($this->guideDir().'/use.txt');
        $this->assertStringEqualsFile($this->guideDir().'/use.txt', 'https://example.com/use');
    }

    public function test_an_invalid_link_is_refused(): void
    {
        File::ensureDirectoryExists($this->guideDir());

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.guides.store'), ['guide_use_link' => 'not a url'])
            ->assertRedirect()
            ->assertSessionHas('guide_errors');

        $this->assertFileDoesNotExist($this->guideDir().'/use.txt');
    }

    public function test_a_custom_entry_with_a_link_is_saved_under_a_sanitised_title(): void
    {
        File::ensureDirectoryExists($this->customDir());

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.guides.store'), [
                'custom_title' => 'راهنمای اتصال V2Box',
                'custom_link' => 'https://example.com/v2box',
            ])
            ->assertRedirect();

        $this->assertFileExists($this->customDir().'/راهنمای اتصال V2Box.txt');
    }

    public function test_a_custom_entry_with_a_video_is_saved(): void
    {
        File::ensureDirectoryExists($this->customDir());

        $video = UploadedFile::fake()->create('clip.mp4', 2048, 'video/mp4');

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.guides.store'), [
                'custom_title' => 'My Guide',
                'custom_video' => $video,
            ])
            ->assertRedirect();

        $this->assertFileExists($this->customDir().'/My Guide.mp4');
    }

    public function test_a_standard_guide_can_be_deleted(): void
    {
        File::ensureDirectoryExists($this->guideDir());
        File::put($this->guideDir().'/linux.txt', 'https://example.com');

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.guides.destroy'), ['type' => 'platform', 'name' => 'linux'])
            ->assertRedirect();

        $this->assertFileDoesNotExist($this->guideDir().'/linux.txt');
    }

    public function test_a_custom_guide_can_be_deleted(): void
    {
        File::ensureDirectoryExists($this->customDir());
        File::put($this->customDir().'/My Guide.mp4', 'bytes');

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.guides.destroy'), ['type' => 'custom', 'name' => 'My Guide'])
            ->assertRedirect();

        $this->assertFileDoesNotExist($this->customDir().'/My Guide.mp4');
    }

    public function test_database_guide_defaults_are_seeded_once_without_overwriting_edits(): void
    {
        $this->assertDatabaseCount('guide_items', 8);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'guide_seeded', 'setting_value' => '1']);
        $android = GuideItem::query()->where('kind', 'guide')->where('category', 'android')->firstOrFail();
        $originalTitle = $android->title;
        $android->update(['title' => 'عنوان ویرایش‌شده']);

        $this->actingAs($this->admin(), 'admin')->get(route('admin.guides.index'))->assertOk();

        $this->assertDatabaseCount('guide_items', 8);
        $this->assertDatabaseHas('guide_items', ['id' => $android->id, 'title' => 'عنوان ویرایش‌شده']);
        $this->assertNotSame('عنوان ویرایش‌شده', $originalTitle);
    }

    public function test_deleted_seed_content_is_not_recreated_on_later_requests(): void
    {
        DB::table('guide_items')->delete();

        $this->actingAs($this->admin(), 'admin')->get(route('admin.guides.index'))->assertOk();

        $this->assertDatabaseCount('guide_items', 0);
    }

    public function test_database_guide_crud_toggle_ordering_and_glass_buttons(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'admin')->post(route('admin.guides.content.store'), [
            'kind' => 'guide',
            'category' => 'other',
            'title' => 'راهنمای سفارشی',
            'body' => '<b>متن امن</b>',
            'dl_os' => 'linux',
            'icon_id' => '123456',
            'sort_order' => '7',
            'is_active' => '1',
            'rows_json' => '[[{"text":"ویدیو","url":"https://example.com/video","color":"success"}]]',
        ])->assertRedirect(route('admin.guides.index'));

        $item = GuideItem::query()->where('title', 'راهنمای سفارشی')->firstOrFail();
        $this->assertSame('other', $item->category);
        $this->assertSame(7, $item->sort_order);
        $this->assertSame('123456', $item->icon_id);
        $this->assertSame('https://example.com/video', $item->buttons_json[0][0]['url']);

        $this->actingAs($admin, 'admin')->post(route('admin.guides.content.toggle'), ['id' => $item->id])->assertRedirect();
        $this->assertDatabaseHas('guide_items', ['id' => $item->id, 'is_active' => 0]);
        $this->assertSame([], app(GuideContentService::class)->items('guide', 'other'));

        $this->actingAs($admin, 'admin')->post(route('admin.guides.content.destroy'), ['id' => $item->id])->assertRedirect();
        $this->assertDatabaseMissing('guide_items', ['id' => $item->id]);
    }

    public function test_database_guide_html_rejects_unsafe_tags_and_attributes(): void
    {
        $this->assertNotNull(GuideContentService::validateHtml('<script>alert(1)</script>'));
        $this->assertNotNull(GuideContentService::validateHtml('<a href="https://example.com" onclick="alert(1)">link</a>'));
        $this->assertNotNull(GuideContentService::validateHtml('<a href="https://bad host">link</a>'));
        $this->assertNotNull(GuideContentService::validateHtml('<b>unclosed'));
        $this->assertNull(GuideContentService::validateHtml('<b>safe</b> &amp; <a href="https://example.com">link</a>'));
    }

    public function test_database_guide_controller_rejects_unsafe_html(): void
    {
        $this->actingAs($this->admin(), 'admin')->post(route('admin.guides.content.store'), [
            'kind' => 'faq',
            'title' => 'سؤال',
            'body' => '<script>alert(1)</script>',
            'sort_order' => '1',
            'rows_json' => '[]',
        ])->assertSessionHasErrors('body');
    }
}
