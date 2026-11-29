<?php

namespace Tests\Feature;

use App\Livewire\Pos\PosCounter;
use App\Models\Category;
use App\Models\FirebaseSyncLog;
use App\Models\FirebaseSyncOutbox;
use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\Patient;
use App\Models\PatientToken;
use App\Models\Sale;
use App\Models\SyncOutbox;
use App\Models\User;
use App\Services\Firebase\FirebaseOutboxService;
use App\Services\Firebase\FirebaseSyncWorkerService;
use App\Services\TokenSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class Phase3SyncEngineTest extends TestCase
{
    use RefreshDatabase;

    private function createFakeServiceAccount(): string
    {
        $sslConfig = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        if (file_exists('C:/xampp/php/extras/ssl/openssl.cnf')) {
            $sslConfig['config'] = 'C:/xampp/php/extras/ssl/openssl.cnf';
        } elseif (file_exists('C:/php/extras/ssl/openssl.cnf')) {
            $sslConfig['config'] = 'C:/php/extras/ssl/openssl.cnf';
        }

        $keyPair = openssl_pkey_new($sslConfig);
        $this->assertNotFalse($keyPair);
        openssl_pkey_export($keyPair, $privateKey, null, $sslConfig);

        $path = storage_path('app/private/test-sa-phase3.json');
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, json_encode([
            'client_email' => 'sync-test@example.iam.gserviceaccount.com',
            'private_key' => $privateKey,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ]));

        return $path;
    }

    public function test_pos_checkout_creates_atomic_sale_and_stock_movement_outbox_events_without_http(): void
    {
        Http::preventStrayRequests();
        config(['firebase.firestore_enabled' => false]);

        $cashier = User::factory()->create(['role' => 'cashier', 'pharmacy_id' => 'ph-001', 'branch_id' => 'br-001']);
        $category = Category::create(['name' => 'Tablets', 'slug' => 'tablets', 'product_type' => 'medicine']);
        $med = Medicine::create([
            'category_id' => $category->id,
            'name' => 'Paracetamol 500mg',
            'product_type' => 'medicine',
            'unit_price' => 30.00,
            'base_unit' => 'Tablet',
        ]);
        MedicineBatch::create([
            'medicine_id' => $med->id,
            'batch_number' => 'B-101',
            'quantity' => 10,
            'purchase_price' => 20.00,
            'selling_price' => 30.00,
            'expiry_date' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);

        Livewire::actingAs($cashier)
            ->test(PosCounter::class)
            ->call('addToCart', $med->id)
            ->call('checkout')
            ->assertSet('showInvoiceModal', true);

        $this->assertDatabaseHas('firebase_sync_outbox', [
            'pharmacy_id' => 'ph-001',
            'branch_id' => 'br-001',
            'event_type' => 'sale.created',
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('firebase_sync_outbox', [
            'pharmacy_id' => 'ph-001',
            'branch_id' => 'br-001',
            'event_type' => 'stock_movement.created',
            'status' => 'pending',
        ]);
    }

    public function test_transaction_rollback_creates_zero_outbox_events(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier', 'pharmacy_id' => 'ph-001']);
        $category = Category::create(['name' => 'Tablets', 'slug' => 'tablets', 'product_type' => 'medicine']);
        $med = Medicine::create([
            'category_id' => $category->id,
            'name' => 'Amoxicillin',
            'product_type' => 'medicine',
            'unit_price' => 50.00,
            'base_unit' => 'Capsule',
        ]);
        $batch = MedicineBatch::create([
            'medicine_id' => $med->id,
            'batch_number' => 'B-202',
            'quantity' => 5,
            'purchase_price' => 30.00,
            'selling_price' => 50.00,
            'expiry_date' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);

        $component = Livewire::actingAs($cashier)
            ->test(PosCounter::class)
            ->call('addToCart', $med->id);

        // Deplete batch to force rollback inside DB::transaction()
        $batch->update(['quantity' => 0, 'status' => 'depleted']);

        $component->call('checkout')->assertSet('showInvoiceModal', false);
        $this->assertSame(0, Sale::count());
        $this->assertSame(0, FirebaseSyncOutbox::count());
    }

    public function test_outbox_strips_sensitive_fields_and_blocks_passwords(): void
    {
        $outbox = app(FirebaseOutboxService::class)->enqueue(
            eventType: 'customer.created',
            aggregateType: 'customer',
            aggregateUuid: 'cust-uuid-1',
            payload: [
                'name' => 'Ali Khan',
                'password' => 'secret-hash',
                'api_key' => 'secret-key',
                'token' => 'secret-token',
            ],
            pharmacyId: 'ph-001',
            branchId: 'br-001'
        );

        $this->assertNotNull($outbox);
        $this->assertArrayNotHasKey('password', $outbox->payload);
        $this->assertArrayNotHasKey('api_key', $outbox->payload);
        $this->assertArrayNotHasKey('token', $outbox->payload);
        $this->assertSame('Ali Khan', $outbox->payload['name']);
    }

    public function test_concurrent_workers_claim_disjoint_batches_and_recover_stale_locks(): void
    {
        $service = app(FirebaseOutboxService::class);
        for ($i = 1; $i <= 4; $i++) {
            $service->enqueue('customer.created', 'customer', "cust-{$i}", ['name' => "C{$i}"], 'ph-001', 'br-001');
        }

        $worker = app(FirebaseSyncWorkerService::class);
        $batch1 = $worker->claimBatch('worker-1', 2);
        $batch2 = $worker->claimBatch('worker-2', 2);

        $this->assertCount(2, $batch1);
        $this->assertCount(2, $batch2);
        $this->assertEmpty(array_intersect($batch1->pluck('id')->all(), $batch2->pluck('id')->all()));

        // Simulate worker-1 crash (locked > 5 mins ago) -> recoverStaleProcessing resets to retry
        FirebaseSyncOutbox::whereIn('id', $batch1->pluck('id'))->update(['locked_at' => now()->subMinutes(10)]);
        $recovered = $worker->recoverStaleProcessing(5);
        $this->assertSame(2, $recovered);
        $this->assertSame(2, FirebaseSyncOutbox::where('status', 'retry')->count());
    }

    public function test_worker_handles_firebase_outage_backoff_and_reconnect_with_mocked_http(): void
    {
        $saPath = $this->createFakeServiceAccount();
        config([
            'firebase.firestore_enabled' => true,
            'firebase.project_id' => 'pharma-sync-test',
            'firebase.credentials_path' => $saPath,
        ]);

        $event = app(FirebaseOutboxService::class)->enqueue(
            'sale.created',
            'sale',
            'sale-uuid-900',
            ['invoice_number' => 'INV-001', 'total_amount' => 100],
            'ph-001',
            'br-001'
        );

        // 1. Simulate internet/Firebase outage (503) followed by reconnect (200)
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'mock-oauth-token', 'expires_in' => 3600], 200),
            'firestore.googleapis.com/*' => Http::sequence()
                ->push(['error' => 'Service Unavailable'], 503)
                ->push(['name' => 'projects/pharma-sync-test/databases/(default)/documents/ok'], 200),
        ]);

        $worker = app(FirebaseSyncWorkerService::class);
        $res1 = $worker->processBatch(10, 'w-outage');
        $this->assertSame(1, $res1['retried']);
        $this->assertSame('retry', $event->fresh()->status);
        $this->assertNotNull($event->fresh()->next_retry_at);

        // 2. Simulate internet reconnect (next_retry_at due, Firestore returns 200)
        $event->update(['next_retry_at' => now()->subSecond()]);

        $res2 = $worker->processBatch(10, 'w-reconnect');
        $this->assertSame(1, $res2['synced']);
        $this->assertSame('synced', $event->fresh()->status);

        @unlink($saPath);
    }

    public function test_invalid_credentials_sanitizes_errors_and_marks_retry(): void
    {
        config([
            'firebase.firestore_enabled' => true,
            'firebase.project_id' => 'pharma-sync-test',
            'firebase.credentials_path' => storage_path('app/private/missing-sa.json'),
        ]);

        $event = app(FirebaseOutboxService::class)->enqueue(
            'medicine.created',
            'medicine',
            'med-uuid-1',
            ['name' => 'Panadol'],
            'ph-001',
            'br-001'
        );

        $res = app(FirebaseSyncWorkerService::class)->processBatch(10);
        $this->assertSame(1, $res['retried']);
        $this->assertSame('retry', $event->fresh()->status);
        $this->assertStringNotContainsString('private_key', (string) $event->fresh()->last_error);
    }

    public function test_duplicate_and_cross_pharmacy_tampered_events_are_handled_safely(): void
    {
        $saPath = $this->createFakeServiceAccount();
        config([
            'firebase.firestore_enabled' => true,
            'firebase.project_id' => 'pharma-sync-test',
            'firebase.credentials_path' => $saPath,
        ]);

        $event = app(FirebaseOutboxService::class)->enqueue(
            'sale.created',
            'sale',
            'sale-uuid-dup',
            ['total_amount' => 50],
            'ph-001',
            'br-001'
        );

        // Pre-existing success log simulates duplicate delivery
        FirebaseSyncLog::create([
            'outbox_id' => $event->id,
            'event_id' => $event->event_id,
            'pharmacy_id' => 'ph-001',
            'status' => 'success',
            'http_status' => 200,
            'created_at' => now(),
        ]);

        // Tampered cross-pharmacy path
        $tampered = FirebaseSyncOutbox::create([
            'pharmacy_id' => 'ph-001',
            'branch_id' => 'br-001',
            'event_type' => 'sale.created',
            'aggregate_type' => 'sale',
            'aggregate_uuid' => 'sale-uuid-tampered',
            'document_path' => 'pharmacies/ph-OTHER/branches/br-1/sales/sale-uuid-tampered',
            'payload' => ['total_amount' => 999],
            'status' => 'pending',
        ]);

        $res = app(FirebaseSyncWorkerService::class)->processBatch(10);
        $this->assertSame(1, $res['synced']);
        $this->assertSame(1, $res['conflicts']);
        $this->assertSame('conflict', $tampered->fresh()->status);

        @unlink($saPath);
    }

    public function test_admin_sync_dashboard_and_retry_endpoints_enforce_admin_role(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $admin = User::factory()->create(['role' => 'admin']);

        $event = FirebaseSyncOutbox::create([
            'pharmacy_id' => 'ph-001',
            'branch_id' => 'br-001',
            'event_type' => 'sale.created',
            'aggregate_type' => 'sale',
            'aggregate_uuid' => 'sale-uuid-fail',
            'document_path' => 'pharmacies/ph-001/branches/br-001/sales/sale-uuid-fail',
            'payload' => ['total_amount' => 100],
            'status' => 'failed',
            'attempts' => 10,
        ]);

        $this->actingAs($cashier)->get('/admin/firebase-sync')->assertRedirect('/pos');
        $this->actingAs($admin)->get('/admin/firebase-sync')->assertStatus(200)->assertSee('Firebase Asynchronous Sync Monitor');

        $this->actingAs($admin)->post("/admin/firebase-sync/{$event->id}/retry")->assertRedirect();
        $this->assertSame('pending', $event->fresh()->status);
    }

    public function test_existing_neon_sync_outbox_remains_isolated_and_intact(): void
    {
        $patient = Patient::create([
            'patient_number' => 'PT-NEON-01',
            'name' => 'Neon Test Patient',
            'age' => 30,
            'gender' => 'Male',
        ]);

        $token = PatientToken::create([
            'patient_id' => $patient->id,
            'token_number' => 1,
            'token_date' => now()->toDateString(),
            'status' => 'waiting',
        ]);

        SyncOutbox::create([
            'event_type' => 'token_created',
            'aggregate_type' => 'patient_token',
            'aggregate_id' => (string) $token->id,
            'payload' => ['token_id' => $token->id],
            'status' => 'pending',
        ]);

        $stats = app(TokenSyncService::class)->getSyncStats();
        $this->assertSame(1, $stats['pending_count']);
        $this->assertSame(0, FirebaseSyncOutbox::count());
    }
}
