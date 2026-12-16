<?php

namespace Tests\Feature;

use App\Models\Camp;
use App\Models\CampStock;
use App\Models\Company;
use App\Models\InventoryItem;
use App\Models\ItemCategory;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Role;
use App\Models\SiteDispatch;
use App\Models\Unit;
use App\Models\UnitOfMeasure;
use App\Models\UsageLog;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorQuotation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryEndToEndFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_complete_flow_from_order_request_to_usage_reports(): void
    {
        [$admin, $company, $camp, $unit, $item, $vendor] = $this->fixtures();

        $this->actingAs($admin)
            ->post(route('purchase-requests.store'), [
                'company_id' => $company->id,
                'camp_id' => $camp->id,
                'purpose' => 'Pengujian alur inventori lengkap',
                'action' => 'post',
                'items' => [[
                    'unit_id' => $unit->id,
                    'inventory_item_id' => $item->id,
                    'quantity' => 10,
                    'uom' => $item->uom,
                    'specification' => 'Filter oli untuk perawatan berkala',
                ]],
            ])
            ->assertSessionHasNoErrors();

        $purchaseRequest = PurchaseRequest::with('items')->firstOrFail();
        $requestItem = $purchaseRequest->items->first();
        $this->assertSame('submitted', $purchaseRequest->status);

        $this->actingAs($admin)
            ->post(route('request-items.approve-equipment', $requestItem))
            ->assertSessionHas('success');
        $this->actingAs($admin)
            ->post(route('request-items.approve-ppic', $requestItem->fresh()))
            ->assertSessionHas('success');
        $this->actingAs($admin)
            ->post(route('request-items.approve-manager-camp', $requestItem->fresh()))
            ->assertSessionHas('success');

        $this->assertSame('ready_for_quotation', $requestItem->fresh()->status);

        $this->actingAs($admin)
            ->post(route('quotations.store', $requestItem->fresh()), [
                'quotations' => [[
                    'vendor_id' => $vendor->id,
                    'unit_price' => 100000,
                    'currency_code' => 'IDR',
                    'reference_exchange_rate' => 1,
                    'exchange_rate' => 1,
                    'available_quantity' => 10,
                    'lead_time_days' => 5,
                    'notes' => 'Penawaran untuk pengujian lengkap',
                ]],
            ])
            ->assertSessionHas('success');

        $quotation = VendorQuotation::firstOrFail();
        $this->actingAs($admin)
            ->post(route('vendor-quotations.select', $quotation))
            ->assertSessionHas('success');
        $this->assertSame('vendor_selected', $requestItem->fresh()->status);

        $this->actingAs($admin)
            ->post(route('request-items.procurement-submit', $requestItem->fresh()))
            ->assertSessionHas('success');
        $this->actingAs($admin)
            ->post(route('request-items.procurement-approve-equipment', $requestItem->fresh()))
            ->assertSessionHas('success');
        $this->actingAs($admin)
            ->post(route('request-items.procurement-approve-director', $requestItem->fresh()))
            ->assertSessionHas('success');

        $this->assertSame('approved', $requestItem->fresh()->procurement_approval_status);

        $this->actingAs($admin)
            ->post(route('purchase-orders.store'), [
                'action' => 'draft',
                'ordered_at' => now()->toDateString(),
                'expected_at' => now()->addDays(5)->toDateString(),
                'delivery_destination' => 'warehouse',
                'selected_quotations' => [$quotation->id],
            ])
            ->assertSessionHas('success');

        $purchaseOrder = PurchaseOrder::with('items')->firstOrFail();
        $this->assertSame('draft', $purchaseOrder->status);
        $this->assertSame(1000000.0, (float) $purchaseOrder->grand_total);

        $this->actingAs($admin)
            ->post(route('purchase-orders.propose', $purchaseOrder))
            ->assertSessionHas('success');
        $this->actingAs($admin)
            ->post(route('purchase-orders.check', $purchaseOrder->fresh()))
            ->assertSessionHas('success');
        $this->actingAs($admin)
            ->post(route('purchase-orders.ppic-review', $purchaseOrder->fresh()))
            ->assertSessionHas('success');
        $this->actingAs($admin)
            ->post(route('purchase-orders.submit', $purchaseOrder->fresh()))
            ->assertSessionHas('success');
        $this->actingAs($admin)
            ->post(route('purchase-orders.issue', $purchaseOrder->fresh()))
            ->assertSessionHas('success');

        $purchaseOrder->refresh()->load('items');
        $orderItem = $purchaseOrder->items->first();
        $this->assertSame('submitted', $purchaseOrder->status);

        $this->actingAs($admin)
            ->post(route('goods-receipts.store', $purchaseOrder), [
                'invoice_number' => 'INV-E2E-001',
                'received_by' => 'Petugas Gudang',
                'items' => [[
                    'purchase_order_item_id' => $orderItem->id,
                    'quantity_received' => 10,
                    'condition' => 'good',
                ]],
            ])
            ->assertSessionHas('success');

        $receiptItem = $orderItem->goodsReceiptItems()->firstOrFail();
        $this->assertSame(10, (int) $item->fresh()->stock_on_hand);

        $this->actingAs($admin)
            ->post(route('dispatches.store'), [
                'camp_id' => $camp->id,
                'driver_name' => 'Ekspedisi Pengujian',
                'vehicle_number' => 'KT 1000 E2E',
                'items' => [[
                    'goods_receipt_item_id' => $receiptItem->id,
                    'quantity_sent' => 10,
                    'notes' => 'Dikirim untuk kebutuhan unit',
                ]],
            ])
            ->assertSessionHas('success');

        $dispatch = SiteDispatch::with('items')->firstOrFail();
        $dispatchItem = $dispatch->items->first();
        $this->assertSame('draft', $dispatch->status);
        $this->assertSame(10, (int) $item->fresh()->stock_on_hand);

        $this->actingAs($admin)
            ->post(route('dispatches.send', $dispatch))
            ->assertSessionHas('success');
        $this->assertSame(0, (int) $item->fresh()->stock_on_hand);
        $this->assertSame(10, (int) $item->fresh()->stock_reserved);

        $this->actingAs($admin)
            ->post(route('site-receipts.store', $dispatch->fresh()), [
                'items' => [[
                    'site_dispatch_item_id' => $dispatchItem->id,
                    'quantity_received' => 10,
                    'condition' => 'good',
                ]],
            ])
            ->assertSessionHas('success');

        $this->assertSame('received_good', $dispatch->fresh()->status);
        $this->assertSame(0, (int) $item->fresh()->stock_reserved);
        $this->assertSame(10.0, (float) CampStock::where([
            'camp_id' => $camp->id,
            'inventory_item_id' => $item->id,
        ])->value('quantity'));

        $this->actingAs($admin)
            ->post(route('usage-logs.store'), [
                'used_at' => now()->toDateString(),
                'unit_id' => $unit->id,
                'inventory_item_id' => $item->id,
                'usage_type' => 'sparepart',
                'quantity' => 4,
                'reference_number' => 'USG-E2E-001',
                'notes' => 'Pemakaian untuk servis unit',
            ])
            ->assertSessionHas('success');

        $this->assertSame(6.0, (float) CampStock::where([
            'camp_id' => $camp->id,
            'inventory_item_id' => $item->id,
        ])->value('quantity'));
        $this->assertDatabaseHas('usage_logs', [
            'unit_id' => $unit->id,
            'inventory_item_id' => $item->id,
            'quantity' => 4,
            'uom' => 'pcs',
            'reference_number' => 'USG-E2E-001',
        ]);

        $usageLog = UsageLog::firstOrFail();
        $this->actingAs($admin)
            ->get(route('reports.show', ['reportType' => 'usage', 'item_id' => $item->id]))
            ->assertOk()
            ->assertSee($item->name)
            ->assertSee($unit->code)
            ->assertSee($usageLog->reference_number);

        $this->actingAs($admin)
            ->get(route('reports.show', ['reportType' => 'stock-movements', 'item_id' => $item->id]))
            ->assertOk()
            ->assertSee($item->name)
            ->assertSee('Pemakaian');
    }

    private function fixtures(): array
    {
        $role = Role::create([
            'name' => 'Administrator E2E',
            'slug' => 'administrator-e2e',
            'permissions' => ['*'],
            'can_see_prices' => true,
            'is_admin' => true,
        ]);
        $admin = User::factory()->create(['role_id' => $role->id]);
        $company = Company::create([
            'code' => 'E2E',
            'name' => 'PT Pengujian Alur Lengkap',
            'order_request_code' => 'E2E-OR',
        ]);
        $camp = Camp::create([
            'company_id' => $company->id,
            'company_name' => $company->name,
            'code' => 'SITE-E2E',
            'name' => 'Site Pengujian',
        ]);
        $unit = Unit::create([
            'camp_id' => $camp->id,
            'code' => 'DT-E2E-01',
            'name' => 'Dump Truck Pengujian',
            'type' => 'Dump Truck',
        ]);
        UnitOfMeasure::create([
            'code' => 'pcs',
            'name' => 'Pieces',
        ]);
        $category = ItemCategory::create([
            'code' => 'SP-E2E',
            'name' => 'Spare Part Pengujian',
            'uses_inventory_planning' => false,
        ]);
        $item = InventoryItem::create([
            'sku' => 'FILTER-E2E-001',
            'name' => 'Filter Oli Pengujian',
            'item_category_id' => $category->id,
            'category' => $category->name,
            'uom' => 'pcs',
            'minimum_stock' => 1,
            'maximum_stock' => 20,
            'stock_on_hand' => 0,
            'stock_reserved' => 0,
        ]);
        $vendor = Vendor::create([
            'code' => 'V-E2E-001',
            'name' => 'Vendor Pengujian',
        ]);

        return [$admin, $company, $camp, $unit, $item, $vendor];
    }
}
