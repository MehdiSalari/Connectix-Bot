<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Bundle;
use App\Models\LocalPlan;
use App\Models\Panel;
use App\Services\Panels\BundleService;
use App\Services\Panels\Drivers\PanelDriverException;
use App\Services\Panels\Drivers\PanelLifecycleDriverInterface;
use App\Services\Panels\PanelNodeService;
use App\Services\Panels\PlanPanelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class BundleLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_builds_one_remote_member_on_every_mapped_panel(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $primaryDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $secondaryDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $username = Mockery::on(static fn (string $value): bool => preg_match('/^u[a-z0-9]{8}$/', $value) === 1);
        $primaryDriver->shouldReceive('create')->once()->with($username, 30, 10.0, 2, '(2x) 10GB-30D Gold')->andReturn('remote-primary');
        $secondaryDriver->shouldReceive('create')->once()->with($username, 30, 10.0, 2, '(2x) 10GB-30D Gold')->andReturn('remote-secondary');
        $panels->shouldReceive('accountDriver')->with((int) $primary->id)->twice()->andReturn($primaryDriver);
        $panels->shouldReceive('accountDriver')->with((int) $secondary->id)->twice()->andReturn($secondaryDriver);

        $result = (new BundleService($panels, $mapping))->create('L'.$plan->id, '555', 123);

        $this->assertSame(['client_id' => 'BN1'], $result);
        $this->assertDatabaseHas('bundles', ['id' => 1, 'chat_id' => '555', 'payment_id' => 123, 'status' => 'active']);
        $this->assertDatabaseHas('bundle_members', ['bundle_id' => 1, 'panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok']);
        $this->assertDatabaseHas('bundle_members', ['bundle_id' => 1, 'panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok']);
        $this->assertSame($result, (new BundleService($panels, $mapping))->create('L'.$plan->id, '555', 123));
    }

    public function test_ambiguous_create_on_a_later_panel_freezes_bundle_and_never_retries_it(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $primaryDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $secondaryDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $primaryDriver->shouldReceive('create')->once()->andReturn('remote-primary');
        $secondaryDriver->shouldReceive('create')->once()->andThrow(new PanelDriverException('timeout', 0, true));
        $panels->shouldReceive('accountDriver')->with((int) $primary->id)->twice()->andReturn($primaryDriver);
        $panels->shouldReceive('accountDriver')->with((int) $secondary->id)->twice()->andReturn($secondaryDriver);

        try {
            (new BundleService($panels, $mapping))->create('L'.$plan->id, '555', 456);
            $this->fail('An ambiguous remote create must not be reported as a successful bundle.');
        } catch (PanelDriverException $exception) {
            $this->assertTrue($exception->ambiguous);
        }

        $this->assertDatabaseHas('bundles', ['id' => 1, 'payment_id' => 456, 'status' => 'manual_review']);
        $this->assertDatabaseHas('bundle_members', ['bundle_id' => 1, 'panel_id' => $primary->id, 'remote_key' => 'remote-primary']);
        $this->assertDatabaseHas('bundle_members', ['bundle_id' => 1, 'panel_id' => $secondary->id, 'state' => 'manual_review', 'pending_operation' => 'create']);

        try {
            (new BundleService($panels, $mapping))->create('L'.$plan->id, '555', 456);
            $this->fail('A manual-review bundle must not be provisioned again.');
        } catch (PanelDriverException $exception) {
            $this->assertTrue($exception->ambiguous);
        }

        $this->expectException(PanelDriverException::class);
        (new BundleService($panels, $mapping))->setEnabled('BN1', true);
    }

    public function test_definite_first_panel_create_rejection_discards_local_bundle_for_safe_payment_retry(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $primaryDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $primaryDriver->shouldReceive('create')->once()
            ->andThrow(new PanelDriverException('validation rejected', 422, false));
        $panels->shouldReceive('accountDriver')->with((int) $primary->id)->twice()->andReturn($primaryDriver);
        $panels->shouldReceive('accountDriver')->with((int) $secondary->id)->once()->andReturn(Mockery::mock(PanelLifecycleDriverInterface::class));

        try {
            (new BundleService($panels, $mapping))->create('L'.$plan->id, '555', 789);
            $this->fail('A definite rejection before any member is created must be retryable.');
        } catch (PanelDriverException $exception) {
            $this->assertFalse($exception->ambiguous);
            $this->assertSame(422, $exception->getCode());
        }

        $this->assertDatabaseCount('bundles', 0);
        $this->assertDatabaseCount('bundle_members', 0);
    }

    public function test_definite_rejection_after_an_earlier_remote_create_freezes_partial_bundle(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $primaryDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $secondaryDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $primaryDriver->shouldReceive('create')->once()->andReturn('remote-primary');
        $secondaryDriver->shouldReceive('create')->once()
            ->andThrow(new PanelDriverException('validation rejected', 422, false));
        $panels->shouldReceive('accountDriver')->with((int) $primary->id)->twice()->andReturn($primaryDriver);
        $panels->shouldReceive('accountDriver')->with((int) $secondary->id)->twice()->andReturn($secondaryDriver);

        try {
            (new BundleService($panels, $mapping))->create('L'.$plan->id, '555', 790);
            $this->fail('A later rejection after a remote create is a partial outcome and needs review.');
        } catch (PanelDriverException $exception) {
            $this->assertTrue($exception->ambiguous);
        }

        $this->assertDatabaseHas('bundles', ['payment_id' => 790, 'status' => 'manual_review']);
        $bundleId = (int) Bundle::query()->where('payment_id', 790)->value('id');
        $this->assertDatabaseHas('bundle_members', [
            'bundle_id' => $bundleId, 'panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok',
        ]);
    }

    public function test_subscription_endpoint_merges_only_allowlisted_panel_subscription_hosts(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $bundle = Bundle::query()->create([
            'token' => str_repeat('b', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => '(2x) 10GB-30D Gold',
            'total_bytes' => 10737418240, 'expire_ts' => time() + 86400, 'devices' => 2, 'status' => 'active',
        ]);
        $bundle->members()->create(['panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok', 'sub_url' => 'https://primary.example/sub/remote-primary']);
        $bundle->members()->create(['panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok', 'sub_url' => 'https://evil.example/sub/remote-secondary']);

        $panels->shouldReceive('getPanel')->with((int) $primary->id)->once()->andReturn([
            'id' => (int) $primary->id, 'name' => 'Primary', 'base_url' => 'https://primary.example', 'extra' => [], 'is_active' => true,
        ]);
        $panels->shouldReceive('getPanel')->with((int) $secondary->id)->once()->andReturn([
            'id' => (int) $secondary->id, 'name' => 'Secondary', 'base_url' => 'https://secondary.example', 'extra' => [], 'is_active' => true,
        ]);
        Http::fake([
            'https://primary.example/*' => Http::response(base64_encode('vless://primary-config'), 200, ['subscription-userinfo' => 'upload=100; download=200']),
            'https://evil.example/*' => Http::response('vless://must-not-fetch', 200),
        ]);

        $response = (new BundleService($panels, $mapping))->subscriptionResponse(str_repeat('b', 32));

        $this->assertSame('', $response->getContent(), 'A partial subscription must not replace the last complete merged subscription.');
        $this->assertSame('upload=0; download=300; total=10737418240; expire='.$bundle->expire_ts, $response->headers->get('subscription-userinfo'));
        Http::assertSentCount(1);
    }

    public function test_subscription_endpoint_merges_all_panel_configs_when_every_host_is_allowlisted(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $bundle = Bundle::query()->create([
            'token' => str_repeat('f', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => '(2x) 10GB-30D Gold',
            'total_bytes' => 10737418240, 'expire_ts' => time() + 86400, 'devices' => 2, 'status' => 'active',
        ]);
        $bundle->members()->create(['panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok', 'sub_url' => 'https://primary.example/sub']);
        $bundle->members()->create(['panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok', 'sub_url' => 'https://secondary.example/sub']);
        $panels->shouldReceive('getPanel')->with((int) $primary->id)->once()->andReturn([
            'id' => (int) $primary->id, 'name' => 'Primary', 'base_url' => 'https://primary.example', 'extra' => [], 'is_active' => true,
        ]);
        $panels->shouldReceive('getPanel')->with((int) $secondary->id)->once()->andReturn([
            'id' => (int) $secondary->id, 'name' => 'Secondary', 'base_url' => 'https://secondary.example', 'extra' => [], 'is_active' => true,
        ]);
        Http::fake([
            'https://primary.example/*' => Http::response(base64_encode('vless://primary-config'), 200),
            'https://secondary.example/*' => Http::response('vless://secondary-config', 200),
        ]);

        $response = (new BundleService($panels, $mapping))->subscriptionResponse(str_repeat('f', 32));
        $merged = base64_decode($response->getContent(), true);

        $this->assertIsString($merged);
        $this->assertStringContainsString('vless://primary-config#Primary', $merged);
        $this->assertStringContainsString('vless://secondary-config#Secondary', $merged);
        Http::assertSentCount(2);
    }

    public function test_renew_updates_every_existing_member_and_resets_pooled_usage(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $bundle = Bundle::query()->create([
            'token' => str_repeat('a', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => 'Old plan',
            'total_bytes' => 100, 'expire_ts' => time() + 100, 'devices' => 1, 'status' => 'active', 'used_bytes' => 90,
        ]);
        $bundle->members()->create(['panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok', 'used_bytes' => 40]);
        $bundle->members()->create(['panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok', 'used_bytes' => 50]);
        $firstDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $secondDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $firstDriver->shouldReceive('renew')->once()->with('remote-primary', 30, 10.0, 2, '(2x) 10GB-30D Gold');
        $secondDriver->shouldReceive('renew')->once()->with('remote-secondary', 30, 10.0, 2, '(2x) 10GB-30D Gold');
        $panels->shouldReceive('accountDriver')->with((int) $primary->id)->once()->andReturn($firstDriver);
        $panels->shouldReceive('accountDriver')->with((int) $secondary->id)->once()->andReturn($secondDriver);

        $result = (new BundleService($panels, $mapping))->renew('BN'.$bundle->id, 'L'.$plan->id);

        $this->assertSame(['ok' => true, 'members_renewed' => 2], $result);
        $this->assertDatabaseHas('bundles', ['id' => $bundle->id, 'status' => 'active', 'used_bytes' => 0, 'devices' => 2]);
        $this->assertSame(0, (int) $bundle->members()->sum('used_bytes'));
        $this->assertSame(0, $bundle->members()->whereNotNull('pending_operation')->count());
    }

    public function test_definite_first_member_renew_rejection_releases_claim_for_safe_retry_or_refund(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $bundle = Bundle::query()->create([
            'token' => str_repeat('e', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => 'Old plan',
            'total_bytes' => 100, 'expire_ts' => time() + 100, 'devices' => 1, 'status' => 'active',
        ]);
        $first = $bundle->members()->create(['panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok']);
        $bundle->members()->create(['panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok']);
        $driver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $driver->shouldReceive('renew')->once()->andThrow(new PanelDriverException('validation rejected', 422, false));
        $panels->shouldReceive('accountDriver')->with((int) $primary->id)->once()->andReturn($driver);

        try {
            (new BundleService($panels, $mapping))->renew('BN'.$bundle->id, 'L'.$plan->id);
            $this->fail('A definite rejection before any member was renewed must remain retryable.');
        } catch (PanelDriverException $exception) {
            $this->assertFalse($exception->ambiguous);
            $this->assertSame(422, $exception->getCode());
        }

        $this->assertDatabaseHas('bundles', ['id' => $bundle->id, 'status' => 'active']);
        $this->assertDatabaseHas('bundle_members', [
            'id' => $first->id, 'state' => 'ok', 'pending_operation' => null,
            'operation_started_at' => null,
        ]);
    }

    public function test_enable_reset_and_delete_mutate_every_member_before_removing_bundle(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $bundle = Bundle::query()->create([
            'token' => str_repeat('9', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => 'Gold',
            'total_bytes' => 1000, 'expire_ts' => time() + 86400, 'devices' => 2, 'status' => 'active', 'used_bytes' => 300,
        ]);
        $bundle->members()->create(['panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok', 'used_bytes' => 100]);
        $bundle->members()->create(['panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok', 'used_bytes' => 200]);
        $firstDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $secondDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        foreach ([[$firstDriver, 'remote-primary'], [$secondDriver, 'remote-secondary']] as [$driver, $remote]) {
            $driver->shouldReceive('setEnabled')->once()->with($remote, false);
            $driver->shouldReceive('resetTraffic')->once()->with($remote);
            $driver->shouldReceive('get')->once()->with($remote)->andReturn(['used' => 0, 'sub' => '']);
            $driver->shouldReceive('delete')->once()->with($remote);
        }
        $panels->shouldReceive('accountDriver')->with((int) $primary->id)->times(3)->andReturn($firstDriver);
        $panels->shouldReceive('accountDriver')->with((int) $secondary->id)->times(3)->andReturn($secondDriver);
        $service = new BundleService($panels, $mapping);

        $this->assertSame(['ok' => true, 'members_updated' => 2], $service->setEnabled('BN'.$bundle->id, false));
        $this->assertSame(['ok' => true, 'members_reset' => 2], $service->resetTraffic('BN'.$bundle->id));
        $this->assertSame(['ok' => true], $service->delete('BN'.$bundle->id));
        $this->assertDatabaseMissing('bundles', ['id' => $bundle->id]);
        $this->assertDatabaseMissing('bundle_members', ['bundle_id' => $bundle->id]);
    }

    public function test_slug_change_rotates_supported_upstream_links_and_rejects_wrong_secret_suffix(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $bundle = Bundle::query()->create([
            'token' => str_repeat('a', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => 'Gold',
            'total_bytes' => 1000, 'expire_ts' => time() + 86400, 'devices' => 2, 'status' => 'active',
            'cache_body' => base64_encode('vless://last-good'), 'cache_at' => time(),
        ]);
        $bundle->members()->create(['panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok']);
        $bundle->members()->create(['panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok']);
        $firstDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $secondDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        foreach ([[$firstDriver, 'remote-primary', 'https://primary.example/new-sub'], [$secondDriver, 'remote-secondary', 'https://secondary.example/new-sub']] as [$driver, $remote, $sub]) {
            $driver->shouldReceive('revokeSub')->once()->with($remote)->andReturn(true);
            $driver->shouldReceive('get')->once()->with($remote)->andReturn(['sub' => $sub]);
        }
        $panels->shouldReceive('accountDriver')->with((int) $primary->id)->once()->andReturn($firstDriver);
        $panels->shouldReceive('accountDriver')->with((int) $secondary->id)->once()->andReturn($secondDriver);

        $result = (new BundleService($panels, $mapping))->setSlug('BN'.$bundle->id, 'my-service');

        $this->assertSame(2, $result['rotated']);
        $this->assertSame(0, $result['unsupported']);
        $this->assertStringContainsString('/bundle-subscription/my-service-aaaaaaaaaa', $result['url']);
        $this->assertDatabaseHas('bundles', ['id' => $bundle->id, 'slug' => 'my-service', 'cache_at' => 0]);
        try {
            (new BundleService($panels, $mapping))->setSlug('BN'.$bundle->id, 'second-service');
            $this->fail('A second slug change inside the v8 cooldown window must be rejected.');
        } catch (PanelDriverException $exception) {
            $this->assertSame(429, $exception->getCode());
        }
        $this->assertSame('my-service', $bundle->fresh()->slug);
        $this->assertSame(404, (new BundleService($panels, $mapping))->subscriptionResponse('my-service-bbbbbbbbbb')->getStatusCode());
    }

    public function test_manual_day_extension_updates_every_member_and_preserves_disabled_state(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $oldExpiry = time() + 3600;
        $bundle = Bundle::query()->create([
            'token' => str_repeat('8', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => 'Gold',
            'total_bytes' => 10737418240, 'expire_ts' => $oldExpiry, 'devices' => 2, 'status' => 'disabled',
        ]);
        $bundle->members()->create(['panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok', 'is_off' => true]);
        $bundle->members()->create(['panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok', 'is_off' => true]);
        $firstDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $secondDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $firstDriver->shouldReceive('renew')->once()->with('remote-primary', 7, 10.0, 2, 'Gold');
        $secondDriver->shouldReceive('renew')->once()->with('remote-secondary', 7, 10.0, 2, 'Gold');
        $panels->shouldReceive('accountDriver')->with((int) $primary->id)->once()->andReturn($firstDriver);
        $panels->shouldReceive('accountDriver')->with((int) $secondary->id)->once()->andReturn($secondDriver);

        $result = (new BundleService($panels, $mapping))->extendDays('BN'.$bundle->id, 7);

        $this->assertSame(['ok' => true, 'members_extended' => 2], $result);
        $this->assertDatabaseHas('bundles', ['id' => $bundle->id, 'status' => 'disabled', 'expire_ts' => $oldExpiry + 7 * 86400]);
    }

    public function test_sync_reads_pooled_usage_and_pushes_the_remaining_limit_to_each_member(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $bundle = Bundle::query()->create([
            'token' => str_repeat('c', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => '(2x) 10GB-30D Gold',
            'total_bytes' => 1000, 'expire_ts' => time() + 86400, 'devices' => 2, 'status' => 'active',
        ]);
        $first = $bundle->members()->create(['panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok']);
        $second = $bundle->members()->create(['panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok']);
        $firstDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $secondDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $firstDriver->shouldReceive('get')->once()->andReturn(['used' => 100, 'sub' => 'https://primary.example/sub']);
        $secondDriver->shouldReceive('get')->once()->andReturn(['used' => 200, 'sub' => 'https://secondary.example/sub']);
        $firstDriver->shouldReceive('setLimit')->once()->with('remote-primary', 800);
        $secondDriver->shouldReceive('setLimit')->once()->with('remote-secondary', 900);
        $panels->shouldReceive('accountDriver')->with((int) $primary->id)->twice()->andReturn($firstDriver);
        $panels->shouldReceive('accountDriver')->with((int) $secondary->id)->twice()->andReturn($secondDriver);

        $this->assertSame(1, (new BundleService($panels, $mapping))->syncHotDue());
        $this->assertDatabaseHas('bundles', ['id' => $bundle->id, 'used_bytes' => 300, 'status' => 'active']);
        $this->assertDatabaseHas('bundle_members', ['id' => $first->id, 'limit_bytes' => 800]);
        $this->assertDatabaseHas('bundle_members', ['id' => $second->id, 'limit_bytes' => 900]);
    }

    public function test_ambiguous_pooled_limit_write_freezes_the_bundle_for_manual_review(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $bundle = Bundle::query()->create([
            'token' => str_repeat('d', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => '(2x) 10GB-30D Gold',
            'total_bytes' => 1000, 'expire_ts' => time() + 86400, 'devices' => 2, 'status' => 'active',
        ]);
        $bundle->members()->create(['panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok']);
        $bundle->members()->create(['panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok']);
        $firstDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $secondDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $firstDriver->shouldReceive('get')->once()->andReturn(['used' => 100, 'sub' => '']);
        $secondDriver->shouldReceive('get')->once()->andReturn(['used' => 200, 'sub' => '']);
        $firstDriver->shouldReceive('setLimit')->once()->with('remote-primary', 800);
        $secondDriver->shouldReceive('setLimit')->once()->with('remote-secondary', 900)->andThrow(new PanelDriverException('timeout', 0, true));
        $panels->shouldReceive('accountDriver')->with((int) $primary->id)->twice()->andReturn($firstDriver);
        $panels->shouldReceive('accountDriver')->with((int) $secondary->id)->twice()->andReturn($secondDriver);

        $this->assertFalse((new BundleService($panels, $mapping))->syncBundle((int) $bundle->id));
        $this->assertDatabaseHas('bundles', ['id' => $bundle->id, 'status' => 'manual_review']);
        $this->assertDatabaseHas('bundle_members', ['bundle_id' => $bundle->id, 'panel_id' => $secondary->id, 'state' => 'manual_review', 'pending_operation' => 'set_limit']);
    }

    public function test_partial_get_snapshot_never_drives_pooled_limit_mutations(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $bundle = Bundle::query()->create([
            'token' => str_repeat('4', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => 'Gold',
            'total_bytes' => 1000, 'expire_ts' => time() + 86400, 'devices' => 2, 'status' => 'active',
        ]);
        $bundle->members()->create(['panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok']);
        $bundle->members()->create(['panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok']);
        $firstDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $secondDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $firstDriver->shouldReceive('get')->once()->andReturn(['used' => 100, 'sub' => '']);
        $secondDriver->shouldReceive('get')->once()->andThrow(new \RuntimeException('GET timeout'));
        $panels->shouldReceive('accountDriver')->with((int) $primary->id)->once()->andReturn($firstDriver);
        $panels->shouldReceive('accountDriver')->with((int) $secondary->id)->once()->andReturn($secondDriver);

        $this->assertFalse((new BundleService($panels, $mapping))->syncBundle((int) $bundle->id));
        $this->assertDatabaseHas('bundles', ['id' => $bundle->id, 'status' => 'active', 'last_sync' => 0]);
        $this->assertSame(0, $bundle->members()->whereNotNull('pending_operation')->count());
    }

    public function test_admin_can_add_a_panel_and_create_its_remote_member_once(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $third = $this->panel('Third');
        $bundle = Bundle::query()->create([
            'token' => str_repeat('7', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => 'Gold',
            'total_bytes' => 10737418240, 'used_bytes' => 3221225472, 'expire_ts' => time() + 86400, 'devices' => 2, 'status' => 'active',
        ]);
        $bundle->members()->create(['panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok']);
        $bundle->members()->create(['panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok']);
        $driver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $driver->shouldReceive('create')->once()->andReturn('remote-third');
        $panels->shouldReceive('getPanel')->with((int) $third->id)->once()->andReturn([
            'id' => (int) $third->id, 'name' => 'Third', 'is_active' => true,
        ]);
        $panels->shouldReceive('accountDriver')->with((int) $third->id)->twice()->andReturn($driver);

        $result = (new BundleService($panels, $mapping))->addMember('BN'.$bundle->id, (int) $third->id);

        $this->assertTrue($result['ok']);
        $this->assertDatabaseHas('bundle_members', [
            'bundle_id' => $bundle->id, 'panel_id' => $third->id, 'remote_key' => 'remote-third',
            'state' => 'ok', 'pending_operation' => null, 'limit_bytes' => 7516192768,
        ]);
    }

    public function test_admin_remove_confirms_remote_absence_before_forgetting_member(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $bundle = Bundle::query()->create([
            'token' => str_repeat('6', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => 'Gold',
            'total_bytes' => 1000, 'expire_ts' => time() + 86400, 'devices' => 2, 'status' => 'active',
        ]);
        $bundle->members()->create(['panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok']);
        $bundle->members()->create(['panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok']);
        $driver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $driver->shouldReceive('get')->once()->with('remote-secondary')->andReturn(null);
        $panels->shouldReceive('accountDriver')->with((int) $secondary->id)->once()->andReturn($driver);

        $this->assertSame(['ok' => true], (new BundleService($panels, $mapping))->removeMember('BN'.$bundle->id, (int) $secondary->id));
        $this->assertDatabaseMissing('bundle_members', ['bundle_id' => $bundle->id, 'panel_id' => $secondary->id]);
        $this->assertDatabaseHas('bundle_members', ['bundle_id' => $bundle->id, 'panel_id' => $primary->id]);
    }

    public function test_ambiguous_admin_member_delete_freezes_bundle_and_retains_remote_reference(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $bundle = Bundle::query()->create([
            'token' => str_repeat('5', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => 'Gold',
            'total_bytes' => 1000, 'expire_ts' => time() + 86400, 'devices' => 2, 'status' => 'active',
        ]);
        $bundle->members()->create(['panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok']);
        $bundle->members()->create(['panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok']);
        $driver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $driver->shouldReceive('get')->once()->with('remote-secondary')->andReturn(['used' => 0]);
        $driver->shouldReceive('delete')->once()->with('remote-secondary')->andThrow(new PanelDriverException('timeout', 0, true));
        $panels->shouldReceive('accountDriver')->with((int) $secondary->id)->once()->andReturn($driver);

        try {
            (new BundleService($panels, $mapping))->removeMember('BN'.$bundle->id, (int) $secondary->id);
            $this->fail('An ambiguous remote delete must not remove its local reference.');
        } catch (PanelDriverException $exception) {
            $this->assertTrue($exception->ambiguous);
        }

        $this->assertDatabaseHas('bundles', ['id' => $bundle->id, 'status' => 'manual_review']);
        $this->assertDatabaseHas('bundle_members', [
            'bundle_id' => $bundle->id, 'panel_id' => $secondary->id,
            'remote_key' => 'remote-secondary', 'state' => 'manual_review', 'pending_operation' => 'delete',
        ]);
    }

    public function test_delete_freezes_before_mutating_any_member_when_another_remote_key_is_unknown(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $bundle = Bundle::query()->create([
            'token' => str_repeat('2', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => 'Gold',
            'total_bytes' => 1000, 'expire_ts' => time() + 86400, 'devices' => 2, 'status' => 'active',
        ]);
        $bundle->members()->create(['panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok']);
        $bundle->members()->create([
            'panel_id' => $secondary->id, 'remote_key' => null, 'state' => 'creating',
            'pending_operation' => 'create', 'operation_started_at' => now()->subSeconds(30),
        ]);

        try {
            (new BundleService($panels, $mapping))->delete('BN'.$bundle->id);
            $this->fail('A Bundle with an unknown remote member must be retained for manual review.');
        } catch (PanelDriverException $exception) {
            $this->assertTrue($exception->ambiguous);
        }

        $this->assertDatabaseHas('bundles', ['id' => $bundle->id, 'status' => 'manual_review']);
        $this->assertDatabaseHas('bundle_members', [
            'bundle_id' => $bundle->id, 'panel_id' => $primary->id, 'remote_key' => 'remote-primary',
        ]);
        $this->assertDatabaseHas('bundle_members', [
            'bundle_id' => $bundle->id, 'panel_id' => $secondary->id,
            'state' => 'manual_review', 'pending_operation' => 'create',
        ]);
    }

    public function test_sync_due_freezes_stale_member_mutation_without_replaying_it(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $bundle = Bundle::query()->create([
            'token' => str_repeat('3', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => 'Gold',
            'total_bytes' => 1000, 'expire_ts' => time() + 86400, 'devices' => 2, 'status' => 'active',
        ]);
        $member = $bundle->members()->create([
            'panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'renewing',
            'pending_operation' => 'renew', 'operation_started_at' => now()->subMinutes(3),
        ]);
        $secondStale = $bundle->members()->create([
            'panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'limiting',
            'pending_operation' => 'set_limit', 'operation_started_at' => now()->subMinutes(3),
        ]);

        $this->assertSame(0, (new BundleService($panels, $mapping))->syncDue());

        $this->assertDatabaseHas('bundles', ['id' => $bundle->id, 'status' => 'manual_review']);
        $this->assertDatabaseHas('bundle_members', [
            'id' => $member->id, 'state' => 'manual_review', 'pending_operation' => 'renew',
        ]);
        $this->assertDatabaseHas('bundle_members', [
            'id' => $secondStale->id, 'state' => 'manual_review', 'pending_operation' => 'set_limit',
        ]);
    }

    public function test_sync_definite_limit_rejection_releases_claim_for_a_safe_later_retry(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $bundle = Bundle::query()->create([
            'token' => str_repeat('4', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => 'Gold',
            'total_bytes' => 1000, 'expire_ts' => time() + 86400, 'devices' => 2, 'status' => 'active',
        ]);
        $bundle->members()->create(['panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok']);
        $bundle->members()->create(['panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok']);
        $firstDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $secondDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $firstDriver->shouldReceive('get')->once()->andReturn(['used' => 100, 'sub' => '']);
        $secondDriver->shouldReceive('get')->once()->andReturn(['used' => 200, 'sub' => '']);
        $firstDriver->shouldReceive('setLimit')->once()->with('remote-primary', 800);
        $secondDriver->shouldReceive('setLimit')->once()->with('remote-secondary', 900)
            ->andThrow(new PanelDriverException('validation rejected', 422, false));
        $panels->shouldReceive('accountDriver')->with((int) $primary->id)->twice()->andReturn($firstDriver);
        $panels->shouldReceive('accountDriver')->with((int) $secondary->id)->twice()->andReturn($secondDriver);

        $this->assertTrue((new BundleService($panels, $mapping))->syncBundle((int) $bundle->id));
        $this->assertDatabaseHas('bundles', ['id' => $bundle->id, 'status' => 'active']);
        $this->assertDatabaseHas('bundle_members', [
            'bundle_id' => $bundle->id, 'panel_id' => $secondary->id,
            'state' => 'ok', 'pending_operation' => null, 'operation_started_at' => null,
        ]);
    }

    public function test_add_traffic_increases_bundle_pool_and_reconciles_every_member_limit(): void
    {
        [$plan, $primary, $secondary, $panels, $mapping] = $this->fixture();
        $gb = 1073741824;
        $bundle = Bundle::query()->create([
            'token' => str_repeat('6', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => $plan->id, 'primary_panel_id' => $primary->id, 'plan_title' => 'Gold',
            'total_bytes' => 10 * $gb, 'expire_ts' => time() + 86400, 'devices' => 2, 'status' => 'active',
        ]);
        $bundle->members()->create([
            'panel_id' => $primary->id, 'remote_key' => 'remote-primary', 'state' => 'ok',
            'used_bytes' => $gb, 'limit_bytes' => 9 * $gb,
        ]);
        $bundle->members()->create([
            'panel_id' => $secondary->id, 'remote_key' => 'remote-secondary', 'state' => 'ok',
            'used_bytes' => $gb, 'limit_bytes' => 9 * $gb,
        ]);
        $firstDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $secondDriver = Mockery::mock(PanelLifecycleDriverInterface::class);
        foreach ([[$firstDriver, 'remote-primary'], [$secondDriver, 'remote-secondary']] as [$driver, $remote]) {
            $driver->shouldReceive('get')->twice()->with($remote)->andReturn(['used' => $gb, 'sub' => '']);
            $driver->shouldReceive('setLimit')->once()->with($remote, 14 * $gb);
        }
        $panels->shouldReceive('accountDriver')->with((int) $primary->id)->times(3)->andReturn($firstDriver);
        $panels->shouldReceive('accountDriver')->with((int) $secondary->id)->times(3)->andReturn($secondDriver);

        $result = (new BundleService($panels, $mapping))->addTraffic('BN'.$bundle->id, 5 * $gb);

        $this->assertSame(['ok' => true, 'total_bytes' => 15 * $gb], $result);
        $this->assertDatabaseHas('bundles', ['id' => $bundle->id, 'total_bytes' => 15 * $gb, 'status' => 'active']);
        $this->assertSame(14 * $gb, (int) $bundle->members()->first()->limit_bytes);
        $this->assertSame(14 * $gb, (int) $bundle->members()->orderByDesc('id')->first()->limit_bytes);
    }

    /** @return array{LocalPlan, Panel, Panel, PanelNodeService, PlanPanelService} */
    private function fixture(): array
    {
        $primary = $this->panel('Primary');
        $secondary = $this->panel('Secondary');
        $plan = LocalPlan::query()->create([
            'name' => 'Gold', 'price' => 100000, 'days' => 30, 'traffic_gb' => 10,
            'devices' => 2, 'panel_id' => $primary->id, 'group_name' => 'default',
            'is_free' => false, 'is_active' => true,
        ]);

        $panels = Mockery::mock(PanelNodeService::class);
        $panels->shouldReceive('listPanels')->andReturn([
            ['id' => (int) $primary->id, 'name' => 'Primary', 'is_active' => true],
            ['id' => (int) $secondary->id, 'name' => 'Secondary', 'is_active' => true],
        ]);
        $panels->shouldReceive('planTitle')->andReturn('(2x) 10GB-30D Gold');
        $mapping = new PlanPanelService($panels);
        $this->assertNull($mapping->save((int) $plan->id, [(int) $secondary->id], []));

        return [$plan, $primary, $secondary, $panels, $mapping];
    }

    private function panel(string $name): Panel
    {
        return Panel::query()->create([
            'name' => $name, 'type' => 'marzban', 'base_url' => 'https://'.strtolower($name).'.example',
            'username' => 'admin', 'secret' => Crypt::encryptString('panel-secret'), 'is_active' => true,
        ]);
    }
}
