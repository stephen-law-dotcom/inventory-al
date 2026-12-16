<?php

namespace Tests\Feature;

use App\Http\Controllers\Inventory\PurchaseRequestApprovalController;
use App\Models\Camp;
use App\Models\Company;
use App\Models\InventoryItem;
use App\Models\ItemCategory;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Models\Role;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\CampStockService;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Tests\TestCase;

class WorkflowQualityFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_request_rejection_requires_a_reason(): void
    {
        $controller = app(PurchaseRequestApprovalController::class);
        $method = new ReflectionMethod($controller, 'reject');
        $method->setAccessible(true);

        $this->expectException(ValidationException::class);
        $method->invoke($controller, Request::create('/', 'POST'), new PurchaseRequestItem, 'logistic');
    }

    public function test_stale_vendor_rejection_cannot_move_to_the_next_approval_stage(): void
    {
        $role = Role::create([
            'name' => 'Administrator',
            'slug' => 'admin-vendor-race-test',
            'permissions' => ['*'],
            'is_admin' => true,
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $company = Company::create([
            'code' => 'VRT',
            'name' => 'Vendor Race Test',
            'order_request_code' => 'VRT-OR',
        ]);
        $camp = Camp::create([
            'code' => 'VRT-CAMP',
            'name' => 'Vendor Race Camp',
            'company_name' => $company->name,
            'company_id' => $company->id,
        ]);
        $category = ItemCategory::create([
            'code' => 'VRT-ITEM',
            'name' => 'Vendor Race Item',
            'uses_inventory_planning' => false,
        ]);
        $item = InventoryItem::create([
            'sku' => 'VRT-001',
            'name' => 'Barang Uji Vendor Race',
            'category' => $category->name,
            'item_category_id' => $category->id,
            'uom' => 'pcs',
        ]);
        $purchaseRequest = PurchaseRequest::create([
            'number' => '001/VRT-OR/12-26',
            'camp_id' => $camp->id,
            'requested_at' => now()->toDateString(),
            'requested_by' => $user->name,
            'status' => 'procurement_approval',
        ]);
        $requestItem = $purchaseRequest->items()->create([
            'inventory_item_id' => $item->id,
            'quantity' => 1,
            'uom' => 'pcs',
            'status' => 'vendor_selected',
            'manager_camp_approval_status' => 'approved',
            'director_approval_status' => 'not_required',
            'procurement_approval_status' => 'pending_director',
        ]);

        $this->actingAs($user)
            ->post(route('request-items.procurement-reject', $requestItem), [
                'expected_stage' => 'pending_equipment',
                'procurement_rejection_note' => 'Keputusan lama tidak boleh berpindah tahap.',
            ])
            ->assertSessionHas('error');

        $requestItem->refresh();
        $this->assertSame('vendor_selected', $requestItem->status);
        $this->assertSame('pending_director', $requestItem->procurement_approval_status);
        $this->assertNull($requestItem->procurement_rejection_note);

        $this->actingAs($user)
            ->post(route('request-items.procurement-reject', $requestItem), [
                'expected_stage' => 'pending_director',
                'procurement_rejection_note' => 'Direktur menolak pengadaan.',
            ])
            ->assertSessionHas('success');

        $requestItem->refresh();
        $this->assertSame('rejected', $requestItem->status);
        $this->assertSame('rejected', $requestItem->procurement_approval_status);
        $this->assertSame('Direktur menolak pengadaan.', $requestItem->procurement_rejection_note);
    }

    public function test_manual_min_max_is_used_for_non_planning_items(): void
    {
        $category = new ItemCategory(['name' => 'Sparepart', 'uses_inventory_planning' => false]);
        $item = new InventoryItem(['minimum_stock' => 5, 'maximum_stock' => 20]);
        $item->setRelation('itemCategory', $category);

        $this->assertSame(5, $item->minimumStockLevel());
        $this->assertSame(20, $item->maximumStockLevel());
    }

    public function test_camp_stock_changes_are_recorded_and_included_in_stock_movement_report(): void
    {
        [$user, $camp, $item] = $this->stockFixtures();
        $this->actingAs($user);

        CampStockService::increase($camp->id, $item->id, 10, 'site_receipt', null, 'Penerimaan site');
        CampStockService::decrease($camp->id, $item->id, 3, 'usage', null, 'Pemakaian unit');

        $this->assertDatabaseHas('camp_stock_movements', [
            'camp_id' => $camp->id,
            'inventory_item_id' => $item->id,
            'type' => 'site_receipt',
            'stock_before' => 0,
            'stock_after' => 10,
        ]);
        $this->assertDatabaseHas('camp_stock_movements', [
            'camp_id' => $camp->id,
            'inventory_item_id' => $item->id,
            'type' => 'usage',
            'stock_before' => 10,
            'stock_after' => 7,
        ]);

        $report = app(ReportService::class)->build('stock_movements', $user, [], false);

        $this->assertCount(2, $report['rows']);
        $this->assertSame(
            ['PT Adimitra Test / Site Nunukan', 'PT Adimitra Test / Site Nunukan'],
            $report['rows']->pluck('location')->all(),
        );
    }

    public function test_notification_page_only_shows_the_authenticated_users_notifications(): void
    {
        $role = Role::create([
            'name' => 'Administrator',
            'slug' => 'admin-test',
            'permissions' => ['*'],
            'is_admin' => true,
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $otherUser = User::factory()->create(['role_id' => $role->id]);

        SystemNotification::create(['user_id' => $user->id, 'title' => 'Notifikasi milik saya']);
        SystemNotification::create(['user_id' => $otherUser->id, 'title' => 'Notifikasi user lain']);

        $this->actingAs($user)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Notifikasi milik saya')
            ->assertDontSee('Notifikasi user lain');

        $this->post(route('notifications.read-all'))->assertRedirect();
        $this->assertDatabaseMissing('system_notifications', [
            'user_id' => $user->id,
            'read_at' => null,
        ]);
        $this->assertDatabaseHas('system_notifications', [
            'user_id' => $otherUser->id,
            'read_at' => null,
        ]);
    }

    private function stockFixtures(): array
    {
        $role = Role::create([
            'name' => 'Administrator',
            'slug' => 'admin-stock-test',
            'permissions' => ['*'],
            'is_admin' => true,
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $company = Company::create([
            'code' => 'AML-T',
            'name' => 'PT Adimitra Test',
            'order_request_code' => 'AML-T-OR',
        ]);
        $camp = Camp::create([
            'code' => 'NUN-T',
            'name' => 'Site Nunukan',
            'company_name' => $company->name,
            'company_id' => $company->id,
        ]);
        $category = ItemCategory::create([
            'code' => 'SP-T',
            'name' => 'Sparepart Test',
            'uses_inventory_planning' => false,
        ]);
        $item = InventoryItem::create([
            'sku' => 'ITEM-T',
            'name' => 'Item Test',
            'category' => $category->name,
            'item_category_id' => $category->id,
            'uom' => 'pcs',
            'minimum_stock' => 2,
            'maximum_stock' => 10,
        ]);

        return [$user, $camp, $item];
    }
}
