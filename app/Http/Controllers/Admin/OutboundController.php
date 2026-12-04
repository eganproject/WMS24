<?php

namespace App\Http\Controllers\Admin;

use App\Exports\OutboundManualExport;
use App\Exports\OutboundReturnTemplateExport;
use App\Exports\StockFlowImportTemplateExport;
use App\Http\Controllers\Controller;
use App\Imports\OutboundReturnsImport;
use App\Models\Item;
use App\Models\OutboundItem;
use App\Models\OutboundTransaction;
use App\Models\StockMutation;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Support\BundleService;
use App\Support\DeliveryNoteNumber;
use App\Support\OutboundKoliExpectation;
use App\Support\OutboundManualQcStatus;
use App\Support\OutboundManualStockPlanner;
use App\Support\OutboundManualReport;
use App\Support\Permission;
use App\Support\StockService;
use App\Support\WarehouseService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class OutboundController extends Controller
{
    public function pickers()
    {
        return $this->index('picker', 'Outbound - Picker', 'pickers');
    }

    public function manuals()
    {
        return $this->index('manual', 'Outbound - Manual', 'manuals');
    }

    public function returns()
    {
        return $this->index('return', 'Outbound - Retur', 'returns');
    }

    public function pickersData(Request $request)
    {
        return $this->data($request, 'picker');
    }

    public function manualsData(Request $request)
    {
        return $this->data($request, 'manual');
    }

    public function manualsExport(Request $request)
    {
        $filename = 'outbound-manual-'.now()->format('YmdHis').'.xlsx';

        return Excel::download(new OutboundManualExport($request->all()), $filename);
    }

    public function returnsData(Request $request)
    {
        return $this->data($request, 'return');
    }

    public function pickersStore(Request $request)
    {
        return $this->store($request, 'picker');
    }

    public function manualsStore(Request $request)
    {
        return $this->store($request, 'manual');
    }

    public function returnsStore(Request $request)
    {
        return $this->store($request, 'return');
    }

    public function pickersShow(int $id)
    {
        return $this->show('picker', $id);
    }

    public function manualsCreate()
    {
        return $this->formPage('manual', 'Tambah Outbound Manual', 'manuals');
    }

    public function manualsEdit(int $id)
    {
        return $this->formPage('manual', 'Edit Outbound Manual', 'manuals', $id);
    }

    public function manualsShow(int $id)
    {
        return $this->show('manual', $id);
    }

    public function returnsShow(int $id)
    {
        return $this->show('return', $id);
    }

    public function pickersDetail(int $id)
    {
        return $this->detail('picker', 'Outbound - Picker', 'pickers', $id);
    }

    public function manualsDetail(int $id)
    {
        return $this->detail('manual', 'Outbound - Manual', 'manuals', $id);
    }

    public function returnsDetail(int $id)
    {
        return $this->detail('return', 'Outbound - Retur', 'returns', $id);
    }

    public function pickersUpdate(Request $request, int $id)
    {
        return $this->update($request, 'picker', $id);
    }

    public function manualsUpdate(Request $request, int $id)
    {
        return $this->update($request, 'manual', $id);
    }

    public function returnsUpdate(Request $request, int $id)
    {
        return $this->update($request, 'return', $id);
    }

    public function pickersDestroy(int $id)
    {
        return $this->destroy('picker', $id);
    }

    public function manualsDestroy(int $id)
    {
        return $this->destroy('manual', $id);
    }

    public function returnsDestroy(int $id)
    {
        return $this->destroy('return', $id);
    }

    public function pickersApprove(int $id)
    {
        return $this->approve('picker', $id);
    }

    public function manualsApprove(int $id)
    {
        return $this->approve('manual', $id);
    }

    public function returnsApprove(int $id)
    {
        return $this->approve('return', $id);
    }

    public function returnsTemplate()
    {
        $filename = 'outbound-retur-template-'.now()->format('YmdHis').'.xlsx';

        return Excel::download(new OutboundReturnTemplateExport, $filename);
    }

    public function manualsTemplate()
    {
        $filename = 'outbound-manual-template-'.now()->format('YmdHis').'.xlsx';

        return Excel::download(
            new StockFlowImportTemplateExport(StockFlowImportTemplateExport::OUTBOUND_MANUAL),
            $filename
        );
    }

    public function manualsImport(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:5120'],
        ]);

        $import = new OutboundReturnsImport(false, true);
        DB::beginTransaction();
        try {
            Excel::import($import, $request->file('file'));
            $groups = $import->groups ?? [];
            if (empty($groups)) {
                throw ValidationException::withMessages([
                    'file' => 'Tidak ada data valid untuk diimport',
                ]);
            }

            $createdTx = 0;
            $createdItems = 0;
            foreach ($groups as $group) {
                $warehouseId = (int) ($group['warehouse_id'] ?? 0);
                if ($warehouseId <= 0) {
                    $warehouseId = WarehouseService::displayWarehouseId();
                }
                OutboundManualStockPlanner::assertAvailable($group['items'], $warehouseId);
                $transactedAt = $this->parseOptionalImportedDate($group['transacted_at'] ?? null, 'transacted_at') ?? now();
                $suratJalanAt = $this->parseOptionalImportedDate($group['surat_jalan_at'] ?? null, 'surat_jalan_at');

                $tx = OutboundTransaction::create([
                    'code' => $this->generateCode('OUT-MNL'),
                    'type' => 'manual',
                    'ref_no' => $group['ref_no'] ?? null,
                    'supplier_id' => null,
                    'recipient_name' => $group['recipient_name'] ?? null,
                    'recipient_phone' => $group['recipient_phone'] ?? null,
                    'recipient_address' => $group['recipient_address'] ?? null,
                    'surat_jalan_no' => $this->resolveDeliveryNoteNo($group['surat_jalan_no'] ?? null, 'SJ-OUT-MNL', 'manual'),
                    'surat_jalan_at' => $suratJalanAt,
                    'note' => $group['note'] ?? null,
                    'warehouse_id' => $warehouseId,
                    'transacted_at' => $transactedAt,
                    'created_by' => auth()->id(),
                    'status' => OutboundManualQcStatus::PENDING_QC,
                ]);
                $createdTx++;

                foreach ($group['items'] as $row) {
                    OutboundItem::create([
                        'outbound_transaction_id' => $tx->id,
                        'item_id' => $row['item_id'],
                        'qty' => $row['qty'],
                        'note' => $row['note'] ?? null,
                    ]);
                    $createdItems++;
                }
            }

            DB::commit();

            return response()->json([
                'message' => 'Import outbound manual berhasil dan masuk tahap QC.',
                'transactions' => $createdTx,
                'items' => $createdItems,
            ]);
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal import outbound manual',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function returnsImport(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:5120'],
        ]);

        $import = new OutboundReturnsImport(true);
        DB::beginTransaction();
        try {
            Excel::import($import, $request->file('file'));
            $groups = $import->groups ?? [];
            if (empty($groups)) {
                throw ValidationException::withMessages([
                    'file' => 'Tidak ada data valid untuk diimport',
                ]);
            }

            $createdTx = 0;
            $createdItems = 0;
            foreach ($groups as $group) {
                $warehouseId = (int) ($group['warehouse_id'] ?? 0);
                if ($warehouseId <= 0) {
                    $warehouseId = WarehouseService::displayWarehouseId();
                }
                StockService::assertSellableAvailable($group['items'], $warehouseId);
                $transactedAt = $this->parseOptionalImportedDate($group['transacted_at'] ?? null, 'transacted_at') ?? now();
                $suratJalanAt = $this->parseOptionalImportedDate($group['surat_jalan_at'] ?? null, 'surat_jalan_at');

                $tx = OutboundTransaction::create([
                    'code' => $this->generateCode('OUT-RET'),
                    'type' => 'return',
                    'ref_no' => $group['ref_no'] ?? null,
                    'supplier_id' => $group['supplier_id'] ?? null,
                    'surat_jalan_no' => $this->resolveDeliveryNoteNo($group['surat_jalan_no'] ?? null, 'SJ-OUT-RET'),
                    'surat_jalan_at' => $suratJalanAt,
                    'note' => $group['note'] ?? null,
                    'warehouse_id' => $warehouseId,
                    'transacted_at' => $transactedAt,
                    'created_by' => auth()->id(),
                    'status' => 'pending',
                ]);
                $createdTx++;

                foreach ($group['items'] as $row) {
                    OutboundItem::create([
                        'outbound_transaction_id' => $tx->id,
                        'item_id' => $row['item_id'],
                        'qty' => $row['qty'],
                        'note' => $row['note'] ?? null,
                    ]);
                    $createdItems++;
                }
            }

            DB::commit();

            return response()->json([
                'message' => 'Import retur outbound berhasil',
                'transactions' => $createdTx,
                'items' => $createdItems,
            ]);
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal import retur outbound',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    private function index(string $type, string $pageTitle, string $routeBase)
    {
        return view('admin.stock-flow.index', $this->indexViewData($type, $pageTitle, $routeBase));
    }

    private function formPage(string $type, string $pageTitle, string $routeBase, ?int $id = null)
    {
        $transaction = null;
        if ($id !== null) {
            $transaction = OutboundTransaction::where('type', $type)->findOrFail($id);
            if (in_array($transaction->status ?? 'pending', $this->lockedStatusesFor($type), true)) {
                return redirect()->route("admin.outbound.{$routeBase}.detail", $transaction->id);
            }
        }

        return view('admin.stock-flow.index', array_merge($this->indexViewData($type, $pageTitle, $routeBase), [
            'pageTitle' => $pageTitle,
            'formPage' => $transaction ? 'edit' : 'create',
            'formEditId' => $transaction?->id,
            'formEditCode' => $transaction?->code,
            'formListTitle' => 'Outbound Manual',
            'formFieldsHint' => 'Gudang, tanggal, referensi, penerima, dan surat jalan.',
            'formDetailUrl' => $transaction
                ? route("admin.outbound.{$routeBase}.detail", $transaction->id)
                : null,
        ]));
    }

    private function indexViewData(string $type, string $pageTitle, string $routeBase): array
    {
        $items = Item::orderBy('name')->get(['id', 'sku', 'name', 'koli_qty', 'item_type']);
        $warehouses = Warehouse::orderBy('name')->get(['id', 'name', 'code']);
        $suppliers = $this->usesSupplier($type)
            ? Supplier::orderBy('name')->get(['id', 'name', 'address'])
            : collect();
        $baseOptions = $this->typeOptions();
        $typeOptions = ['all' => 'Semua'] + $baseOptions;
        $routeMap = [
            'picker' => [
                'store' => route('admin.outbound.pickers.store'),
                'show' => route('admin.outbound.pickers.show', ':id'),
                'update' => route('admin.outbound.pickers.update', ':id'),
                'delete' => route('admin.outbound.pickers.destroy', ':id'),
                'detail' => route('admin.outbound.pickers.detail', ':id'),
                'delivery_note' => route('admin.outbound.delivery-notes.show', ':id'),
                'delivery_note_print' => route('admin.outbound.delivery-notes.print', ':id'),
                'approve' => route('admin.outbound.pickers.approve', ':id'),
            ],
            'manual' => [
                'store' => route('admin.outbound.manuals.store'),
                'show' => route('admin.outbound.manuals.show', ':id'),
                'update' => route('admin.outbound.manuals.update', ':id'),
                'delete' => route('admin.outbound.manuals.destroy', ':id'),
                'detail' => route('admin.outbound.manuals.detail', ':id'),
                'delivery_note' => route('admin.outbound.delivery-notes.show', ':id'),
                'delivery_note_print' => route('admin.outbound.delivery-notes.print', ':id'),
                'approve' => route('admin.outbound.manuals.approve', ':id'),
                'edit_page' => route('admin.outbound.manuals.edit', ':id'),
            ],
            'return' => [
                'store' => route('admin.outbound.returns.store'),
                'show' => route('admin.outbound.returns.show', ':id'),
                'update' => route('admin.outbound.returns.update', ':id'),
                'delete' => route('admin.outbound.returns.destroy', ':id'),
                'detail' => route('admin.outbound.returns.detail', ':id'),
                'delivery_note' => route('admin.outbound.delivery-notes.show', ':id'),
                'delivery_note_print' => route('admin.outbound.delivery-notes.print', ':id'),
                'approve' => route('admin.outbound.returns.approve', ':id'),
            ],
        ];

        return [
            'pageTitle' => $pageTitle,
            'dataUrl' => route("admin.outbound.{$routeBase}.data"),
            'storeUrl' => route("admin.outbound.{$routeBase}.store"),
            'createPageUrl' => $type === 'manual' ? route('admin.outbound.manuals.create') : null,
            'indexUrl' => route("admin.outbound.{$routeBase}.index"),
            'showUrlTpl' => route("admin.outbound.{$routeBase}.show", ':id'),
            'updateUrlTpl' => route("admin.outbound.{$routeBase}.update", ':id'),
            'deleteUrlTpl' => route("admin.outbound.{$routeBase}.destroy", ':id'),
            'detailUrlTpl' => route("admin.outbound.{$routeBase}.detail", ':id'),
            'items' => $items,
            'warehouses' => $warehouses,
            'warehouseOptions' => $warehouses->map(fn ($w) => [
                'id' => $w->id,
                'name' => $w->name,
                'code' => $w->code,
            ])->values(),
            'defaultWarehouseId' => WarehouseService::defaultWarehouseId(),
            'displayWarehouseId' => WarehouseService::displayWarehouseId(),
            'enableWarehouseSelect' => in_array($type, ['manual', 'return'], true),
            'enableKoli' => in_array($type, ['manual', 'return'], true),
            'koliFlowTypes' => ['manual', 'return'],
            'koliRequiresDefaultWarehouse' => true,
            'allowKoliImport' => in_array($type, ['manual', 'return'], true),
            'suppliers' => $suppliers,
            'supplierFlowTypes' => $this->usesSupplier($type) ? [$type] : [],
            'showSupplierColumn' => $this->usesSupplier($type),
            'supplierManageUrl' => $this->usesSupplier($type) && Permission::can(auth()->user(), 'admin.masterdata.suppliers.index')
                ? route('admin.masterdata.suppliers.index')
                : null,
            'importRequiresSupplier' => $this->usesSupplier($type),
            'showDeliveryNoteFields' => in_array($type, ['manual', 'return'], true),
            'showRecipientFields' => $type === 'manual',
            'deliveryNotePrefixMap' => [
                'picker' => 'SJ-OUT-PCK',
                'manual' => DeliveryNoteNumber::MANUAL_PREFIX,
                'return' => 'SJ-OUT-RET',
            ],
            'typeOptions' => $typeOptions,
            'typeDefault' => $type,
            'routeMap' => $routeMap,
            'importUrl' => match ($type) {
                'return' => route('admin.outbound.returns.import'),
                'manual' => route('admin.outbound.manuals.import'),
                default => null,
            },
            'importTitle' => match ($type) {
                'return' => 'Import Retur Outbound',
                'manual' => 'Import Manual Outbound',
                default => null,
            },
            'templateUrl' => match ($type) {
                'return' => route('admin.outbound.returns.template'),
                'manual' => route('admin.outbound.manuals.template'),
                default => null,
            },
            'templateLabel' => match ($type) {
                'return' => 'Download Template Retur Outbound',
                'manual' => 'Unduh Template Outbound Manual',
                default => 'Download Template',
            },
            'templateNote' => match ($type) {
                'return' => 'Gunakan template agar format SKU, qty/koli, supplier, gudang, dan dokumen sesuai validasi sistem.',
                'manual' => 'Template dilengkapi contoh, panduan pengisian, data penerima, serta referensi SKU dan gudang.',
                default => null,
            },
            'statusLabels' => $type === 'manual' ? OutboundManualQcStatus::labels() : [],
            'statusFilterOptions' => $type === 'manual'
                ? OutboundManualQcStatus::labels()
                : [
                    'pending' => 'Menunggu Approval',
                    'approved' => 'Selesai',
                ],
            'lockedStatuses' => $type === 'manual' ? OutboundManualQcStatus::lockedForEdit() : ['approved'],
            'deleteLockedStatuses' => $this->deleteLockedStatusesFor($type),
            'deleteWarningText' => $type === 'manual'
                ? 'Transaksi outbound manual beserta detail dan scan QC miliknya akan dihapus. Penghapusan saat sedang QC hanya tersedia untuk admin@gmail.com.'
                : 'Data akan dihapus dan stok akan dikembalikan',
            'showScanProgressColumn' => $type === 'manual',
            'exportUrl' => $type === 'manual' ? route('admin.outbound.manuals.export') : null,
            'defaultDateFrom' => (string) request()->input('date_from', ''),
            'defaultDateTo' => (string) request()->input('date_to', ''),
            'initialWarehouseId' => request()->input('warehouse_id'),
            'initialStatus' => request()->input('status'),
            'initialSearch' => request()->input('q'),
        ];
    }

    private function data(Request $request, string $type)
    {
        $allowed = array_keys($this->typeOptions());
        $filterType = $request->input('type');
        $baseType = null;
        if ($filterType === 'all') {
            $baseType = null;
        } elseif (in_array($filterType, $allowed, true)) {
            $baseType = $filterType;
        } else {
            $baseType = $type;
        }

        $query = OutboundTransaction::query()
            ->with(['items.item', 'creator', 'warehouse', 'supplier', 'qcSession.items'])
            ->select([
                'outbound_transactions.id',
                'outbound_transactions.code',
                'outbound_transactions.transacted_at',
                'outbound_transactions.type',
                'outbound_transactions.ref_no',
                'outbound_transactions.supplier_id',
                'outbound_transactions.recipient_name',
                'outbound_transactions.recipient_phone',
                'outbound_transactions.recipient_address',
                'outbound_transactions.surat_jalan_no',
                'outbound_transactions.surat_jalan_at',
                'outbound_transactions.note',
                'outbound_transactions.warehouse_id',
                'outbound_transactions.status',
                'outbound_transactions.created_by',
            ])
            ->orderBy('outbound_transactions.transacted_at', 'desc');
        if ($baseType) {
            $query->where('outbound_transactions.type', $baseType);
        }

        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $exact = $this->isExactSearch($request);
            $query->where(function ($q) use ($search, $exact) {
                $this->applyTextSearch($q, 'outbound_transactions.code', $search, $exact);
                $this->applyTextSearch($q, 'outbound_transactions.ref_no', $search, $exact, 'or');
                $this->applyTextSearch($q, 'outbound_transactions.surat_jalan_no', $search, $exact, 'or');
                $this->applyTextSearch($q, 'outbound_transactions.recipient_name', $search, $exact, 'or');
                $this->applyTextSearch($q, 'outbound_transactions.recipient_phone', $search, $exact, 'or');
                $this->applyTextSearch($q, 'outbound_transactions.recipient_address', $search, $exact, 'or');
                $q->orWhereHas('supplier', function ($supplierQ) use ($search, $exact) {
                    $this->applyTextSearch($supplierQ, 'name', $search, $exact);
                })->orWhereHas('items.item', function ($itemQ) use ($search, $exact) {
                    $this->applyTextSearch($itemQ, 'sku', $search, $exact);
                    $this->applyTextSearch($itemQ, 'name', $search, $exact, 'or');
                });
            });
        }

        $this->applyDateFilter($query, $request);

        $warehouseFilter = $request->input('warehouse_id');
        if ($warehouseFilter !== null && $warehouseFilter !== '' && $warehouseFilter !== 'all') {
            $query->where('outbound_transactions.warehouse_id', (int) $warehouseFilter);
        }

        $statusFilter = $request->input('status');
        if ($statusFilter !== null && $statusFilter !== '' && $statusFilter !== 'all') {
            $query->where('outbound_transactions.status', $statusFilter);
        }

        // Pastikan tabel Outbound Manual dan file export memakai satu definisi filter.
        if ($type === 'manual' && $baseType === 'manual') {
            $query = (new OutboundManualReport($request->all()))->transactionQuery();
        }

        $recordsTotalQuery = OutboundTransaction::query();
        if ($baseType) {
            $recordsTotalQuery->where('type', $baseType);
        }
        $recordsTotal = $recordsTotalQuery->count();
        $recordsFiltered = (clone $query)->count();

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 10);
        if ($length > 0) {
            $query->skip($start)->take($length);
        }

        $data = $query->get()->map(function ($row) {
            $ts = $row->transacted_at ? Carbon::parse($row->transacted_at)->format('Y-m-d H:i') : '';
            $items = $row->items ?? collect();
            $labels = $items->map(function ($it) {
                $sku = trim($it->item?->sku ?? '');
                if ($sku === '') {
                    return '';
                }
                $qty = (int) ($it->qty ?? 0);

                return sprintf('%s (%d)', $sku, $qty);
            })->filter()->values();
            $itemLabel = $labels->implode(', ');
            $totalQty = (int) $items->sum('qty');
            $usesKoli = in_array($row->type ?? '', ['manual', 'return'], true)
                && (int) $row->warehouse_id === WarehouseService::defaultWarehouseId();
            $itemDetails = $items->map(function ($it) use ($usesKoli) {
                $qty = (int) ($it->qty ?? 0);
                $qtyPerKoli = (int) ($it->item?->koli_qty ?? 0);
                $koli = $usesKoli && $qty > 0 && $qtyPerKoli > 0 && $qty % $qtyPerKoli === 0
                    ? (int) ($qty / $qtyPerKoli)
                    : 0;

                return [
                    'sku' => $it->item?->sku ?? '-',
                    'name' => $it->item?->name ?? '-',
                    'qty' => $qty,
                    'koli' => $koli,
                    'note' => $it->note ?? '',
                ];
            })->values();
            $qcItems = $row->qcSession?->items ?? collect();
            $scanProgress = null;
            if (($row->type ?? '') === 'manual') {
                $scanProgress = [
                    'expected_qty' => $qcItems->isNotEmpty() ? (int) $qcItems->sum('expected_qty') : $totalQty,
                    'scanned_qty' => $qcItems->isNotEmpty()
                        ? (int) $qcItems->sum('scanned_qty')
                        : (($row->status ?? '') === OutboundManualQcStatus::APPROVED ? $totalQty : 0),
                ];
            }

            return [
                'id' => $row->id,
                'code' => $row->code,
                'transacted_at' => $ts,
                'surat_jalan_no' => $row->surat_jalan_no ?? '',
                'surat_jalan_at' => $row->surat_jalan_at?->format('Y-m-d') ?? '',
                'submit_by' => $row->creator?->name ?? '-',
                'warehouse' => $row->warehouse?->name ?? '-',
                'warehouse_id' => $row->warehouse_id,
                'supplier' => $row->supplier?->name ?? '-',
                'recipient_name' => $row->recipient_name ?? '',
                'recipient_phone' => $row->recipient_phone ?? '',
                'recipient_address' => $row->recipient_address ?? '',
                'item' => $itemLabel ?: '-',
                'item_details' => $itemDetails,
                'sku_count' => $itemDetails->count(),
                'qty' => $totalQty,
                'note' => $row->note ?? '',
                'type' => $row->type,
                'status' => $row->status ?? 'pending',
                'scan_progress' => $scanProgress,
                'can_delete' => !in_array($row->status ?? 'pending', $this->deleteLockedStatusesFor($row->type), true),
            ];
        });

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    private function show(string $type, int $id)
    {
        $tx = OutboundTransaction::with(['items.item:id,koli_qty', 'supplier'])
            ->where('type', $type)
            ->findOrFail($id);

        return response()->json([
            'id' => $tx->id,
            'code' => $tx->code,
            'ref_no' => $tx->ref_no,
            'supplier_id' => $tx->supplier_id,
            'supplier' => $tx->supplier?->name,
            'recipient_name' => $tx->recipient_name,
            'recipient_phone' => $tx->recipient_phone,
            'recipient_address' => $tx->recipient_address,
            'surat_jalan_no' => $tx->surat_jalan_no,
            'surat_jalan_at' => $tx->surat_jalan_at?->format('Y-m-d'),
            'note' => $tx->note,
            'status' => $tx->status ?? 'pending',
            'warehouse_id' => $tx->warehouse_id,
            'transacted_at' => $tx->transacted_at?->format('Y-m-d\TH:i'),
            'items' => $tx->items->map(function ($item) use ($type, $tx) {
                $qty = (int) $item->qty;
                $qtyPerKoli = (int) ($item->item?->koli_qty ?? 0);
                $koli = null;
                $usesKoli = in_array($type, ['manual', 'return'], true)
                    && (int) $tx->warehouse_id === WarehouseService::defaultWarehouseId();
                if ($usesKoli && $qty > 0 && $qtyPerKoli > 0 && $qty % $qtyPerKoli === 0) {
                    $koli = (int) ($qty / $qtyPerKoli);
                }

                return [
                    'item_id' => $item->item_id,
                    'qty' => $qty,
                    'koli' => $koli,
                    'note' => $item->note ?? '',
                ];
            })->values(),
        ]);
    }

    private function detail(string $type, string $pageTitle, string $routeBase, int $id)
    {
        $tx = OutboundTransaction::with(['items.item', 'warehouse', 'supplier'])
            ->where('type', $type)
            ->findOrFail($id);

        $totalQty = $tx->items->sum('qty');

        return view('admin.stock-flow.detail', [
            'pageTitle' => $pageTitle,
            'transaction' => $tx,
            'totalQty' => $totalQty,
            'showSupplierField' => $this->usesSupplier($type),
            'showRecipientFields' => $type === 'manual',
            'showDeliveryNoteFields' => in_array($type, ['manual', 'return'], true),
            'warehouseLabel' => $tx->warehouse?->name,
            'backUrl' => route("admin.outbound.{$routeBase}.index"),
        ]);
    }

    private function store(Request $request, string $type)
    {
        $validated = $this->validatePayload($request, $type);

        $warehouseId = (int) ($validated['warehouse_id'] ?? 0);
        if (in_array($type, ['manual', 'return'], true)) {
            if ($warehouseId <= 0) {
                throw ValidationException::withMessages([
                    'warehouse_id' => 'Gudang wajib dipilih',
                ]);
            }
        } else {
            $warehouseId = WarehouseService::displayWarehouseId();
        }

        $prefix = $this->prefixForType($type);

        if ($type !== 'manual') {
            StockService::assertSellableAvailable($validated['items'], $warehouseId);
        }

        $code = $this->generateCode($prefix);
        $transactedAt = $validated['transacted_at'] ?? now();

        DB::beginTransaction();
        try {
            if ($type === 'manual') {
                // Di dalam transaksi supaya baris stok terkunci dan order bersamaan tidak lolos ganda.
                OutboundManualStockPlanner::assertAvailable($validated['items'], $warehouseId);
            }

            $tx = OutboundTransaction::create([
                'code' => $code,
                'type' => $type,
                'ref_no' => $validated['ref_no'] ?? null,
                'supplier_id' => $validated['supplier_id'] ?? null,
                'recipient_name' => $validated['recipient_name'] ?? null,
                'recipient_phone' => $validated['recipient_phone'] ?? null,
                'recipient_address' => $validated['recipient_address'] ?? null,
                'surat_jalan_no' => $this->resolveDeliveryNoteNo($validated['surat_jalan_no'] ?? null, 'SJ-'.$prefix, $type),
                'surat_jalan_at' => $validated['surat_jalan_at'] ?? null,
                'note' => $validated['note'] ?? null,
                'warehouse_id' => $warehouseId,
                'transacted_at' => $transactedAt,
                'created_by' => auth()->id(),
                'status' => $type === 'manual' ? OutboundManualQcStatus::PENDING_QC : 'pending',
            ]);

            foreach ($validated['items'] as $row) {
                OutboundItem::create([
                    'outbound_transaction_id' => $tx->id,
                    'item_id' => $row['item_id'],
                    'qty' => $row['qty'],
                    'note' => $row['note'] ?? null,
                ]);
            }

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal menyimpan outbound',
                'error' => $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'message' => $type === 'manual'
                ? 'Outbound manual berhasil disimpan dan masuk tahap QC.'
                : 'Outbound berhasil disimpan dan menunggu approval.',
        ]);
    }

    private function update(Request $request, string $type, int $id)
    {
        $validated = $this->validatePayload($request, $type);

        $warehouseId = (int) ($validated['warehouse_id'] ?? 0);
        if (in_array($type, ['manual', 'return'], true)) {
            if ($warehouseId <= 0) {
                throw ValidationException::withMessages([
                    'warehouse_id' => 'Gudang wajib dipilih',
                ]);
            }
        } else {
            $warehouseId = WarehouseService::displayWarehouseId();
        }

        if ($type !== 'manual') {
            StockService::assertSellableAvailable($validated['items'], $warehouseId);
        }

        DB::beginTransaction();
        try {
            $tx = OutboundTransaction::where('type', $type)->findOrFail($id);
            if (in_array($tx->status ?? 'pending', $this->lockedStatusesFor($type), true)) {
                DB::rollBack();

                return response()->json(['message' => 'Data sudah masuk tahap QC/selesai dan tidak bisa diubah'], 422);
            }

            if ($type === 'manual') {
                OutboundManualStockPlanner::assertAvailable($validated['items'], $warehouseId, $id);
            }

            StockService::rollbackBySource('outbound', $tx->id);
            StockMutation::where('source_type', 'outbound')->where('source_id', $tx->id)->delete();
            OutboundItem::where('outbound_transaction_id', $tx->id)->delete();

            $tx->update([
                'ref_no' => $validated['ref_no'] ?? null,
                'supplier_id' => $validated['supplier_id'] ?? null,
                'recipient_name' => $validated['recipient_name'] ?? null,
                'recipient_phone' => $validated['recipient_phone'] ?? null,
                'recipient_address' => $validated['recipient_address'] ?? null,
                'surat_jalan_no' => $this->resolveDeliveryNoteNo($validated['surat_jalan_no'] ?? null, 'SJ-'.$this->prefixForType($type), $type),
                'surat_jalan_at' => $validated['surat_jalan_at'] ?? null,
                'note' => $validated['note'] ?? null,
                'warehouse_id' => $warehouseId,
                'transacted_at' => $validated['transacted_at'] ?? $tx->transacted_at,
            ]);

            foreach ($validated['items'] as $row) {
                OutboundItem::create([
                    'outbound_transaction_id' => $tx->id,
                    'item_id' => $row['item_id'],
                    'qty' => $row['qty'],
                    'note' => $row['note'] ?? null,
                ]);
            }

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal memperbarui outbound',
                'error' => $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'message' => 'Outbound berhasil diperbarui',
        ]);
    }

    private function destroy(string $type, int $id)
    {
        DB::beginTransaction();
        try {
            $tx = OutboundTransaction::where('type', $type)->lockForUpdate()->findOrFail($id);
            if (in_array($tx->status ?? 'pending', $this->deleteLockedStatusesFor($type), true)) {
                DB::rollBack();

                return response()->json(['message' => 'Data sudah masuk tahap QC/selesai dan tidak bisa dihapus'], 422);
            }

            if ($type === 'manual' && $tx->status === OutboundManualQcStatus::QC_SCANNING) {
                // QC scanning does not deplete stock. Refuse inconsistent or linked
                // transactions rather than changing stock or detaching other data.
                $session = $tx->qcSession()->lockForUpdate()->first();
                if ($tx->approved_at || $tx->approved_by || $session?->completed_at
                    || $tx->damagedAllocation()->exists()
                    || StockMutation::where('source_type', 'outbound')->where('source_id', $tx->id)->exists()) {
                    DB::rollBack();

                    return response()->json([
                        'message' => 'Data tidak bisa dihapus karena memiliki approval, QC selesai, mutasi stok, atau alokasi barang rusak. Periksa transaksi terlebih dahulu.',
                    ], 422);
                }
            } else {
                StockService::rollbackBySource('outbound', $tx->id);
                StockMutation::where('source_type', 'outbound')->where('source_id', $tx->id)->delete();
            }
            // QR koli Gudang Besar yang dipakai order ini kembali tersedia.
            \App\Support\OutboundKoliService::releaseFor((int) $tx->id);
            // Foreign keys cascade only this transaction's items and QC session/items.
            $tx->delete();

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            $msg = collect($e->errors())->flatten()->first() ?? $e->getMessage();

            return response()->json([
                'message' => $msg,
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal menghapus outbound',
                'error' => $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'message' => 'Outbound berhasil dihapus',
        ]);
    }

    private function approve(string $type, int $id)
    {
        DB::beginTransaction();
        try {
            $tx = OutboundTransaction::with('items')
                ->where('type', $type)
                ->lockForUpdate()
                ->findOrFail($id);

            if (($tx->status ?? 'pending') === 'approved') {
                DB::rollBack();

                return response()->json(['message' => 'Data sudah disetujui']);
            }

            if ($type === 'manual') {
                if (($tx->status ?? '') === OutboundManualQcStatus::PENDING_QC) {
                    DB::rollBack();

                    return response()->json(['message' => 'Outbound manual masih menunggu QC.']);
                }

                if (($tx->status ?? '') === OutboundManualQcStatus::QC_SCANNING) {
                    DB::rollBack();

                    return response()->json(['message' => 'Outbound manual sedang diproses QC.']);
                }

                if (($tx->status ?? '') !== OutboundManualQcStatus::PENDING) {
                    DB::rollBack();

                    return response()->json(['message' => 'Outbound manual belum siap approval.']);
                }

                $qcSession = $tx->qcSession()->first();
                if (! $qcSession || ! $qcSession->completed_at) {
                    DB::rollBack();

                    return response()->json(['message' => 'QC manual harus diselesaikan sebelum approval.'], 422);
                }

                $hasMutations = StockMutation::where('source_type', 'outbound')
                    ->where('source_id', $tx->id)
                    ->exists();

                $approvedAt = now();
                if (! $hasMutations) {
                    StockService::depleteSellableRows($tx->items, (int) $tx->warehouse_id, [
                        'source_type' => 'outbound',
                        'source_subtype' => $tx->type,
                        'source_id' => $tx->id,
                        'source_code' => $tx->code,
                        'note' => 'Outbound manual approved after QC',
                        'occurred_at' => $approvedAt,
                        'created_by' => auth()->id(),
                    ]);
                }

                // QR koli yang discan saat QC: dus utuh keluar, dus dibuka sisanya jadi stok tanpa rincian.
                \App\Support\OutboundKoliService::finalizeFor((int) $tx->id);

                $tx->status = OutboundManualQcStatus::APPROVED;
                $tx->approved_at = $approvedAt;
                $tx->approved_by = auth()->id();
                $tx->save();

                DB::commit();

                return response()->json(['message' => 'Outbound manual berhasil di-approve dan siap cetak surat jalan.']);
            }

            $hasMutations = StockMutation::where('source_type', 'outbound')
                ->where('source_id', $tx->id)
                ->exists();

            $approvedAt = now();
            if (! $hasMutations) {
                StockService::depleteSellableRows($tx->items, (int) $tx->warehouse_id, [
                    'source_type' => 'outbound',
                    'source_subtype' => $tx->type,
                    'source_id' => $tx->id,
                    'source_code' => $tx->code,
                    'note' => 'Outbound approved',
                    'occurred_at' => $approvedAt,
                    'created_by' => auth()->id(),
                ]);
            }

            $tx->status = 'approved';
            $tx->approved_at = $approvedAt;
            $tx->approved_by = auth()->id();
            $tx->save();

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal menyetujui outbound',
                'error' => $e->getMessage(),
            ], 500);
        }

        return response()->json(['message' => 'Outbound berhasil disetujui']);
    }

    private function validatePayload(Request $request, string $type): array
    {
        $usesSupplier = $this->usesSupplier($type);
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['required', 'integer', 'exists:items,id'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.koli' => ['nullable', 'integer', 'min:1'],
            'items.*.note' => ['nullable', 'string'],
            'ref_no' => ['nullable', 'string', 'max:100'],
            'surat_jalan_no' => ['nullable', 'string', 'max:100'],
            'surat_jalan_at' => ['nullable', 'date'],
            'recipient_name' => ['nullable', 'string', 'max:150'],
            'recipient_phone' => ['nullable', 'string', 'max:50'],
            'recipient_address' => ['nullable', 'string', 'max:1000'],
            'supplier_id' => $usesSupplier
                ? ['required', 'integer', 'exists:suppliers,id']
                : ['nullable'],
            'note' => ['nullable', 'string'],
            'transacted_at' => ['required', 'date'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
        ]);

        if (! $usesSupplier && $request->filled('supplier_id')) {
            throw ValidationException::withMessages([
                'supplier_id' => 'Supplier hanya digunakan untuk outbound retur.',
            ]);
        }

        if ($type !== 'manual') {
            $validated['recipient_name'] = null;
            $validated['recipient_phone'] = null;
            $validated['recipient_address'] = null;
        } else {
            $validated['recipient_name'] = $this->normalizeNullableText($validated['recipient_name'] ?? null);
            $validated['recipient_phone'] = $this->normalizeNullableText($validated['recipient_phone'] ?? null);
            $validated['recipient_address'] = $this->normalizeNullableText($validated['recipient_address'] ?? null);
        }

        $rawItems = collect($validated['items'] ?? [])->values();
        $itemMap = Item::query()
            ->whereIn('id', $rawItems->pluck('item_id')->filter()->map(fn ($id) => (int) $id)->all())
            ->get(['id', 'sku', 'item_type', 'koli_qty'])
            ->keyBy('id');

        $warehouseId = (int) ($validated['warehouse_id'] ?? 0);
        $usesKoli = in_array($type, ['manual', 'return'], true)
            && $warehouseId === WarehouseService::defaultWarehouseId();
        $koliRequiredMessage = $type === 'return'
            ? 'Koli wajib diisi untuk retur dari Gudang Besar.'
            : 'Koli wajib diisi untuk outbound manual dari Gudang Besar.';

        $items = $rawItems
            ->filter(fn ($row) => (int) ($row['qty'] ?? 0) > 0 && (int) ($row['item_id'] ?? 0) > 0)
            ->map(function ($row, $index) use ($itemMap, $usesKoli, $koliRequiredMessage) {
                $itemId = (int) ($row['item_id'] ?? 0);
                $item = $itemMap->get($itemId);

                if (! $item) {
                    throw ValidationException::withMessages([
                        "items.{$index}.item_id" => 'Item outbound tidak ditemukan.',
                    ]);
                }

                $qty = (int) ($row['qty'] ?? 0);
                if ($usesKoli) {
                    if (! isset($row['koli']) || (int) $row['koli'] <= 0) {
                        throw ValidationException::withMessages([
                            "items.{$index}.koli" => $koliRequiredMessage,
                        ]);
                    }

                    try {
                        $qty = OutboundKoliExpectation::resolve($item, $qty, $row['koli'] ?? null)['qty'];
                    } catch (ValidationException $e) {
                        $message = collect($e->errors())->flatten()->first() ?? $e->getMessage();
                        throw ValidationException::withMessages([
                            "items.{$index}.qty" => $message,
                            "items.{$index}.koli" => $message,
                        ]);
                    }
                }

                return [
                    'item_id' => $itemId,
                    'qty' => $qty,
                    'note' => $row['note'] ?? null,
                ];
            })->values();

        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'Minimal 1 item diperlukan',
            ]);
        }

        $duplicates = $items->groupBy('item_id')->filter(fn ($rows) => $rows->count() > 1);
        if ($duplicates->isNotEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'Item tidak boleh duplikat pada outbound',
            ]);
        }

        $normalized = $items->groupBy('item_id')->map(function ($rows, $itemId) {
            $qty = $rows->sum('qty');
            $note = $rows->pluck('note')->first(fn ($n) => $n !== null && $n !== '') ?? null;

            return [
                'item_id' => (int) $itemId,
                'qty' => $qty,
                'note' => $note,
            ];
        })->values()->all();

        $validated['items'] = $normalized;
        $itemMap = Item::query()
            ->whereIn('id', collect($normalized)->pluck('item_id')->all())
            ->get(['id', 'sku', 'item_type'])
            ->keyBy('id');

        foreach ($normalized as $row) {
            $item = $itemMap->get((int) $row['item_id']);
            if (! $item) {
                throw ValidationException::withMessages([
                    'items' => 'Item outbound tidak ditemukan.',
                ]);
            }
            if ($item->isBundle()) {
                BundleService::validateComponents($item, $item->bundleComponents()->get(['component_item_id as item_id', 'required_qty as qty'])->toArray());
            }
        }

        $validated['supplier_id'] = $usesSupplier ? (int) ($validated['supplier_id'] ?? 0) : null;
        if (! empty($validated['transacted_at'])) {
            $validated['transacted_at'] = Carbon::parse($validated['transacted_at']);
        } else {
            $validated['transacted_at'] = null;
        }

        $validated['surat_jalan_at'] = ! empty($validated['surat_jalan_at'])
            ? Carbon::parse($validated['surat_jalan_at'])
            : null;

        return $validated;
    }

    private function typeOptions(): array
    {
        return [
            'picker' => 'Picker',
            'manual' => 'Manual',
            'return' => 'Retur',
        ];
    }

    private function lockedStatusesFor(string $type): array
    {
        if ($type === 'manual') {
            return OutboundManualQcStatus::lockedForEdit();
        }

        return ['approved'];
    }

    private function deleteLockedStatusesFor(string $type): array
    {
        if ($type === 'manual') {
            $statuses = OutboundManualQcStatus::lockedForDelete();
            if (auth()->user()?->email === 'admin@gmail.com') {
                $statuses = array_values(array_diff($statuses, [OutboundManualQcStatus::QC_SCANNING]));
            }

            return $statuses;
        }

        return ['approved'];
    }

    private function applyDateFilter($query, Request $request): void
    {
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');

        try {
            if ($dateFrom) {
                $from = Carbon::parse($dateFrom)->startOfDay();
                $query->where('outbound_transactions.transacted_at', '>=', $from);
            }
            if ($dateTo) {
                $to = Carbon::parse($dateTo)->endOfDay();
                $query->where('outbound_transactions.transacted_at', '<=', $to);
            }
        } catch (\Throwable) {
            // ignore invalid date filters
        }
    }

    private function generateCode(string $prefix): string
    {
        return $prefix.'-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4));
    }

    private function prefixForType(string $type): string
    {
        return match ($type) {
            'picker' => 'OUT-PCK',
            'return' => 'OUT-RET',
            default => 'OUT-MNL',
        };
    }

    private function resolveDeliveryNoteNo(?string $value, string $prefix, ?string $type = null): string
    {
        $value = trim((string) $value);
        if ($value !== '') {
            return $value;
        }

        return $type === 'manual'
            ? DeliveryNoteNumber::nextManual()
            : $this->generateCode($prefix);
    }

    private function normalizeNullableText(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        return preg_replace('/[ \t]+/', ' ', $value) ?? $value;
    }

    private function usesSupplier(string $type): bool
    {
        return $type === 'return';
    }

    private function parseOptionalImportedDate(?string $value, string $field): ?Carbon
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            if (is_numeric($value) && (float) $value > 0) {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value));
            }

            return Carbon::parse($value);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'file' => "Format {$field} tidak valid: {$value}",
            ]);
        }
    }
}
