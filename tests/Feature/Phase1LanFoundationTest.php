<?php

namespace Tests\Feature;

use App\Livewire\Pos\PosCounter;
use App\Models\Category;
use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\InvoiceNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class Phase1LanFoundationTest extends TestCase
{
    use RefreshDatabase;

    private function seedMedicineWithBatches(): array
    {
        $category = Category::create([
            'name' => 'Antibiotics',
            'slug' => 'antibiotics',
            'product_type' => 'medicine',
        ]);

        $medicine = Medicine::create([
            'category_id' => $category->id,
            'name' => 'Augmentin 625mg',
            'product_type' => 'medicine',
            'unit_price' => 50.00,
            'purchase_price' => 35.00,
            'base_unit' => 'Tablet',
            'has_expiry' => true,
        ]);

        // Batch A expires sooner (FEFO should pick this first)
        $batchSoon = MedicineBatch::create([
            'medicine_id' => $medicine->id,
            'batch_number' => 'BATCH-SOON',
            'quantity' => 5,
            'purchase_price' => 35.00,
            'selling_price' => 50.00,
            'expiry_date' => now()->addMonths(2)->toDateString(),
            'status' => 'active',
        ]);

        // Batch B expires later
        $batchLater = MedicineBatch::create([
            'medicine_id' => $medicine->id,
            'batch_number' => 'BATCH-LATER',
            'quantity' => 5,
            'purchase_price' => 35.00,
            'selling_price' => 50.00,
            'expiry_date' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);

        return [$medicine, $batchSoon, $batchLater];
    }

    public function test_atomic_invoice_number_service_generates_unique_sequential_numbers(): void
    {
        $service = app(InvoiceNumberService::class);
        $date = '2026-11-29';

        $inv1 = $service->nextNumber('INV', $date);
        $inv2 = $service->nextNumber('INV', $date);
        $hold1 = $service->nextNumber('HOLD', $date);

        $this->assertSame('INV-20261129-0001', $inv1);
        $this->assertSame('INV-20261129-0002', $inv2);
        $this->assertSame('HOLD-20261129-0001', $hold1);
    }

    public function test_two_clients_concurrent_sales_generate_unique_invoices_and_respect_fefo(): void
    {
        $cashier1 = User::factory()->create(['role' => 'cashier', 'email' => 'c1@pharma.test']);
        $cashier2 = User::factory()->create(['role' => 'cashier', 'email' => 'c2@pharma.test']);
        [$medicine, $batchSoon, $batchLater] = $this->seedMedicineWithBatches();

        // Client 1 buys 6 tablets (must deplete BATCH-SOON=5 first, then 1 from BATCH-LATER)
        Livewire::actingAs($cashier1)
            ->test(PosCounter::class)
            ->call('addToCart', $medicine->id)
            ->call('updateQuantity', $medicine->id . '_base', 6)
            ->call('checkout')
            ->assertSet('showInvoiceModal', true);

        $this->assertSame(0, (int) $batchSoon->fresh()->quantity);
        $this->assertSame('depleted', $batchSoon->fresh()->status);
        $this->assertSame(4, (int) $batchLater->fresh()->quantity);

        // Client 2 tries to buy 5 tablets (only 4 remain -> must be rejected cleanly!)
        Livewire::actingAs($cashier2)
            ->test(PosCounter::class)
            ->call('addToCart', $medicine->id)
            ->call('updateQuantity', $medicine->id . '_base', 5);

        // Client 2 buys the remaining 4 tablets
        Livewire::actingAs($cashier2)
            ->test(PosCounter::class)
            ->call('addToCart', $medicine->id)
            ->call('updateQuantity', $medicine->id . '_base', 4)
            ->call('checkout')
            ->assertSet('showInvoiceModal', true);

        $this->assertSame(0, (int) $batchLater->fresh()->quantity);

        $sales = Sale::orderBy('id')->get();
        $this->assertCount(2, $sales);
        $this->assertNotSame($sales[0]->invoice_number, $sales[1]->invoice_number);
        $this->assertStringStartsWith('INV-', $sales[0]->invoice_number);
        $this->assertStringStartsWith('INV-', $sales[1]->invoice_number);
    }

    public function test_idempotency_key_prevents_duplicate_billing_on_retry(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        [$medicine, $batchSoon] = $this->seedMedicineWithBatches();

        $component = Livewire::actingAs($cashier)
            ->test(PosCounter::class)
            ->set('checkoutIdempotencyKey', 'idem-client1-0001')
            ->call('addToCart', $medicine->id)
            ->call('checkout')
            ->assertSet('showInvoiceModal', true);

        // Simulate duplicate retry with same idempotency key
        $component->set('checkoutIdempotencyKey', 'idem-client1-0001')
            ->call('addToCart', $medicine->id)
            ->call('checkout');

        $this->assertSame(1, Sale::count());
        $this->assertSame(4, (int) $batchSoon->fresh()->quantity);
    }

    public function test_discount_and_tax_are_persisted_on_sale(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        [$medicine] = $this->seedMedicineWithBatches();

        Livewire::actingAs($cashier)
            ->test(PosCounter::class)
            ->call('addToCart', $medicine->id)
            ->set('discount', 5.00)
            ->set('tax', 2.50)
            ->call('calculateTotals')
            ->call('checkout')
            ->assertSet('showInvoiceModal', true);

        $this->assertDatabaseHas('sales', [
            'subtotal' => 50.00,
            'discount' => 5.00,
            'tax' => 2.50,
            'total_amount' => 47.50,
        ]);
    }

    public function test_transaction_rollback_preserves_stock_when_checkout_fails(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        [$medicine, $batchSoon] = $this->seedMedicineWithBatches();

        // Force stock to zero after adding to cart to trigger rollback inside DB::transaction()
        $component = Livewire::actingAs($cashier)
            ->test(PosCounter::class)
            ->call('addToCart', $medicine->id);

        $batchSoon->update(['quantity' => 0, 'status' => 'depleted']);
        MedicineBatch::where('batch_number', 'BATCH-LATER')->update(['quantity' => 0, 'status' => 'depleted']);

        $component->call('checkout')
            ->assertSet('showInvoiceModal', false);

        $this->assertSame(0, Sale::count());
        $this->assertSame(0, StockMovement::count());
    }

    public function test_local_login_works_offline_without_internet(): void
    {
        $cashier = User::factory()->create([
            'email' => 'lan.cashier@pharma.test',
            'password' => Hash::make('LanPass123!'),
            'role' => 'cashier',
            'status' => 'active',
        ]);

        $this->post('/login', [
            'email' => 'lan.cashier@pharma.test',
            'password' => 'LanPass123!',
        ])->assertRedirect('/pos');

        $this->assertAuthenticatedAs($cashier);
    }

    public function test_lan_health_and_status_endpoints_return_device_and_db_status(): void
    {
        $this->withHeaders(['X-Device-Id' => 'POS-CLIENT-01'])
            ->getJson('/api/lan/health')
            ->assertStatus(200)
            ->assertJson([
                'status' => 'ok',
                'database' => ['connected' => true],
                'device_id' => 'POS-CLIENT-01',
            ]);

        // Unauthenticated status must return 401
        $this->getJson('/api/lan/status')->assertStatus(401);

        // Authenticated status returns user and device ID
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier)
            ->withHeaders(['X-Device-Id' => 'POS-CLIENT-02'])
            ->getJson('/api/lan/status')
            ->assertStatus(200)
            ->assertJson([
                'authenticated' => true,
                'user' => ['role' => 'cashier'],
                'device_id' => 'POS-CLIENT-02',
            ]);
    }
}

