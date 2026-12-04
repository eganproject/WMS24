<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Exports\ItemStocksExport;
use App\Models\ActivityLog;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\PickingList;
use App\Models\Warehouse;
use App\Support\BundleService;
use App\Support\ItemTextSearch;
use App\Support\WarehouseService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ItemStockController extends Controller
{
    public function index()
    {
        $defaultId = WarehouseService::defaultWarehouseId();
        $displayId = WarehouseService::displayWarehouseId();
        $damagedId = WarehouseService::damagedWarehouseId();
        $defaultLabel = Warehouse::where('id', $defaultId)->value('name') ?? 'Gudang Besar';
        $displayLabel = Warehouse::where('id', $displayId)->value('name') ?? 'Gudang Display';
        $damagedLabel = Warehouse::where('id', $damagedId)->value('name') ?? 'Gudang Rusak';
        $warehouses = Warehouse::orderBy('name')->get(['id', 'name']);

        return view('admin.inventory.item-stocks.index', [
            'defaultWarehouseLabel' => $defaultLabel,
            'displayWarehouseLabel' => $displayLabel,
            'damagedWarehouseLabel' => $damagedLabel,
            'defaultWarehouseId'   => $defaultId,
            'displayWarehouseId'   => $displayId,
            'damagedWarehouseId'   => $damagedId,
            'warehouses'           => $warehouses,
            'updateSafetyUrl'      => route('admin.inventory.item-stocks.update-safety'),
            'bulkUpdateUrl'        => route('admin.inventory.item-stocks.update'),
        ]);
    }

    public function data(Request $request)
    {
        $defaultId = WarehouseService::defaultWarehouseId();
        $displayId = WarehouseService::displayWarehouseId();
        $damagedId = WarehouseService::damagedWarehouseId();
        $query = Item::with([
            'category',
            'location.area',
            'mainLocation',
            'secondaryLocation',
            'mainSecondaryLocation',
            'area',
            'bundleComponents.component',
            'stocks' => function ($q) use ($defaultId, $displayId, $damagedId) {
                $q->whereIn('warehouse_id', [$defaultId, $displayId, $damagedId]);
            },
        ])
            ->leftJoin('item_stocks as stock_main_sort', function ($join) use ($defaultId) {
                $join->on('stock_main_sort.item_id', '=', 'items.id')
                    ->where('stock_main_sort.warehouse_id', '=', $defaultId);
            })
            ->leftJoin('item_stocks as stock_display_sort', function ($join) use ($displayId) {
                $join->on('stock_display_sort.item_id', '=', 'items.id')
                    ->where('stock_display_sort.warehouse_id', '=', $displayId);
            })
            ->leftJoin('item_stocks as stock_damaged_sort', function ($join) use ($damagedId) {
                $join->on('stock_damaged_sort.item_id', '=', 'items.id')
                    ->where('stock_damaged_sort.warehouse_id', '=', $damagedId);
            })
            ->select('items.*');

        $statusFilter = (string) $request->input('status', 'active');
        if ($statusFilter === 'inactive') {
            $query->where('items.status', Item::STATUS_INACTIVE);
        } elseif ($statusFilter !== 'all') {
            $query->where('items.status', Item::STATUS_ACTIVE);
        }

        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            ItemTextSearch::apply($query, $search, $this->isExactSearch($request));
        }

        $recordsTotalQuery = Item::query();
        if ($statusFilter === 'inactive') {
            $recordsTotalQuery->where('status', Item::STATUS_INACTIVE);
        } elseif ($statusFilter !== 'all') {
            $recordsTotalQuery->where('status', Item::STATUS_ACTIVE);
        }
        $recordsTotal = $recordsTotalQuery->count();
        $recordsFiltered = (clone $query)->count();

        $this->applyDataTableOrder($query, $request);

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 10);
        if ($length > 0) {
            $query->skip($start)->take($length);
        }

        $items = $query->get();
        $pickingDate = today()->toDateString();
        $itemSkus = $items->pluck('sku')->filter()->unique()->values();
        $lockedStockBySku = $itemSkus->isEmpty()
            ? collect()
            : PickingList::query()
                ->selectRaw('sku, SUM(CASE WHEN remaining_qty > 0 THEN remaining_qty ELSE 0 END) as locked_qty')
                ->whereIn('sku', $itemSkus)
                ->whereDate('list_date', $pickingDate)
                ->where('remaining_qty', '>', 0)
                ->groupBy('sku')
                ->pluck('locked_qty', 'sku');

        $gbKoliByItem = \App\Support\GbKoliStock::forItems(
            $items->reject(fn ($i) => $i->isBundle())->pluck('id')->map(fn ($id) => (int) $id)->all()
        );

        $data = $items->map(function ($i) use ($defaultId, $displayId, $damagedId, $lockedStockBySku, $gbKoliByItem) {
            $stocks = $i->stocks?->keyBy('warehouse_id') ?? collect();
            $baseSafety = (int) ($i->safety_stock ?? 0);
            $isBundle = $i->isBundle();
            $stockMain = $isBundle ? null : (int) ($stocks->get($defaultId)?->stock ?? 0);
            $stockDisplay = $isBundle ? null : (int) ($stocks->get($displayId)?->stock ?? 0);
            $stockLocked = $isBundle ? null : max(0, (int) ($lockedStockBySku->get($i->sku) ?? 0));
            $stockAfterPicking = $isBundle ? null : $stockDisplay - $stockLocked;
            $stockDamaged = $isBundle ? null : (int) ($stocks->get($damagedId)?->stock ?? 0);
            $safetyMainRaw = $stocks->get($defaultId)?->safety_stock;
            $safetyDisplayRaw = $stocks->get($displayId)?->safety_stock;
            $monitorMain = (bool) ($stocks->get($defaultId)?->is_stock_monitored ?? true);
            $monitorDisplay = (bool) ($stocks->get($displayId)?->is_stock_monitored ?? true);
            $safetyMain = $safetyMainRaw !== null ? (int) $safetyMainRaw : $baseSafety;
            $safetyDisplay = $safetyDisplayRaw !== null ? (int) $safetyDisplayRaw : $baseSafety;
            $virtualMain = $isBundle ? BundleService::virtualAvailableQty($i, $defaultId) : null;
            $virtualDisplay = $isBundle ? BundleService::virtualAvailableQty($i, $displayId) : null;
            $stockGoodTotal = $isBundle ? null : ($stockMain + $stockDisplay);
            $koliQty = $isBundle ? 0 : max(0, (int) ($i->koli_qty ?? 0));
            $mainKoliFull = $koliQty > 0 ? intdiv($stockMain, $koliQty) : null;
            $mainKoliRemainder = $koliQty > 0 ? ($stockMain % $koliQty) : null;
            $location = $i->location;
            $area = $i->resolvedArea();

            return [
                'id' => $i->id,
                'sku' => $i->sku,
                'name' => $i->name,
                'item_type' => $i->item_type,
                'status' => $i->status ?: Item::STATUS_ACTIVE,
                'status_label' => ($i->status ?: Item::STATUS_ACTIVE) === Item::STATUS_ACTIVE ? 'Aktif' : 'Nonaktif',
                'category' => $i->category?->name ?? '-',
                'address' => $i->resolvedAddress(),
                'main_address' => $i->mainAddress(),
                'display_address_label' => $i->displayAddressLabel(),
                'main_address_label' => $i->mainAddressLabel(),
                'area_code' => $area?->code ?? '',
                'rack_code' => $location?->rack_code ?? '',
                'column_no' => $location?->column_no ?? '',
                'row_no' => $location?->row_no ?? '',
                'description' => $i->description ?? '',
                'bundle_summary' => $isBundle ? BundleService::summarize($i) : '',
                'bundle_components' => $isBundle ? $i->bundleComponents->map(fn ($row) => [
                    'component_sku' => $row->component?->sku,
                    'component_name' => $row->component?->name,
                    'required_qty' => (int) $row->required_qty,
                ])->values()->all() : [],
                'koli_qty' => $koliQty,
                'stock_main' => $stockMain,
                'stock_main_koli' => $mainKoliFull,
                'stock_main_koli_remainder' => $mainKoliRemainder,
                // Rincian koli Gudang Besar dari QR koli penerimaan; tanpa rincian = stok lama/dus dibuka.
                'gb_koli_breakdown' => $isBundle ? [] : ($gbKoliByItem->get($i->id)['koli_breakdown'] ?? []),
                'gb_koli_untracked' => $isBundle ? null : ($gbKoliByItem->get($i->id)['untracked_qty'] ?? $stockMain),
                'gb_koli_qty' => $isBundle ? null : ($gbKoliByItem->get($i->id)['koli_qty'] ?? 0),
                'gb_koli_mismatch' => !$isBundle && (bool) ($gbKoliByItem->get($i->id)['mismatch'] ?? false),
                'stock_display' => $stockDisplay,
                'stock_locked' => $stockLocked,
                'stock_after_picking' => $stockAfterPicking,
                'stock_damaged' => $stockDamaged,
                'stock_good_total' => $stockGoodTotal,
                'stock_total' => $isBundle ? null : ($stockGoodTotal + $stockDamaged),
                'virtual_main' => $virtualMain,
                'virtual_display' => $virtualDisplay,
                'virtual_total' => $isBundle ? (($virtualMain ?? 0) + ($virtualDisplay ?? 0)) : null,
                'safety_main' => $safetyMain,
                'safety_display' => $safetyDisplay,
                'safety_base' => $baseSafety,
                'safety_main_raw' => $safetyMainRaw,
                'safety_display_raw' => $safetyDisplayRaw,
                'monitor_main' => $monitorMain,
                'monitor_display' => $monitorDisplay,
                'is_main_below_safety' => !$isBundle && $monitorMain && $safetyMain > 0 && $stockMain < $safetyMain,
                'is_display_below_safety' => !$isBundle && $monitorDisplay && $safetyDisplay > 0 && $stockDisplay < $safetyDisplay,
            ];
        });

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'picking_date' => $pickingDate,
            'data' => $data,
        ]);
    }

    public function export(Request $request)
    {
        $search = trim((string) $request->input('q', ''));
        $status = (string) $request->input('status', 'active');
        $filename = 'item-stocks-'.now()->format('YmdHis').'.xlsx';

        return Excel::download(new ItemStocksExport($search, $this->isExactSearch($request), $status), $filename);
    }

    public function updateSafety(Request $request)
    {
        $validated = $request->validate([
            'item_id' => ['nullable', 'integer', 'exists:items,id'],
            'item_ids' => ['nullable', 'array', 'min:1'],
            'item_ids.*' => ['integer', 'distinct', 'exists:items,id'],
            'safety_main' => ['nullable', 'integer', 'min:0'],
            'safety_display' => ['nullable', 'integer', 'min:0'],
            'monitor_main' => ['nullable', 'boolean'],
            'monitor_display' => ['nullable', 'boolean'],
        ]);

        $itemIds = collect($validated['item_ids'] ?? [])
            ->push($validated['item_id'] ?? null)
            ->filter(fn ($id) => $id !== null && $id !== '')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($itemIds->isEmpty()) {
            throw ValidationException::withMessages([
                'item_id' => 'Pilih minimal satu item.',
            ]);
        }

        $items = Item::query()->whereIn('id', $itemIds)->get(['id', 'item_type']);
        $bundleCount = $items->filter(fn (Item $item) => $item->isBundle())->count();
        if ($bundleCount > 0) {
            throw ValidationException::withMessages([
                'item_ids' => 'Bundle tidak memiliki safety stock fisik.',
            ]);
        }

        $defaultId = WarehouseService::defaultWarehouseId();
        $displayId = WarehouseService::displayWarehouseId();

        $updateMain = $request->has('safety_main');
        $updateDisplay = $request->has('safety_display');
        $updateMonitorMain = $request->has('monitor_main');
        $updateMonitorDisplay = $request->has('monitor_display');
        if (!$updateMain && !$updateDisplay && !$updateMonitorMain && !$updateMonitorDisplay) {
            throw ValidationException::withMessages([
                'safety_display' => 'Isi safety stock atau monitoring yang akan diubah.',
            ]);
        }

        $mainVal = $validated['safety_main'] ?? null;
        $displayVal = $validated['safety_display'] ?? null;

        $mainVal = ($mainVal === '' || $mainVal === null) ? null : (int) $mainVal;
        $displayVal = ($displayVal === '' || $displayVal === null) ? null : (int) $displayVal;

        DB::beginTransaction();
        try {
            foreach ($itemIds as $itemId) {
                if ($updateMain) {
                    $mainStock = ItemStock::firstOrCreate(
                        ['item_id' => $itemId, 'warehouse_id' => $defaultId],
                        ['stock' => 0]
                    );
                    $mainStock->safety_stock = $mainVal;
                    if ($updateMonitorMain) {
                        $mainStock->is_stock_monitored = (bool) $validated['monitor_main'];
                    }
                    $mainStock->save();
                } elseif ($updateMonitorMain) {
                    $mainStock = ItemStock::firstOrCreate(
                        ['item_id' => $itemId, 'warehouse_id' => $defaultId],
                        ['stock' => 0]
                    );
                    $mainStock->is_stock_monitored = (bool) $validated['monitor_main'];
                    $mainStock->save();
                }

                if ($updateDisplay) {
                    $displayStock = ItemStock::firstOrCreate(
                        ['item_id' => $itemId, 'warehouse_id' => $displayId],
                        ['stock' => 0]
                    );
                    $displayStock->safety_stock = $displayVal;
                    if ($updateMonitorDisplay) {
                        $displayStock->is_stock_monitored = (bool) $validated['monitor_display'];
                    }
                    $displayStock->save();
                } elseif ($updateMonitorDisplay) {
                    $displayStock = ItemStock::firstOrCreate(
                        ['item_id' => $itemId, 'warehouse_id' => $displayId],
                        ['stock' => 0]
                    );
                    $displayStock->is_stock_monitored = (bool) $validated['monitor_display'];
                    $displayStock->save();
                }
            }

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal menyimpan safety stock',
                'error' => $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'message' => $itemIds->count() > 1
                ? 'Safety stock berhasil disimpan untuk '.$itemIds->count().' item'
                : 'Safety stock berhasil disimpan',
        ]);
    }

    public function bulkUpdate(Request $request)
    {
        $validated = $request->validate([
            'item_ids' => ['required', 'array', 'min:1', 'max:100'],
            'item_ids.*' => ['required', 'integer', 'distinct', 'exists:items,id'],
            'action' => ['required', Rule::in([
                'activate_items',
                'deactivate_items',
                'enable_monitoring',
                'disable_monitoring',
            ])],
            'monitoring_scope' => ['nullable', Rule::in(['main', 'display', 'both'])],
        ]);

        $itemIds = collect($validated['item_ids'])->map(fn ($id) => (int) $id)->sort()->values();
        $action = $validated['action'];
        $isMonitoringAction = in_array($action, ['enable_monitoring', 'disable_monitoring'], true);
        if ($isMonitoringAction && empty($validated['monitoring_scope'])) {
            throw ValidationException::withMessages([
                'monitoring_scope' => ['Pilih gudang yang monitoring stoknya akan diubah.'],
            ]);
        }

        $result = DB::transaction(function () use ($request, $itemIds, $action, $validated, $isMonitoringAction) {
            $items = Item::query()
                ->whereIn('id', $itemIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'sku', 'name', 'item_type', 'status']);

            if ($items->count() !== $itemIds->count()) {
                throw ValidationException::withMessages([
                    'item_ids' => ['Sebagian item tidak lagi tersedia. Muat ulang tabel lalu coba kembali.'],
                ]);
            }

            if ($isMonitoringAction && $items->contains(fn (Item $item) => $item->isBundle())) {
                throw ValidationException::withMessages([
                    'item_ids' => ['Monitoring stok hanya berlaku untuk item fisik. Hapus bundle dari pilihan lalu coba kembali.'],
                ]);
            }

            $changedItemIds = collect();
            $auditChanges = [];
            if (!$isMonitoringAction) {
                $targetStatus = $action === 'activate_items' ? Item::STATUS_ACTIVE : Item::STATUS_INACTIVE;
                foreach ($items as $item) {
                    $before = $item->status ?: Item::STATUS_ACTIVE;
                    if ($before === $targetStatus) {
                        continue;
                    }

                    $item->update(['status' => $targetStatus]);
                    $changedItemIds->push($item->id);
                    $auditChanges[] = [
                        'item_id' => $item->id,
                        'sku' => $item->sku,
                        'field' => 'status',
                        'before' => $before,
                        'after' => $targetStatus,
                    ];
                }
            } else {
                $scope = $validated['monitoring_scope'];
                $warehouseIds = match ($scope) {
                    'main' => [WarehouseService::defaultWarehouseId()],
                    'display' => [WarehouseService::displayWarehouseId()],
                    default => [WarehouseService::defaultWarehouseId(), WarehouseService::displayWarehouseId()],
                };
                $warehouseIds = collect($warehouseIds)->filter()->unique()->values();
                if ($warehouseIds->isEmpty()) {
                    throw ValidationException::withMessages([
                        'monitoring_scope' => ['Gudang monitoring belum dikonfigurasi.'],
                    ]);
                }

                $targetMonitored = $action === 'enable_monitoring';
                foreach ($items as $item) {
                    $itemChanged = false;
                    foreach ($warehouseIds as $warehouseId) {
                        $stock = ItemStock::firstOrCreate(
                            ['item_id' => $item->id, 'warehouse_id' => $warehouseId],
                            ['stock' => 0, 'is_stock_monitored' => true]
                        );
                        $wasCreated = $stock->wasRecentlyCreated;
                        $before = $wasCreated ? null : (bool) $stock->is_stock_monitored;
                        if (!$wasCreated && $before === $targetMonitored) {
                            continue;
                        }

                        if ((bool) $stock->is_stock_monitored !== $targetMonitored) {
                            $stock->update(['is_stock_monitored' => $targetMonitored]);
                        }
                        $itemChanged = true;
                        $auditChanges[] = [
                            'item_id' => $item->id,
                            'sku' => $item->sku,
                            'warehouse_id' => (int) $warehouseId,
                            'field' => 'is_stock_monitored',
                            'before' => $before,
                            'after' => $targetMonitored,
                        ];
                    }
                    if ($itemChanged) {
                        $changedItemIds->push($item->id);
                    }
                }
            }

            $changedCount = $changedItemIds->unique()->count();
            $this->writeBulkAudit($request, $action, $itemIds, $auditChanges);

            return [
                'selected_count' => $itemIds->count(),
                'changed_count' => $changedCount,
                'unchanged_count' => $itemIds->count() - $changedCount,
            ];
        });

        $labels = [
            'activate_items' => 'diaktifkan',
            'deactivate_items' => 'dinonaktifkan',
            'enable_monitoring' => 'diaktifkan monitoring stoknya',
            'disable_monitoring' => 'dinonaktifkan monitoring stoknya',
        ];
        $message = $result['changed_count'].' item berhasil '.$labels[$action].'.';
        if ($result['unchanged_count'] > 0) {
            $message .= ' '.$result['unchanged_count'].' item sudah dalam kondisi tersebut sehingga tidak diubah.';
        }

        return response()->json(array_merge($result, ['message' => $message]));
    }

    private function writeBulkAudit(Request $request, string $action, $itemIds, array $changes): void
    {
        try {
            ActivityLog::create([
                'user_id' => auth()->id(),
                'action' => 'Bulk update item stock: '.$action,
                'route_name' => $request->route()?->getName(),
                'method' => strtoupper($request->method()),
                'url' => $request->fullUrl(),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'payload' => [
                    'ringkasan' => [
                        'hasil' => 'Berhasil',
                        'aktivitas' => 'Bulk update item stock',
                        'modul' => 'Inventory',
                        'aksi' => $action,
                        'target' => $itemIds->count().' item',
                    ],
                    'audit' => [
                        'item_ids' => $itemIds->all(),
                        'changes' => $changes,
                    ],
                ],
            ]);
        } catch (\Throwable) {
            // Audit tambahan tidak boleh menggagalkan perubahan utama.
        }
    }

    private function applyDataTableOrder($query, Request $request): void
    {
        $columns = [
            1 => 'items.id',
            2 => 'items.sku',
            3 => 'items.name',
            4 => 'items.item_type',
            5 => 'COALESCE(stock_main_sort.stock, 0)',
            6 => 'COALESCE(stock_main_sort.safety_stock, items.safety_stock, 0)',
            7 => 'COALESCE(stock_display_sort.stock, 0)',
            10 => 'COALESCE(stock_display_sort.safety_stock, items.safety_stock, 0)',
            11 => 'COALESCE(stock_damaged_sort.stock, 0)',
            12 => '(COALESCE(stock_main_sort.stock, 0) + COALESCE(stock_display_sort.stock, 0))',
            13 => '(COALESCE(stock_main_sort.stock, 0) + COALESCE(stock_display_sort.stock, 0) + COALESCE(stock_damaged_sort.stock, 0))',
        ];

        $orderColumn = (int) $request->input('order.0.column', 3);
        $direction = strtolower((string) $request->input('order.0.dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $expression = $columns[$orderColumn] ?? 'items.name';

        $query->orderByRaw($expression.' '.$direction)
            ->orderBy('items.name')
            ->orderBy('items.id');
    }
}
