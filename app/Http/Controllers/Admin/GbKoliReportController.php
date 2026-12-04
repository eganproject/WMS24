<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\InboundKoliUnit;
use App\Models\Item;
use App\Models\Warehouse;
use App\Support\GbKoliStock;
use App\Support\KoliBreakdown;
use App\Support\WarehouseService;
use Illuminate\Http\Request;

/**
 * Laporan Rincian Koli Gudang Besar: per SKU, QR koli tersedia per isi, stok tanpa rincian, dan tanda tidak cocok.
 * Hanya membaca data; tidak mengubah stok maupun status QR.
 */
class GbKoliReportController extends Controller
{
    private const STATUS_LABELS = [
        InboundKoliUnit::STATUS_AVAILABLE => 'Tersedia di Gudang Besar',
        InboundKoliUnit::STATUS_RESERVED => 'Dipakai (transfer / order manual)',
        InboundKoliUnit::STATUS_COMPLETED => 'Sudah ditransfer',
        InboundKoliUnit::STATUS_SHIPPED => 'Keluar utuh (order manual)',
        InboundKoliUnit::STATUS_OPENED => 'Dibuka (order manual)',
        InboundKoliUnit::STATUS_NOT_RECEIVED => 'Tidak diterima',
        InboundKoliUnit::STATUS_MISSING => 'Dinyatakan tidak ada',
    ];

    public function index()
    {
        $warehouseId = WarehouseService::defaultWarehouseId();

        return view('admin.reports.gb-koli.index', [
            'dataUrl' => route('admin.reports.gb-koli.data'),
            'unitsUrl' => route('admin.reports.gb-koli.units', ['item' => ':id']),
            'updateUrl' => route('admin.reports.gb-koli.update'),
            'canUpdate' => auth()->user() && \App\Support\Permission::can(auth()->user(), 'admin.reports.gb-koli.index', 'update'),
            'warehouseLabel' => Warehouse::where('id', $warehouseId)->value('name') ?? 'Gudang Besar',
        ]);
    }

    public function data(Request $request)
    {
        $rows = GbKoliStock::forItems()
            ->filter(fn ($row) => $row['stock'] > 0 || $row['koli_count'] > 0);

        $items = Item::query()
            ->whereIn('id', $rows->keys()->all() ?: [0])
            ->where('item_type', '!=', Item::TYPE_BUNDLE)
            ->get(['id', 'sku', 'name', 'koli_qty'])
            ->keyBy('id');

        $rows = $rows->filter(fn ($row) => $items->has($row['item_id']))
            ->map(function ($row) use ($items) {
                $item = $items->get($row['item_id']);

                return [
                    'item_id' => $row['item_id'],
                    'sku' => (string) $item->sku,
                    'name' => (string) $item->name,
                    'standard_qty_per_koli' => (int) ($item->koli_qty ?? 0),
                    'stock' => $row['stock'],
                    'koli_breakdown' => $row['koli_breakdown'],
                    'koli_label' => $row['koli_breakdown'] ? KoliBreakdown::label($row['koli_breakdown']) : '-',
                    'koli_count' => $row['koli_count'],
                    'koli_qty' => $row['koli_qty'],
                    'untracked_qty' => $row['untracked_qty'],
                    'is_mixed' => count($row['koli_breakdown']) > 1,
                    'mismatch' => $row['mismatch'],
                ];
            });

        $summary = [
            'sku_with_koli' => $rows->where('koli_count', '>', 0)->count(),
            'sku_mixed' => $rows->where('is_mixed', true)->count(),
            'sku_mismatch' => $rows->where('mismatch', true)->count(),
            'total_koli' => (int) $rows->sum('koli_count'),
        ];

        $recordsTotal = $rows->count();

        $search = mb_strtolower(trim((string) $request->input('q', '')));
        if ($search !== '') {
            $rows = $rows->filter(fn ($row) => str_contains(mb_strtolower($row['sku']), $search)
                || str_contains(mb_strtolower($row['name']), $search));
        }
        $filter = (string) $request->input('filter', '');
        $rows = match ($filter) {
            'mismatch' => $rows->where('mismatch', true),
            'mixed' => $rows->where('is_mixed', true),
            'with_koli' => $rows->where('koli_count', '>', 0),
            'untracked' => $rows->where('untracked_qty', '>', 0),
            default => $rows,
        };

        // Tidak cocok di atas, lalu SKU.
        $rows = $rows->sortBy([['mismatch', 'desc'], ['sku', 'asc']])->values();
        $recordsFiltered = $rows->count();

        $start = max(0, (int) $request->input('start', 0));
        $length = (int) $request->input('length', 25);
        if ($length > 0) {
            $rows = $rows->slice($start, $length)->values();
        }

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'summary' => $summary,
            'data' => $rows,
        ]);
    }

    /**
     * Tandai QR koli yang dusnya sudah tidak ada di gudang (hasil cek fisik), atau batalkan tanda itu.
     * Hanya status QR yang berubah; stok pcs dan mutasi tidak disentuh.
     */
    public function update(Request $request)
    {
        $validated = $request->validate([
            'action' => ['required', 'in:missing,restore'],
            'unit_ids' => ['required', 'array', 'min:1', 'max:500'],
            'unit_ids.*' => ['integer', 'distinct'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $reason = trim((string) ($validated['reason'] ?? ''));
        if ($validated['action'] === 'missing' && $reason === '') {
            return response()->json(['message' => 'Alasan wajib diisi.'], 422);
        }

        $warehouseId = WarehouseService::defaultWarehouseId();
        $fromStatus = $validated['action'] === 'missing' ? InboundKoliUnit::STATUS_AVAILABLE : InboundKoliUnit::STATUS_MISSING;

        $updated = \Illuminate\Support\Facades\DB::transaction(function () use ($validated, $warehouseId, $fromStatus, $reason) {
            $units = InboundKoliUnit::query()
                ->whereIn('id', $validated['unit_ids'])
                ->whereHas('transaction', fn ($q) => $q->where('warehouse_id', $warehouseId))
                ->lockForUpdate()
                ->get();

            if ($units->count() !== count($validated['unit_ids'])
                || $units->contains(fn ($unit) => $unit->status !== $fromStatus || $unit->reserved_outbound_id || $unit->reserved_transfer_id)) {
                return null;
            }

            foreach ($units as $unit) {
                $unit->fill($validated['action'] === 'missing'
                    ? ['status' => InboundKoliUnit::STATUS_MISSING, 'missing_reason' => $reason, 'missing_at' => now(), 'missing_by' => auth()->id()]
                    : ['status' => InboundKoliUnit::STATUS_AVAILABLE, 'missing_reason' => null, 'missing_at' => null, 'missing_by' => null]
                )->save();
            }

            return $units->count();
        });

        if ($updated === null) {
            return response()->json([
                'message' => $validated['action'] === 'missing'
                    ? 'Hanya QR koli Gudang Besar berstatus tersedia (tidak sedang dipakai transfer/order) yang bisa ditandai tidak ada.'
                    : 'Hanya QR koli berstatus "dinyatakan tidak ada" yang bisa dikembalikan.',
            ], 422);
        }

        return response()->json([
            'message' => $validated['action'] === 'missing'
                ? "{$updated} QR koli ditandai sudah tidak ada. Stok pcs tidak berubah."
                : "{$updated} QR koli dikembalikan menjadi tersedia.",
        ]);
    }

    /** Riwayat status QR koli penerimaan Gudang Besar untuk satu SKU. */
    public function units(int $item)
    {
        $item = Item::findOrFail($item);
        $warehouseId = WarehouseService::defaultWarehouseId();

        $units = InboundKoliUnit::query()
            ->with([
                'transaction:id,code,warehouse_id,status,transacted_at',
                'transferScan.transfer:id,code,status',
            ])
            ->where('item_id', $item->id)
            ->whereHas('transaction', fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->orderByDesc('id')
            ->limit(500)
            ->get();

        $outboundCodes = \App\Models\OutboundTransaction::query()
            ->whereIn('id', $units->pluck('reserved_outbound_id')->filter()->unique()->values()->all() ?: [0])
            ->pluck('code', 'id');

        return response()->json([
            'sku' => $item->sku,
            'name' => $item->name,
            'units' => $units->map(fn (InboundKoliUnit $unit) => [
                'id' => (int) $unit->id,
                'code' => $unit->code,
                'missing_reason' => $unit->missing_reason,
                'missing_at' => $unit->missing_at?->format('Y-m-d H:i'),
                'inbound_code' => $unit->transaction?->code ?? '-',
                'inbound_at' => $unit->transaction?->transacted_at?->format('Y-m-d') ?? '-',
                'koli_no' => (int) $unit->koli_no,
                'qty' => (int) $unit->qty,
                'status' => (string) $unit->status,
                'status_label' => self::STATUS_LABELS[(string) $unit->status] ?? (string) $unit->status,
                'reference' => $unit->reserved_outbound_id
                    ? 'Order '.($outboundCodes[$unit->reserved_outbound_id] ?? '#'.$unit->reserved_outbound_id)
                    : ($unit->transferScan?->transfer?->code ? 'Transfer '.$unit->transferScan->transfer->code : '-'),
            ])->values(),
        ]);
    }
}
