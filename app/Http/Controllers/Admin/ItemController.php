<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\InboundItem;
use App\Models\InboundTransaction;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemBarcodeScanMiss;
use App\Models\ItemKoliSize;
use App\Models\ItemStock;
use App\Models\Area;
use App\Models\Location;
use App\Models\Warehouse;
use App\Exports\ItemBarcodeTemplateExport;
use App\Exports\ItemBundleTemplateExport;
use App\Exports\ItemUpdatesTemplateExport;
use App\Exports\ItemsExport;
use App\Exports\ItemsTemplateExport;
use App\Imports\ItemBarcodesImport;
use App\Imports\ItemBundleImport;
use App\Imports\ItemUpdatesImport;
use App\Imports\ItemsImport;
use App\Models\ItemBundleComponent;
use App\Support\BundleService;
use App\Support\ItemBarcodeResolver;
use App\Support\ItemUpdateFields;
use App\Support\ItemQrCodeService;
use App\Support\LocationService;
use App\Support\StockService;
use App\Support\InboundScanStatus;
use App\Support\WarehouseService;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ItemController extends Controller
{
    protected ?int $defaultCategoryId = null;

    public function index()
    {
        $categories = Category::orderBy('name')->get(['id', 'name']);
        $componentItems = Item::query()
            ->where('item_type', Item::TYPE_SINGLE)
            ->orderBy('sku')
            ->get(['id', 'sku', 'name']);

        $itemUpdateFields = ItemUpdateFields::definitions();
        return view('admin.masterdata.items.index', compact('categories', 'componentItems', 'itemUpdateFields'));
    }

    public function create()
    {
        return view('admin.masterdata.items.form', $this->formViewData(null));
    }

    public function edit(Item $item)
    {
        return view('admin.masterdata.items.form', $this->formViewData($item));
    }

    public function show(Item $item)
    {
        $item->load([
            'category',
            'area',
            'location.area',
            'mainLocation.area',
            'secondaryLocation.area',
            'mainSecondaryLocation.area',
            'barcodes',
            'bundleComponents.component',
            'bundleParents.bundle',
            'stocks',
            'koliSizes',
        ]);

        $stocksByWarehouse = $item->stocks->keyBy('warehouse_id');
        $warehouseStocks = Warehouse::orderBy('name')->get(['id', 'code', 'name'])
            ->map(function (Warehouse $warehouse) use ($item, $stocksByWarehouse) {
                $stock = $stocksByWarehouse->get($warehouse->id);

                return [
                    'name' => $warehouse->name,
                    'code' => $warehouse->code,
                    'stock' => $item->isBundle()
                        ? BundleService::virtualAvailableQty($item, (int) $warehouse->id)
                        : (int) ($stock?->stock ?? 0),
                    'safety_stock' => $stock?->safety_stock,
                    'has_record' => (bool) $stock,
                ];
            });

        return view('admin.masterdata.items.show', [
            'item' => $item,
            'area' => $item->resolvedArea(),
            'address' => $item->resolvedAddress(),
            'warehouseStocks' => $warehouseStocks,
            'gbKoli' => $item->isBundle() ? null : \App\Support\GbKoliStock::forItem((int) $item->id),
        ]);
    }

    private function formViewData(?Item $item): array
    {
        $itemPayload = null;
        if ($item) {
            $item->load(['location', 'mainLocation', 'secondaryLocation', 'mainSecondaryLocation', 'area', 'barcodes', 'bundleComponents', 'koliSizes']);
            $location = $item->location;
            $mainLocation = $item->mainLocation;
            $itemPayload = [
                'id' => $item->id,
                'sku' => $item->sku,
                'name' => $item->name,
                'item_type' => $item->item_type ?: Item::TYPE_SINGLE,
                'status' => $item->status ?: Item::STATUS_ACTIVE,
                'category_id' => $item->category_id,
                'area_id' => $item->resolvedArea()?->id,
                'rack_code' => $location?->rack_code ?? '',
                'column_no' => $location?->column_no ?? '',
                'row_no' => $location?->row_no ?? '',
                'address' => $item->resolvedAddress(),
                'main_area_id' => $mainLocation?->area_id,
                'main_rack_code' => $mainLocation?->rack_code ?? '',
                'main_column_no' => $mainLocation?->column_no ?? '',
                'main_row_no' => $mainLocation?->row_no ?? '',
                ...$this->slotPayload('secondary_', $item->secondaryLocation),
                ...$this->slotPayload('main_secondary_', $item->mainSecondaryLocation),
                'description' => $item->description ?? '',
                'safety_stock' => (int) ($item->safety_stock ?? 0),
                'koli_qty' => $item->koli_qty !== null ? (int) $item->koli_qty : null,
                'weight_per_pcs' => $item->weight_per_pcs,
                'weight_per_koli' => $item->weight_per_koli,
                'volume_per_koli' => $item->volumePerKoliCm3(),
                'length_per_koli' => $item->length_per_koli,
                'width_per_koli' => $item->width_per_koli,
                'height_per_koli' => $item->height_per_koli,
                'koli_sizes' => $item->koliSizes->map(fn (ItemKoliSize $size) => [
                    'qty_per_koli' => (int) $size->qty_per_koli,
                    'weight_per_koli' => $size->weight_per_koli,
                    'length_per_koli' => $size->length_per_koli,
                    'width_per_koli' => $size->width_per_koli,
                    'height_per_koli' => $size->height_per_koli,
                ])->values()->all(),
                'bundle_components' => $item->bundleComponents->map(fn ($row) => [
                    'component_item_id' => (int) $row->component_item_id,
                    'required_qty' => (int) $row->required_qty,
                ])->values()->all(),
                'external_barcodes' => $item->barcodes->map(fn (ItemBarcode $row) => [
                    'barcode_value' => $row->barcode_value,
                    'source_name' => $row->source_name,
                    'note' => $row->note,
                ])->values()->all(),
            ];
        }

        return [
            'item' => $item,
            'itemPayload' => $itemPayload,
            'categories' => Category::orderBy('name')->get(['id', 'name']),
            'areas' => Area::query()
                ->where(fn ($q) => $q->whereNull('warehouse_id')->orWhere('warehouse_id', WarehouseService::displayWarehouseId()))
                ->orderBy('code')
                ->get(['id', 'code', 'name']),
            'mainAreas' => Area::query()
                ->where('warehouse_id', WarehouseService::defaultWarehouseId())
                ->orderBy('code')
                ->get(['id', 'code', 'name']),
            'componentItems' => Item::query()
                ->where('item_type', Item::TYPE_SINGLE)
                ->when($item, fn ($query) => $query->where('id', '!=', $item->id))
                ->orderBy('sku')
                ->get(['id', 'sku', 'name']),
        ];
    }

    public function data(Request $request)
    {
        $query = Item::with(['category', 'location.area', 'mainLocation.area', 'secondaryLocation.area', 'mainSecondaryLocation.area', 'area', 'barcodes', 'bundleComponents.component'])->orderBy('name');
        $this->applyListFilters($query, $request);
        $statusFilter = (string) $request->input('status', 'active');

        $recordsTotalQuery = Item::query();
        if ($statusFilter === Item::STATUS_INACTIVE) {
            $recordsTotalQuery->where('status', Item::STATUS_INACTIVE);
        } elseif ($statusFilter !== 'all') {
            $recordsTotalQuery->where('status', Item::STATUS_ACTIVE);
        }
        $recordsTotal = $recordsTotalQuery->count();
        $recordsFiltered = (clone $query)->count();

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 10);
        if ($length > 0) {
            $query->skip($start)->take($length);
        }

        $data = $query->get()->map(function ($i) {
            $location = $i->location;
            $area = $i->resolvedArea();
            $address = $i->resolvedAddress();
            $mainLocation = $i->mainLocation;
            return [
                'id' => $i->id,
                'sku' => $i->sku,
                'name' => $i->name,
                'item_type' => $i->item_type ?: Item::TYPE_SINGLE,
                'type_label' => $i->isBundle() ? 'Bundle' : 'Single',
                'status' => $i->status ?: Item::STATUS_ACTIVE,
                'status_label' => ($i->status ?: Item::STATUS_ACTIVE) === Item::STATUS_ACTIVE ? 'Aktif' : 'Nonaktif',
                'category' => $i->category?->name ?? '-',
                'category_id' => $i->category_id,
                'address' => $address,
                'area_id' => $area?->id,
                'area_code' => $area?->code ?? '',
                'rack_code' => $location?->rack_code ?? '',
                'column_no' => $location?->column_no ?? '',
                'row_no' => $location?->row_no ?? '',
                'main_address' => $mainLocation?->code ?? '',
                'main_area_id' => $mainLocation?->area_id,
                'main_rack_code' => $mainLocation?->rack_code ?? '',
                'main_column_no' => $mainLocation?->column_no ?? '',
                'main_row_no' => $mainLocation?->row_no ?? '',
                'secondary_address' => $i->secondaryAddress(),
                'main_secondary_address' => $i->mainSecondaryAddress(),
                'display_address_label' => $i->displayAddressLabel(),
                'main_address_label' => $i->mainAddressLabel(),
                'description' => $i->description ?? '',
                'safety_stock' => (int) ($i->safety_stock ?? 0),
                'koli_qty' => $i->koli_qty !== null ? (int) $i->koli_qty : null,
                'bundle_summary' => BundleService::summarize($i),
                'bundle_components' => $i->bundleComponents->map(fn ($row) => [
                    'component_item_id' => (int) $row->component_item_id,
                    'required_qty' => (int) $row->required_qty,
                    'component_sku' => $row->component?->sku,
                    'component_name' => $row->component?->name,
                ])->values()->all(),
                'external_barcodes' => $i->barcodes->map(fn (ItemBarcode $row) => [
                    'barcode_value' => $row->barcode_value,
                    'source_name' => $row->source_name,
                    'note' => $row->note,
                ])->values()->all(),
            ];
        });

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    /**
     * Export Excel data items sesuai filter halaman master items
     * (pencarian, kategori, status), termasuk alamat gudang besar & gudang kecil.
     */
    public function export(Request $request)
    {
        $query = Item::with(['location', 'mainLocation', 'secondaryLocation', 'mainSecondaryLocation'])->orderBy('name');
        $this->applyListFilters($query, $request);
        $filename = 'items-'.now()->format('YmdHis').'.xlsx';

        return Excel::download(new ItemsExport($query, $this->exportFilterSummary($request)), $filename);
    }

    private function exportFilterSummary(Request $request): string
    {
        $status = (string) $request->input('status', 'active');
        $parts = ['Status: '.match ($status) {
            Item::STATUS_INACTIVE => 'Nonaktif',
            'all' => 'Semua',
            default => 'Aktif',
        }];

        $categoryId = $request->input('category_id');
        if ($categoryId !== null && $categoryId !== '') {
            $parts[] = 'Kategori: '.((int) $categoryId === 0
                ? 'Tanpa Kategori'
                : (Category::whereKey((int) $categoryId)->value('name') ?? '-'));
        }

        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $parts[] = sprintf('Pencarian: "%s"%s', $search, $this->isExactSearch($request) ? ' (persis)' : '');
        }

        return 'Filter: '.implode(' | ', $parts);
    }

    private function applyListFilters(\Illuminate\Database\Eloquent\Builder $query, Request $request): void
    {
        $statusFilter = (string) $request->input('status', 'active');
        if ($statusFilter === Item::STATUS_INACTIVE) {
            $query->where('status', Item::STATUS_INACTIVE);
        } elseif ($statusFilter !== 'all') {
            $query->where('status', Item::STATUS_ACTIVE);
        }

        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $exact = $this->isExactSearch($request);
            $query->where(function ($q) use ($search, $exact) {
                $this->applyTextSearch($q, 'sku', $search, $exact);
                $this->applyTextSearch($q, 'name', $search, $exact, 'or');
                $this->applyTextSearch($q, 'address', $search, $exact, 'or');
                $this->applyTextSearch($q, 'description', $search, $exact, 'or');
                $q->orWhereHas('area', function ($areaQ) use ($search, $exact) {
                    $this->applyTextSearch($areaQ, 'code', $search, $exact);
                    $this->applyTextSearch($areaQ, 'name', $search, $exact, 'or');
                })->orWhereHas('location', function ($locQ) use ($search, $exact) {
                    $this->applyTextSearch($locQ, 'code', $search, $exact);
                    $this->applyTextSearch($locQ, 'rack_code', $search, $exact, 'or');
                    $locQ->orWhereHas('area', function ($areaQ) use ($search, $exact) {
                        $this->applyTextSearch($areaQ, 'code', $search, $exact);
                        $this->applyTextSearch($areaQ, 'name', $search, $exact, 'or');
                    });
                })->orWhereHas('mainLocation', function ($locQ) use ($search, $exact) {
                    $this->applyTextSearch($locQ, 'code', $search, $exact);
                })->orWhereHas('secondaryLocation', function ($locQ) use ($search, $exact) {
                    $this->applyTextSearch($locQ, 'code', $search, $exact);
                })->orWhereHas('mainSecondaryLocation', function ($locQ) use ($search, $exact) {
                    $this->applyTextSearch($locQ, 'code', $search, $exact);
                })->orWhereHas('barcodes', function ($barcodeQ) use ($search, $exact) {
                    $this->applyTextSearch($barcodeQ, 'barcode_value', $search, $exact);
                    $this->applyTextSearch($barcodeQ, 'source_name', $search, $exact, 'or');
                });
            });
        }

        $catFilter = $request->input('category_id');
        if ($catFilter !== null && $catFilter !== '') {
            if ((int)$catFilter === 0) {
                $query->where('category_id', 0);
            } else {
                $query->where('category_id', (int)$catFilter);
            }
        }
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'sku' => ['required', 'string', 'max:100', 'unique:items,sku'],
            'name' => ['required', 'string', 'max:150'],
            'item_type' => ['required', Rule::in([Item::TYPE_SINGLE, Item::TYPE_BUNDLE])],
            'status' => ['nullable', Rule::in([Item::STATUS_ACTIVE, Item::STATUS_INACTIVE])],
            'category_id' => ['nullable', 'integer', 'min:0', function($attr, $value, $fail) {
                if ((int)$value === 0) return;
                if (!Category::where('id', $value)->exists()) {
                    $fail('Kategori tidak valid');
                }
            }],
            'area_id' => ['nullable', 'integer', 'exists:areas,id'],
            'rack_code' => ['nullable', 'string', 'max:20'],
            'column_no' => ['nullable', 'integer', 'min:1'],
            'row_no' => ['nullable', 'integer', 'min:1'],
            'address' => ['nullable', 'string'],
            'main_area_id' => ['nullable', 'integer', 'exists:areas,id'],
            'main_rack_code' => ['nullable', 'string', 'max:20'],
            'main_column_no' => ['nullable', 'integer', 'min:1'],
            'main_row_no' => ['nullable', 'integer', 'min:1'],
            'main_address' => ['nullable', 'string'],
            'secondary_area_id' => ['nullable', 'integer', 'exists:areas,id'],
            'secondary_rack_code' => ['nullable', 'string', 'max:20'],
            'secondary_column_no' => ['nullable', 'integer', 'min:1'],
            'secondary_row_no' => ['nullable', 'integer', 'min:1'],
            'secondary_address' => ['nullable', 'string'],
            'main_secondary_area_id' => ['nullable', 'integer', 'exists:areas,id'],
            'main_secondary_rack_code' => ['nullable', 'string', 'max:20'],
            'main_secondary_column_no' => ['nullable', 'integer', 'min:1'],
            'main_secondary_row_no' => ['nullable', 'integer', 'min:1'],
            'main_secondary_address' => ['nullable', 'string'],
            'description' => ['nullable', 'string'],
            'safety_stock' => ['nullable', 'integer', 'min:0'],
            'koli_qty' => ['nullable', 'integer', 'min:0', 'max:4294967295'],
            'weight_per_pcs' => ['nullable', 'numeric', 'min:0', 'max:9999999.999'],
            'weight_per_koli' => ['nullable', 'numeric', 'min:0', 'max:9999999.999'],
            'volume_per_koli' => ['nullable', 'numeric', 'min:0', 'max:'.Item::MAX_VOLUME_CM3],
            'length_per_koli' => ['nullable', 'numeric', 'gt:0', 'max:'.Item::MAX_DIMENSION_CM],
            'width_per_koli' => ['nullable', 'numeric', 'gt:0', 'max:'.Item::MAX_DIMENSION_CM],
            'height_per_koli' => ['nullable', 'numeric', 'gt:0', 'max:'.Item::MAX_DIMENSION_CM],
            'koli_sizes' => ['nullable', 'array', 'max:50'],
            'koli_sizes.*.qty_per_koli' => ['nullable', 'integer', 'min:1', 'max:4294967295'],
            'koli_sizes.*.weight_per_koli' => ['nullable', 'numeric', 'min:0', 'max:9999999.999'],
            'koli_sizes.*.length_per_koli' => ['nullable', 'numeric', 'gt:0', 'max:'.Item::MAX_DIMENSION_CM],
            'koli_sizes.*.width_per_koli' => ['nullable', 'numeric', 'gt:0', 'max:'.Item::MAX_DIMENSION_CM],
            'koli_sizes.*.height_per_koli' => ['nullable', 'numeric', 'gt:0', 'max:'.Item::MAX_DIMENSION_CM],
            'bundle_components' => ['nullable', 'array'],
            'bundle_components.*.component_item_id' => ['nullable', 'integer', 'exists:items,id'],
            'bundle_components.*.required_qty' => ['nullable', 'integer', 'min:1'],
            'external_barcodes' => ['nullable', 'array'],
            'external_barcodes.*.barcode_value' => ['nullable', 'string'],
            'external_barcodes.*.source_name' => ['nullable', 'string', 'max:100'],
            'external_barcodes.*.note' => ['nullable', 'string'],
        ]);
        $this->assertSkuDoesNotCollideWithBarcodeAlias($validated['sku']);

        $catId = $request->input('category_id');
        $validated['category_id'] = ($catId === null || (int)$catId === 0) ? 0 : $catId;
        $validated['status'] = $validated['status'] ?? Item::STATUS_ACTIVE;
        if (array_key_exists('safety_stock', $validated)) {
            $validated['safety_stock'] = max(0, (int) $validated['safety_stock']);
        }
        if (array_key_exists('koli_qty', $validated)) {
            $validated['koli_qty'] = $validated['koli_qty'] === null || $validated['koli_qty'] === ''
                ? null
                : max(0, (int) $validated['koli_qty']);
        }
        $this->normalizeMeasurementPayload($validated);

        $bundleComponents = $validated['bundle_components'] ?? [];
        $externalBarcodes = $validated['external_barcodes'] ?? [];
        // Daftar isi/koli lain hanya disinkronkan bila dikirim dari form item.
        $koliSizes = $request->boolean('koli_sizes_present')
            ? $this->normalizeKoliSizeRows($validated['koli_sizes'] ?? [], (int) ($validated['koli_qty'] ?? 0))
            : null;
        unset($validated['bundle_components']);
        unset($validated['external_barcodes']);
        unset($validated['koli_sizes']);

        if (($validated['item_type'] ?? Item::TYPE_SINGLE) === Item::TYPE_BUNDLE) {
            $this->normalizeBundlePayload($validated);
            BundleService::validateComponents(null, $bundleComponents);
            $externalBarcodes = [];
        } else {
            $this->applyLocationPayload($validated);
            $this->applyMainLocationPayload($validated);
            $this->applySecondaryLocationPayloads($validated);
            $externalBarcodes = $this->normalizeBarcodeRows($externalBarcodes, $validated['sku']);
        }

        DB::beginTransaction();
        try {
            $item = Item::create($validated);
            BundleService::syncComponents($item, $bundleComponents);
            $this->syncExternalBarcodes($item, $externalBarcodes);
            $this->syncKoliSizes($item, $koliSizes);

            if ($item->isSingle()) {
                $warehouseId = WarehouseService::defaultWarehouseId();
                ItemStock::firstOrCreate(
                    ['item_id' => $item->id, 'warehouse_id' => $warehouseId],
                    ['stock' => 0]
                );
            }
            DB::commit();

            return response()->json([
                'message' => 'Item berhasil dibuat',
                'item' => [
                    'id' => $item->id,
                    'sku' => $item->sku,
                    'name' => $item->name,
                    'item_type' => $item->item_type,
                    'category_id' => $item->category_id,
                    'koli_qty' => $item->koli_qty,
                ]
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal membuat item',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function update(Request $request, Item $item)
    {
        $validated = $request->validate([
            'sku' => ['required', 'string', 'max:100', Rule::unique('items', 'sku')->ignore($item->id)],
            'name' => ['required', 'string', 'max:150'],
            'item_type' => ['required', Rule::in([Item::TYPE_SINGLE, Item::TYPE_BUNDLE])],
            'status' => ['nullable', Rule::in([Item::STATUS_ACTIVE, Item::STATUS_INACTIVE])],
            'category_id' => ['nullable', 'integer', 'min:0', function($attr, $value, $fail) {
                if ((int)$value === 0) return;
                if (!Category::where('id', $value)->exists()) {
                    $fail('Kategori tidak valid');
                }
            }],
            'area_id' => ['nullable', 'integer', 'exists:areas,id'],
            'rack_code' => ['nullable', 'string', 'max:20'],
            'column_no' => ['nullable', 'integer', 'min:1'],
            'row_no' => ['nullable', 'integer', 'min:1'],
            'address' => ['nullable', 'string'],
            'main_area_id' => ['nullable', 'integer', 'exists:areas,id'],
            'main_rack_code' => ['nullable', 'string', 'max:20'],
            'main_column_no' => ['nullable', 'integer', 'min:1'],
            'main_row_no' => ['nullable', 'integer', 'min:1'],
            'main_address' => ['nullable', 'string'],
            'secondary_area_id' => ['nullable', 'integer', 'exists:areas,id'],
            'secondary_rack_code' => ['nullable', 'string', 'max:20'],
            'secondary_column_no' => ['nullable', 'integer', 'min:1'],
            'secondary_row_no' => ['nullable', 'integer', 'min:1'],
            'secondary_address' => ['nullable', 'string'],
            'main_secondary_area_id' => ['nullable', 'integer', 'exists:areas,id'],
            'main_secondary_rack_code' => ['nullable', 'string', 'max:20'],
            'main_secondary_column_no' => ['nullable', 'integer', 'min:1'],
            'main_secondary_row_no' => ['nullable', 'integer', 'min:1'],
            'main_secondary_address' => ['nullable', 'string'],
            'description' => ['nullable', 'string'],
            'safety_stock' => ['nullable', 'integer', 'min:0'],
            'koli_qty' => ['nullable', 'integer', 'min:0', 'max:4294967295'],
            'weight_per_pcs' => ['nullable', 'numeric', 'min:0', 'max:9999999.999'],
            'weight_per_koli' => ['nullable', 'numeric', 'min:0', 'max:9999999.999'],
            'volume_per_koli' => ['nullable', 'numeric', 'min:0', 'max:'.Item::MAX_VOLUME_CM3],
            'length_per_koli' => ['nullable', 'numeric', 'gt:0', 'max:'.Item::MAX_DIMENSION_CM],
            'width_per_koli' => ['nullable', 'numeric', 'gt:0', 'max:'.Item::MAX_DIMENSION_CM],
            'height_per_koli' => ['nullable', 'numeric', 'gt:0', 'max:'.Item::MAX_DIMENSION_CM],
            'koli_sizes' => ['nullable', 'array', 'max:50'],
            'koli_sizes.*.qty_per_koli' => ['nullable', 'integer', 'min:1', 'max:4294967295'],
            'koli_sizes.*.weight_per_koli' => ['nullable', 'numeric', 'min:0', 'max:9999999.999'],
            'koli_sizes.*.length_per_koli' => ['nullable', 'numeric', 'gt:0', 'max:'.Item::MAX_DIMENSION_CM],
            'koli_sizes.*.width_per_koli' => ['nullable', 'numeric', 'gt:0', 'max:'.Item::MAX_DIMENSION_CM],
            'koli_sizes.*.height_per_koli' => ['nullable', 'numeric', 'gt:0', 'max:'.Item::MAX_DIMENSION_CM],
            'bundle_components' => ['nullable', 'array'],
            'bundle_components.*.component_item_id' => ['nullable', 'integer', 'exists:items,id'],
            'bundle_components.*.required_qty' => ['nullable', 'integer', 'min:1'],
            'external_barcodes' => ['nullable', 'array'],
            'external_barcodes.*.barcode_value' => ['nullable', 'string'],
            'external_barcodes.*.source_name' => ['nullable', 'string', 'max:100'],
            'external_barcodes.*.note' => ['nullable', 'string'],
        ]);
        $this->assertSkuDoesNotCollideWithBarcodeAlias($validated['sku'], $item);

        $catId = $request->input('category_id');
        $validated['category_id'] = ($catId === null || (int)$catId === 0) ? 0 : $catId;
        $validated['status'] = $validated['status'] ?? Item::STATUS_ACTIVE;
        if (array_key_exists('safety_stock', $validated)) {
            $validated['safety_stock'] = max(0, (int) $validated['safety_stock']);
        }
        if (array_key_exists('koli_qty', $validated)) {
            $validated['koli_qty'] = $validated['koli_qty'] === null || $validated['koli_qty'] === ''
                ? null
                : max(0, (int) $validated['koli_qty']);
        }
        $this->normalizeMeasurementPayload($validated);

        $bundleComponents = $validated['bundle_components'] ?? [];
        $externalBarcodes = $validated['external_barcodes'] ?? [];
        // Daftar isi/koli lain hanya disinkronkan bila dikirim dari form item.
        $koliSizes = $request->boolean('koli_sizes_present')
            ? $this->normalizeKoliSizeRows($validated['koli_sizes'] ?? [], (int) ($validated['koli_qty'] ?? 0))
            : null;
        unset($validated['bundle_components']);
        unset($validated['external_barcodes']);
        unset($validated['koli_sizes']);

        $switchingToBundle = $item->isSingle() && ($validated['item_type'] ?? Item::TYPE_SINGLE) === Item::TYPE_BUNDLE;
        $switchingToSingle = $item->isBundle() && ($validated['item_type'] ?? Item::TYPE_SINGLE) === Item::TYPE_SINGLE;

        if (($validated['item_type'] ?? Item::TYPE_SINGLE) === Item::TYPE_BUNDLE) {
            if ($switchingToBundle && ItemStock::query()->where('item_id', $item->id)->where('stock', '>', 0)->exists()) {
                throw ValidationException::withMessages([
                    'item_type' => 'Item tidak bisa diubah menjadi bundle selama masih memiliki stok fisik.',
                ]);
            }

            $this->normalizeBundlePayload($validated);
            BundleService::validateComponents($item, $bundleComponents);
            $externalBarcodes = [];
        } else {
            $this->applyLocationPayload($validated);
            $this->applyMainLocationPayload($validated);
            $this->applySecondaryLocationPayloads($validated);
            $externalBarcodes = $this->normalizeBarcodeRows($externalBarcodes, $validated['sku'], $item);
        }

        DB::beginTransaction();
        try {
            $item->update($validated);
            BundleService::syncComponents($item->fresh(), $bundleComponents);
            $this->syncExternalBarcodes($item->fresh(), $externalBarcodes);
            $this->syncKoliSizes($item->fresh(), $koliSizes);

            if ($switchingToSingle) {
                ItemStock::firstOrCreate(
                    ['item_id' => $item->id, 'warehouse_id' => WarehouseService::defaultWarehouseId()],
                    ['stock' => 0]
                );
            }

            if (($validated['item_type'] ?? Item::TYPE_SINGLE) === Item::TYPE_BUNDLE) {
                ItemStock::query()->where('item_id', $item->id)->update(['safety_stock' => null]);
            }
            DB::commit();

            return response()->json([
                'message' => 'Item berhasil diperbarui',
                'item' => [
                    'id' => $item->id,
                    'sku' => $item->sku,
                    'name' => $item->name,
                    'item_type' => $item->item_type,
                    'category_id' => $item->category_id,
                    'koli_qty' => $item->koli_qty,
                ]
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal memperbarui item',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function destroy(Item $item)
    {
        DB::beginTransaction();
        try {
            $item->delete();
            DB::commit();
            return response()->json(['message' => 'Item berhasil dihapus']);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal menghapus item',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function import(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:5120'],
        ]);

        $created = 0;
        $updated = 0;
        DB::beginTransaction();
        try {
            $import = new ItemsImport();
            Excel::import($import, $request->file('file'));
            $created = $import->created;
            $updated = $import->updated;

            $initialStocksByWarehouse = $import->initialStocksByWarehouse ?? [];
            if (empty($initialStocksByWarehouse)) {
                $initialStocks = $import->initialStocks ?? [];
                if (!empty($initialStocks)) {
                    $initialStocksByWarehouse = [
                        WarehouseService::defaultWarehouseId() => $initialStocks,
                    ];
                }
            }

            foreach ($initialStocksByWarehouse as $warehouseId => $stocks) {
                if (empty($stocks)) {
                    continue;
                }
                $code = 'INB-OPN-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4));
                $transactedAt = now();

                $tx = InboundTransaction::create([
                    'code' => $code,
                    'type' => 'opening',
                    'ref_no' => null,
                    'note' => 'Saldo awal dari import items',
                    'warehouse_id' => (int) $warehouseId,
                    'transacted_at' => $transactedAt,
                    'created_by' => auth()->id(),
                    'status' => InboundScanStatus::COMPLETED,
                    'approved_at' => $transactedAt,
                    'approved_by' => auth()->id(),
                ]);

                foreach ($stocks as $itemId => $qty) {
                    $qty = (int) $qty;
                    if ($qty <= 0) {
                        continue;
                    }
                    InboundItem::create([
                        'inbound_transaction_id' => $tx->id,
                        'item_id' => $itemId,
                        'qty' => $qty,
                        'koli' => null,
                        'note' => 'Saldo awal import',
                    ]);

                    StockService::mutate([
                        'item_id' => $itemId,
                        'warehouse_id' => (int) $warehouseId,
                        'direction' => 'in',
                        'qty' => $qty,
                        'source_type' => 'inbound',
                        'source_subtype' => 'opening',
                        'source_id' => $tx->id,
                        'source_code' => $tx->code,
                        'note' => 'Saldo awal import',
                        'occurred_at' => $transactedAt,
                        'created_by' => auth()->id(),
                    ]);
                }
            }
            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal import: '.$e->getMessage()], 500);
        }

        return response()->json([
            'message' => 'Import selesai',
            'created' => $created,
            'updated' => $updated,
        ]);
    }

    public function updateTemplate(Request $request)
    {
        $fields = $this->validatedItemUpdateFields($request);
        $filename = 'items-update-'.implode('-', $fields).'-'.now()->format('YmdHis').'.xlsx';

        return Excel::download(new ItemUpdatesTemplateExport($fields), $filename);
    }

    public function updateImport(Request $request)
    {
        $fields = $this->validatedItemUpdateFields($request);
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:5120'],
        ]);

        DB::beginTransaction();
        try {
            $import = new ItemUpdatesImport($fields);
            Excel::import($import, $request->file('file'));
            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal update data items: '.$e->getMessage()], 500);
        }

        return response()->json([
            'message' => 'Update data items selesai.',
            'processed' => $import->processed,
            'updated' => $import->updated,
            'unchanged' => $import->unchanged,
        ]);
    }

    private function validatedItemUpdateFields(Request $request): array
    {
        $validated = $request->validate([
            'fields' => ['required', 'array', 'min:1'],
            'fields.*' => ['required', 'string', 'distinct', Rule::in(ItemUpdateFields::keys())],
        ], [
            'fields.required' => 'Pilih minimal satu field yang akan diperbarui.',
            'fields.min' => 'Pilih minimal satu field yang akan diperbarui.',
            'fields.*.in' => 'Terdapat field update yang tidak diizinkan.',
        ]);

        return ItemUpdateFields::normalize($validated['fields']);
    }

    public function barcodeTemplate()
    {
        $filename = 'item-barcode-template-'.now()->format('YmdHis').'.xlsx';
        return Excel::download(new ItemBarcodeTemplateExport(), $filename);
    }

    public function barcodeImport(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:5120'],
        ]);

        DB::beginTransaction();
        try {
            $import = new ItemBarcodesImport();
            Excel::import($import, $request->file('file'));
            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal import barcode alias: '.$e->getMessage()], 500);
        }

        return response()->json([
            'message' => 'Import barcode alias selesai',
            'created' => $import->created,
            'updated' => $import->updated,
        ]);
    }

    public function barcodeMissesData(Request $request)
    {
        $query = ItemBarcodeScanMiss::query()
            ->with(['creator:id,name', 'resolvedItem:id,sku,name'])
            ->orderByRaw('resolved_at is not null')
            ->orderByDesc('last_scanned_at');

        $status = trim((string) $request->input('status', 'open'));
        if ($status === 'resolved') {
            $query->whereNotNull('resolved_at');
        } elseif ($status !== 'all') {
            $query->whereNull('resolved_at');
        }

        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $exact = $this->isExactSearch($request);
            $query->where(function ($q) use ($search, $exact) {
                $this->applyTextSearch($q, 'scan_code', $search, $exact);
                $this->applyTextSearch($q, 'context', $search, $exact, 'or');
                $this->applyTextSearch($q, 'source_code', $search, $exact, 'or');
            });
        }

        $recordsTotal = ItemBarcodeScanMiss::count();
        $recordsFiltered = (clone $query)->count();

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 10);
        if ($length > 0) {
            $query->skip($start)->take($length);
        }

        $data = $query->get()->map(function (ItemBarcodeScanMiss $row) {
            return [
                'id' => $row->id,
                'context' => $this->barcodeMissContextLabel((string) $row->context),
                'raw_context' => $row->context,
                'scan_code' => $row->scan_code,
                'source_code' => $row->source_code ?? '-',
                'scan_count' => (int) $row->scan_count,
                'last_scanned_at' => $row->last_scanned_at?->format('Y-m-d H:i') ?? '-',
                'created_by' => $row->creator?->name ?? '-',
                'resolved_item' => $row->resolvedItem
                    ? trim($row->resolvedItem->sku.' - '.$row->resolvedItem->name)
                    : '-',
                'resolved_at' => $row->resolved_at?->format('Y-m-d H:i') ?? '-',
                'is_resolved' => $row->resolved_at !== null,
            ];
        });

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    public function resolveBarcodeMiss(Request $request, string $miss)
    {
        $miss = ItemBarcodeScanMiss::query()->findOrFail((int) $miss);

        $validated = $request->validate([
            'item_id' => ['required', 'integer', 'exists:items,id'],
            'source_name' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string'],
        ]);

        if ($miss->resolved_at !== null) {
            return response()->json(['message' => 'Barcode tidak dikenal ini sudah diselesaikan.'], 422);
        }

        $item = Item::query()->findOrFail((int) $validated['item_id']);
        if (!$item->isSingle()) {
            return response()->json(['message' => 'Barcode alias hanya bisa dihubungkan ke item stok fisik.'], 422);
        }

        DB::beginTransaction();
        try {
            $barcodeValue = trim((string) $miss->scan_code);
            $normalized = ItemBarcodeResolver::normalize($barcodeValue);
            if ($normalized === '') {
                throw ValidationException::withMessages([
                    'item_id' => 'Barcode tidak valid.',
                ]);
            }

            if ($normalized === ItemBarcodeResolver::normalize((string) $item->sku)) {
                throw ValidationException::withMessages([
                    'item_id' => 'Barcode eksternal tidak boleh sama dengan SKU item.',
                ]);
            }

            $hash = ItemBarcodeResolver::hash($normalized);
            $skuConflict = Item::query()
                ->whereRaw('LOWER(sku) = ?', [$normalized])
                ->where('id', '!=', $item->id)
                ->exists();
            if ($skuConflict) {
                throw ValidationException::withMessages([
                    'item_id' => 'Barcode bentrok dengan SKU item lain.',
                ]);
            }

            $existingBarcode = ItemBarcode::query()
                ->where('normalized_hash', $hash)
                ->first();

            if ($existingBarcode && (int) $existingBarcode->item_id !== (int) $item->id) {
                throw ValidationException::withMessages([
                    'item_id' => 'Barcode sudah digunakan item lain.',
                ]);
            }

            if (!$existingBarcode) {
                $item->barcodes()->create([
                    'barcode_value' => $barcodeValue,
                    'normalized_barcode' => $normalized,
                    'normalized_hash' => $hash,
                    'source_name' => $this->nullableTrim($validated['source_name'] ?? null) ?? $this->barcodeMissContextLabel((string) $miss->context),
                    'note' => $this->nullableTrim($validated['note'] ?? null) ?? 'Dari log barcode tidak dikenal',
                    'is_active' => true,
                ]);
            }
            $miss->resolved_item_id = $item->id;
            $miss->resolved_by = auth()->id();
            $miss->resolved_at = now();
            $miss->save();

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal menghubungkan barcode: '.$e->getMessage()], 500);
        }

        return response()->json([
            'message' => 'Barcode berhasil dihubungkan ke item.',
        ]);
    }

    public function bundleImport(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:5120'],
        ]);

        $processed = 0;
        DB::beginTransaction();
        try {
            $import = new ItemBundleImport();
            Excel::import($import, $request->file('file'));

            foreach ($import->groups as $group) {
                BundleService::syncComponents($group['bundle'], $group['components']);
                $processed++;
            }

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal import bundle: '.$e->getMessage()], 500);
        }

        return response()->json([
            'message' => 'Import bundle selesai',
            'processed' => $processed,
        ]);
    }

    public function bundleTemplate()
    {
        $filename = 'bundle-template-'.now()->format('YmdHis').'.xlsx';
        return Excel::download(new ItemBundleTemplateExport(), $filename);
    }

    public function template()
    {
        $filename = 'items-template-'.now()->format('YmdHis').'.xlsx';
        return Excel::download(new ItemsTemplateExport(), $filename);
    }

    public function qrCode(Request $request, int $item)
    {
        $qrCodeService = app(ItemQrCodeService::class);
        $item = Item::query()->findOrFail($item);
        $download = $request->boolean('download');

        return response(
            $qrCodeService->pngForItem($item),
            200,
            [
                'Content-Type' => 'image/png',
                'Content-Disposition' => ($download ? 'attachment' : 'inline').'; filename="'.$qrCodeService->downloadFilename($item).'"',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ]
        );
    }

    protected function findOrCreateCategory(string $name, int $parentId = 0): ?Category
    {
        $trimmed = trim($name);
        if ($trimmed === '') {
            return null;
        }
        $normalized = mb_strtolower($trimmed);
        $category = Category::whereRaw('LOWER(name) = ?', [$normalized])->first();
        if ($category) {
            if ($parentId !== 0 && $category->parent_id !== $parentId) {
                $category->parent_id = $parentId;
                $category->save();
            }
            return $category;
        }
        return Category::create([
            'name' => $trimmed,
            'parent_id' => $parentId,
        ]);
    }

    protected function getDefaultCategoryId(): int
    {
        if ($this->defaultCategoryId !== null) {
            return $this->defaultCategoryId;
        }
        $default = Category::firstOrCreate(
            ['name' => 'Tanpa Kategori'],
            ['parent_id' => 0]
        );
        $this->defaultCategoryId = $default->id;
        return $this->defaultCategoryId;
    }

    private function applyLocationPayload(array &$validated): void
    {
        $areaId = $validated['area_id'] ?? null;
        $rack = trim((string) ($validated['rack_code'] ?? ''));
        $col = $validated['column_no'] ?? null;
        $row = $validated['row_no'] ?? null;

        $hasDetailedParts = $rack !== '' ||
            ($col !== null && $col !== '') ||
            ($row !== null && $row !== '');

        $displayWarehouseId = WarehouseService::displayWarehouseId();
        if ($areaId !== null && $areaId !== '') {
            $selectedArea = Area::find((int) $areaId);
            if ($selectedArea && !LocationService::areaBelongsToWarehouse($selectedArea, $displayWarehouseId)) {
                throw ValidationException::withMessages([
                    'area_id' => 'Area ini bukan area gudang display.',
                ]);
            }
        }

        if ($hasDetailedParts) {
            if ($areaId === null || $areaId === '' || $rack === '' || $col === null || $col === '' || $row === null || $row === '') {
                throw ValidationException::withMessages([
                    'rack_code' => 'Lengkapi area, rack, kolom, dan baris.',
                ]);
            }

            $location = LocationService::resolveLocationFromParts((int) $areaId, (string) $rack, (int) $col, (int) $row);
            if ($location) {
                $validated['area_id'] = $location->area_id;
                $validated['location_id'] = $location->id;
                $validated['address'] = $location->code;
                return;
            }
        }

        if ($areaId !== null && $areaId !== '') {
            $area = Area::find((int) $areaId);
            if ($area) {
                $validated['area_id'] = $area->id;
                $validated['location_id'] = null;
                $validated['address'] = $area->code;
                return;
            }
        }

        if (array_key_exists('address', $validated)) {
            $address = trim((string) ($validated['address'] ?? ''));
            if (!LocationService::addressFitsWarehouse($address, $displayWarehouseId)) {
                throw ValidationException::withMessages([
                    'address' => 'Area pada alamat ini bukan area gudang display.',
                ]);
            }
            $location = LocationService::resolveLocation($address, $displayWarehouseId);
            if ($location) {
                $validated['area_id'] = $location->area_id;
                $validated['location_id'] = $location->id;
                $validated['address'] = $location->code;
                return;
            }

            $area = LocationService::resolveArea($address, $displayWarehouseId);
            if ($area) {
                $validated['area_id'] = $area->id;
                $validated['location_id'] = null;
                $validated['address'] = $area->code;
                return;
            }

            $validated['area_id'] = null;
            $validated['location_id'] = null;
            $validated['address'] = $address;
        }
    }

    /**
     * Bin location gudang besar (Alamat 1): wajib slot lengkap (area + rack + kolom + baris) atau kosong.
     */
    private function applyMainLocationPayload(array &$validated): void
    {
        $this->applySlotLocationPayload(
            $validated,
            'main_',
            'main_location_id',
            WarehouseService::defaultWarehouseId(),
            'lokasi gudang besar'
        );
    }

    /**
     * Alamat 2 gudang display dan gudang besar. Hanya informasi, aturannya sama: slot lengkap atau kosong.
     */
    private function applySecondaryLocationPayloads(array &$validated): void
    {
        $this->applySlotLocationPayload(
            $validated,
            'secondary_',
            'secondary_location_id',
            WarehouseService::displayWarehouseId(),
            'alamat 2 gudang display'
        );
        $this->applySlotLocationPayload(
            $validated,
            'main_secondary_',
            'main_secondary_location_id',
            WarehouseService::defaultWarehouseId(),
            'alamat 2 gudang besar'
        );
    }

    private function applySlotLocationPayload(array &$validated, string $prefix, string $column, int $warehouseId, string $label): void
    {
        $keys = array_map(fn ($suffix) => $prefix.$suffix, ['area_id', 'rack_code', 'column_no', 'row_no', 'address']);
        $present = array_filter($keys, fn ($key) => array_key_exists($key, $validated));
        if ($present === []) {
            return;
        }

        [$areaKey, $rackKey, $colKey, $rowKey, $addressKey] = $keys;
        $areaId = $validated[$areaKey] ?? null;
        $rack = trim((string) ($validated[$rackKey] ?? ''));
        $col = $validated[$colKey] ?? null;
        $row = $validated[$rowKey] ?? null;
        $address = trim((string) ($validated[$addressKey] ?? ''));
        foreach ($keys as $key) {
            unset($validated[$key]);
        }

        $warehouseLabel = $warehouseId === WarehouseService::defaultWarehouseId() ? 'gudang besar' : 'gudang display';
        $hasParts = ($areaId !== null && $areaId !== '') || $rack !== '' ||
            ($col !== null && $col !== '') ||
            ($row !== null && $row !== '');

        if ($hasParts) {
            if ($areaId === null || $areaId === '' || $rack === '' || $col === null || $col === '' || $row === null || $row === '') {
                throw ValidationException::withMessages([
                    $rackKey => "Lengkapi area, rack, kolom, dan baris untuk {$label}.",
                ]);
            }

            $area = Area::find((int) $areaId);
            if (!$area || !LocationService::areaBelongsToWarehouse($area, $warehouseId)) {
                throw ValidationException::withMessages([
                    $areaKey => "Area ini bukan area {$warehouseLabel}.",
                ]);
            }

            $location = LocationService::resolveLocationFromParts($area->id, $rack, (int) $col, (int) $row);
            $validated[$column] = $location?->id;
            return;
        }

        try {
            $validated[$column] = LocationService::resolveSlotLocation($address, $warehouseId, $label)?->id;
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                $addressKey => ucfirst($e->getMessage()),
            ]);
        }
    }

    private function slotPayload(string $prefix, ?Location $location): array
    {
        return [
            $prefix.'address' => $location?->code ?? '',
            $prefix.'area_id' => $location?->area_id,
            $prefix.'rack_code' => $location?->rack_code ?? '',
            $prefix.'column_no' => $location?->column_no ?? '',
            $prefix.'row_no' => $location?->row_no ?? '',
        ];
    }

    /**
     * Berat, dimensi & volume bersifat opsional: kosong disimpan sebagai NULL.
     * Jika P, L, T lengkap, volume dihitung otomatis dari P × L × T.
     */
    private function normalizeMeasurementPayload(array &$validated): void
    {
        foreach (['weight_per_pcs', 'weight_per_koli', ...Item::DIMENSION_FIELDS] as $field) {
            if (!array_key_exists($field, $validated)) {
                continue;
            }
            $value = $validated[$field];
            $validated[$field] = ($value === null || trim((string) $value) === '') ? null : trim((string) $value);
        }

        $dimensions = array_map(fn ($field) => $validated[$field] ?? null, Item::DIMENSION_FIELDS);
        $filled = count(array_filter($dimensions, fn ($value) => $value !== null));
        if ($filled > 0 && $filled < 3) {
            throw ValidationException::withMessages([
                'length_per_koli' => 'Isi panjang, lebar, dan tinggi koli lengkap, atau kosongkan ketiganya.',
            ]);
        }

        $volume = Item::volumeFromDimensions(...$dimensions);
        if ($volume !== null) {
            if ($volume > Item::MAX_VOLUME_CM3) {
                throw ValidationException::withMessages([
                    'length_per_koli' => 'Volume dari panjang × lebar × tinggi terlalu besar.',
                ]);
            }
            $validated['volume_per_koli'] = $volume;
        }

        // Volume diinput dalam cm³, disimpan sebagai m³ di cbm_per_koli.
        if (array_key_exists('volume_per_koli', $validated)) {
            $validated['cbm_per_koli'] = Item::cm3ToCbm($validated['volume_per_koli']);
            unset($validated['volume_per_koli']);
        }
    }


    /**
     * Rapikan baris isi/koli lain: buang baris kosong & isi standar, tolak isi duplikat, hitung CBM dari P × L × T.
     *
     * @return array<int, array<string, mixed>>
     */
    private function normalizeKoliSizeRows(array $rows, int $standardQty): array
    {
        $result = [];
        foreach (array_values($rows) as $idx => $row) {
            $qty = (int) ($row['qty_per_koli'] ?? 0);
            if ($qty < 1) {
                continue;
            }
            if ($qty === $standardQty) {
                throw ValidationException::withMessages([
                    "koli_sizes.$idx.qty_per_koli" => "Isi/koli $qty sama dengan isi standar. Berat & dimensinya diisi di kolom standar.",
                    'koli_sizes' => "Isi/koli $qty sama dengan isi standar. Berat & dimensinya diisi di kolom standar.",
                ]);
            }
            if (isset($result[$qty])) {
                throw ValidationException::withMessages([
                    'koli_sizes' => "Isi/koli $qty tercatat lebih dari sekali.",
                ]);
            }

            $clean = fn ($value) => ($value === null || trim((string) $value) === '') ? null : trim((string) $value);
            $dims = [$clean($row['length_per_koli'] ?? null), $clean($row['width_per_koli'] ?? null), $clean($row['height_per_koli'] ?? null)];
            $filled = count(array_filter($dims, fn ($v) => $v !== null));
            if ($filled > 0 && $filled < 3) {
                throw ValidationException::withMessages([
                    'koli_sizes' => "Isi panjang, lebar, dan tinggi untuk isi/koli $qty lengkap, atau kosongkan ketiganya.",
                ]);
            }
            $volume = Item::volumeFromDimensions(...$dims);
            if ($volume !== null && $volume > Item::MAX_VOLUME_CM3) {
                throw ValidationException::withMessages([
                    'koli_sizes' => "Volume isi/koli $qty dari panjang × lebar × tinggi terlalu besar.",
                ]);
            }

            $result[$qty] = [
                'qty_per_koli' => $qty,
                'weight_per_koli' => $clean($row['weight_per_koli'] ?? null),
                'length_per_koli' => $dims[0],
                'width_per_koli' => $dims[1],
                'height_per_koli' => $dims[2],
                'cbm_per_koli' => $volume !== null ? Item::cm3ToCbm($volume) : null,
            ];
        }

        return array_values($result);
    }

    /** @param  array<int, array<string, mixed>>|null  $rows  null = tidak diubah */
    private function syncKoliSizes(Item $item, ?array $rows): void
    {
        if ($rows === null) {
            return;
        }
        if ($item->isBundle()) {
            $item->koliSizes()->delete();

            return;
        }

        $keep = [];
        foreach ($rows as $row) {
            $size = ItemKoliSize::updateOrCreate(
                ['item_id' => $item->id, 'qty_per_koli' => $row['qty_per_koli']],
                $row
            );
            $keep[] = $size->id;
        }
        ItemKoliSize::where('item_id', $item->id)->whereNotIn('id', $keep ?: [0])->delete();
    }

    private function normalizeBundlePayload(array &$validated): void
    {
        $validated['area_id'] = null;
        $validated['location_id'] = null;
        $validated['main_location_id'] = null;
        $validated['secondary_location_id'] = null;
        $validated['main_secondary_location_id'] = null;
        foreach (['main_', 'secondary_', 'main_secondary_'] as $prefix) {
            foreach (['area_id', 'rack_code', 'column_no', 'row_no', 'address'] as $suffix) {
                unset($validated[$prefix.$suffix]);
            }
        }
        $validated['address'] = null;
        $validated['safety_stock'] = 0;
        $validated['koli_qty'] = null;
        $validated['weight_per_pcs'] = null;
        $validated['weight_per_koli'] = null;
        $validated['cbm_per_koli'] = null;
        foreach (Item::DIMENSION_FIELDS as $field) {
            $validated[$field] = null;
        }
        unset($validated['rack_code'], $validated['column_no'], $validated['row_no']);
    }

    private function assertSkuDoesNotCollideWithBarcodeAlias(string $sku, ?Item $item = null): void
    {
        $normalized = ItemBarcodeResolver::normalize($sku);
        if ($normalized === '') {
            return;
        }

        $exists = ItemBarcode::query()
            ->where('normalized_hash', ItemBarcodeResolver::hash($normalized))
            ->when($item, fn ($q) => $q->where('item_id', '!=', $item->id))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'sku' => 'SKU bentrok dengan barcode eksternal item lain.',
            ]);
        }
    }

    /**
     * @return array<int,array{barcode_value:string,normalized_barcode:string,normalized_hash:string,source_name:?string,note:?string,is_active:bool}>
     */
    private function normalizeBarcodeRows(array $rows, string $itemSku, ?Item $item = null): array
    {
        $normalizedSku = ItemBarcodeResolver::normalize($itemSku);
        $normalizedRows = [];
        $seen = [];

        foreach ($rows as $idx => $row) {
            $value = trim((string) ($row['barcode_value'] ?? ''));
            if ($value === '') {
                continue;
            }

            $normalized = ItemBarcodeResolver::normalize($value);
            if ($normalized === $normalizedSku) {
                throw ValidationException::withMessages([
                    "external_barcodes.{$idx}.barcode_value" => 'Barcode eksternal tidak boleh sama dengan SKU item.',
                ]);
            }

            $hash = ItemBarcodeResolver::hash($normalized);
            if (isset($seen[$hash])) {
                throw ValidationException::withMessages([
                    "external_barcodes.{$idx}.barcode_value" => 'Barcode eksternal tidak boleh duplikat pada item yang sama.',
                ]);
            }
            $seen[$hash] = true;

            $skuConflict = Item::query()
                ->whereRaw('LOWER(sku) = ?', [$normalized])
                ->when($item, fn ($q) => $q->where('id', '!=', $item->id))
                ->exists();
            if ($skuConflict) {
                throw ValidationException::withMessages([
                    "external_barcodes.{$idx}.barcode_value" => 'Barcode eksternal bentrok dengan SKU item lain.',
                ]);
            }

            $barcodeConflict = ItemBarcode::query()
                ->where('normalized_hash', $hash)
                ->when($item, fn ($q) => $q->where('item_id', '!=', $item->id))
                ->exists();
            if ($barcodeConflict) {
                throw ValidationException::withMessages([
                    "external_barcodes.{$idx}.barcode_value" => 'Barcode eksternal sudah digunakan item lain.',
                ]);
            }

            $normalizedRows[] = [
                'barcode_value' => $value,
                'normalized_barcode' => $normalized,
                'normalized_hash' => $hash,
                'source_name' => $this->nullableTrim($row['source_name'] ?? null),
                'note' => $this->nullableTrim($row['note'] ?? null),
                'is_active' => true,
            ];
        }

        return $normalizedRows;
    }

    private function syncExternalBarcodes(Item $item, array $rows): void
    {
        ItemBarcode::query()->where('item_id', $item->id)->delete();

        if ($item->isBundle()) {
            return;
        }

        foreach ($rows as $row) {
            $item->barcodes()->create($row);
        }
    }

    private function nullableTrim(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));
        return $trimmed === '' ? null : $trimmed;
    }

    private function barcodeMissContextLabel(string $context): string
    {
        return match ($context) {
            'qc_scan_sku' => 'QC Scan SKU',
            'stock_opname' => 'Stock Opname',
            default => $context,
        };
    }
}
