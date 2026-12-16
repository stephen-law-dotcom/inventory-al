<?php

namespace Tests\Feature;

use App\Http\Controllers\Inventory\PurchaseRequestController;
use App\Models\Camp;
use App\Models\Company;
use App\Models\InventoryItem;
use App\Models\ItemCategory;
use App\Models\PurchaseRequest;
use App\Models\Role;
use App\Models\Unit;
use App\Models\UnitOfMeasure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class PurchaseRequestControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_request_can_be_created_posted_and_approved_through_dedicated_controllers(): void
    {
        [$admin, $company, $camp, $unit, $item] = $this->fixtures();

        $this->actingAs($admin)
            ->get(route('requests'))
            ->assertOk();

        $this->actingAs($admin)
            ->get(route('purchase-requests.create', ['company_id' => $company->id]))
            ->assertOk();

        $this->actingAs($admin)
            ->post(route('purchase-requests.store'), [
                'company_id' => $company->id,
                'camp_id' => $camp->id,
                'purpose' => 'Pengujian pemisahan controller',
                'action' => 'post',
                'items' => [[
                    'unit_id' => $unit->id,
                    'inventory_item_id' => $item->id,
                    'quantity' => 2,
                    'uom' => $item->uom,
                    'specification' => 'Spesifikasi pengujian',
                ]],
            ])
            ->assertRedirect(route('requests', ['company_id' => $company->id]));

        $purchaseRequest = PurchaseRequest::with('items')->firstOrFail();
        $requestItem = $purchaseRequest->items->first();

        $this->assertSame('submitted', $purchaseRequest->status);

        $this->actingAs($admin)
            ->get(route('purchase-requests.review', $purchaseRequest))
            ->assertOk()
            ->assertSee($purchaseRequest->number);

        $this->actingAs($admin)
            ->get(route('purchase-requests.print', $purchaseRequest))
            ->assertOk()
            ->assertSee($purchaseRequest->number);

        $this->actingAs($admin)
            ->get(route('approvals.review', $purchaseRequest))
            ->assertOk();

        $this->actingAs($admin)
            ->post(route('request-items.approve-equipment', $requestItem))
            ->assertSessionHas('success');

        $this->actingAs($admin)
            ->post(route('request-items.reject-equipment', $requestItem->fresh()), [
                'rejection_note' => 'Keputusan dari tampilan lama tidak boleh menimpa approval.',
            ])
            ->assertSessionHas('error');
        $this->assertSame('logistic_checked', $requestItem->fresh()->status);

        $this->actingAs($admin)
            ->post(route('request-items.approve-ppic', $requestItem->fresh()))
            ->assertSessionHas('success');

        $this->actingAs($admin)
            ->post(route('request-items.approve-manager-camp', $requestItem->fresh()))
            ->assertSessionHas('success');

        $this->assertSame('ready_for_quotation', $requestItem->fresh()->status);
        $this->assertSame('ready_for_quotation', $purchaseRequest->fresh()->status);

        $this->actingAs($admin)
            ->get(route('vendor-prices', ['company_id' => $company->id]))
            ->assertOk()
            ->assertSee($purchaseRequest->number);

        $this->actingAs($admin)
            ->get(route('vendor-prices.review', $requestItem->fresh()))
            ->assertOk()
            ->assertSee($item->name);

        $this->actingAs($admin)
            ->get(route('vendor-prices.print', $requestItem->fresh()))
            ->assertOk()
            ->assertSee($item->name);
    }

    public function test_stale_draft_edit_cannot_change_an_order_request_that_was_already_posted(): void
    {
        [$admin, $company, $camp, $unit, $item] = $this->fixtures();
        $purchaseRequest = PurchaseRequest::create([
            'number' => '001/AML-OR/12-26',
            'camp_id' => $camp->id,
            'requested_at' => now()->toDateString(),
            'requested_by' => $admin->name,
            'purpose' => 'Tujuan awal',
            'status' => 'draft',
        ]);
        $requestItem = $purchaseRequest->items()->create([
            'unit_id' => $unit->id,
            'inventory_item_id' => $item->id,
            'quantity' => 2,
            'uom' => $item->uom,
            'status' => 'draft',
        ]);
        $stalePurchaseRequest = PurchaseRequest::with('camp')->findOrFail($purchaseRequest->id);

        $purchaseRequest->update(['status' => 'submitted']);
        $requestItem->update([
            'status' => 'submitted',
            'logistic_approval_status' => 'pending',
        ]);

        $httpRequest = Request::create('/order-requests/'.$purchaseRequest->id, 'PUT', [
            'company_id' => $company->id,
            'camp_id' => $camp->id,
            'purpose' => 'Ditimpa dari form lama',
            'action' => 'save_draft',
            'items' => [[
                'id' => $requestItem->id,
                'unit_id' => $unit->id,
                'inventory_item_id' => $item->id,
                'quantity' => 9,
                'uom' => $item->uom,
            ]],
        ]);
        $httpRequest->setLaravelSession(app('session')->driver());
        $httpRequest->setUserResolver(fn () => $admin);

        $this->actingAs($admin);
        app(PurchaseRequestController::class)->update($httpRequest, $stalePurchaseRequest);

        $this->assertDatabaseHas('purchase_requests', [
            'id' => $purchaseRequest->id,
            'status' => 'submitted',
            'purpose' => 'Tujuan awal',
        ]);
        $this->assertDatabaseHas('purchase_request_items', [
            'id' => $requestItem->id,
            'status' => 'submitted',
            'quantity' => 2,
        ]);
    }

    public function test_stale_post_and_delete_actions_cannot_override_a_processed_order_request(): void
    {
        [$admin, , $camp, $unit, $item] = $this->fixtures();
        $purchaseRequest = PurchaseRequest::create([
            'number' => '002/AML-OR/12-26',
            'camp_id' => $camp->id,
            'requested_at' => now()->toDateString(),
            'requested_by' => $admin->name,
            'status' => 'draft',
        ]);
        $requestItem = $purchaseRequest->items()->create([
            'unit_id' => $unit->id,
            'inventory_item_id' => $item->id,
            'quantity' => 2,
            'uom' => $item->uom,
            'status' => 'draft',
        ]);
        $staleForPost = PurchaseRequest::with('camp')->findOrFail($purchaseRequest->id);
        $staleForDelete = PurchaseRequest::with('camp')->findOrFail($purchaseRequest->id);

        $purchaseRequest->update([
            'status' => 'logistic_checked',
            'logistic_approval_status' => 'approved',
        ]);
        $requestItem->update([
            'status' => 'logistic_checked',
            'logistic_approval_status' => 'approved',
        ]);

        $this->actingAs($admin);
        app(PurchaseRequestController::class)->post($staleForPost);
        app(PurchaseRequestController::class)->destroy($staleForDelete);

        $this->assertDatabaseHas('purchase_requests', [
            'id' => $purchaseRequest->id,
            'status' => 'logistic_checked',
            'logistic_approval_status' => 'approved',
        ]);
        $this->assertDatabaseHas('purchase_request_items', [
            'id' => $requestItem->id,
            'status' => 'logistic_checked',
            'logistic_approval_status' => 'approved',
        ]);
    }

    private function fixtures(): array
    {
        $role = Role::create([
            'name' => 'Administrator',
            'slug' => 'admin',
            'permissions' => ['*'],
            'can_see_prices' => true,
            'is_admin' => true,
        ]);
        $admin = User::factory()->create(['role_id' => $role->id]);
        $company = Company::create([
            'code' => 'AML',
            'name' => 'PT Adimitra Lestari',
            'order_request_code' => 'AML-OR',
        ]);
        $camp = Camp::create([
            'company_id' => $company->id,
            'company_name' => $company->name,
            'code' => 'NNK',
            'name' => 'Site Nunukan',
        ]);
        $unit = Unit::create([
            'camp_id' => $camp->id,
            'code' => 'DT-01',
            'name' => 'Dump Truck 01',
        ]);
        $category = ItemCategory::create([
            'code' => 'SP',
            'name' => 'Spare Part',
            'uses_inventory_planning' => false,
        ]);
        UnitOfMeasure::create(['code' => 'pcs', 'name' => 'Pieces']);
        $item = InventoryItem::create([
            'sku' => 'SP-001',
            'name' => 'Filter Oli',
            'item_category_id' => $category->id,
            'category' => $category->name,
            'uom' => 'pcs',
            'minimum_stock' => 1,
            'maximum_stock' => 5,
            'stock_on_hand' => 0,
        ]);

        return [$admin, $company, $camp, $unit, $item];
    }
}
