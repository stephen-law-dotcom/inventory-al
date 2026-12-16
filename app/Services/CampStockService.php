<?php

namespace App\Services;

use App\Models\CampStock;
use App\Models\CampStockMovement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CampStockService
{
    /**
     * Menyesuaikan saldo camp ke jumlah tertentu dan mencatat selisihnya.
     */
    public static function adjustTo(
        int $campId,
        int $inventoryItemId,
        float $quantity,
        ?string $type = null,
        ?Model $reference = null,
        ?string $notes = null,
    ): CampStock
    {
        $stock = self::lockedBalance($campId, $inventoryItemId);
        $before = (float) $stock->quantity;
        $after = max(0, $quantity);
        $stock->update(['quantity' => $after]);

        if ($type !== null && abs($after - $before) > 0.00001) {
            CampStockMovement::create([
                'camp_id' => $campId,
                'inventory_item_id' => $inventoryItemId,
                'user_id' => auth()->id(),
                'type' => $type,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->getKey(),
                'quantity' => $after - $before,
                'stock_before' => $before,
                'stock_after' => $after,
                'notes' => $notes,
            ]);
        }

        return $stock->refresh();
    }

    /**
     * Menambah stok camp setelah barang diterima atau dikembalikan.
     */
    public static function increase(
        int $campId,
        int $inventoryItemId,
        float $quantity,
        ?string $type = null,
        ?Model $reference = null,
        ?string $notes = null,
    ): CampStock
    {
        $stock = self::lockedBalance($campId, $inventoryItemId);
        $before = (float) $stock->quantity;
        $after = $before + abs($quantity);
        $stock->update(['quantity' => $after]);

        self::recordMovement($stock, $before, $after, $type, $reference, $notes);

        return $stock->refresh();
    }

    /**
     * Mengurangi stok camp setelah memastikan saldo tidak menjadi negatif.
     */
    public static function decrease(
        int $campId,
        int $inventoryItemId,
        float $quantity,
        ?string $type = null,
        ?Model $reference = null,
        ?string $notes = null,
    ): CampStock
    {
        $stock = self::lockedBalance($campId, $inventoryItemId);
        $before = (float) $stock->quantity;
        $after = $before - abs($quantity);

        if ($after < 0) {
            throw ValidationException::withMessages([
                'stock' => 'Stok barang di camp tidak cukup. Stok tersedia '.number_format((float) $stock->quantity, 2, ',', '.').'.',
            ]);
        }

        $stock->update(['quantity' => $after]);

        self::recordMovement($stock, $before, $after, $type, $reference, $notes);

        return $stock->refresh();
    }

    /**
     * Menyimpan jejak perubahan saldo camp jika benar-benar terjadi perubahan.
     */
    private static function recordMovement(
        CampStock $stock,
        float $before,
        float $after,
        ?string $type,
        ?Model $reference,
        ?string $notes,
    ): void {
        if ($type === null || abs($after - $before) <= 0.00001) {
            return;
        }

        CampStockMovement::create([
            'camp_id' => $stock->camp_id,
            'inventory_item_id' => $stock->inventory_item_id,
            'user_id' => auth()->id(),
            'type' => $type,
            'reference_type' => $reference?->getMorphClass(),
            'reference_id' => $reference?->getKey(),
            'quantity' => $after - $before,
            'stock_before' => $before,
            'stock_after' => $after,
            'notes' => $notes,
        ]);
    }

    /**
     * Membuat saldo awal bila belum ada lalu menguncinya selama transaksi berjalan.
     */
    private static function lockedBalance(int $campId, int $inventoryItemId): CampStock
    {
        CampStock::firstOrCreate([
            'camp_id' => $campId,
            'inventory_item_id' => $inventoryItemId,
        ], ['quantity' => 0]);

        return CampStock::where('camp_id', $campId)
            ->where('inventory_item_id', $inventoryItemId)
            ->lockForUpdate()
            ->firstOrFail();
    }
}
