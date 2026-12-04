<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\InboundKoliUnit;
use App\Models\OutboundKoliScan;
use App\Models\OutboundQcSession;
use App\Models\OutboundQcSessionItem;
use App\Models\OutboundTransaction;
use App\Support\GbKoliStock;
use App\Support\InboundScanStatus;
use App\Support\OutboundKoliService;
use App\Support\OutboundManualQcStatus;
use App\Support\OutboundManualStockPlanner;
use App\Support\Permission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OutboundManualQcController extends Controller
{
    public function index()
    {
        return view('admin.outbound.manual-qc.index', [
            'routes' => [
                'transactions' => route('admin.outbound.manual-qc.transactions'),
                'open' => route('admin.outbound.manual-qc.open'),
                'scanSku' => route('admin.outbound.manual-qc.scan-sku'),
                'complete' => route('admin.outbound.manual-qc.complete'),
                'reset' => route('admin.outbound.manual-qc.reset'),
            ],
        ]);
    }

    public function transactions(Request $request)
    {
        $query = trim((string) $request->input('query', ''));
        $limit = $query !== '' ? 50 : 15;
        $statuses = $query === ''
            ? [OutboundManualQcStatus::PENDING_QC, OutboundManualQcStatus::QC_SCANNING]
            : [OutboundManualQcStatus::PENDING_QC, OutboundManualQcStatus::QC_SCANNING, OutboundManualQcStatus::APPROVED];

        $builder = OutboundTransaction::query()
            ->with(['items.item', 'warehouse', 'qcSession.items'])
            ->where('type', 'manual')
            ->whereIn('status', $statuses)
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
        $replenishment = OutboundManualStockPlanner::statusFor($transactions);

        return response()->json([
            'transactions' => $transactions
                ->map(fn (OutboundTransaction $transaction) => $this->serializeTransactionSummary(
                    $transaction,
                    $replenishment[(int) $transaction->id] ?? null,
                ))
                ->values(),
        ]);
    }

    public function open(Request $request)
    {
        $validated = $request->validate([
            'transaction_id' => ['required', 'integer', 'exists:outbound_transactions,id'],
        ]);

        DB::beginTransaction();
        try {
            $transaction = OutboundTransaction::with(['items.item', 'qcSession.items'])
                ->where('id', (int) $validated['transaction_id'])
                ->where('type', 'manual')
                ->lockForUpdate()
                ->firstOrFail();

            if (($transaction->status ?? '') === OutboundManualQcStatus::APPROVED) {
                DB::commit();
            } else {
                if (!in_array($transaction->status ?? '', [OutboundManualQcStatus::PENDING_QC, OutboundManualQcStatus::QC_SCANNING], true)) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Outbound manual belum masuk tahap QC.',
                    ], 422);
                }

                if ($transaction->items->isEmpty()) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Item outbound belum tersedia.',
                    ], 422);
                }

                $session = $transaction->qcSession;
                if (!$session) {
                    $session = OutboundQcSession::create([
                        'outbound_transaction_id' => $transaction->id,
                        'started_by' => auth()->id(),
                        'started_at' => now(),
                    ]);
                    $this->syncSessionItems($session, $transaction);
                } elseif ($session->items->isEmpty()) {
                    $this->syncSessionItems($session, $transaction);
                }

                if (($transaction->status ?? '') !== OutboundManualQcStatus::QC_SCANNING) {
                    $transaction->status = OutboundManualQcStatus::QC_SCANNING;
                    $transaction->save();
                }

                DB::commit();
            }
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal membuka QC outbound manual.',
                'error' => $e->getMessage(),
            ], 500);
        }

        $transaction = $this->loadTransaction((int) $validated['transaction_id']);

        return response()->json([
            'message' => ($transaction->status ?? '') === OutboundManualQcStatus::APPROVED
                ? 'Outbound manual sudah selesai QC.'
                : 'Outbound manual siap discan.',
            'transaction' => $this->serializeTransactionDetail($transaction),
        ]);
    }

    public function scanSku(Request $request)
    {
        $validated = $request->validate([
            'session_id' => ['required', 'integer', 'exists:outbound_qc_sessions,id'],
            'code' => ['required', 'string'],
            'qty' => ['nullable', 'integer', 'min:1'],
            'open_box' => ['nullable', 'boolean'],
            'confirm_without_qr' => ['nullable', 'boolean'],
        ]);

        $code = trim((string) $validated['code']);
        $qty = (int) ($validated['qty'] ?? 1);
        if ($code === '') {
            return response()->json(['message' => 'SKU tidak boleh kosong.'], 422);
        }

        DB::beginTransaction();
        try {
            $session = OutboundQcSession::where('id', (int) $validated['session_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $transaction = OutboundTransaction::where('id', $session->outbound_transaction_id)
                ->where('type', 'manual')
                ->lockForUpdate()
                ->firstOrFail();

            if (($transaction->status ?? '') === OutboundManualQcStatus::APPROVED) {
                DB::rollBack();
                return response()->json(['message' => 'QC outbound manual sudah selesai.'], 422);
            }

            if (!in_array($transaction->status ?? '', [OutboundManualQcStatus::PENDING_QC, OutboundManualQcStatus::QC_SCANNING], true)) {
                DB::rollBack();
                return response()->json(['message' => 'QC outbound manual sudah selesai dan menunggu approval.'], 422);
            }

            $items = OutboundQcSessionItem::where('outbound_qc_session_id', $session->id)
                ->lockForUpdate()
                ->get();

            $isMainWarehouse = OutboundKoliService::isMainWarehouseOrder($transaction);
            if (str_starts_with(strtoupper($code), 'INB~')) {
                if (!$isMainWarehouse) {
                    DB::rollBack();
                    return response()->json(['message' => 'QR koli hanya dipakai untuk order manual Gudang Besar. Untuk order Gudang Display scan barcode SKU.'], 422);
                }

                $result = $this->scanKoliUnit($transaction, $session, $items, $code, $request->boolean('open_box'));
                if ($result instanceof \Illuminate\Http\JsonResponse) {
                    DB::rollBack();
                    return $result;
                }

                DB::commit();

                return response()->json([
                    'message' => $result,
                    'transaction' => $this->serializeTransactionDetail($this->loadTransaction($session->outbound_transaction_id)),
                ]);
            }

            $target = $items->first(function (OutboundQcSessionItem $row) use ($code) {
                return strtolower((string) $row->sku) === strtolower($code);
            });

            if (!$target) {
                DB::rollBack();
                return response()->json(['message' => 'SKU tidak ada pada outbound manual ini.'], 422);
            }

            $expected = (int) $target->expected_qty;
            $scanned = (int) $target->scanned_qty;
            if ($scanned + $qty > $expected) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Qty scan melebihi kebutuhan.',
                    'details' => [[
                        'sku' => $target->sku,
                        'required' => $expected,
                        'scanned' => $scanned,
                        'attempt' => $qty,
                    ]],
                ], 422);
            }

            if ($isMainWarehouse && !$request->boolean('confirm_without_qr')) {
                // Dus utuh wajib lewat QR koli; scan SKU dipakai untuk stok tanpa rincian (stok lama / dus dibuka).
                $gb = GbKoliStock::forItem((int) $target->item_id);
                $pendingSku = $this->pendingSkuQty($transaction, $target);
                $available = max(0, (int) $gb['untracked_qty'] - $pendingSku);
                if ($qty > $available) {
                    DB::rollBack();
                    return response()->json([
                        'message' => sprintf(
                            'Stok tanpa rincian koli SKU %s tinggal %d pcs (koli ber-QR: %s). Dus utuh wajib discan QR koli. Lanjutkan scan SKU hanya bila QR dus hilang/rusak.',
                            $target->sku,
                            $available,
                            $gb['koli_breakdown'] ? \App\Support\KoliBreakdown::label($gb['koli_breakdown']) : '-'
                        ),
                        'action' => 'confirm_without_qr',
                    ], 409);
                }
            }

            $target->scanned_qty = $scanned + $qty;
            $target->save();

            $session->last_scanned_by = auth()->id();
            $session->last_scanned_at = now();
            $session->save();

            if (($transaction->status ?? '') !== OutboundManualQcStatus::QC_SCANNING) {
                $transaction->status = OutboundManualQcStatus::QC_SCANNING;
                $transaction->save();
            }

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal memproses scan SKU outbound manual.',
                'error' => $e->getMessage(),
            ], 500);
        }

        $transaction = $this->loadTransaction($session->outbound_transaction_id);

        return response()->json([
            'message' => 'SKU berhasil discan.',
            'transaction' => $this->serializeTransactionDetail($transaction),
        ]);
    }

    public function complete(Request $request)
    {
        $validated = $request->validate([
            'session_id' => ['required', 'integer', 'exists:outbound_qc_sessions,id'],
        ]);

        DB::beginTransaction();
        try {
            $session = OutboundQcSession::where('id', (int) $validated['session_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $transaction = OutboundTransaction::with('items')
                ->where('id', $session->outbound_transaction_id)
                ->where('type', 'manual')
                ->lockForUpdate()
                ->firstOrFail();

            if (($transaction->status ?? '') === OutboundManualQcStatus::APPROVED) {
                DB::rollBack();
                return response()->json(['message' => 'QC outbound manual sudah selesai sebelumnya.'], 422);
            }

            if (!in_array($transaction->status ?? '', [OutboundManualQcStatus::PENDING_QC, OutboundManualQcStatus::QC_SCANNING], true)) {
                DB::rollBack();
                return response()->json(['message' => 'QC outbound manual sudah selesai dan menunggu approval.'], 422);
            }

            $items = OutboundQcSessionItem::where('outbound_qc_session_id', $session->id)
                ->lockForUpdate()
                ->get();

            $missing = [];
            foreach ($items as $item) {
                if ((int) $item->scanned_qty !== (int) $item->expected_qty) {
                    $missing[] = [
                        'sku' => $item->sku,
                        'required' => (int) $item->expected_qty,
                        'scanned' => (int) $item->scanned_qty,
                    ];
                }
            }

            if (!empty($missing)) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Masih ada SKU yang belum sesuai.',
                    'details' => $missing,
                ], 422);
            }

            try {
                OutboundManualStockPlanner::assertReadyForQcComplete($transaction);
            } catch (ValidationException $e) {
                DB::rollBack();
                return response()->json([
                    'message' => collect($e->errors())->flatten()->first() ?? $e->getMessage(),
                ], 422);
            }

            $completedAt = now();
            $transaction->status = OutboundManualQcStatus::PENDING;
            $transaction->approved_at = null;
            $transaction->approved_by = null;
            $transaction->save();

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
                'message' => 'Gagal menyelesaikan QC outbound manual.',
                'error' => $e->getMessage(),
            ], 500);
        }

        $transaction = $this->loadTransaction($session->outbound_transaction_id);

        return response()->json([
            'message' => 'QC outbound manual selesai dan menunggu approval.',
            'transaction' => $this->serializeTransactionDetail($transaction),
        ]);
    }

    public function reset(Request $request)
    {
        $validated = $request->validate([
            'session_id' => ['required', 'integer', 'exists:outbound_qc_sessions,id'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $reason = trim((string) $validated['reason']);
        if ($reason === '') {
            return response()->json(['message' => 'Alasan reset wajib diisi.'], 422);
        }

        DB::beginTransaction();
        try {
            $session = OutboundQcSession::where('id', (int) $validated['session_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $transaction = OutboundTransaction::where('id', $session->outbound_transaction_id)
                ->where('type', 'manual')
                ->lockForUpdate()
                ->firstOrFail();

            if (($transaction->status ?? '') === OutboundManualQcStatus::APPROVED) {
                DB::rollBack();
                return response()->json(['message' => 'QC yang sudah selesai tidak bisa direset.'], 422);
            }

            if (!in_array($transaction->status ?? '', [OutboundManualQcStatus::PENDING_QC, OutboundManualQcStatus::QC_SCANNING], true)) {
                DB::rollBack();
                return response()->json(['message' => 'QC yang sudah menunggu approval tidak bisa direset.'], 422);
            }

            OutboundQcSessionItem::where('outbound_qc_session_id', $session->id)
                ->update(['scanned_qty' => 0]);
            OutboundKoliService::releaseFor((int) $transaction->id);

            $session->reset_count = (int) ($session->reset_count ?? 0) + 1;
            $session->reset_by = auth()->id();
            $session->reset_at = now();
            $session->reset_reason = $reason;
            $session->save();

            if (($transaction->status ?? '') !== OutboundManualQcStatus::QC_SCANNING) {
                $transaction->status = OutboundManualQcStatus::QC_SCANNING;
                $transaction->save();
            }

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal reset QC outbound manual.',
                'error' => $e->getMessage(),
            ], 500);
        }

        $transaction = $this->loadTransaction($session->outbound_transaction_id);

        return response()->json([
            'message' => 'QC outbound manual berhasil direset.',
            'transaction' => $this->serializeTransactionDetail($transaction),
        ]);
    }

    /**
     * Scan QR koli inbound untuk order manual Gudang Besar. Mengembalikan pesan sukses atau response error.
     *
     * @return string|\Illuminate\Http\JsonResponse
     */
    private function scanKoliUnit(OutboundTransaction $transaction, OutboundQcSession $session, $items, string $code, bool $openBox)
    {
        $unit = InboundKoliUnit::with('transaction')
            ->where('code', $code)
            ->lockForUpdate()
            ->first();

        if (!$unit) {
            return response()->json(['message' => 'QR koli tidak ditemukan.'], 422);
        }

        if ((int) ($unit->transaction?->warehouse_id ?? 0) !== (int) $transaction->warehouse_id
            || !in_array((string) ($unit->transaction?->status ?? ''), [InboundScanStatus::COMPLETED, 'approved'], true)) {
            return response()->json(['message' => 'QR koli ini bukan stok Gudang Besar yang sudah diterima.'], 422);
        }

        if ((int) ($unit->reserved_outbound_id ?? 0) === (int) $transaction->id) {
            return response()->json(['message' => "QR koli {$unit->code} sudah discan untuk order ini."], 422);
        }

        if (($unit->status ?? '') !== InboundKoliUnit::STATUS_AVAILABLE) {
            return response()->json(['message' => match ((string) $unit->status) {
                InboundKoliUnit::STATUS_NOT_RECEIVED => 'QR koli ini tidak tercatat diterima saat penerimaan.',
                InboundKoliUnit::STATUS_SHIPPED, InboundKoliUnit::STATUS_OPENED => 'QR koli ini sudah keluar lewat order manual lain.',
                InboundKoliUnit::STATUS_MISSING => 'QR koli ini ditandai sudah tidak ada di gudang. Bila dusnya ditemukan, kembalikan statusnya di laporan Rincian Koli Gudang Besar.',
                InboundKoliUnit::STATUS_COMPLETED => 'QR koli ini sudah dipindah lewat transfer gudang.',
                default => (int) ($unit->reserved_outbound_id ?? 0) > 0
                    ? 'QR koli ini sedang dipakai order manual lain.'
                    : 'QR koli ini sedang dipakai transfer gudang.',
            }], 422);
        }

        $target = $items->first(fn (OutboundQcSessionItem $row) => (int) $row->item_id === (int) $unit->item_id);
        if (!$target) {
            return response()->json(['message' => "SKU {$unit->sku} pada QR koli tidak ada di order ini."], 422);
        }

        $remaining = (int) $target->expected_qty - (int) $target->scanned_qty;
        if ($remaining <= 0) {
            return response()->json(['message' => "Qty SKU {$target->sku} sudah terpenuhi."], 422);
        }

        $unitQty = (int) $unit->qty;
        $isOpened = false;
        $takeQty = $unitQty;
        if ($unitQty > $remaining) {
            if (!$openBox) {
                return response()->json([
                    'message' => "Isi dus {$unitQty} pcs melebihi sisa kebutuhan SKU {$target->sku} ({$remaining} pcs). Buka dus dan ambil {$remaining} pcs? Sisa ".($unitQty - $remaining).' pcs tetap di Gudang Besar sebagai stok tanpa rincian koli.',
                    'action' => 'confirm_open_box',
                    'details' => [
                        'code' => $unit->code,
                        'sku' => $target->sku,
                        'unit_qty' => $unitQty,
                        'take_qty' => $remaining,
                    ],
                ], 409);
            }
            $isOpened = true;
            $takeQty = $remaining;
        }

        OutboundKoliScan::create([
            'outbound_transaction_id' => $transaction->id,
            'inbound_koli_unit_id' => $unit->id,
            'item_id' => $unit->item_id,
            'unit_qty' => $unitQty,
            'qty' => $takeQty,
            'is_opened' => $isOpened,
            'scanned_by' => auth()->id(),
            'scanned_at' => now(),
        ]);

        $unit->status = InboundKoliUnit::STATUS_RESERVED;
        $unit->reserved_outbound_id = $transaction->id;
        $unit->save();

        $target->scanned_qty = (int) $target->scanned_qty + $takeQty;
        $target->save();

        $session->last_scanned_by = auth()->id();
        $session->last_scanned_at = now();
        $session->save();

        if (($transaction->status ?? '') !== OutboundManualQcStatus::QC_SCANNING) {
            $transaction->status = OutboundManualQcStatus::QC_SCANNING;
            $transaction->save();
        }

        return $isOpened
            ? "Dus {$unit->code} dibuka, diambil {$takeQty} pcs."
            : "QR koli {$unit->code} berhasil discan ({$takeQty} pcs).";
    }

    /** Qty SKU yang sudah discan tanpa QR di order ini (belum memotong stok). */
    private function pendingSkuQty(OutboundTransaction $transaction, OutboundQcSessionItem $target): int
    {
        $viaQr = OutboundKoliService::scannedQtyByItem((int) $transaction->id)[(int) $target->item_id] ?? 0;

        return max(0, (int) $target->scanned_qty - (int) $viaQr);
    }

    private function syncSessionItems(OutboundQcSession $session, OutboundTransaction $transaction): void
    {
        foreach ($transaction->items as $row) {
            $item = $row->item;
            if (!$item) {
                throw ValidationException::withMessages([
                    'transaction' => 'Ada item outbound yang tidak valid.',
                ]);
            }

            OutboundQcSessionItem::create([
                'outbound_qc_session_id' => $session->id,
                'item_id' => $row->item_id,
                'sku' => $item->sku,
                'item_name' => $item->name,
                'expected_qty' => (int) $row->qty,
                'scanned_qty' => 0,
                'note' => $row->note,
            ]);
        }
    }

    private function loadTransaction(int $id): OutboundTransaction
    {
        return OutboundTransaction::with([
            'items.item',
            'warehouse',
            'qcSession.items',
            'qcSession.starter:id,name',
            'qcSession.lastScanner:id,name',
            'qcSession.completer:id,name',
            'qcSession.resetter:id,name',
        ])->findOrFail($id);
    }

    private function serializeTransactionSummary(OutboundTransaction $transaction, ?array $replenishment = null): array
    {
        $expectedQty = (int) $transaction->items->sum('qty');
        $sessionItems = $transaction->qcSession?->items ?? collect();
        $scannedQty = (int) $sessionItems->sum('scanned_qty');
        if (($transaction->status ?? '') === OutboundManualQcStatus::APPROVED && $sessionItems->isEmpty()) {
            $scannedQty = $expectedQty;
        }

        return [
            'id' => $transaction->id,
            'code' => $transaction->code,
            'ref_no' => $transaction->ref_no,
            'surat_jalan_no' => $transaction->surat_jalan_no,
            'surat_jalan_at' => $transaction->surat_jalan_at?->format('Y-m-d'),
            'warehouse' => $transaction->warehouse?->name ?? '-',
            'transacted_at' => $transaction->transacted_at?->format('Y-m-d H:i'),
            'status' => $transaction->status ?? OutboundManualQcStatus::PENDING,
            'replenishment_state' => $replenishment['state'] ?? null,
            'summary' => [
                'expected_qty' => $expectedQty,
                'scanned_qty' => $scannedQty,
                'remaining_qty' => max(0, $expectedQty - $scannedQty),
            ],
        ];
    }

    private function serializeReplenishment(OutboundTransaction $transaction): ?array
    {
        $status = OutboundManualStockPlanner::statusFor([$transaction])[(int) $transaction->id] ?? null;
        if (! $status || $status['state'] === OutboundManualStockPlanner::STATE_READY) {
            return $status;
        }

        // Tombol transfer hanya untuk user yang boleh membuat transfer gudang.
        $canTransfer = auth()->user()
            && Permission::can(auth()->user(), 'admin.inventory.stock-transfers.index', 'create');
        $status['transfer_url'] = $canTransfer
            ? OutboundManualStockPlanner::transferUrl($transaction, $status['items'])
            : null;

        return $status;
    }

    private function serializeTransactionDetail(OutboundTransaction $transaction): array
    {
        $session = $transaction->qcSession;
        $sessionItems = $session?->items ?? collect();
        $hasSessionItems = $sessionItems->isNotEmpty();
        $items = $hasSessionItems ? $sessionItems : $transaction->items;
        $expectedQty = (int) ($hasSessionItems ? $items->sum('expected_qty') : $items->sum('qty'));
        $scannedQty = (int) ($hasSessionItems ? $items->sum('scanned_qty') : 0);
        if (($transaction->status ?? '') === OutboundManualQcStatus::APPROVED && !$hasSessionItems) {
            $scannedQty = $expectedQty;
        }

        return [
            'id' => $transaction->id,
            'code' => $transaction->code,
            'ref_no' => $transaction->ref_no,
            'surat_jalan_no' => $transaction->surat_jalan_no,
            'surat_jalan_at' => $transaction->surat_jalan_at?->format('Y-m-d'),
            'warehouse' => $transaction->warehouse?->name ?? '-',
            'transacted_at' => $transaction->transacted_at?->format('Y-m-d H:i'),
            'status' => $transaction->status ?? OutboundManualQcStatus::PENDING,
            'replenishment' => $this->serializeReplenishment($transaction),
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
                'scanned_qty' => $scannedQty,
                'remaining_qty' => max(0, $expectedQty - $scannedQty),
            ],
            'uses_koli_qr' => OutboundKoliService::isMainWarehouseOrder($transaction),
            'koli_scans' => OutboundKoliScan::with('unit:id,code,sku,koli_no')
                ->where('outbound_transaction_id', $transaction->id)
                ->orderBy('id')
                ->get()
                ->map(fn (OutboundKoliScan $scan) => [
                    'code' => (string) ($scan->unit?->code ?? ''),
                    'sku' => (string) ($scan->unit?->sku ?? ''),
                    'unit_qty' => (int) $scan->unit_qty,
                    'qty' => (int) $scan->qty,
                    'is_opened' => (bool) $scan->is_opened,
                ])
                ->values(),
            'items' => $items->map(function ($row) use ($hasSessionItems, $transaction) {
                if ($hasSessionItems) {
                    return [
                        'sku' => $row->sku,
                        'item_name' => $row->item_name,
                        'expected_qty' => (int) $row->expected_qty,
                        'scanned_qty' => (int) $row->scanned_qty,
                    ];
                }

                $isCompleted = ($transaction->status ?? '') === OutboundManualQcStatus::APPROVED;
                return [
                    'sku' => $row->item?->sku ?? null,
                    'item_name' => $row->item?->name ?? null,
                    'expected_qty' => (int) $row->qty,
                    'scanned_qty' => $isCompleted ? (int) $row->qty : 0,
                ];
            })->values(),
        ];
    }
}
