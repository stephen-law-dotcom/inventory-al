<?php

namespace Tests\Feature;

use App\Models\Camp;
use App\Models\CampStock;
use App\Models\Company;
use App\Models\InventoryItem;
use App\Models\ItemCategory;
use App\Models\Role;
use App\Models\Unit;
use App\Models\UnitOfMeasure;
use App\Models\UsageImportBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class UsageImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_operational_import_is_previewed_and_reduces_camp_stock_after_confirmation(): void
    {
        [$user, $camp, $unit, $item] = $this->fixtures();

        $preview = $this->actingAs($user)->post(route('usage-import.preview'), [
            'mode' => UsageImportBatch::MODE_OPERATIONAL,
            'period' => now()->format('Y-m'),
            'import_file' => $this->csv($camp, $unit, $item, 3),
        ]);

        $preview->assertOk()
            ->assertViewIs('inventory.usage.import-preview')
            ->assertSee('Stok akan berkurang')
            ->assertSee($item->name);

        $token = $preview->viewData('token');
        $this->assertNotEmpty($token);

        $this->actingAs($user)
            ->post(route('usage-import.confirm'), ['token' => $token])
            ->assertRedirect(route('usage', [
                'date_from' => now()->startOfMonth()->toDateString(),
                'date_to' => now()->endOfMonth()->toDateString(),
            ]))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('usage_logs', [
            'unit_id' => $unit->id,
            'inventory_item_id' => $item->id,
            'quantity' => 3,
            'reference_number' => 'BON-001',
        ]);
        $this->assertDatabaseHas('usage_import_batches', [
            'mode' => UsageImportBatch::MODE_OPERATIONAL,
            'row_count' => 1,
        ]);
        $this->assertSame(7.0, (float) CampStock::where([
            'camp_id' => $camp->id,
            'inventory_item_id' => $item->id,
        ])->value('quantity'));
    }

    public function test_history_import_creates_usage_without_changing_stock_and_rejects_duplicate_file(): void
    {
        [$user, $camp, $unit, $item] = $this->fixtures();

        $firstPreview = $this->actingAs($user)->post(route('usage-import.preview'), [
            'mode' => UsageImportBatch::MODE_HISTORY,
            'period' => now()->format('Y-m'),
            'import_file' => $this->csv($camp, $unit, $item, 4),
        ]);
        $token = $firstPreview->viewData('token');

        $this->actingAs($user)->post(route('usage-import.confirm'), ['token' => $token])->assertSessionHas('success');

        $this->assertSame(10.0, (float) CampStock::where([
            'camp_id' => $camp->id,
            'inventory_item_id' => $item->id,
        ])->value('quantity'));

        $duplicatePreview = $this->actingAs($user)->post(route('usage-import.preview'), [
            'mode' => UsageImportBatch::MODE_OPERATIONAL,
            'period' => now()->format('Y-m'),
            'import_file' => $this->csv($camp, $unit, $item, 4),
        ]);

        $duplicatePreview->assertOk()->assertSee('Data yang sama sudah pernah diimpor');
        $this->assertNull($duplicatePreview->viewData('token'));
        $this->assertDatabaseCount('usage_logs', 1);
    }

    public function test_template_can_be_downloaded(): void
    {
        [$user] = $this->fixtures();

        $this->actingAs($user)
            ->get(route('usage-import.template'))
            ->assertOk()
            ->assertDownload('template-import-pemakaian.xlsx');
    }

    public function test_operational_preview_blocks_import_when_camp_stock_is_insufficient(): void
    {
        [$user, $camp, $unit, $item] = $this->fixtures();

        $preview = $this->actingAs($user)->post(route('usage-import.preview'), [
            'mode' => UsageImportBatch::MODE_OPERATIONAL,
            'period' => now()->format('Y-m'),
            'import_file' => $this->csv($camp, $unit, $item, 11),
        ]);

        $preview->assertOk()->assertSee('Stok camp tidak cukup');
        $this->assertNull($preview->viewData('token'));
        $this->assertDatabaseCount('usage_logs', 0);
        $this->assertSame(10.0, (float) CampStock::where([
            'camp_id' => $camp->id,
            'inventory_item_id' => $item->id,
        ])->value('quantity'));
    }

    private function csv(Camp $camp, Unit $unit, InventoryItem $item, int $quantity): UploadedFile
    {
        $content = implode("\n", [
            'tanggal,kode_camp,kode_unit,sku_barang,jenis_pemakaian,jumlah,shift,meter_reading,nomor_referensi,mekanik_operator,lokasi,catatan',
            implode(',', [now()->toDateString(), $camp->code, $unit->code, $item->sku, 'sparepart', $quantity, 'Day', '1200', 'BON-001', 'Operator A', 'Workshop', 'Testing import']),
        ]);

        return UploadedFile::fake()->createWithContent('pemakaian.csv', $content);
    }

    private function fixtures(): array
    {
        $role = Role::create([
            'name' => 'Administrator',
            'slug' => 'admin-usage-import-test',
            'permissions' => ['*'],
            'can_see_prices' => true,
            'is_admin' => true,
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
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
            'type' => 'Dump Truck',
        ]);
        UnitOfMeasure::create(['code' => 'pcs', 'name' => 'Pieces']);
        $category = ItemCategory::create([
            'code' => 'SP',
            'name' => 'Spare Part',
            'uses_inventory_planning' => false,
        ]);
        $item = InventoryItem::create([
            'sku' => 'SP-IMPORT-001',
            'name' => 'Filter Import',
            'item_category_id' => $category->id,
            'category' => $category->name,
            'uom' => 'pcs',
            'minimum_stock' => 1,
            'maximum_stock' => 10,
            'stock_on_hand' => 0,
        ]);
        CampStock::create([
            'camp_id' => $camp->id,
            'inventory_item_id' => $item->id,
            'quantity' => 10,
        ]);

        return [$user, $camp, $unit, $item];
    }
}
