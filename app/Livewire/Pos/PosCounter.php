<?php

namespace App\Livewire\Pos;

use App\Models\Customer;
use App\Models\HoldInvoice;
use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\MedicinePackaging;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Services\InvoiceNumberService;
use App\Services\PackagingService;
use App\Services\StockLedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Component;

class PosCounter extends Component
{
    public $search = '';
    public $productTypeFilter = 'all';
    public $cart = [];
    public $discount = 0;
    public $tax = 0;
    public $paid_amount = 0;
    public $payment_type = 'full'; // full, partial, credit
    public $customer_id = '';
    public $customer_outstanding = 0;
    public $restored_hold_ref = '';
    public $checkoutIdempotencyKey = '';

    // Public properties for direct calculation
    public $subtotal = 0;
    public $totalAmount = 0;
    public $changeAmount = 0;

    // Customer Modal Properties
    public $showCustomerModal = false;
    public $new_customer_name;
    public $new_customer_phone;

    // Invoice Print Modal Properties
    public $showInvoiceModal = false;
    public $completedSale = null;

    protected $queryString = [
        'search' => ['except' => ''],
        'productTypeFilter' => ['except' => 'all'],
    ];

    protected $listeners = [
        'stockUpdated' => '$refresh',
        'refreshPos' => '$refresh',
    ];

    public function setProductTypeFilter($type)
    {
        $this->productTypeFilter = $type;
        $this->dispatch('focus-product-search');
    }

    public function setPaymentType($type)
    {
        $type = in_array($type, ['full', 'partial', 'credit'], true) ? $type : 'full';
        $this->payment_type = $type;

        if ($type === 'full') {
            $this->paid_amount = $this->totalAmount;
        } elseif ($type === 'credit') {
            $this->paid_amount = 0;
        }

        $this->calculateTotals();
        $this->dispatch('focus-paid-amount');
    }

    public function mount()
    {
        $this->checkoutIdempotencyKey = (string) Str::uuid();
        if (request()->has('restore_hold')) {
            $this->restoreHoldInvoice(request('restore_hold'));
        } else {
            $this->calculateTotals();
        }
    }

    public function holdInvoice()
    {
        if (empty($this->cart)) {
            session()->flash('error', 'Cart is empty! Cannot hold an empty invoice.');
            return;
        }

        $customer = $this->customer_id ? Customer::find($this->customer_id) : null;
        $customerName = $customer ? $customer->name : 'Walk-in Customer';

        $holdRef = app(InvoiceNumberService::class)->nextNumber('HOLD');

        $hold = HoldInvoice::create([
            'reference_number' => $holdRef,
            'terminal_id' => request()->header('X-Device-Id') ?: null,
            'user_id' => auth()->id(),
            'customer_id' => $this->customer_id ?: null,
            'customer_name' => $customerName,
            'cart_data' => $this->cart,
            'subtotal' => $this->subtotal,
            'discount' => $this->discount,
            'tax' => $this->tax,
            'total_amount' => $this->totalAmount,
            'status' => 'held',
        ]);

        $this->clearCart();
        session()->flash('message', "Invoice held successfully! Ref: {$hold->reference_number}");
    }

    public function restoreHoldInvoice($holdId)
    {
        $hold = HoldInvoice::find($holdId);
        if (!$hold) {
            session()->flash('error', 'Held invoice not found.');
            return;
        }

        $this->cart = $hold->cart_data ?? [];
        $this->customer_id = $hold->customer_id ?? '';
        $this->discount = $hold->discount ?? 0;
        $this->tax = $hold->tax ?? 0;
        $this->restored_hold_ref = $hold->reference_number;
        $this->calculateTotals();

        // Refresh stock indicators for restored items
        $hasOutOfStock = false;
        foreach ($this->cart as $key => &$item) {
            $med = Medicine::find($item['medicine_id']);
            if ($med) {
                $avail = (float)$med->getAvailableStock();
                $item['total_base_available'] = $avail;
                if ($avail <= 0 || $avail < (float)($item['base_qty'] ?? 1)) {
                    $hasOutOfStock = true;
                }
            }
        }
        unset($item);

        $hold->update(['status' => 'restored']);
        if ($hasOutOfStock) {
            session()->flash('error', "Held Invoice {$hold->reference_number} restored. WARNING: Some items have zero or insufficient available stock!");
        } else {
            session()->flash('message', "Held Invoice {$hold->reference_number} restored to cart!");
        }
    }

    public function render()
    {
        $medicinesQuery = Medicine::with([
                'batches' => function ($q) {
                    $q->where('quantity', '>', 0);
                },
                'packagings.unit',
                'category',
                'inventory',
            ])
            ->when($this->productTypeFilter !== 'all', function($query) {
                $query->productType($this->productTypeFilter);
            })
            ->when($this->search, function($query) {
                $like = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $terms = array_filter(explode(' ', strtolower($this->search)));
                
                $query->where(function($q) use ($like, $terms) {
                    $q->where('barcode', '=', $this->search)
                      ->orWhere('name', $like, '%' . $this->search . '%')
                      ->orWhere('generic_name', $like, '%' . $this->search . '%')
                      ->orWhere('brand', $like, '%' . $this->search . '%')
                      ->orWhereHas('packagings', function($pq) use ($like) {
                          $pq->where('barcode', '=', $this->search);
                      })
                      ->orWhere(function($subq) use ($terms, $like) {
                          foreach ($terms as $term) {
                              $subq->where(function($q2) use ($term, $like) {
                                  $q2->where('name', $like, "%{$term}%")
                                     ->orWhere('strength', $like, "%{$term}%")
                                     ->orWhere('dosage_form', $like, "%{$term}%");
                              });
                          }
                      });
                });
            });

        $searchTerm = trim($this->search);
        if ($searchTerm !== '') {
            $prefix = strtolower($searchTerm) . '%';
            $medicines = $medicinesQuery->orderByRaw(
                "CASE 
                    WHEN LOWER(name) LIKE ? THEN 0 
                    WHEN LOWER(brand) LIKE ? THEN 1 
                    WHEN LOWER(generic_name) LIKE ? THEN 2 
                    ELSE 3 
                END, name ASC",
                [$prefix, $prefix, $prefix]
            )->take(24)->get();
        } else {
            $medicines = $medicinesQuery->orderBy('name')->take(24)->get();
        }

        $customers = Customer::all();

        $masterMedicines = collect();
        if ($searchTerm !== '') {
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('medicine_master')) {
                    $promotedNames = Medicine::query()
                        ->get(['name', 'brand'])
                        ->flatMap(function ($m) {
                            $keys = [strtolower(trim($m->name))];
                            if (!empty($m->brand)) {
                                $keys[] = strtolower(trim($m->brand));
                            }
                            return $keys;
                        })
                        ->filter()
                        ->flip()
                        ->all();

                    $like = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                    $prefix = strtolower($searchTerm) . '%';

                    $masterMedicines = \App\Models\MedicineMaster::query()
                        ->where(function($q) use ($searchTerm, $like) {
                            $q->where('medicine_name', $like, "%{$searchTerm}%")
                              ->orWhere('brand_name', $like, "%{$searchTerm}%")
                              ->orWhere('generic_name', $like, "%{$searchTerm}%")
                              ->orWhere('manufacturer', $like, "%{$searchTerm}%")
                              ->orWhere('strength', $like, "%{$searchTerm}%")
                              ->orWhere('dosage_form', $like, "%{$searchTerm}%");
                        })
                        ->orderByRaw(
                            "CASE 
                                WHEN LOWER(medicine_name) LIKE ? THEN 0 
                                WHEN LOWER(brand_name) LIKE ? THEN 1 
                                WHEN LOWER(generic_name) LIKE ? THEN 2 
                                ELSE 3 
                            END, medicine_name ASC",
                            [$prefix, $prefix, $prefix]
                        )
                        ->limit(12)
                        ->get()
                        ->filter(function($m) use ($promotedNames) {
                            $nameKey = strtolower(trim($m->medicine_name));
                            $brandKey = !empty($m->brand_name) ? strtolower(trim($m->brand_name)) : null;
                            return !isset($promotedNames[$nameKey]) && (!$brandKey || !isset($promotedNames[$brandKey]));
                        });
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Master search in PosCounter skipped: " . $e->getMessage());
            }
        }

        return view('livewire.pos.pos-counter', compact('medicines', 'customers', 'masterMedicines'));
    }

    /**
     * Promote a master formulary item to operational inventory and add it to cart.
     */
    public function promoteAndAddToCart(int $masterId)
    {
        $master = \App\Models\MedicineMaster::findOrFail($masterId);
        $apiService = app(\App\Services\ExternalMedicineApiService::class);

        // 1. Promote to operational inventory
        $medicine = $apiService->promoteToOperational($master);

        // 2. Ensure initial active batch exists so POS counter can sell it
        if ($medicine->batches()->count() === 0) {
            $defaultPrice = (float) ($medicine->unit_price ?: 10.00);
            $costPrice = (float) ($medicine->purchase_price ?: round($defaultPrice * 0.8, 2));

            $batch = \App\Models\MedicineBatch::create([
                'medicine_id'                  => $medicine->id,
                'batch_number'                 => 'INIT-' . strtoupper(substr(md5($medicine->id . time()), 0, 6)),
                'quantity'                     => 100,
                'purchase_price'               => $costPrice,
                'selling_price'                => $defaultPrice,
                'purchase_price_per_base_unit' => $costPrice,
                'selling_price_per_base_unit'  => $defaultPrice,
                'expiry_date'                  => now()->addYears(2)->toDateString(),
                'status'                       => 'active',
            ]);

            app(\App\Services\StockLedgerService::class)->recordMovement(
                medicineId: $medicine->id,
                batchId: $batch->id,
                type: 'OPENING_STOCK',
                referenceId: null,
                referenceType: null,
                selectedUnitId: $medicine->base_unit_id,
                quantity: 100,
                conversionToBase: 1.0,
                baseQuantity: 100,
                userId: auth()->id() ?? 1,
                notes: 'Auto-initialized opening stock on Master product import'
            );

            app(\App\Services\StockLedgerService::class)->syncInventory($medicine->id);
        }

        // 3. Clear search and add to cart
        $this->search = '';
        $this->addToCart($medicine->id);

        session()->flash('message', "Imported \"{$medicine->name}\" from Master catalog and added to cart!");
    }

    /**
     * Add product to cart with chosen packaging unit or barcode scan
     */
    public function addToCart($medicineId, $packagingId = null)
    {
        $medicine = Medicine::with(['batches' => function($q) {
            $q->where('quantity', '>', 0)->oldest('expiry_date');
        }, 'packagings.unit'])->find($medicineId);

        if (!$medicine) {
            session()->flash('error', 'Product not found!');
            return;
        }

        // Validate physical stock and unexpired valid stock
        $physicalStock = (float) $medicine->getPhysicalStock();
        $totalBaseAvailable = (float) $medicine->getAvailableStock();

        if ($physicalStock <= 0) {
            session()->flash('error', "{$medicine->name} is currently out of stock.");
            return;
        }

        if ($totalBaseAvailable <= 0) {
            session()->flash('error', "Cannot add {$medicine->name}: All available physical stock ({$physicalStock} {$medicine->base_unit}s) is expired!");
            return;
        }

        // Determine packaging level
        $pkg = null;
        if ($packagingId) {
            $pkg = $medicine->packagings->firstWhere('id', (int)$packagingId);
            if ($pkg && (float)$pkg->conversion_to_base > $totalBaseAvailable) {
                $unitName = $pkg->unit?->name ?? $pkg->display_name ?? 'Unit';
                session()->flash('error', "Insufficient stock for {$medicine->name} ({$unitName})! Available: {$totalBaseAvailable} {$medicine->base_unit}s.");
                return;
            }
        }
        if (!$pkg) {
            // Default to Base Unit or smallest saleable packaging that fits available stock
            $pkg = $medicine->packagings->where('allow_sale', true)->firstWhere('conversion_to_base', 1.0)
                ?: $medicine->packagings->where('allow_sale', true)->filter(fn($p) => (float)$p->conversion_to_base <= $totalBaseAvailable)->first();
        }

        $conversionToBase = $pkg ? (float)$pkg->conversion_to_base : 1.0;
        $unitName = $pkg?->unit?->name ?? $pkg?->display_name ?? ($medicine->base_unit ?: 'Tablet');
        $unitId = $pkg?->unit_id ?? $medicine->base_unit_id;
        $price = $pkg && $pkg->sale_price !== null ? (float)$pkg->sale_price : (float)($medicine->unit_price ?? 0);

        // FEFO: Find oldest valid, non-expired batch with available stock
        $now = now()->toDateString();
        $availableBatches = $medicine->batches->filter(function($b) use ($medicine, $now) {
            if ($b->quantity <= 0) return false;
            if ($b->status === 'expired' || $b->status === 'depleted') return false;
            if ($medicine->has_expiry && !empty($b->expiry_date)) {
                $exp = $b->expiry_date instanceof \DateTimeInterface 
                    ? $b->expiry_date->format('Y-m-d') 
                    : substr((string)$b->expiry_date, 0, 10);
                if ($exp < $now) {
                    return false;
                }
            }
            return true;
        })->sortBy('expiry_date');

        $batch = $availableBatches->first();

        if (!$batch) {
            session()->flash('error', "No valid/unexpired batch available for {$medicine->name}!");
            return;
        }

        $existingCartBase = collect($this->cart)->where('medicine_id', $medicine->id)->sum('base_qty');
        $requiredBase = $existingCartBase + $conversionToBase;

        if ($totalBaseAvailable < $requiredBase) {
            if ($existingCartBase >= $totalBaseAvailable) {
                session()->flash('error', "Cannot add more {$medicine->name}. Maximum available stock ({$totalBaseAvailable} {$medicine->base_unit}s) already added to cart.");
            } else {
                session()->flash('error', "Insufficient stock for {$medicine->name} ({$unitName})! Available: {$totalBaseAvailable} {$medicine->base_unit}s.");
            }
            return;
        }

        $cartKey = $medicine->id . '_' . ($pkg ? $pkg->id : 'base');

        if (isset($this->cart[$cartKey])) {
            $newQty = $this->cart[$cartKey]['qty'] + 1;
            $this->cart[$cartKey]['qty'] = $newQty;
            $this->cart[$cartKey]['base_qty'] = round($newQty * $conversionToBase, 4);
            $this->cart[$cartKey]['subtotal'] = round($newQty * $price, 2);
        } else {
            $this->cart[$cartKey] = [
                'cart_key' => $cartKey,
                'medicine_id' => $medicine->id,
                'batch_id' => $batch->id,
                'packaging_id' => $pkg?->id,
                'unit_id' => $unitId,
                'name' => $medicine->name,
                'generic_name' => $medicine->generic_name ?? ($medicine->is_general ? 'General Store' : 'Medicine'),
                'batch_number' => $batch->batch_number ?? 'DEFAULT',
                'expiry_date' => $batch->expiry_date ? $batch->expiry_date->format('d M Y') : 'N/A',
                'unit' => $unitName,
                'conversion_to_base' => $conversionToBase,
                'price' => (float) $price,
                'qty' => 1,
                'base_qty' => (float) $conversionToBase,
                'base_unit' => $medicine->base_unit ?: 'Tablet',
                'subtotal' => (float) $price,
                'total_base_available' => $totalBaseAvailable,
            ];
        }

        $this->dispatch('focus-product-search');
        $this->calculateTotals();
    }

    /**
     * Handle barcode scan in POS search input
     */
    public function scanBarcode($barcode)
    {
        $barcode = trim($barcode);
        if (empty($barcode)) {
            return;
        }

        $packagingService = app(PackagingService::class);
        $result = $packagingService->findByBarcode($barcode);

        if ($result) {
            $this->addToCart($result['medicine']->id, $result['packaging']?->id);
            $this->search = '';
            session()->flash('message', "Scanned: {$result['medicine']->name} ({$result['packaging']?->display_name})");
        } else {
            session()->flash('error', "Barcode '{$barcode}' not found!");
        }
    }

    /**
     * Switch packaging unit for an item currently in the cart
     */
    public function updateCartPackaging($cartKey, $newPackagingId)
    {
        if (!isset($this->cart[$cartKey])) {
            return;
        }

        $item = $this->cart[$cartKey];
        $medicine = Medicine::with(['packagings.unit', 'batches'])->find($item['medicine_id']);

        if (!$medicine) {
            return;
        }

        $newPkg = $medicine->packagings->firstWhere('id', (int)$newPackagingId);
        if (!$newPkg) {
            return;
        }

        $conversionToBase = (float)$newPkg->conversion_to_base;
        $price = $newPkg->sale_price !== null ? (float)$newPkg->sale_price : (float)$medicine->unit_price;
        $unitName = $newPkg->unit?->name ?? $newPkg->display_name ?? 'Unit';
        $newBaseQty = round($item['qty'] * $conversionToBase, 4);

        // Check stock availability
        $otherBaseQty = collect($this->cart)->reject(fn($c, $k) => $k === $cartKey)->where('medicine_id', $medicine->id)->sum('base_qty');
        $totalBaseAvailable = (float) $medicine->getAvailableStock();

        if ($totalBaseAvailable <= 0) {
            $msg = $medicine->getPhysicalStock() > 0
                ? "Cannot change packaging for {$medicine->name}: All available stock is expired."
                : "This medicine is currently out of stock.";
            session()->flash('error', $msg);
            return;
        }

        if ($totalBaseAvailable < ($otherBaseQty + $newBaseQty)) {
            session()->flash('error', "Insufficient stock for unit change! Available: {$totalBaseAvailable} {$medicine->base_unit}s.");
            return;
        }

        unset($this->cart[$cartKey]);

        $newCartKey = $medicine->id . '_' . $newPkg->id;

        $item['cart_key'] = $newCartKey;
        $item['packaging_id'] = $newPkg->id;
        $item['unit_id'] = $newPkg->unit_id;
        $item['unit'] = $unitName;
        $item['conversion_to_base'] = $conversionToBase;
        $item['price'] = $price;
        $item['base_qty'] = $newBaseQty;
        $item['subtotal'] = round($item['qty'] * $price, 2);
        $item['total_base_available'] = $totalBaseAvailable;

        $this->cart[$newCartKey] = $item;
        $this->calculateTotals();
    }

    public function incrementQty($cartKey)
    {
        if (isset($this->cart[$cartKey])) {
            $item = $this->cart[$cartKey];
            $medicine = Medicine::with('batches')->find($item['medicine_id']);

            if ($medicine) {
                $newQty = $item['qty'] + 1;
                $newBase = round($newQty * $item['conversion_to_base'], 4);

                $otherBase = collect($this->cart)->reject(fn($c, $k) => $k === $cartKey)->where('medicine_id', $medicine->id)->sum('base_qty');
                $totalAvailable = (float) $medicine->getAvailableStock();

                if ($totalAvailable <= 0) {
                    $msg = $medicine->getPhysicalStock() > 0
                        ? "Cannot add {$medicine->name}: All available stock is expired."
                        : "{$medicine->name} is currently out of stock.";
                    session()->flash('error', $msg);
                    return;
                }

                if ($totalAvailable < ($otherBase + $newBase)) {
                    session()->flash('error', "Insufficient stock! Only {$totalAvailable} {$medicine->base_unit}s available in total.");
                    return;
                }

                $this->cart[$cartKey]['qty'] = $newQty;
                $this->cart[$cartKey]['base_qty'] = $newBase;
                $this->cart[$cartKey]['subtotal'] = round($newQty * $item['price'], 2);
                $this->cart[$cartKey]['total_base_available'] = $totalAvailable;
                $this->calculateTotals();
            }
        }
    }

    public function updateQuantity($cartKey, $newQty)
    {
        if (!isset($this->cart[$cartKey])) {
            return;
        }

        $qty = (float) $newQty;
        if ($qty <= 0) {
            $this->removeItem($cartKey);
            return;
        }

        $item = $this->cart[$cartKey];
        $medicine = Medicine::with('batches')->find($item['medicine_id']);

        if (!$medicine) {
            session()->flash('error', 'Product not found!');
            return;
        }

        $totalAvailable = (float) $medicine->getAvailableStock();
        if ($totalAvailable <= 0) {
            $msg = $medicine->getPhysicalStock() > 0
                ? "Cannot add {$medicine->name}: All available stock is expired."
                : "{$medicine->name} is currently out of stock.";
            session()->flash('error', $msg);
            return;
        }

        $newBase = round($qty * $item['conversion_to_base'], 4);
        $otherBase = collect($this->cart)->reject(fn($c, $k) => $k === $cartKey)->where('medicine_id', $medicine->id)->sum('base_qty');

        if ($totalAvailable < ($otherBase + $newBase)) {
            session()->flash('error', "Insufficient stock for {$medicine->name}! Only {$totalAvailable} {$medicine->base_unit}s available in total.");
            return;
        }

        $this->cart[$cartKey]['qty'] = $qty;
        $this->cart[$cartKey]['base_qty'] = $newBase;
        $this->cart[$cartKey]['subtotal'] = round($qty * $item['price'], 2);
        $this->cart[$cartKey]['total_base_available'] = $totalAvailable;
        $this->calculateTotals();
    }

    public function decrementQty($cartKey)
    {
        if (isset($this->cart[$cartKey])) {
            if ($this->cart[$cartKey]['qty'] > 1) {
                $this->cart[$cartKey]['qty']--;
                $this->cart[$cartKey]['base_qty'] = round($this->cart[$cartKey]['qty'] * $this->cart[$cartKey]['conversion_to_base'], 4);
                $this->cart[$cartKey]['subtotal'] = round($this->cart[$cartKey]['qty'] * $this->cart[$cartKey]['price'], 2);
            } else {
                unset($this->cart[$cartKey]);
            }
            $this->calculateTotals();
        }
    }

    public function removeItem($cartKey) 
    { 
        unset($this->cart[$cartKey]); 
        $this->calculateTotals();
    }

    public function clearCart()
    {
        $this->cart = [];
        $this->discount = 0;
        $this->tax = 0;
        $this->paid_amount = 0;
        $this->checkoutIdempotencyKey = (string) Str::uuid();
        $this->calculateTotals();
    }

    public function updatedDiscount()
    {
        $this->calculateTotals();
    }

    public function updatedPaidAmount()
    {
        if ($this->payment_type === 'full') {
            $this->payment_type = 'partial';
        }
        $this->calculateTotals();
    }

    public function updatedPaymentType()
    {
        $this->calculateTotals();
    }

    public function updatedCustomerId()
    {
        if ($this->customer_id) {
            $customer = Customer::find($this->customer_id);
            $this->customer_outstanding = $customer ? $customer->outstanding_balance : 0;
        } else {
            $this->customer_outstanding = 0;
            $this->payment_type = 'full';
        }
        $this->calculateTotals();
    }

    public function calculateTotals()
    {
        $this->subtotal = round(collect($this->cart)->sum(fn($i) => ($i['price'] ?? 0) * ($i['qty'] ?? 1)), 2);
        $disc = is_numeric($this->discount) ? (float)$this->discount : 0;
        $tx = is_numeric($this->tax) ? (float)$this->tax : 0;
        
        $this->totalAmount = max(0, round(($this->subtotal - $disc) + $tx, 2));

        if ($this->payment_type === 'full') {
            $this->paid_amount = $this->totalAmount;
        } elseif ($this->payment_type === 'credit') {
            $this->paid_amount = 0;
        }
        
        $paid = is_numeric($this->paid_amount) ? (float)$this->paid_amount : 0;
        $this->changeAmount = max(0, round($paid - $this->totalAmount, 2));
    }

    public function openCustomerModal()
    {
        $this->showCustomerModal = true;
    }

    public function closeCustomerModal()
    {
        $this->showCustomerModal = false;
        $this->new_customer_name = '';
        $this->new_customer_phone = '';
    }

    public function saveCustomer()
    {
        $this->validate([
            'new_customer_name' => 'required|string|max:255',
            'new_customer_phone' => 'required|string|max:20',
        ]);

        $customer = Customer::create([
            'name' => $this->new_customer_name,
            'phone' => $this->new_customer_phone,
        ]);

        $this->customer_id = $customer->id;
        $this->closeCustomerModal();
    }

    public function checkout()
    {
        if (empty($this->cart)) {
            session()->flash('error', 'Cart is empty!');
            return;
        }

        try {
            if (!$this->customer_id && $this->payment_type !== 'full') {
                session()->flash('error', 'Only registered customers can use partial payment or credit.');
                return;
            }

            if ($this->payment_type === 'partial' && (empty($this->paid_amount) || $this->paid_amount <= 0 || $this->paid_amount > $this->totalAmount)) {
                 session()->flash('error', 'For partial payments, the paid amount must be greater than 0 and less than or equal to the total amount.');
                 return;
            }

            $lastSaleId = null;

            DB::transaction(function () use (&$lastSaleId) {
                $packagingService = app(PackagingService::class);
                $stockLedgerService = app(StockLedgerService::class);

                // 1. Recalculate available stock on server with row locking and validate every cart item
                $medicineRequirements = [];
                foreach ($this->cart as $item) {
                    $mId = (int)$item['medicine_id'];
                    $qty = (float)($item['qty'] ?? 1);
                    if ($qty <= 0) {
                        throw new \Exception("Invalid quantity for product " . ($item['name'] ?? "ID {$mId}"));
                    }

                    // Validate selected unit conversion
                    $pkgId = $item['packaging_id'] ?? null;
                    $conversion = 1.0;
                    if ($pkgId) {
                        $pkg = MedicinePackaging::find((int)$pkgId);
                        if ($pkg && (int)$pkg->medicine_id === $mId) {
                            $conversion = (float)($pkg->conversion_to_base ?: 1.0);
                        }
                    }
                    $baseNeeded = round($qty * $conversion, 4);

                    if (!isset($medicineRequirements[$mId])) {
                        $medicineRequirements[$mId] = [
                            'name' => $item['name'] ?? "Medicine #{$mId}",
                            'total_base_needed' => 0.0,
                        ];
                    }
                    $medicineRequirements[$mId]['total_base_needed'] += $baseNeeded;
                }

                $now = now()->toDateString();
                foreach ($medicineRequirements as $medicineId => $req) {
                    $med = Medicine::lockForUpdate()->find($medicineId);
                    if (!$med) {
                        throw new \Exception("Product '{$req['name']}' not found.");
                    }

                    $batchQuery = MedicineBatch::where('medicine_id', $medicineId)
                        ->where('quantity', '>', 0)
                        ->whereNotIn('status', ['expired', 'depleted']);

                    if ($med->has_expiry) {
                        $batchQuery->where(function ($q) use ($now) {
                            $q->whereNull('expiry_date')
                              ->orWhereDate('expiry_date', '>=', $now);
                        });
                    }

                    $availableBatches = $batchQuery->lockForUpdate()->get();
                    $availableStock = (float) $availableBatches->sum('quantity');

                    if ($availableStock <= 0) {
                        $physicalStock = (float) MedicineBatch::where('medicine_id', $medicineId)->where('quantity', '>', 0)->sum('quantity');
                        if ($physicalStock > 0) {
                            throw new \Exception("Cannot checkout {$med->name}: All available batches are expired.");
                        }
                        throw new \Exception("{$med->name} is currently out of stock.");
                    }

                    if ($availableStock < $req['total_base_needed']) {
                        throw new \Exception("Insufficient valid stock for {$med->name}! Required: {$req['total_base_needed']} {$med->base_unit}s, Available: {$availableStock} {$med->base_unit}s.");
                    }
                }

                $cashierId = auth()->id();
                if (!$cashierId) {
                    throw new \Exception('Authentication required to complete checkout.');
                }

                $idempotencyKey = trim((string) $this->checkoutIdempotencyKey);
                if ($idempotencyKey !== '') {
                    $existingSale = Sale::where('idempotency_key', $idempotencyKey)->first();
                    if ($existingSale) {
                        $lastSaleId = $existingSale->id;
                        return;
                    }
                }

                $paid = is_numeric($this->paid_amount) ? (float)$this->paid_amount : 0;
                $disc = is_numeric($this->discount) ? (float)$this->discount : 0;
                $tx = is_numeric($this->tax) ? (float)$this->tax : 0;
                
                $status = 'paid';
                if ($paid == 0 && $this->totalAmount > 0) {
                    $status = 'unpaid';
                } elseif ($paid < $this->totalAmount) {
                    $status = 'partial';
                }

                $invoiceNumber = app(InvoiceNumberService::class)->nextNumber('INV');

                $sale = Sale::create([
                    'invoice_number' => $invoiceNumber,
                    'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                    'terminal_id' => request()->header('X-Device-Id') ?: null,
                    'user_id' => $cashierId,
                    'customer_id' => $this->customer_id ?: null,
                    'subtotal' => $this->subtotal,
                    'discount' => $disc,
                    'tax' => $tx,
                    'total_amount' => $this->totalAmount,
                    'paid_amount' => $paid,
                    'change_amount' => $this->changeAmount,
                    'payment_status' => $status,
                ]);

                if ($paid > 0 && $this->customer_id) {
                    \App\Models\CustomerPayment::create([
                        'customer_id' => $this->customer_id,
                        'sale_id' => $sale->id,
                        'amount' => $paid,
                        'payment_method' => 'cash',
                        'payment_date' => now(),
                        'user_id' => $cashierId,
                        'remarks' => 'Initial payment for ' . $sale->invoice_number,
                    ]);
                }

                $lastSaleId = $sale->id;

                foreach ($this->cart as $item) {
                    $medicineId = (int)$item['medicine_id'];
                    $baseQuantityNeeded = (float)$item['base_qty'];

                    // Allocate batches using FEFO with row locks
                    $allocatedBatches = $packagingService->allocateBatchesFefo($medicineId, $baseQuantityNeeded);

                    foreach ($allocatedBatches as $allocation) {
                        $batch = $allocation['batch'];
                        $deductedBase = (float)($allocation['allocated_quantity'] ?? $allocation['base_quantity'] ?? $allocation['allocated_base_quantity'] ?? 0);

                        // Calculate item proportion if split across batches
                        $itemQtyProportion = $baseQuantityNeeded > 0 ? ($deductedBase / $baseQuantityNeeded) * $item['qty'] : $item['qty'];
                        $subtotalProportion = round($itemQtyProportion * $item['price'], 2);

                        $saleItem = SaleItem::create([
                            'sale_id' => $sale->id,
                            'medicine_id' => $medicineId,
                            'batch_id' => $batch->id,
                            'packaging_id' => $item['packaging_id'] ?? null,
                            'unit_id' => $item['unit_id'] ?? null,
                            'unit' => $item['unit'] ?? 'base',
                            'conversion_to_base' => $item['conversion_to_base'] ?? 1.0,
                            'quantity' => round($itemQtyProportion, 4),
                            'base_quantity' => $deductedBase,
                            'unit_price' => $item['price'],
                            'subtotal' => $subtotalProportion,
                        ]);

                        // 1. Decrement batch stock in strictly Base Units
                        $batch->decrement('quantity', $deductedBase);
                        if ($batch->fresh()->quantity <= 0) {
                            $batch->update(['status' => 'depleted']);
                        }

                        // 2. Record immutable stock movement
                        $stockLedgerService->recordMovement(
                            medicineId: $medicineId,
                            batchId: $batch->id,
                            type: 'SALE',
                            referenceId: $saleItem->id,
                            referenceType: SaleItem::class,
                            selectedUnitId: $item['unit_id'] ?? null,
                            quantity: $itemQtyProportion,
                            conversionToBase: $item['conversion_to_base'] ?? 1.0,
                            baseQuantity: $deductedBase,
                            userId: auth()->id() ?? 1,
                            notes: "POS Checkout #{$sale->invoice_number}: {$itemQtyProportion} {$item['unit']} (batch {$batch->batch_number})"
                        );
                    }
                }

                if ($sale->uuid) {
                    app(\App\Services\Firebase\FirebaseOutboxService::class)->enqueue(
                        eventType: 'sale.created',
                        aggregateType: 'sale',
                        aggregateUuid: $sale->uuid,
                        payload: [
                            'invoice_number' => $sale->invoice_number,
                            'idempotency_key' => $sale->idempotency_key,
                            'terminal_id' => $sale->terminal_id,
                            'subtotal' => (float) $sale->subtotal,
                            'discount' => (float) ($sale->discount ?? 0),
                            'tax' => (float) ($sale->tax ?? 0),
                            'total_amount' => (float) $sale->total_amount,
                            'paid_amount' => (float) $sale->paid_amount,
                            'payment_status' => $sale->payment_status,
                            'created_at' => $sale->created_at?->toIso8601String() ?? now()->toIso8601String(),
                        ]
                    );
                }
            });

            $this->clearCart();
            $this->completedSale = Sale::with(['items.medicine', 'items.packaging', 'customer', 'user'])->find($lastSaleId);
            $this->showInvoiceModal = true;
            $this->dispatch('stockUpdated');
            $this->dispatch('focus-product-search');
            session()->flash('message', 'Sale Successful & Stock Deducted in Base Units!');
            session()->flash('last_sale_id', $lastSaleId);

        } catch (\Exception $e) {
            session()->flash('error', 'Checkout Error: ' . $e->getMessage());
        }
    }

    public function closeInvoiceModal()
    {
        $this->showInvoiceModal = false;
        $this->completedSale = null;
        $this->dispatch('focus-product-search');
    }
}