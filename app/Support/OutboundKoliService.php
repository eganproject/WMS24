<?php

namespace App\Support;

use App\Models\InboundKoliUnit;
use App\Models\OutboundKoliScan;
use App\Models\OutboundTransaction;

/**
 * QR koli inbound yang dipakai order manual Gudang Besar.
 *
 * Saat QC: koli ditandai reserved untuk order (stok pcs belum berubah).
 * Saat approve: koli utuh menjadi shipped, koli dibuka menjadi opened (sisa isinya masuk stok tanpa rincian).
 * Saat reset QC / hapus order: koli dikembalikan ke available.
 */
class OutboundKoliService
{
    public static function isMainWarehouseOrder(OutboundTransaction $transaction): bool
    {
        return ($transaction->type ?? '') === 'manual'
            && (int) $transaction->warehouse_id === WarehouseService::defaultWarehouseId();
    }

    public static function releaseFor(int $transactionId): void
    {
        InboundKoliUnit::where('reserved_outbound_id', $transactionId)
            ->whereIn('status', [
                InboundKoliUnit::STATUS_RESERVED,
                InboundKoliUnit::STATUS_SHIPPED,
                InboundKoliUnit::STATUS_OPENED,
            ])
            ->update([
                'status' => InboundKoliUnit::STATUS_AVAILABLE,
                'reserved_outbound_id' => null,
            ]);

        OutboundKoliScan::where('outbound_transaction_id', $transactionId)->delete();
    }

    public static function finalizeFor(int $transactionId): void
    {
        $scans = OutboundKoliScan::where('outbound_transaction_id', $transactionId)->get();
        foreach ($scans as $scan) {
            InboundKoliUnit::whereKey($scan->inbound_koli_unit_id)
                ->where('reserved_outbound_id', $transactionId)
                ->update([
                    'status' => $scan->is_opened ? InboundKoliUnit::STATUS_OPENED : InboundKoliUnit::STATUS_SHIPPED,
                ]);
        }
    }

    /** Total pcs yang discan lewat QR koli per item untuk order ini. */
    public static function scannedQtyByItem(int $transactionId): array
    {
        return OutboundKoliScan::where('outbound_transaction_id', $transactionId)
            ->selectRaw('item_id, SUM(qty) as total')
            ->groupBy('item_id')
            ->pluck('total', 'item_id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }
}
