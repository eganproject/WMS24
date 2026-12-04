<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\DamagedGood;
use App\Models\DamagedGoodItem;
use App\Models\InboundKoliUnit;
use App\Models\InboundScanSession;
use App\Models\InboundScanSessionItem;
use App\Models\InboundTransaction;
use App\Support\InboundKoliUnitService;
use App\Support\InboundScanStatus;
use App\Support\KoliBreakdown;
use App\Support\StockService;
use App\Support\WarehouseService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InboundScanController extends Controller
{
    public function index()
    {
        return view('mobile.inbound-scan', [
            'routes' => [
                'dashboard' => route('mobile.dashboard'),
                'search' => route('mobile.inbound-scan.transactions'),
                'open' => route('mobile.inbound-scan.open'),
                'scanSku' => route('mobile.inbound-scan.scan-sku'),
                'complete' => route('mobile.inbound-scan.complete'),
                'reset' => route('mobile.inbound-scan.reset'),
                'logout' => route('logout'),
            ],
        ]);
    }

    public function transactions(Request $request)
    {
        $query = trim((string) $request->input('query', ''));

        $limit = $query !== '' ? 50 : 12;
        $statusFilter = $query === ''
            ? [InboundScanStatus::PENDING_SCAN, InboundScanStatus::SCANNING]
            : InboundScanStatus::all();

        $builder = InboundTransaction::query()
            ->with(['items.item', 'scanSession.items', 'warehouse'])
            ->whereIn('status', $statusFilter)
            ->orderByDesc('transacted_at')
            ->limit($limit);

        if ($query !== '') {
            $builder->where(function ($q) use ($query) {
                $like = "%{$query}%";
                $loose = '%'.preg_replace('/[^A-Za-z0-9]+/', '%', $query).'%';

                $q->where('code', 'like', $like)
                    ->orWhere('code', 'like', $loose)
                    ->orWhere('ref_no', 'like', $like)
                    ->orWhere('ref_no', 'like', $loose)
                    ->orWhere('surat_jalan_no', 'like', $like)
                    ->orWhere('surat_jalan_no', 'like', $loose);

                if (ctype_digit($query)) {
                    $q->orWhere('id', (int) $query);
                }
            });
        }

        $transactions = $builder->get();

        return response()->json([
            'transactions' => $transactions->map(fn (InboundTransaction $transaction) => $this->serializeTransactionSummary($transaction))->values(),
        ]);
    }

    public function open(Request $request)
    {
        $validated = $request->validate([
            'transaction_id' => ['required', 'integer', 'exists:inbound_transactions,id'],
        ]);

        DB::beginTransaction();
        try {
            $transaction = InboundTransaction::with(['items.item', 'scanSession.items'])
                ->where('id', (int) $validated['transaction_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if (($transaction->status ?? '') === InboundScanStatus::COMPLETED) {
                DB::commit();
            } else {
                if ($transaction->items->isEmpty()) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Item inbound belum tersedia.',
                    ], 422);
                }

                $session = $transaction->scanSession;
                if (!$session) {
                    $usesQr = $this->usesQrScan($transaction);
                    if ($usesQr && !$transaction->qr_printed_at) {
                        DB::rollBack();
                        return response()->json([
                            'message' => 'QR koli penerimaan ini belum dicetak (atau perlu dicetak ulang karena rincian koli berubah). Cetak QR koli dulu, tempel di setiap dus, lalu mulai scan.',
                        ], 422);
                    }

                    $session = InboundScanSession::create([
                        'inbound_transaction_id' => $transaction->id,
                        'started_by' => auth()->id(),
                        'started_at' => now(),
                        'scan_mode' => $usesQr ? InboundScanSession::MODE_QR : InboundScanSession::MODE_LEGACY,
                    ]);
                    $this->syncSessionItems($session, $transaction);
                    if ($usesQr) {
                        // Pastikan setiap koli punya baris QR sebelum discan.
                        $transaction->setRelation('scanSession', $session);
                        app(InboundKoliUnitService::class)->syncForTransaction($transaction);
                    }
                } elseif ($session->items->isEmpty()) {
                    $this->syncSessionItems($session, $transaction);
                }

                $transaction->status = InboundScanStatus::SCANNING;
                $transaction->save();

                DB::commit();
            }
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal membuka inbound scan.',
                'error' => $e->getMessage(),
            ], 500);
        }

        $transaction = InboundTransaction::with([
            'items.item',
            'warehouse',
            'scanSession.items',
            'scanSession.starter:id,name',
            'scanSession.lastScanner:id,name',
            'scanSession.completer:id,name',
            'scanSession.resetter:id,name',
        ])->findOrFail((int) $validated['transaction_id']);

        return response()->json([
            'message' => ($transaction->status ?? '') === InboundScanStatus::COMPLETED
                ? 'Inbound sudah selesai discan.'
                : 'Inbound siap discan.',
            'transaction' => $this->serializeTransactionDetail($transaction),
        ]);
    }

    public function scanSku(Request $request)
    {
        $validated = $request->validate([
            'session_id' => ['required', 'integer', 'exists:inbound_scan_sessions,id'],
            'code' => ['required', 'string'],
        ]);

        $code = trim((string) $validated['code']);
        if ($code === '') {
            return response()->json([
                'message' => 'SKU tidak boleh kosong.',
            ], 422);
        }

        DB::beginTransaction();
        try {
            $session = InboundScanSession::where('id', (int) $validated['session_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $transaction = InboundTransaction::where('id', $session->inbound_transaction_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (($transaction->status ?? '') === InboundScanStatus::COMPLETED) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Inbound sudah selesai discan.',
                ], 422);
            }

            $parsedCode = $this->parseInboundKoliQrCode($code, $transaction);
            if (!$parsedCode['valid']) {
                DB::rollBack();
                return response()->json([
                    'message' => $parsedCode['message'],
                ], 422);
            }
            $skuCode = $parsedCode['sku'];

            $items = InboundScanSessionItem::where('inbound_scan_session_id', $session->id)
                ->lockForUpdate()
                ->get();

            $target = $items->first(function (InboundScanSessionItem $row) use ($skuCode) {
                return strtolower((string) $row->sku) === strtolower($skuCode);
            });

            if (!$target) {
                DB::rollBack();
                return response()->json([
                    'message' => 'SKU tidak ada pada inbound ini.',
                ], 422);
            }

            $scannedUnit = null;
            if ($session->isQrMode() && ($target->input_unit ?: 'koli') === 'koli') {
                // Mode QR: setiap koli wajib discan dari label QR-nya, dan tiap QR hanya sekali.
                if ($parsedCode['koli_no'] === null) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Scan QR koli pada label dus, bukan barcode SKU.',
                    ], 422);
                }

                $scannedUnit = InboundKoliUnit::query()
                    ->where('inbound_transaction_id', $transaction->id)
                    ->where('item_id', $target->item_id)
                    ->where('koli_no', $parsedCode['koli_no'])
                    ->lockForUpdate()
                    ->first();
                if (!$scannedUnit) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'QR koli tidak dikenal untuk penerimaan ini. Pastikan label yang dipakai hasil cetak terbaru.',
                    ], 422);
                }
                if ($scannedUnit->scanned_at) {
                    DB::rollBack();
                    return response()->json([
                        'message' => "QR koli {$scannedUnit->koli_no} SKU {$target->sku} sudah discan sebelumnya.",
                    ], 422);
                }
            }

            $scanQty = $scannedUnit ? (int) $scannedUnit->qty : (int) $target->qty_per_koli;
            $nextScannedKoli = (int) $target->scanned_koli + 1;
            $willOverScan = $nextScannedKoli > (int) $target->expected_koli;
            if ($willOverScan) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Scan inbound tidak boleh melebihi jumlah penerimaan barang.',
                    'details' => [[
                        'sku' => $target->sku,
                        'expected_koli' => (int) $target->expected_koli,
                        'scanned_koli' => (int) $target->scanned_koli,
                        'expected_qty' => (int) $target->expected_qty,
                        'scanned_qty' => (int) $target->scanned_qty,
                        'next_scanned_koli' => $nextScannedKoli,
                        'next_scanned_qty' => (int) $target->scanned_qty + $scanQty,
                    ]],
                ], 422);
            }

            $target->scanned_koli = $nextScannedKoli;
            $target->scanned_qty = (int) $target->scanned_qty + $scanQty;
            $target->save();

            if ($scannedUnit) {
                $scannedUnit->scanned_at = now();
                $scannedUnit->scanned_by = auth()->id();
                $scannedUnit->save();
            }

            $session->last_scanned_by = auth()->id();
            $session->last_scanned_at = now();
            $session->save();

            if (($transaction->status ?? '') !== InboundScanStatus::SCANNING) {
                $transaction->status = InboundScanStatus::SCANNING;
                $transaction->save();
            }

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal memproses scan inbound.',
                'error' => $e->getMessage(),
            ], 500);
        }

        $transaction = InboundTransaction::with([
            'items.item',
            'scanSession.items',
            'scanSession.starter:id,name',
            'scanSession.lastScanner:id,name',
            'scanSession.completer:id,name',
            'scanSession.resetter:id,name',
        ])->findOrFail($session->inbound_transaction_id);

        return response()->json([
            'message' => 'SKU inbound berhasil discan.',
            'transaction' => $this->serializeTransactionDetail($transaction),
        ]);
    }

    public function complete(Request $request)
    {
        $validated = $request->validate([
            'session_id' => ['required', 'integer', 'exists:inbound_scan_sessions,id'],
            'confirm_variance' => ['sometimes', 'boolean'],
        ]);

        DB::beginTransaction();
        try {
            $session = InboundScanSession::where('id', (int) $validated['session_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $transaction = InboundTransaction::where('id', $session->inbound_transaction_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (($transaction->status ?? '') === InboundScanStatus::COMPLETED) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Inbound sudah selesai sebelumnya.',
                ], 422);
            }

            $items = InboundScanSessionItem::where('inbound_scan_session_id', $session->id)
                ->lockForUpdate()
                ->get();

            $totalScannedKoli = (int) $items->sum('scanned_koli');
            if ($totalScannedKoli <= 0) {
                DB::rollBack();
                return response()->json([
                    'message' => $transaction->type === 'return'
                        ? 'Belum ada unit yang discan. Scan minimal 1 unit sebelum complete.'
                        : 'Belum ada scan koli. Scan minimal 1 koli sebelum complete.',
                ], 422);
            }

            $variance = [];
            foreach ($items as $item) {
                $scannedKoli = (int) $item->scanned_koli;
                $expectedKoli = (int) $item->expected_koli;
                $scannedQty = (int) $item->scanned_qty;
                $expectedQty = (int) $item->expected_qty;
                if ($scannedKoli !== $expectedKoli || $scannedQty !== $expectedQty) {
                    $type = match (true) {
                        $scannedKoli === 0 => 'not_received',
                        $scannedKoli > $expectedKoli => 'over',
                        default => 'under',
                    };
                    $variance[] = [
                        'missing_label' => $session->isQrMode() ? $this->unscannedKoliLabel($transaction, $item) : '',
                        'sku' => $item->sku,
                        'input_unit' => $item->input_unit ?: 'koli',
                        'type' => $type,
                        'expected_koli' => $expectedKoli,
                        'scanned_koli' => $scannedKoli,
                        'expected_qty' => $expectedQty,
                        'scanned_qty' => $scannedQty,
                        'diff_koli' => $scannedKoli - $expectedKoli,
                        'diff_qty' => $scannedQty - $expectedQty,
                    ];
                }
            }

            if (!empty($variance) && empty($validated['confirm_variance'])) {
                $counts = collect($variance)->countBy('type');
                $parts = array_filter([
                    ($counts['not_received'] ?? 0) > 0 ? ($counts['not_received']).' SKU tidak diterima sama sekali' : null,
                    ($counts['under'] ?? 0) > 0 ? ($counts['under']).' SKU kurang dari surat jalan' : null,
                    ($counts['over'] ?? 0) > 0 ? ($counts['over']).' SKU melebihi surat jalan' : null,
                ]);
                $message = implode(', ', $parts).'. Jika dilanjutkan, stok masuk sesuai hasil scan fisik.';

                $order = ['not_received' => 0, 'under' => 1, 'over' => 2];
                usort($variance, fn ($a, $b) => ($order[$a['type']] ?? 9) <=> ($order[$b['type']] ?? 9));

                DB::rollBack();
                return response()->json([
                    'message' => $message,
                    'action' => 'confirm_variance',
                    'details' => array_values($variance),
                ], 409);
            }

            $completedAt = now();
            foreach ($items as $item) {
                if (!(int) $item->item_id) {
                    throw ValidationException::withMessages([
                        'transaction' => "Item untuk SKU {$item->sku} sudah tidak valid.",
                    ]);
                }

                $qty = (int) $item->scanned_qty;
                if ($qty > 0) {
                    StockService::mutate([
                        'item_id' => $item->item_id,
                        'warehouse_id' => $transaction->warehouse_id,
                        'direction' => 'in',
                        'qty' => $qty,
                        'source_type' => 'inbound',
                        'source_subtype' => $transaction->type,
                        'source_id' => $transaction->id,
                        'source_code' => $transaction->code,
                        'note' => $item->note,
                        'occurred_at' => $completedAt,
                        'created_by' => auth()->id(),
                    ]);
                }
            }

            $this->recordDamagedGoodsForReturn($transaction, $items, $completedAt);

            $transaction->status = InboundScanStatus::COMPLETED;
            $transaction->approved_at = $completedAt;
            $transaction->approved_by = auth()->id();
            $transaction->save();

            app(InboundKoliUnitService::class)->syncForTransaction($transaction->fresh(['items.item']));

            $session->completed_by = auth()->id();
            $session->completed_at = $completedAt;
            $session->last_scanned_by = auth()->id();
            $session->last_scanned_at = $completedAt;
            $session->save();

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal menyelesaikan scan inbound.',
                'error' => $e->getMessage(),
            ], 500);
        }

        $transaction = InboundTransaction::with([
            'items.item',
            'scanSession.items',
            'scanSession.starter:id,name',
            'scanSession.lastScanner:id,name',
            'scanSession.completer:id,name',
            'scanSession.resetter:id,name',
        ])->findOrFail($session->inbound_transaction_id);

        return response()->json([
            'message' => 'Scan inbound selesai dan stok sudah masuk.',
            'transaction' => $this->serializeTransactionDetail($transaction),
        ]);
    }

    public function reset(Request $request)
    {
        $validated = $request->validate([
            'session_id' => ['required', 'integer', 'exists:inbound_scan_sessions,id'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        DB::beginTransaction();
        try {
            $session = InboundScanSession::where('id', (int) $validated['session_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $transaction = InboundTransaction::where('id', $session->inbound_transaction_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (($transaction->status ?? '') === InboundScanStatus::COMPLETED) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Inbound yang sudah selesai tidak bisa direset.',
                ], 422);
            }

            InboundScanSessionItem::where('inbound_scan_session_id', $session->id)->update([
                'scanned_qty' => 0,
                'scanned_koli' => 0,
            ]);
            InboundKoliUnit::where('inbound_transaction_id', $transaction->id)->update([
                'scanned_at' => null,
                'scanned_by' => null,
            ]);

            $session->reset_count = (int) ($session->reset_count ?? 0) + 1;
            $session->reset_by = auth()->id();
            $session->reset_at = now();
            $session->reset_reason = trim((string) $validated['reason']);
            $session->save();

            if (($transaction->status ?? '') !== InboundScanStatus::SCANNING) {
                $transaction->status = InboundScanStatus::SCANNING;
                $transaction->save();
            }

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal mereset scan inbound.',
                'error' => $e->getMessage(),
            ], 500);
        }

        $transaction = InboundTransaction::with([
            'items.item',
            'scanSession.items',
            'scanSession.starter:id,name',
            'scanSession.lastScanner:id,name',
            'scanSession.completer:id,name',
            'scanSession.resetter:id,name',
        ])->findOrFail($session->inbound_transaction_id);

        return response()->json([
            'message' => 'Scan inbound berhasil direset.',
            'transaction' => $this->serializeTransactionDetail($transaction),
        ]);
    }

    /**
     * Retur yang masuk ke Gudang Rusak juga harus tercatat sebagai barang rusak,
     * supaya muncul di saldo barang rusak dan bisa dialokasikan.
     */
    private function recordDamagedGoodsForReturn(InboundTransaction $transaction, Collection $items, Carbon $completedAt): void
    {
        if ($transaction->type !== 'return') {
            return;
        }

        $damagedWarehouseId = WarehouseService::damagedWarehouseId();
        if ($damagedWarehouseId <= 0 || (int) $transaction->warehouse_id !== $damagedWarehouseId) {
            return;
        }

        $rows = $items->filter(fn (InboundScanSessionItem $item) => (int) $item->scanned_qty > 0 && (int) $item->item_id > 0);
        if ($rows->isEmpty()) {
            return;
        }

        $damagedGood = DamagedGood::create([
            'code' => 'DMG-'.$completedAt->format('YmdHis').'-'.Str::upper(Str::random(4)),
            'source_type' => DamagedGood::SOURCE_INBOUND_RETURN,
            'source_warehouse_id' => null,
            'source_ref' => mb_substr(trim($transaction->code.($transaction->ref_no ? ' / '.$transaction->ref_no : '')), 0, 100),
            'note' => $transaction->note,
            'transacted_at' => $completedAt,
            'created_by' => auth()->id(),
            'status' => 'approved',
            'approved_at' => $completedAt,
            'approved_by' => auth()->id(),
        ]);

        foreach ($rows as $item) {
            DamagedGoodItem::create([
                'damaged_good_id' => $damagedGood->id,
                'item_id' => (int) $item->item_id,
                'qty' => (int) $item->scanned_qty,
                'reason_code' => DamagedGoodItem::REASON_OTHER,
                'note' => $item->note,
            ]);
        }
    }

    private function syncSessionItems(InboundScanSession $session, InboundTransaction $transaction): void
    {
        foreach ($transaction->items as $row) {
            $item = $row->item;
            if (!$item) {
                throw ValidationException::withMessages([
                    'transaction' => 'Ada item inbound yang tidak valid.',
                ]);
            }

            $qty = (int) $row->qty;
            $koli = (int) ($row->koli ?? 0);
            $inputUnit = $transaction->type === 'return' && ($row->input_unit ?: 'koli') === 'pcs' ? 'pcs' : 'koli';
            if ($inputUnit === 'pcs') {
                $koli = $qty;
                $qtyPerKoli = 1;
                $consistent = $qty > 0;
            } else {
                // Multi isi/koli: qty_per_koli di sesi hanya acuan (isi pertama); qty scan diambil dari QR tiap koli.
                $breakdown = $row->koliBreakdown();
                $qtyPerKoli = (int) ($breakdown[0]['qty_per_koli'] ?? 0);
                $consistent = $breakdown !== null
                    && KoliBreakdown::totalQty($breakdown) === $qty
                    && KoliBreakdown::totalKoli($breakdown) === $koli;
                if (KoliBreakdown::isMixed($breakdown) && !$session->isQrMode()) {
                    throw ValidationException::withMessages([
                        'transaction' => "SKU {$item->sku} punya isi/koli campur dan wajib discan lewat QR koli.",
                    ]);
                }
            }
            if (!$consistent || $koli <= 0 || $qtyPerKoli <= 0) {
                throw ValidationException::withMessages([
                    'transaction' => $inputUnit === 'pcs'
                        ? "Data inbound untuk SKU {$item->sku} tidak konsisten. Periksa qty dan satuan input."
                        : "Data inbound untuk SKU {$item->sku} tidak konsisten. Periksa qty dan koli.",
                ]);
            }

            InboundScanSessionItem::create([
                'inbound_scan_session_id' => $session->id,
                'item_id' => $row->item_id,
                'sku' => $item->sku,
                'item_name' => $item->name,
                'input_unit' => $inputUnit,
                'qty_per_koli' => $qtyPerKoli,
                'expected_qty' => $qty,
                'expected_koli' => $koli,
                'scanned_qty' => 0,
                'scanned_koli' => 0,
                'note' => $row->note,
            ]);
        }
    }

    /**
     * @return array{valid:bool,sku:string,message?:string}
     */
    private function parseInboundKoliQrCode(string $code, InboundTransaction $transaction): array
    {
        $code = trim($code);
        if (!str_starts_with($code, 'INB~')) {
            return [
                'valid' => true,
                'sku' => $code,
                'koli_no' => null,
            ];
        }

        $parts = explode('~', $code);
        if (count($parts) !== 4 || $parts[0] !== 'INB') {
            return [
                'valid' => false,
                'sku' => '',
                'message' => 'Format QR inbound tidak valid.',
            ];
        }

        $inboundCode = trim($parts[1]);
        $sku = trim($parts[2]);
        $koliNo = trim($parts[3]);

        if ($inboundCode === '' || $sku === '' || $koliNo === '' || !ctype_digit($koliNo)) {
            return [
                'valid' => false,
                'sku' => '',
                'message' => 'Format QR inbound tidak valid.',
            ];
        }

        if (strcasecmp($inboundCode, (string) $transaction->code) !== 0) {
            return [
                'valid' => false,
                'sku' => '',
                'message' => 'QR inbound tidak sesuai dengan inbound yang sedang dibuka.',
            ];
        }

        return [
            'valid' => true,
            'sku' => $sku,
            'koli_no' => (int) $koliNo,
        ];
    }

    /**
     * Penerimaan barang (receipt) yang punya koli memakai scan QR wajib. Retur/inbound manual tetap scan SKU.
     */
    private function usesQrScan(InboundTransaction $transaction): bool
    {
        if ($transaction->type !== 'receipt') {
            return false;
        }

        return $transaction->items->contains(fn ($row) => ($row->input_unit ?: 'koli') === 'koli');
    }

    /** Rincian koli yang belum discan, contoh "2 koli × 20". */
    private function unscannedKoliLabel(InboundTransaction $transaction, InboundScanSessionItem $item): string
    {
        $groups = InboundKoliUnit::query()
            ->where('inbound_transaction_id', $transaction->id)
            ->where('item_id', $item->item_id)
            ->whereNull('scanned_at')
            ->get(['qty'])
            ->countBy('qty')
            ->map(fn ($koli, $qty) => ['qty_per_koli' => (int) $qty, 'koli' => (int) $koli])
            ->values()
            ->all();

        return $groups === [] ? '' : KoliBreakdown::label($groups);
    }

    private function serializeTransactionSummary(InboundTransaction $transaction): array
    {
        $expectedQty = (int) $transaction->items->sum('qty');
        $expectedKoli = (int) $transaction->items->sum(fn ($row) => (int) ($row->koli ?? 0));
        $scanItems = $transaction->scanSession?->items ?? collect();
        $scannedQty = (int) $scanItems->sum('scanned_qty');
        $scannedKoli = (int) $scanItems->sum('scanned_koli');

        if (($transaction->status ?? '') === InboundScanStatus::COMPLETED && $scanItems->isEmpty()) {
            $scannedQty = $expectedQty;
            $scannedKoli = $expectedKoli;
        }

        return [
            'id' => $transaction->id,
            'code' => $transaction->code,
            'type' => $transaction->type,
            'ref_no' => $transaction->ref_no,
            'surat_jalan_no' => $transaction->surat_jalan_no,
            'surat_jalan_at' => $transaction->surat_jalan_at?->format('Y-m-d'),
            'transacted_at' => $transaction->transacted_at?->format('Y-m-d H:i'),
            'warehouse_id' => (int) ($transaction->warehouse_id ?? 0),
            'warehouse' => $transaction->warehouse?->name,
            'status' => $transaction->status ?? InboundScanStatus::PENDING_SCAN,
            'summary' => [
                'expected_qty' => $expectedQty,
                'expected_koli' => $expectedKoli,
                'scanned_qty' => $scannedQty,
                'scanned_koli' => $scannedKoli,
                'remaining_koli' => max(0, $expectedKoli - $scannedKoli),
            ],
        ];
    }

    private function serializeTransactionDetail(InboundTransaction $transaction): array
    {
        $session = $transaction->scanSession;
        $sessionItems = $session?->items ?? collect();
        $hasSessionItems = $sessionItems->isNotEmpty();

        $items = $hasSessionItems
            ? $sessionItems
            : ($transaction->relationLoaded('items') ? $transaction->items : $transaction->items()->with('item')->get());

        $transactionItems = $transaction->relationLoaded('items') ? $transaction->items : $transaction->items()->get();
        $breakdownLabels = $transactionItems
            ->filter(fn ($row) => KoliBreakdown::isMixed($row->koliBreakdown()))
            ->mapWithKeys(fn ($row) => [(int) $row->item_id => KoliBreakdown::label($row->koliBreakdown())])
            ->all();

        if ($hasSessionItems) {
            $expectedQty = (int) $items->sum('expected_qty');
            $expectedKoli = (int) $items->sum('expected_koli');
            $scannedQty = (int) $items->sum('scanned_qty');
            $scannedKoli = (int) $items->sum('scanned_koli');
        } else {
            $expectedQty = (int) $items->sum('qty');
            $expectedKoli = (int) $items->sum(fn ($row) => (int) ($row->koli ?? 0));
            $isCompleted = ($transaction->status ?? '') === InboundScanStatus::COMPLETED;
            $scannedQty = $isCompleted ? $expectedQty : 0;
            $scannedKoli = $isCompleted ? $expectedKoli : 0;
        }

        return [
            'id' => $transaction->id,
            'code' => $transaction->code,
            'type' => $transaction->type,
            'ref_no' => $transaction->ref_no,
            'surat_jalan_no' => $transaction->surat_jalan_no,
            'surat_jalan_at' => $transaction->surat_jalan_at?->format('Y-m-d'),
            'transacted_at' => $transaction->transacted_at?->format('Y-m-d H:i'),
            'warehouse_id' => (int) ($transaction->warehouse_id ?? 0),
            'warehouse' => $transaction->warehouse?->name,
            'status' => $transaction->status ?? InboundScanStatus::PENDING_SCAN,
            'session' => [
                'id' => $session?->id,
                'started_at' => $session?->started_at?->format('Y-m-d H:i'),
                'completed_at' => $session?->completed_at?->format('Y-m-d H:i'),
                'audit' => [
                    'started_by' => $session?->starter?->name ?? '-',
                    'last_scanned_by' => $session?->lastScanner?->name ?? '-',
                    'last_scanned_at' => $session?->last_scanned_at?->format('Y-m-d H:i'),
                    'completed_by' => $session?->completer?->name ?? '-',
                    'reset_count' => (int) ($session?->reset_count ?? 0),
                    'reset_by' => $session?->resetter?->name ?? '-',
                    'reset_at' => $session?->reset_at?->format('Y-m-d H:i'),
                    'reset_reason' => $session?->reset_reason,
                ],
            ],
            'summary' => [
                'expected_qty' => $expectedQty,
                'expected_koli' => $expectedKoli,
                'scanned_qty' => $scannedQty,
                'scanned_koli' => $scannedKoli,
                'remaining_koli' => max(0, $expectedKoli - $scannedKoli),
            ],
            'scan_mode' => $session?->scan_mode,
            'qr_required' => $session ? $session->isQrMode() : $this->usesQrScan($transaction),
            'items' => $hasSessionItems
                ? $items->map(function (InboundScanSessionItem $item) use ($breakdownLabels) {
                    return [
                        'sku' => $item->sku,
                        'item_name' => $item->item_name,
                        'input_unit' => $item->input_unit ?: 'koli',
                        'koli_breakdown_label' => $breakdownLabels[(int) $item->item_id] ?? '',
                        'qty_per_koli' => (int) $item->qty_per_koli,
                        'expected_qty' => (int) $item->expected_qty,
                        'expected_koli' => (int) $item->expected_koli,
                        'scanned_qty' => (int) $item->scanned_qty,
                        'scanned_koli' => (int) $item->scanned_koli,
                    ];
                })->values()
                : $items->map(function ($row) use ($transaction) {
                    $item = $row->item ?? null;
                    $qty = (int) ($row->qty ?? 0);
                    $koli = (int) ($row->koli ?? 0);
                    $inputUnit = $transaction->type === 'return' && ($row->input_unit ?: 'koli') === 'pcs' ? 'pcs' : 'koli';
                    $qtyPerKoli = 0;
                    if ($inputUnit === 'pcs') {
                        $koli = $qty;
                        $qtyPerKoli = 1;
                    } elseif ($qty > 0 && $koli > 0 && $qty % $koli === 0) {
                        $qtyPerKoli = (int) ($qty / $koli);
                    } elseif ($item) {
                        $qtyPerKoli = (int) ($item->koli_qty ?? 0);
                    }

                    $isCompleted = ($transaction->status ?? '') === InboundScanStatus::COMPLETED;
                    $scannedQty = $isCompleted ? $qty : 0;
                    $scannedKoli = $isCompleted ? $koli : 0;

                    return [
                        'sku' => $item?->sku ?? null,
                        'item_name' => $item?->name ?? null,
                        'input_unit' => $inputUnit,
                        'koli_breakdown_label' => $inputUnit === 'koli' && KoliBreakdown::isMixed($row->koliBreakdown())
                            ? KoliBreakdown::label($row->koliBreakdown())
                            : '',
                        'qty_per_koli' => $qtyPerKoli,
                        'expected_qty' => $qty,
                        'expected_koli' => $koli,
                        'scanned_qty' => $scannedQty,
                        'scanned_koli' => $scannedKoli,
                    ];
                })->values(),
        ];
    }
}
