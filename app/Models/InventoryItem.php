<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

class InventoryItem extends Model
{
    protected $guarded = [];

    private ?float $cachedOutstandingPurchaseOrderQuantity = null;

    private ?float $cachedMaximumDailyDemand = null;

    private ?float $cachedHistoricalAnnualDemand = null;

    private ?array $cachedUsageHistoryWindow = null;

    private ?array $cachedHistoricalLeadTimeDays = null;

    protected $casts = [
        'minimum_stock' => 'integer',
        'maximum_stock' => 'integer',
        'forecast_annual_demand' => 'float',
        'safety_stock' => 'float',
        'ordering_cost' => 'float',
        'holding_cost_per_unit' => 'float',
        'shrinkage_tolerance_percent' => 'float',
    ];

    public function requestItems()
    {
        return $this->hasMany(PurchaseRequestItem::class);
    }

    public function purchaseOrderItems()
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function itemCategory()
    {
        return $this->belongsTo(ItemCategory::class);
    }

    public function stockOpnameItems()
    {
        return $this->hasMany(StockOpnameItem::class);
    }

    public function stockMovements()
    {
        return $this->hasMany(StockMovement::class);
    }

    public function campStockMovements()
    {
        return $this->hasMany(CampStockMovement::class);
    }

    public function usageLogs()
    {
        return $this->hasMany(UsageLog::class);
    }

    public function campStocks()
    {
        return $this->hasMany(CampStock::class);
    }

    /**
     * Mengambil total pemakaian dalam jendela 365 hari sampai transaksi terbaru.
     */
    public function historicalAnnualDemand(): float
    {
        if ($this->cachedHistoricalAnnualDemand !== null) {
            return $this->cachedHistoricalAnnualDemand;
        }

        $window = $this->usageHistoryWindow();
        if ($window === null) {
            return $this->cachedHistoricalAnnualDemand = 0;
        }

        return $this->cachedHistoricalAnnualDemand = (float) $this->usageLogs()
            ->whereDate('used_at', '>=', $window['start'])
            ->whereDate('used_at', '<=', $window['end'])
            ->sum('quantity');
    }

    /**
     * Menggunakan demand historis, atau forecast master saat histori belum tersedia.
     */
    public function annualDemand(): float
    {
        if (! $this->usesInventoryPlanning()) {
            return 0;
        }

        $historical = $this->historicalAnnualDemand();
        if ($historical > 0) {
            return $historical;
        }

        $forecast = (float) $this->forecast_annual_demand;

        return $forecast > 0 ? $forecast : 0;
    }

    /**
     * Menghitung rata-rata kebutuhan harian dari demand tahunan.
     */
    public function averageDailyDemand(): float
    {
        return $this->annualDemand() / 365;
    }

    /**
     * Mengambil total pemakaian tertinggi dalam satu hari pada periode historis.
     */
    public function maximumDailyDemand(): float
    {
        if ($this->cachedMaximumDailyDemand !== null) {
            return $this->cachedMaximumDailyDemand;
        }

        $window = $this->usageHistoryWindow();
        if ($window === null) {
            return $this->cachedMaximumDailyDemand = 0;
        }

        $maximum = $this->usageLogs()
            ->whereDate('used_at', '>=', $window['start'])
            ->whereDate('used_at', '<=', $window['end'])
            ->selectRaw('DATE(used_at) as usage_date, SUM(quantity) as daily_quantity')
            ->groupByRaw('DATE(used_at)')
            ->orderByDesc('daily_quantity')
            ->value('daily_quantity');

        return $this->cachedMaximumDailyDemand = (float) ($maximum ?? 0);
    }

    /**
     * Menentukan periode 365 hari yang berakhir pada transaksi pemakaian terbaru.
     */
    private function usageHistoryWindow(): ?array
    {
        if ($this->cachedUsageHistoryWindow !== null) {
            return $this->cachedUsageHistoryWindow;
        }

        $latestUsageDate = $this->usageLogs()->max('used_at');
        if (! $latestUsageDate) {
            return null;
        }

        $end = CarbonImmutable::parse($latestUsageDate)->toDateString();

        return $this->cachedUsageHistoryWindow = [
            'start' => CarbonImmutable::parse($end)->subDays(364)->toDateString(),
            'end' => $end,
        ];
    }

    /**
     * Menggunakan rata-rata lead time historis, atau nilai master sebagai fallback.
     */
    public function averageLeadTimeDays(): float
    {
        $history = $this->historicalLeadTimeDays();

        return $history !== []
            ? array_sum($history) / count($history)
            : (float) $this->lead_time_days;
    }

    /**
     * Menggunakan lead time historis terlama, atau nilai master sebagai fallback.
     */
    public function maximumLeadTimeDays(): float
    {
        $history = $this->historicalLeadTimeDays();

        return $history !== [] ? (float) max($history) : (float) $this->lead_time_days;
    }

    /**
     * Menghitung Safety Stock dari pemakaian dan lead time historis.
     */
    public function safetyStockLevel(): float
    {
        $historicalDemand = $this->historicalAnnualDemand();
        $maximumDailyDemand = $this->maximumDailyDemand();
        $leadTimes = $this->historicalLeadTimeDays();

        if ($historicalDemand <= 0 || $maximumDailyDemand <= 0 || $leadTimes === []) {
            return (float) $this->safety_stock;
        }

        $averageDailyDemand = $historicalDemand / 365;
        $averageLeadTime = array_sum($leadTimes) / count($leadTimes);
        $maximumLeadTime = max($leadTimes);

        return max(
            0,
            ($maximumDailyDemand * $maximumLeadTime)
                - ($averageDailyDemand * $averageLeadTime)
        );
    }

    /**
     * Memastikan data pemakaian dan lead time historis lengkap untuk perencanaan.
     */
    public function usesHistoricalPlanningData(): bool
    {
        return $this->historicalAnnualDemand() > 0
            && $this->maximumDailyDemand() > 0
            && $this->historicalLeadTimeDays() !== [];
    }

    /**
     * Menghitung EOQ dari demand tahunan, biaya pesan, dan biaya simpan per unit.
     */
    public function eoq(): float
    {
        if (! $this->usesInventoryPlanning()) {
            return 0;
        }

        $demand = $this->annualDemand();
        $orderingCost = (float) $this->ordering_cost;
        $holdingCost = (float) $this->holding_cost_per_unit;

        if ($demand <= 0 || $orderingCost <= 0 || $holdingCost <= 0) {
            return 0;
        }

        return sqrt((2 * $demand * $orderingCost) / $holdingCost);
    }

    /**
     * Menghitung ROP dari kebutuhan selama lead time ditambah Safety Stock.
     */
    public function reorderPoint(): float
    {
        if (! $this->usesInventoryPlanning()) {
            return 0;
        }

        return ($this->averageDailyDemand() * $this->averageLeadTimeDays()) + $this->safetyStockLevel();
    }

    /**
     * Menggunakan ROP sebagai minimum barang planning, atau minimum master barang.
     */
    public function minimumStockLevel(): int
    {
        if (! $this->usesInventoryPlanning()) {
            return (int) $this->minimum_stock;
        }

        $calculated = (int) ceil($this->reorderPoint());

        return $calculated > 0 ? $calculated : (int) $this->minimum_stock;
    }

    /**
     * Mengambil batas maksimum manual untuk barang yang menggunakan metode Min-Max.
     */
    public function maximumStockLevel(): int
    {
        if ($this->usesInventoryPlanning()) {
            return 0;
        }

        return max($this->minimumStockLevel(), (int) $this->maximum_stock);
    }

    /**
     * Menandai kebutuhan order saat posisi persediaan mencapai batas minimum.
     */
    public function shouldReorder(): bool
    {
        return $this->inventoryPosition() <= $this->minimumStockLevel();
    }

    /**
     * Merekomendasikan EOQ untuk barang planning atau pengisian sampai batas maksimum.
     */
    public function recommendedOrderQuantity(): int
    {
        if (! $this->shouldReorder()) {
            return 0;
        }

        if ($this->usesInventoryPlanning()) {
            return max(0, (int) ceil($this->eoq()));
        }

        return max(0, (int) ceil($this->maximumStockLevel() - $this->inventoryPosition()));
    }

    public function warehouseStock(): float
    {
        return (float) $this->stock_on_hand;
    }

    public function campStock(): float
    {
        if (array_key_exists('camp_stocks_sum_quantity', $this->attributes)) {
            return (float) ($this->attributes['camp_stocks_sum_quantity'] ?? 0);
        }

        return (float) $this->campStocks()->sum('quantity');
    }

    public function inTransitStock(): float
    {
        return (float) $this->stock_reserved;
    }

    /**
     * Menghitung sisa quantity PO aktif yang belum diterima di lokasi tujuan.
     */
    public function outstandingPurchaseOrderQuantity(): float
    {
        if (array_key_exists('outstanding_po_quantity', $this->attributes)) {
            return (float) ($this->attributes['outstanding_po_quantity'] ?? 0);
        }

        if ($this->cachedOutstandingPurchaseOrderQuantity !== null) {
            return $this->cachedOutstandingPurchaseOrderQuantity;
        }

        $items = $this->relationLoaded('purchaseOrderItems')
            ? $this->purchaseOrderItems->filter(fn (PurchaseOrderItem $item) => in_array($item->purchaseOrder?->status, ['issued', 'partial_received'], true))
            : PurchaseOrderItem::with([
                'purchaseOrder',
                'goodsReceiptItems',
                'dispatchItems.receiptItems',
            ])
                ->where('inventory_item_id', $this->id)
                ->whereHas('purchaseOrder', fn ($query) => $query->whereIn('status', ['issued', 'partial_received']))
                ->get();

        return $this->cachedOutstandingPurchaseOrderQuantity = (float) $items->sum(function (PurchaseOrderItem $item) {
            $received = $item->purchaseOrder?->delivery_destination === 'direct_site'
                ? $item->dispatchItems->flatMap->receiptItems->sum('quantity_received')
                : $item->goodsReceiptItems->sum('quantity_received');

            return max(0, (float) $item->quantity_ordered - (float) $received);
        });
    }

    /**
     * Menjumlahkan stok gudang, camp, perjalanan, dan sisa PO aktif.
     */
    public function inventoryPosition(): float
    {
        return $this->warehouseStock()
            + $this->campStock()
            + $this->inTransitStock()
            + $this->outstandingPurchaseOrderQuantity();
    }

    /**
     * Menentukan apakah barang menggunakan perencanaan EOQ dan ROP.
     */
    public function usesInventoryPlanning(): bool
    {
        if ($this->itemCategory) {
            return (bool) $this->itemCategory->uses_inventory_planning;
        }

        return in_array(strtolower(trim((string) $this->category)), ['consumable', 'solar'], true);
    }

    /**
     * Menghitung lead time dari tanggal PO sampai penerimaan pertama di gudang atau site.
     */
    private function historicalLeadTimeDays(): array
    {
        if ($this->cachedHistoricalLeadTimeDays !== null) {
            return $this->cachedHistoricalLeadTimeDays;
        }

        $purchaseOrderItems = $this->relationLoaded('purchaseOrderItems')
            ? $this->purchaseOrderItems
            : $this->purchaseOrderItems()
                ->with([
                    'purchaseOrder:id,ordered_at',
                    'goodsReceiptItems.goodsReceipt:id,received_at',
                    'dispatchItems.receiptItems.siteReceipt:id,received_at',
                ])
                ->get();

        return $this->cachedHistoricalLeadTimeDays = $purchaseOrderItems
            ->map(function (PurchaseOrderItem $item) {
                $orderedAt = $item->purchaseOrder?->ordered_at;
                if (! $orderedAt) {
                    return null;
                }

                $receivedAt = $item->goodsReceiptItems
                    ->pluck('goodsReceipt.received_at')
                    ->merge($item->dispatchItems->flatMap->receiptItems->pluck('siteReceipt.received_at'))
                    ->filter()
                    ->sort()
                    ->first();

                if (! $receivedAt || $receivedAt->isBefore($orderedAt)) {
                    return null;
                }

                return (float) $orderedAt->diffInDays($receivedAt);
            })
            ->filter(fn ($days) => $days !== null)
            ->values()
            ->all();
    }

    public function usesShrinkageTolerance(): bool
    {
        if ($this->itemCategory?->uses_shrinkage_tolerance) {
            return true;
        }

        $text = strtolower(trim($this->category.' '.$this->name.' '.$this->uom));

        foreach (['solar', 'bensin', 'oli', 'oil', 'fuel', 'bbm', 'cairan', 'liter'] as $keyword) {
            if (str_contains($text, $keyword)) {
                return true;
            }
        }

        return (float) $this->shrinkage_tolerance_percent > 0;
    }

    public function stockOpnameToleranceQuantity(int|float $systemStock): float
    {
        if (! $this->usesShrinkageTolerance()) {
            return 0.0;
        }

        return round(((float) $systemStock * (float) $this->shrinkage_tolerance_percent) / 100, 2);
    }

    public function stockOpnameVarianceStatus(int|float $systemStock, int|float $physicalStock): string
    {
        $difference = (float) $physicalStock - (float) $systemStock;

        if ($difference === 0.0) {
            return 'matched';
        }

        $toleranceQuantity = $this->stockOpnameToleranceQuantity($systemStock);

        if ($toleranceQuantity > 0 && abs($difference) <= $toleranceQuantity) {
            return 'within_tolerance';
        }

        return 'out_of_tolerance';
    }
}
