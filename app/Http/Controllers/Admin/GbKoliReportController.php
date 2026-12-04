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
    ];

    public function index()
    {
        $warehouseId = WarehouseService::defaultWarehouseId();

        return view('admin.reports.gb-koli.index', [
            'dataUrl' => route('admin.reports.gb-koli.data'),
            'unitsUrl' => route('admin.reports.gb-koli.units', ['item' => ':id']),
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
                'code' => $unit->code,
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
