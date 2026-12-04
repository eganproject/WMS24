<?php

namespace App\Support;

use App\Models\InboundItem;
use App\Models\InboundKoliUnit;
use App\Models\InboundTransaction;
use App\Support\InboundScanStatus;
use Illuminate\Support\Collection;

class InboundKoliUnitService
{
    private const QR_PREFIX = 'INB';
    private const QR_SEPARATOR = '~';

    public function syncForTransaction(InboundTransaction $transaction): Collection
    {
        $transaction->loadMissing(['items.item', 'scanSession.items']);
        $units = collect();

        foreach ($transaction->items as $row) {
            $units = $units->merge($this->syncForInboundItem($transaction, $row));
        }

        return $units->values();
    }

    public function syncForInboundItem(InboundTransaction $transaction, InboundItem $row): Collection
    {
        if ($transaction->type === 'return' && ($row->input_unit ?: 'koli') === 'pcs') {
            $row->koliUnits()->delete();

            return collect();
        }

        $item = $row->item;
        if (!$item) {
            return collect();
        }

        // Isi tiap koli berurutan sesuai rincian, contoh [24, 24, ..., 20, 20].
        $sizes = KoliBreakdown::unitSizes($row->koliBreakdown());
        if ($sizes === []) {
            return collect();
        }

        $qrMode = (bool) $transaction->scanSession?->isQrMode();
        $isCompleted = ($transaction->status ?? '') === InboundScanStatus::COMPLETED;
        $receivedKoli = $qrMode ? null : $this->receivedKoliFor($transaction, $row);
        $units = collect();

        foreach ($sizes as $index => $qtyPerKoli) {
            $no = $index + 1;
            $unit = InboundKoliUnit::firstOrNew([
                'inbound_item_id' => $row->id,
                'koli_no' => $no,
            ]);
            $isOpen = !$unit->exists || in_array((string) $unit->status, [InboundKoliUnit::STATUS_AVAILABLE, InboundKoliUnit::STATUS_NOT_RECEIVED, ''], true);

            $unit->fill([
                'code' => $this->codeFor($transaction, $row, $no),
                'inbound_transaction_id' => $transaction->id,
                'item_id' => $row->item_id,
                'sku' => (string) $item->sku,
            ]);

            if ($isOpen) {
                // Isi koli yang sudah dipakai transfer/order tidak diubah lagi.
                $unit->qty_per_koli = $qtyPerKoli;
                $unit->qty = $qtyPerKoli;

                if ($qrMode) {
                    // Mode QR: koli diterima = QR yang benar-benar discan.
                    $unit->status = !$isCompleted || $unit->scanned_at
                        ? InboundKoliUnit::STATUS_AVAILABLE
                        : InboundKoliUnit::STATUS_NOT_RECEIVED;
                } else {
                    $unit->status = $receivedKoli === null || $no <= $receivedKoli
                        ? InboundKoliUnit::STATUS_AVAILABLE
                        : InboundKoliUnit::STATUS_NOT_RECEIVED;
                }
            }

            $unit->save();
            $units->push($unit);
        }

        // Koli berlebih dari rincian sebelumnya (belum pernah discan/dipakai) dibuang.
        InboundKoliUnit::query()
            ->where('inbound_item_id', $row->id)
            ->where('koli_no', '>', count($sizes))
            ->whereIn('status', [InboundKoliUnit::STATUS_AVAILABLE, InboundKoliUnit::STATUS_NOT_RECEIVED])
            ->whereNull('scanned_at')
            ->whereNull('reserved_transfer_id')
            ->whereNull('reserved_outbound_id')
            ->delete();

        return $units;
    }

    public function codeFor(InboundTransaction $transaction, InboundItem $row, int $koliNo): string
    {
        $inboundCode = str_replace(self::QR_SEPARATOR, '-', trim((string) $transaction->code));
        $sku = str_replace(self::QR_SEPARATOR, '-', trim((string) ($row->item?->sku ?? '')));

        return implode(self::QR_SEPARATOR, [
            self::QR_PREFIX,
            $inboundCode,
            $sku,
            $koliNo,
        ]);
    }

    private function receivedKoliFor(InboundTransaction $transaction, InboundItem $row): ?int
    {
        if (($transaction->status ?? '') !== InboundScanStatus::COMPLETED || !$transaction->scanSession) {
            return null;
        }

        $scanItem = $transaction->scanSession->items
            ->first(fn ($scanRow) => (int) $scanRow->item_id === (int) $row->item_id);

        return $scanItem ? (int) $scanItem->scanned_koli : null;
    }
}
