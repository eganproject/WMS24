<?php

namespace Tests\Feature\Inventory;

use App\Models\InboundItem;
use App\Models\InboundKoliUnit;
use App\Models\InboundTransaction;
use App\Models\Item;
use App\Models\ItemKoliSize;
use App\Models\ItemStock;
use App\Models\OutboundItem;
use App\Models\OutboundKoliScan;
use App\Models\OutboundTransaction;
use App\Models\StockMutation;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\GbKoliStock;
use App\Support\InboundKoliUnitService;
use App\Support\KoliBreakdown;
use App\Support\OutboundManualQcStatus;
use App\Support\WarehouseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MultiKoliTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $main;
    private Warehouse $display;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->main = Warehouse::firstOrCreate(['code' => 'GUDANG_BESAR'], ['name' => 'Gudang Besar']);
        $this->display = Warehouse::firstOrCreate(['code' => 'GUDANG_DISPLAY'], ['name' => 'Gudang Display']);
        WarehouseService::flushCache();
        $this->user = User::factory()->create(['is_active' => true]);
        $this->withoutMiddleware();
    }

    public function test_koli_breakdown_helpers(): void
    {
        $groups = KoliBreakdown::normalize([
            ['qty_per_koli' => 24, 'koli' => 10],
            ['qty_per_koli' => 20, 'koli' => 2],
            ['qty_per_koli' => 24, 'koli' => 1],
            ['qty_per_koli' => 0, 'koli' => 5],
        ]);

        $this->assertSame([['qty_per_koli' => 24, 'koli' => 11], ['qty_per_koli' => 20, 'koli' => 2]], $groups);
        $this->assertSame(304, KoliBreakdown::totalQty($groups));
        $this->assertSame(13, KoliBreakdown::totalKoli($groups));
        $this->assertTrue(KoliBreakdown::isMixed($groups));
        $this->assertSame('11 koli × 24 + 2 koli × 20 + 6 pcs', KoliBreakdown::label($groups, 310));
        // Isi seragam tetap memakai format lama.
        $this->assertSame('10 koli + 4 pcs x 24', KoliBreakdown::documentLabel([['qty_per_koli' => 24, 'koli' => 10]], 244));
        $this->assertNull(KoliBreakdown::fromQtyAndKoli(25, 2));
    }

    public function test_receipt_with_mixed_koli_sizes_requires_confirmation_and_creates_qr_per_size(): void
    {
        $supplier = Supplier::create(['name' => 'Supplier Multi Koli']);
        $item = $this->createItem('MK-IN-1', 24);

        $payload = [
            'ref_no' => 'REF-MK-1',
            'supplier_id' => $supplier->id,
            'transacted_at' => now()->format('Y-m-d H:i:s'),
            'items' => [
                ['item_id' => $item->id, 'koli' => 2, 'qty_per_koli' => 24, 'qty' => 48],
                ['item_id' => $item->id, 'koli' => 1, 'qty_per_koli' => 20, 'qty' => 20],
            ],
        ];

        $this->actingAs($this->user)
            ->postJson(route('admin.inbound.receipts.store'), $payload)
            ->assertStatus(409)
            ->assertJsonPath('action', 'confirm_koli_size')
            ->assertJsonPath('details.0.qty_per_koli', 20);

        $this->assertSame(0, InboundTransaction::count());

        $payload['confirm_koli_size'] = 1;
        $this->actingAs($this->user)
            ->postJson(route('admin.inbound.receipts.store'), $payload)
            ->assertOk();

        $row = InboundItem::firstOrFail();
        $this->assertSame(68, (int) $row->qty);
        $this->assertSame(3, (int) $row->koli);
        $this->assertSame([['qty_per_koli' => 24, 'koli' => 2], ['qty_per_koli' => 20, 'koli' => 1]], $row->koliBreakdown());
        $this->assertDatabaseHas('item_koli_sizes', ['item_id' => $item->id, 'qty_per_koli' => 20]);

        $transaction = InboundTransaction::firstOrFail();
        app(InboundKoliUnitService::class)->syncForTransaction($transaction->fresh(['items.item']));
        $this->assertSame([24, 24, 20], InboundKoliUnit::orderBy('koli_no')->pluck('qty')->map(fn ($q) => (int) $q)->all());
    }

    public function test_return_still_rejects_duplicate_sku_rows(): void
    {
        $item = $this->createItem('MK-RET-1', 12);

        $this->actingAs($this->user)
            ->postJson(route('admin.inbound.returns.store'), [
                'transacted_at' => now()->format('Y-m-d H:i:s'),
                'warehouse_id' => $this->display->id,
                'items' => [
                    ['item_id' => $item->id, 'qty' => 2],
                    ['item_id' => $item->id, 'qty' => 3],
                ],
            ])
            ->assertStatus(422);
    }

    public function test_transfer_qc_adjusts_qty_to_scanned_koli_after_confirmation(): void
    {
        $item = $this->createItem('MK-TRF-1', 24);
        $this->setStock($this->main, $item, 100);
        $units = $this->receiveUnits($item, [24, 20]);

        $this->actingAs($this->user)
            ->postJson(route('admin.inventory.stock-transfers.store'), [
                'from_warehouse_id' => $this->main->id,
                'to_warehouse_id' => $this->display->id,
                'transacted_at' => now()->format('Y-m-d H:i'),
                'items' => [['item_id' => $item->id, 'koli' => 2, 'qty_per_koli' => 24, 'qty' => 48]],
            ])
            ->assertOk();

        $transfer = StockTransfer::firstOrFail();
        $this->assertSame(52, $this->stock($this->main, $item));

        $scans = [];
        foreach ($units as $unit) {
            $scans[] = $this->actingAs($this->user)
                ->postJson(route('admin.inventory.stock-transfers.scan-koli', $transfer->id), ['code' => $unit->code])
                ->assertOk()
                ->json('scan');
        }

        $qcPayload = [
            'traceability_mode' => 'qr',
            'items' => [['item_id' => $item->id, 'qty_ok' => 44, 'qty_reject' => 0, 'qty_short' => 0]],
            'scans' => array_map(fn ($scan) => [
                'id' => $scan['id'], 'qty_ok' => $scan['qty'], 'qty_reject' => 0, 'qty_short' => 0,
            ], $scans),
        ];

        $this->actingAs($this->user)
            ->postJson(route('admin.inventory.stock-transfers.qc', $transfer->id), $qcPayload)
            ->assertStatus(409)
            ->assertJsonPath('action', 'confirm_qty_adjust')
            ->assertJsonPath('details.0.qty_transfer', 48)
            ->assertJsonPath('details.0.qty_scanned', 44);

        $qcPayload['confirm_qty_adjust'] = 1;
        $this->actingAs($this->user)
            ->postJson(route('admin.inventory.stock-transfers.qc', $transfer->id), $qcPayload)
            ->assertOk();

        $transferItem = StockTransferItem::firstOrFail();
        $this->assertSame(44, (int) $transferItem->qty);
        $this->assertSame(44, (int) $transferItem->qty_ok);
        $this->assertSame([['qty_per_koli' => 24, 'koli' => 1], ['qty_per_koli' => 20, 'koli' => 1]], $transferItem->koliBreakdown());
        // 4 pcs selisih dikembalikan ke Gudang Besar lewat mutasi penyesuaian.
        $this->assertSame(56, $this->stock($this->main, $item));
        $this->assertSame(44, $this->stock($this->display, $item));
        $this->assertDatabaseHas('stock_mutations', [
            'source_type' => 'transfer',
            'source_subtype' => 'send_adjust',
            'source_id' => $transfer->id,
            'direction' => 'in',
            'qty' => 4,
        ]);
    }

    public function test_main_warehouse_manual_order_uses_koli_qr_and_open_box(): void
    {
        $item = $this->createItem('MK-OUT-1', 24);
        $this->setStock($this->main, $item, 50);
        [$fullUnit, $openUnit] = $this->receiveUnits($item, [24, 24]);

        $transaction = $this->createManualOrder($this->main, $item, 30);
        $sessionId = $this->actingAs($this->user)
            ->postJson(route('admin.outbound.manual-qc.open'), ['transaction_id' => $transaction->id])
            ->assertOk()
            ->assertJsonPath('transaction.uses_koli_qr', true)
            ->json('transaction.session.id');

        // Stok tanpa rincian hanya 2 pcs; scan SKU 6 pcs minta konfirmasi (dus utuh wajib QR).
        $this->actingAs($this->user)
            ->postJson(route('admin.outbound.manual-qc.scan-sku'), ['session_id' => $sessionId, 'code' => 'MK-OUT-1', 'qty' => 6])
            ->assertStatus(409)
            ->assertJsonPath('action', 'confirm_without_qr');

        $this->actingAs($this->user)
            ->postJson(route('admin.outbound.manual-qc.scan-sku'), ['session_id' => $sessionId, 'code' => $fullUnit->code])
            ->assertOk();

        $this->actingAs($this->user)
            ->postJson(route('admin.outbound.manual-qc.scan-sku'), ['session_id' => $sessionId, 'code' => $fullUnit->code])
            ->assertStatus(422);

        $this->actingAs($this->user)
            ->postJson(route('admin.outbound.manual-qc.scan-sku'), ['session_id' => $sessionId, 'code' => $openUnit->code])
            ->assertStatus(409)
            ->assertJsonPath('action', 'confirm_open_box')
            ->assertJsonPath('details.take_qty', 6);

        $this->actingAs($this->user)
            ->postJson(route('admin.outbound.manual-qc.scan-sku'), ['session_id' => $sessionId, 'code' => $openUnit->code, 'open_box' => true])
            ->assertOk()
            ->assertJsonPath('transaction.summary.remaining_qty', 0);

        $this->assertSame(InboundKoliUnit::STATUS_RESERVED, $fullUnit->fresh()->status);
        // Koli yang sedang dipakai order masih dihitung di stok Gudang Besar sampai approve.
        $this->assertSame(48, GbKoliStock::forItem($item->id)['koli_qty']);

        $this->actingAs($this->user)
            ->postJson(route('admin.outbound.manual-qc.complete'), ['session_id' => $sessionId])
            ->assertOk();
        $this->actingAs($this->user)
            ->postJson(route('admin.outbound.manuals.approve', $transaction->id))
            ->assertOk();

        $this->assertSame(InboundKoliUnit::STATUS_SHIPPED, $fullUnit->fresh()->status);
        $this->assertSame(InboundKoliUnit::STATUS_OPENED, $openUnit->fresh()->status);
        $this->assertSame(20, $this->stock($this->main, $item));

        $gb = GbKoliStock::forItem($item->id);
        $this->assertSame([], $gb['koli_breakdown']);
        $this->assertSame(20, $gb['untracked_qty']);
        $this->assertFalse($gb['mismatch']);
    }

    public function test_reset_manual_qc_releases_koli_qr(): void
    {
        $item = $this->createItem('MK-OUT-2', 24);
        $this->setStock($this->main, $item, 24);
        [$unit] = $this->receiveUnits($item, [24]);

        $transaction = $this->createManualOrder($this->main, $item, 24);
        $sessionId = $this->actingAs($this->user)
            ->postJson(route('admin.outbound.manual-qc.open'), ['transaction_id' => $transaction->id])
            ->json('transaction.session.id');

        $this->actingAs($this->user)
            ->postJson(route('admin.outbound.manual-qc.scan-sku'), ['session_id' => $sessionId, 'code' => $unit->code])
            ->assertOk();

        $this->actingAs($this->user)
            ->postJson(route('admin.outbound.manual-qc.reset'), ['session_id' => $sessionId, 'reason' => 'Salah scan'])
            ->assertOk();

        $this->assertSame(InboundKoliUnit::STATUS_AVAILABLE, $unit->fresh()->status);
        $this->assertNull($unit->fresh()->reserved_outbound_id);
        $this->assertSame(0, OutboundKoliScan::count());
    }

    public function test_display_manual_order_rejects_koli_qr(): void
    {
        $item = $this->createItem('MK-OUT-3', 24);
        $this->setStock($this->main, $item, 24);
        $this->setStock($this->display, $item, 24);
        [$unit] = $this->receiveUnits($item, [24]);

        $transaction = $this->createManualOrder($this->display, $item, 5);
        $sessionId = $this->actingAs($this->user)
            ->postJson(route('admin.outbound.manual-qc.open'), ['transaction_id' => $transaction->id])
            ->assertJsonPath('transaction.uses_koli_qr', false)
            ->json('transaction.session.id');

        $this->actingAs($this->user)
            ->postJson(route('admin.outbound.manual-qc.scan-sku'), ['session_id' => $sessionId, 'code' => $unit->code])
            ->assertStatus(422);

        $this->actingAs($this->user)
            ->postJson(route('admin.outbound.manual-qc.scan-sku'), ['session_id' => $sessionId, 'code' => 'MK-OUT-3', 'qty' => 5])
            ->assertOk();
    }

    public function test_gb_koli_stock_flags_mismatch_and_report_lists_it(): void
    {
        $item = $this->createItem('MK-RPT-1', 24);
        $this->setStock($this->main, $item, 30);
        $this->receiveUnits($item, [24, 20]);

        $gb = GbKoliStock::forItem($item->id);
        $this->assertTrue($gb['mismatch']);
        $this->assertSame(44, $gb['koli_qty']);

        $this->actingAs($this->user)
            ->getJson(route('admin.reports.gb-koli.data', ['filter' => 'mismatch']))
            ->assertOk()
            ->assertJsonPath('summary.sku_mismatch', 1)
            ->assertJsonPath('data.0.sku', 'MK-RPT-1')
            ->assertJsonPath('data.0.is_mixed', true);

        $this->actingAs($this->user)
            ->getJson(route('admin.reports.gb-koli.units', $item->id))
            ->assertOk()
            ->assertJsonCount(2, 'units');

        $this->actingAs($this->user)
            ->get(route('admin.reports.gb-koli.index'))
            ->assertOk()
            ->assertSee('Rincian Koli');

        $this->actingAs($this->user)
            ->getJson(route('admin.inventory.item-stocks.data'))
            ->assertOk()
            ->assertJsonPath('data.0.gb_koli_mismatch', true);
    }

    public function test_report_can_mark_stale_qr_missing_without_touching_stock(): void
    {
        $item = $this->createItem('MK-RPT-2', 24);
        $this->setStock($this->main, $item, 20);
        [$stale, $kept] = $this->receiveUnits($item, [24, 24]);
        $this->assertTrue(GbKoliStock::forItem($item->id)['mismatch']);

        $this->actingAs($this->user)
            ->postJson(route('admin.reports.gb-koli.update'), ['action' => 'missing', 'unit_ids' => [$stale->id]])
            ->assertStatus(422);

        $this->actingAs($this->user)
            ->postJson(route('admin.reports.gb-koli.update'), ['action' => 'missing', 'unit_ids' => [$stale->id, $kept->id], 'reason' => 'Cek fisik: dus sudah tidak ada'])
            ->assertOk();

        $this->assertSame(InboundKoliUnit::STATUS_MISSING, $stale->fresh()->status);
        $this->assertSame('Cek fisik: dus sudah tidak ada', $stale->fresh()->missing_reason);
        $gb = GbKoliStock::forItem($item->id);
        $this->assertFalse($gb['mismatch']);
        $this->assertSame(20, $gb['untracked_qty']);
        $this->assertSame(20, $this->stock($this->main, $item));
        $this->assertSame(0, StockMutation::count());

        $this->actingAs($this->user)
            ->postJson(route('admin.reports.gb-koli.update'), ['action' => 'restore', 'unit_ids' => [$kept->id]])
            ->assertOk();
        $this->assertSame(InboundKoliUnit::STATUS_AVAILABLE, $kept->fresh()->status);
        $this->assertNull($kept->fresh()->missing_at);
    }

    public function test_item_form_syncs_other_koli_sizes(): void
    {
        // Route model binding butuh middleware; cukup lewati cek menu.
        $this->withMiddleware();
        $this->withoutMiddleware(\App\Http\Middleware\AuthorizeMenuPermission::class);
        $item = $this->createItem('MK-ITEM-1', 24);
        ItemKoliSize::create(['item_id' => $item->id, 'qty_per_koli' => 12]);

        $this->actingAs($this->user)
            ->putJson(route('admin.masterdata.items.update', $item->id), [
                'sku' => 'MK-ITEM-1',
                'name' => 'Item Multi Koli',
                'item_type' => Item::TYPE_SINGLE,
                'category_id' => 0,
                'koli_qty' => 24,
                'koli_sizes_present' => 1,
                'koli_sizes' => [
                    ['qty_per_koli' => 20, 'weight_per_koli' => '10.5', 'length_per_koli' => 50, 'width_per_koli' => 30, 'height_per_koli' => 20],
                ],
            ])
            ->assertOk();

        $sizes = ItemKoliSize::where('item_id', $item->id)->get();
        $this->assertSame([20], $sizes->pluck('qty_per_koli')->all());
        $this->assertSame(30000, $sizes->first()->volumePerKoliCm3());

        // Update tanpa field form (misal API/import) tidak menghapus daftar isi/koli.
        $this->actingAs($this->user)
            ->putJson(route('admin.masterdata.items.update', $item->id), [
                'sku' => 'MK-ITEM-1',
                'name' => 'Item Multi Koli',
                'item_type' => Item::TYPE_SINGLE,
                'category_id' => 0,
                'koli_qty' => 24,
            ])
            ->assertOk();
        $this->assertSame(1, ItemKoliSize::where('item_id', $item->id)->count());
    }

    private function createItem(string $sku, int $koliQty): Item
    {
        return Item::create([
            'sku' => $sku,
            'name' => 'Item '.$sku,
            'item_type' => Item::TYPE_SINGLE,
            'category_id' => 0,
            'koli_qty' => $koliQty,
        ]);
    }

    private function setStock(Warehouse $warehouse, Item $item, int $qty): void
    {
        ItemStock::updateOrCreate(['item_id' => $item->id, 'warehouse_id' => $warehouse->id], ['stock' => $qty]);
    }

    private function stock(Warehouse $warehouse, Item $item): int
    {
        return (int) ItemStock::where('item_id', $item->id)->where('warehouse_id', $warehouse->id)->value('stock');
    }

    /** Penerimaan Gudang Besar selesai dengan QR koli sesuai daftar isi. */
    private function receiveUnits(Item $item, array $sizes)
    {
        $breakdown = KoliBreakdown::normalize(array_map(fn ($size) => ['qty_per_koli' => $size, 'koli' => 1], $sizes));
        $transaction = InboundTransaction::create([
            'code' => 'INB-MK-'.$item->sku,
            'type' => 'receipt',
            'warehouse_id' => $this->main->id,
            'transacted_at' => now(),
            'status' => 'completed',
        ]);
        InboundItem::create([
            'inbound_transaction_id' => $transaction->id,
            'item_id' => $item->id,
            'qty' => array_sum($sizes),
            'koli' => count($sizes),
            'koli_breakdown' => $breakdown,
        ]);

        return app(InboundKoliUnitService::class)
            ->syncForTransaction($transaction->fresh(['items.item']))
            ->sortBy('koli_no')
            ->values();
    }

    private function createManualOrder(Warehouse $warehouse, Item $item, int $qty): OutboundTransaction
    {
        $transaction = OutboundTransaction::create([
            'code' => 'OUT-MK-'.$item->sku,
            'type' => 'manual',
            'warehouse_id' => $warehouse->id,
            'transacted_at' => now(),
            'status' => OutboundManualQcStatus::PENDING_QC,
        ]);
        OutboundItem::create(['outbound_transaction_id' => $transaction->id, 'item_id' => $item->id, 'qty' => $qty]);

        return $transaction;
    }
}
