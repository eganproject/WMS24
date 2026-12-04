<?php

namespace App\Support;

use App\Models\InboundKoliUnit;
use App\Models\ItemStock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Rincian koli stok Gudang Besar per SKU, dihitung dari QR koli penerimaan.
 *
 * - Koli tercatat = QR koli dari penerimaan Gudang Besar yang masih ada di gudang:
 *   status available, atau sedang dipakai order manual (reserved_outbound_id) yang stoknya belum dipotong.
 * - Tanpa rincian = stok pcs Gudang Besar dikurangi total isi koli tercatat (stok lama, dus dibuka, retur, dll).
 * - Tidak cocok = total isi koli tercatat lebih besar dari stok pcs. Hanya tanda; stok tidak diubah.
 */
class GbKoliStock
{
    /** Query QR koli yang secara fisik dianggap masih ada di Gudang Besar. */
    public static function unitsInStockQuery(?array $itemIds = null): Builder
    {
        $warehouseId = WarehouseService::defaultWarehouseId();

        return InboundKoliUnit::query()
            ->whereHas('transaction', function ($q) use ($warehouseId) {
                $q->where('warehouse_id', $warehouseId)
                    ->whereIn('status', [InboundScanStatus::COMPLETED, 'approved']);
            })
            ->where(function ($q) {
                $q->where('status', InboundKoliUnit::STATUS_AVAILABLE)
                    ->orWhere(function ($q2) {
                        $q2->where('status', InboundKoliUnit::STATUS_RESERVED)
                            ->whereNotNull('reserved_outbound_id');
                    });
            })
            ->when($itemIds !== null, fn ($q) => $q->whereIn('item_id', $itemIds ?: [0]));
    }

    /**
     * @param  array<int>|null  $itemIds  null = semua SKU yang punya stok GB atau QR koli tersedia
     * @return Collection<int, array{item_id:int,stock:int,koli_breakdown:array,koli_qty:int,koli_count:int,untracked_qty:int,mismatch:bool,label:string}>
     */
    public static function forItems(?array $itemIds = null): Collection
    {
        $warehouseId = WarehouseService::defaultWarehouseId();

        $units = self::unitsInStockQuery($itemIds)
            ->selectRaw('item_id, qty, COUNT(*) as total')
            ->groupBy('item_id', 'qty')
            ->get()
            ->groupBy('item_id');

        $stocks = ItemStock::query()
            ->where('warehouse_id', $warehouseId)
            ->when($itemIds !== null, fn ($q) => $q->whereIn('item_id', $itemIds ?: [0]))
            ->pluck('stock', 'item_id');

        $ids = $itemIds ?? $stocks->keys()->merge($units->keys())->unique()->values()->all();

        return collect($ids)->mapWithKeys(function ($itemId) use ($units, $stocks) {
            $itemId = (int) $itemId;
            $breakdown = KoliBreakdown::normalize(
                ($units->get($itemId) ?? collect())
                    ->sortByDesc('qty')
                    ->map(fn ($row) => ['qty_per_koli' => (int) $row->qty, 'koli' => (int) $row->total])
                    ->values()
            );
            $stock = (int) ($stocks[$itemId] ?? 0);
            $koliQty = KoliBreakdown::totalQty($breakdown);

            return [$itemId => [
                'item_id' => $itemId,
                'stock' => $stock,
                'koli_breakdown' => $breakdown,
                'koli_qty' => $koliQty,
                'koli_count' => KoliBreakdown::totalKoli($breakdown),
                'untracked_qty' => max(0, $stock - $koliQty),
                'mismatch' => $koliQty > $stock,
                'label' => self::label($breakdown, $stock),
            ]];
        });
    }

    /** @return array{item_id:int,stock:int,koli_breakdown:array,koli_qty:int,koli_count:int,untracked_qty:int,mismatch:bool,label:string} */
    public static function forItem(int $itemId): array
    {
        return self::forItems([$itemId])->get($itemId);
    }

    /** Contoh: "10 koli × 24 + 2 koli × 20 + 5 pcs tanpa rincian". */
    public static function label(array $breakdown, int $stock): string
    {
        $parts = [];
        if ($breakdown !== []) {
            $parts[] = KoliBreakdown::label($breakdown);
        }
        $untracked = max(0, $stock - KoliBreakdown::totalQty($breakdown));
        if ($untracked > 0) {
            $parts[] = number_format($untracked, 0, ',', '.').' pcs tanpa rincian';
        }

        return $parts === [] ? '-' : implode(' + ', $parts);
    }
}
