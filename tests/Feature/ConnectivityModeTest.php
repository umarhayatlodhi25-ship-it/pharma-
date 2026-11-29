<?php

namespace Tests\Feature;

use App\Models\FirebaseSyncOutbox;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConnectivityModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_connectivity_endpoints(): void
    {
        $this->getJson('/connectivity/status')->assertStatus(401);
        $this->postJson('/connectivity/mode', ['mode' => 'offline'])->assertStatus(401);
        $this->postJson('/connectivity/sync-now')->assertStatus(401);
    }

    public function test_authenticated_user_receives_tenant_scoped_connectivity_status(): void
    {
        Http::preventStrayRequests();
        config(['firebase.firestore_enabled' => false]);

        $userA = User::factory()->create([
            'role' => 'cashier',
            'pharmacy_id' => 'ph-alpha',
            'branch_id' => 'br-001',
        ]);

        FirebaseSyncOutbox::create([
            'event_id' => (string) Str::uuid(),
            'pharmacy_id' => 'ph-alpha',
            'branch_id' => 'br-001',
            'event_type' => 'sale.created',
            'aggregate_type' => 'Sale',
            'aggregate_uuid' => 'sale-alpha-1',
            'document_path' => 'pharmacies/ph-alpha/branches/br-001/sales/sale-alpha-1',
            'payload' => ['uuid' => 'sale-alpha-1'],
            'version' => 1,
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => 10,
        ]);

        // Different tenant record must NOT appear in ph-alpha's queue
        FirebaseSyncOutbox::create([
            'event_id' => (string) Str::uuid(),
            'pharmacy_id' => 'ph-beta',
            'branch_id' => 'br-001',
            'event_type' => 'sale.created',
            'aggregate_type' => 'Sale',
            'aggregate_uuid' => 'sale-beta-1',
            'document_path' => 'pharmacies/ph-beta/branches/br-001/sales/sale-beta-1',
            'payload' => ['uuid' => 'sale-beta-1'],
            'version' => 1,
            'status' => 'failed',
            'attempts' => 1,
            'max_attempts' => 10,
        ]);

        $response = $this->actingAs($userA)->getJson('/connectivity/status');

        $response->assertOk()
            ->assertJsonPath('mode', 'auto')
            ->assertJsonPath('local_db.connected', true)
            ->assertJsonPath('queue.firebase_pending', 1)
            ->assertJsonPath('queue.firebase_failed', 0)
            ->assertJsonPath('queue.total_pending', 1)
            ->assertJsonCount(1, 'queue.recent_items');
    }

    public function test_user_can_switch_between_auto_online_and_offline_modes(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create([
            'role' => 'admin',
            'pharmacy_id' => 'ph-001',
            'branch_id' => 'br-001',
        ]);

        $this->actingAs($user)
            ->postJson('/connectivity/mode', ['mode' => 'invalid'])
            ->assertStatus(422);

        $this->actingAs($user)
            ->postJson('/connectivity/mode', ['mode' => 'offline'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('status.mode', 'offline')
            ->assertJsonPath('status.effective_status', 'offline');

        $this->assertSame('offline', Cache::get("connectivity:mode:user:{$user->id}"));

        $this->actingAs($user)
            ->postJson('/connectivity/mode', ['mode' => 'auto'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('status.mode', 'auto');
    }

    public function test_sync_now_is_blocked_in_manual_offline_mode_and_runs_in_auto_mode(): void
    {
        Http::preventStrayRequests();
        config(['firebase.firestore_enabled' => false]);

        $user = User::factory()->create([
            'role' => 'pharmacist',
            'pharmacy_id' => 'ph-001',
            'branch_id' => 'br-001',
        ]);

        $this->actingAs($user)
            ->postJson('/connectivity/mode', ['mode' => 'offline'])
            ->assertOk();

        $this->actingAs($user)
            ->postJson('/connectivity/sync-now')
            ->assertStatus(409)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('blocked', true);

        $this->actingAs($user)
            ->postJson('/connectivity/mode', ['mode' => 'online'])
            ->assertOk();

        $this->actingAs($user)
            ->postJson('/connectivity/sync-now')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('blocked', false);
    }

    public function test_pos_page_renders_online_offline_widget(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'pharmacy_id' => 'ph-001',
            'branch_id' => 'br-001',
        ]);

        $response = $this->actingAs($admin)->get('/pos');

        $response->assertOk()
            ->assertSee('onlineOfflineWidget', false)
            ->assertSee('Sync Now', false);
    }
}
