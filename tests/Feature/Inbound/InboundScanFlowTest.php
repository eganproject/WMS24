<?php

namespace Tests\Feature\Inbound;

use App\Http\Middleware\AuthorizeMenuPermission;
use App\Models\InboundScanSession;
use App\Models\InboundTransaction;
use App\Models\Item;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InboundScanFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_inbound_receipt_form_page_enables_koli_input_without_warehouse_dependency(): void
    {
        $this->withoutMiddleware(AuthorizeMenuPermission::class);

        $admin = User::factory()->create(['is_active' => true]);

        $this->actingAs($admin)
            ->get(route('admin.inbound.receipts.index'))
            ->assertOk()
            ->assertSee('const enableKoli = true;', false)
            ->assertSee('const koliFlowTypes = ["receipt"];', false)
            ->assertSee('const koliRequiresDefaultWarehouse = false;', false)
            ->assertSee('const enableInputUnitSelect = false;', false)
            ->assertSee('const requireExplicitWarehouseSelection = false;', false)
            ->assertDontSee('id="flow_quick_input_unit"', false)
            ->assertDontSee('id="flow_warehouse_id"', false);
    }

    public function test_inbound_receipt_detail_renders_document_layout(): void
    {
        $this->withoutMiddleware(AuthorizeMenuPermission::class);

        $admin = User::factory()->create(['is_active' => true]);
        $supplier = Supplier::create(['name' => 'Supplier Dokumen Inbound']);
        $item = Item::create([
            'sku' => 'SKU-DOC-IN-001',
            'name' => 'Item Dokumen Inbound',
            'category_id' => 0,
            'koli_qty' => 12,
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.inbound.receipts.store'), [
                'ref_no' => 'REF-DOC-IN-001',
                'supplier_id' => $supplier->id,
                'surat_jalan_no' => 'SJ-DOC-IN-001',
                'surat_jalan_at' => now()->format('Y-m-d'),
                'transacted_at' => now()->format('Y-m-d H:i:s'),
                'items' => [
                    [
                        'item_id' => $item->id,
                        'qty' => 24,
                        'koli' => 2,
                    ],
                ],
            ])
            ->assertOk();

        $transaction = InboundTransaction::firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.inbound.receipts.detail', $transaction->id))
            ->assertOk()
            ->assertSee('Dokumen Penerimaan Barang')
            ->assertSee('No. Penerimaan')
            ->assertSee('Daftar Barang')
            ->assertSee('SKU-DOC-IN-001')
            ->assertSee('Item Dokumen Inbound')
            ->assertSee('Dibuat Oleh');
    }

    public function test_inbound_receipt_accepts_explicit_koli_and_keeps_qty_consistent(): void
    {
        $this->withoutMiddleware(AuthorizeMenuPermission::class);

        $admin = User::factory()->create(['is_active' => true]);
        $supplier = Supplier::create(['name' => 'Supplier Inbound Koli']);
        $item = Item::create([
            'sku' => 'SKU-IN-KOLI-001',
            'name' => 'Inbound Item Koli',
            'category_id' => 0,
            'koli_qty' => 12,
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.inbound.receipts.store'), [
                'ref_no' => 'REF-IN-KOLI-001',
                'supplier_id' => $supplier->id,
                'transacted_at' => now()->format('Y-m-d H:i:s'),
                'items' => [
                    [
                        'item_id' => $item->id,
                        'qty' => 24,
                        'koli' => 2,
                    ],
                ],
            ])
            ->assertOk();

        $this->assertDatabaseHas('inbound_items', [
            'item_id' => $item->id,
            'qty' => 24,
            'koli' => 2,
        ]);
    }

    public function test_inbound_receipt_rejects_return_only_pcs_input_unit(): void
    {
        $this->withoutMiddleware(AuthorizeMenuPermission::class);

        $admin = User::factory()->create(['is_active' => true]);
        $supplier = Supplier::create(['name' => 'Supplier Receipt Scope']);
        $item = Item::create([
            'sku' => 'SKU-IN-SCOPE-PCS',
            'name' => 'Inbound Receipt Scope Item',
            'category_id' => 0,
            'koli_qty' => 12,
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.inbound.receipts.store'), [
                'supplier_id' => $supplier->id,
                'transacted_at' => now()->format('Y-m-d H:i:s'),
                'items' => [[
                    'item_id' => $item->id,
                    'qty' => 5,
                    'input_unit' => 'pcs',
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.input_unit');

        $this->assertDatabaseCount('inbound_transactions', 0);
    }

    public function test_inbound_receipt_rejects_koli_when_qty_does_not_match_item_koli_qty(): void
    {
        $this->withoutMiddleware(AuthorizeMenuPermission::class);

        $admin = User::factory()->create(['is_active' => true]);
        $supplier = Supplier::create(['name' => 'Supplier Inbound Koli Invalid']);
        $item = Item::create([
            'sku' => 'SKU-IN-KOLI-002',
            'name' => 'Inbound Item Koli Invalid',
            'category_id' => 0,
            'koli_qty' => 12,
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.inbound.receipts.store'), [
                'ref_no' => 'REF-IN-KOLI-002',
                'supplier_id' => $supplier->id,
                'transacted_at' => now()->format('Y-m-d H:i:s'),
                'items' => [
                    [
                        'item_id' => $item->id,
                        'qty' => 25,
                        'koli' => 2,
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.qty', 'items.0.koli'])
            ->assertJsonFragment(['Qty SKU SKU-IN-KOLI-002 harus sama dengan koli x isi/koli (2 x 12 = 24).']);
    }

    public function test_inbound_receipt_posts_stock_only_after_scan_complete(): void
    {
        $this->withoutMiddleware(AuthorizeMenuPermission::class);

        $admin = User::factory()->create(['is_active' => true]);
        $scanner = $this->createUserWithRole('inbound-scan');
        $supplier = Supplier::create(['name' => 'Supplier Inbound 1']);
        $warehouse = Warehouse::firstOrCreate(
            ['code' => 'GUDANG_BESAR'],
            ['name' => 'Gudang Besar', 'type' => 'main']
        );
        $item = Item::create([
            'sku' => 'SKU-IN-001',
            'name' => 'Inbound Item',
            'category_id' => 0,
            'koli_qty' => 10,
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.inbound.receipts.store'), [
                'ref_no' => 'REF-IN-001',
                'supplier_id' => $supplier->id,
                'surat_jalan_no' => 'SJ-IN-001',
                'surat_jalan_at' => now()->toDateString(),
                'transacted_at' => now()->format('Y-m-d H:i:s'),
                'items' => [
                    [
                        'item_id' => $item->id,
                        'qty' => 20,
                    ],
                ],
            ])
            ->assertOk();

        $transaction = InboundTransaction::firstOrFail();

        $this->assertSame('pending_scan', $transaction->status);
        $this->assertMatchesRegularExpression('/^RCV-\d{12}-[A-Z0-9]{3}$/', $transaction->code);
        $this->assertStringNotContainsString('~', $transaction->code);
        $this->assertStringNotContainsString('INB-RCV', $transaction->code);
        $this->assertSame('SJ-IN-001', $transaction->surat_jalan_no);
        $this->assertDatabaseMissing('stock_mutations', [
            'source_type' => 'inbound',
            'source_id' => $transaction->id,
        ]);
        $this->assertDatabaseMissing('item_stocks', [
            'item_id' => $item->id,
            'warehouse_id' => $warehouse->id,
        ]);

        // Scan penerimaan baru bisa dimulai setelah QR koli dicetak.
        $this->actingAs($scanner)
            ->postJson(route('mobile.inbound-scan.open'), [
                'transaction_id' => $transaction->id,
            ])
            ->assertStatus(422);

        $this->printQr($admin, $transaction);

        $this->actingAs($scanner)
            ->postJson(route('mobile.inbound-scan.open'), [
                'transaction_id' => $transaction->id,
            ])
            ->assertOk()
            ->assertJsonPath('transaction.status', 'scanning')
            ->assertJsonPath('transaction.qr_required', true)
            ->assertJsonPath('transaction.summary.expected_koli', 2)
            ->assertJsonPath('transaction.items.0.qty_per_koli', 10);

        $session = InboundScanSession::firstOrFail();

        $this->actingAs($scanner)
            ->postJson(route('mobile.inbound-scan.scan-sku'), [
                'session_id' => $session->id,
                'code' => 'INB~'.$transaction->code.'~SKU-IN-001~1',
            ])
            ->assertOk()
            ->assertJsonPath('transaction.summary.scanned_koli', 1)
            ->assertJsonPath('transaction.summary.scanned_qty', 10);

        // Barcode SKU biasa ditolak: koli wajib discan dari QR-nya.
        $this->actingAs($scanner)
            ->postJson(route('mobile.inbound-scan.scan-sku'), [
                'session_id' => $session->id,
                'code' => 'SKU-IN-001',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Scan QR koli pada label dus, bukan barcode SKU.');

        // QR yang sama tidak boleh terhitung dua kali.
        $this->actingAs($scanner)
            ->postJson(route('mobile.inbound-scan.scan-sku'), [
                'session_id' => $session->id,
                'code' => 'INB~'.$transaction->code.'~SKU-IN-001~1',
            ])
            ->assertStatus(422)
            ->assertJsonPath('transaction', null);

        $this->actingAs($scanner)
            ->postJson(route('mobile.inbound-scan.scan-sku'), [
                'session_id' => $session->id,
                'code' => 'INB~'.$transaction->code.'~SKU-IN-001~2',
            ])
            ->assertOk()
            ->assertJsonPath('transaction.summary.scanned_koli', 2)
            ->assertJsonPath('transaction.summary.scanned_qty', 20);

        $this->actingAs($scanner)
            ->postJson(route('mobile.inbound-scan.scan-sku'), [
                'session_id' => $session->id,
                'code' => 'INB~RCV-WRONG~SKU-IN-001~1',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'QR inbound tidak sesuai dengan inbound yang sedang dibuka.');

        $this->actingAs($scanner)
            ->postJson(route('mobile.inbound-scan.scan-sku'), [
                'session_id' => $session->id,
                'code' => 'INB~'.$transaction->code.'~SKU-IN-001~3',
            ])
            ->assertStatus(422);

        $this->actingAs($scanner)
            ->postJson(route('mobile.inbound-scan.complete'), [
                'session_id' => $session->id,
            ])
            ->assertOk()
            ->assertJsonPath('transaction.status', 'completed');

        $transaction->refresh();
        $session->refresh();

        $this->assertSame('completed', $transaction->status);
        $this->assertSame($scanner->id, $transaction->approved_by);
        $this->assertSame($scanner->id, $session->completed_by);
        $this->assertDatabaseHas('stock_mutations', [
            'source_type' => 'inbound',
            'source_id' => $transaction->id,
            'source_subtype' => 'receipt',
            'item_id' => $item->id,
            'qty' => 20,
            'warehouse_id' => $warehouse->id,
        ]);
        $this->assertDatabaseHas('item_stocks', [
            'item_id' => $item->id,
            'warehouse_id' => $warehouse->id,
            'stock' => 20,
        ]);
    }

    public function test_inbound_receipt_cannot_be_updated_after_scanning_starts(): void
    {
        $this->withoutMiddleware(AuthorizeMenuPermission::class);

        $admin = User::factory()->create(['is_active' => true]);
        $scanner = $this->createUserWithRole('inbound-scan');
        $supplier = Supplier::create(['name' => 'Supplier Inbound 2']);
        Warehouse::firstOrCreate(
            ['code' => 'GUDANG_BESAR'],
            ['name' => 'Gudang Besar', 'type' => 'main']
        );
        $item = Item::create([
            'sku' => 'SKU-IN-002',
            'name' => 'Inbound Item 2',
            'category_id' => 0,
            'koli_qty' => 5,
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.inbound.receipts.store'), [
                'ref_no' => 'REF-IN-002',
                'supplier_id' => $supplier->id,
                'transacted_at' => now()->format('Y-m-d H:i:s'),
                'items' => [
                    [
                        'item_id' => $item->id,
                        'qty' => 10,
                    ],
                ],
            ])
            ->assertOk();

        $transaction = InboundTransaction::firstOrFail();
        $this->printQr($admin, $transaction);

        $this->actingAs($scanner)
            ->postJson(route('mobile.inbound-scan.open'), [
                'transaction_id' => $transaction->id,
            ])
            ->assertOk()
            ->assertJsonPath('transaction.status', 'scanning');

        $this->actingAs($admin)
            ->putJson(route('admin.inbound.receipts.update', $transaction->id), [
                'ref_no' => 'REF-IN-002-EDIT',
                'supplier_id' => $supplier->id,
                'transacted_at' => now()->format('Y-m-d H:i:s'),
                'items' => [
                    [
                        'item_id' => $item->id,
                        'qty' => 15,
                        'koli' => 3,
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Inbound yang sudah mulai discan tidak bisa diubah.');
    }

    public function test_inbound_receipt_can_complete_with_variance_and_posts_scanned_qty(): void
    {
        $this->withoutMiddleware(AuthorizeMenuPermission::class);

        $admin = User::factory()->create(['is_active' => true]);
        $scanner = $this->createUserWithRole('inbound-scan');
        $supplier = Supplier::create(['name' => 'Supplier Inbound 3']);
        $warehouse = Warehouse::firstOrCreate(
            ['code' => 'GUDANG_BESAR'],
            ['name' => 'Gudang Besar', 'type' => 'main']
        );
        $item = Item::create([
            'sku' => 'SKU-IN-003',
            'name' => 'Inbound Item 3',
            'category_id' => 0,
            'koli_qty' => 10,
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.inbound.receipts.store'), [
                'ref_no' => 'REF-IN-003',
                'supplier_id' => $supplier->id,
                'transacted_at' => now()->format('Y-m-d H:i:s'),
                'items' => [
                    [
                        'item_id' => $item->id,
                        'qty' => 20,
                    ],
                ],
            ])
            ->assertOk();

        $transaction = InboundTransaction::firstOrFail();
        $this->printQr($admin, $transaction);

        $this->actingAs($scanner)
            ->postJson(route('mobile.inbound-scan.open'), [
                'transaction_id' => $transaction->id,
            ])
            ->assertOk()
            ->assertJsonPath('transaction.status', 'scanning');

        $session = InboundScanSession::firstOrFail();

        $this->actingAs($scanner)
            ->postJson(route('mobile.inbound-scan.scan-sku'), [
                'session_id' => $session->id,
                'code' => 'INB~'.$transaction->code.'~SKU-IN-003~1',
            ])
            ->assertOk()
            ->assertJsonPath('transaction.summary.scanned_koli', 1)
            ->assertJsonPath('transaction.summary.scanned_qty', 10);

        $this->actingAs($scanner)
            ->postJson(route('mobile.inbound-scan.complete'), [
                'session_id' => $session->id,
            ])
            ->assertStatus(409)
            ->assertJsonPath('action', 'confirm_variance')
            ->assertJsonPath('details.0.missing_label', '1 koli × 10');

        $this->actingAs($scanner)
            ->postJson(route('mobile.inbound-scan.complete'), [
                'session_id' => $session->id,
                'confirm_variance' => true,
            ])
            ->assertOk()
            ->assertJsonPath('transaction.status', 'completed');

        $transaction->refresh();
        $session->refresh();

        $this->assertSame('completed', $transaction->status);
        $this->assertSame($scanner->id, $transaction->approved_by);
        $this->assertSame($scanner->id, $session->completed_by);
        $this->assertDatabaseHas('stock_mutations', [
            'source_type' => 'inbound',
            'source_id' => $transaction->id,
            'source_subtype' => 'receipt',
            'item_id' => $item->id,
            'qty' => 10,
            'warehouse_id' => $warehouse->id,
        ]);
        $this->assertDatabaseHas('item_stocks', [
            'item_id' => $item->id,
            'warehouse_id' => $warehouse->id,
            'stock' => 10,
        ]);
    }

    private function printQr(User $admin, InboundTransaction $transaction): void
    {
        $this->actingAs($admin)
            ->get(route('admin.inbound.receipts.qr-pdf', $transaction->id))
            ->assertOk();
    }

    private function createUserWithRole(string $slug): User
    {
        $role = Role::firstOrCreate(
            ['slug' => $slug],
            [
                'name' => strtoupper(str_replace('-', ' ', $slug)),
                'description' => $slug,
            ]
        );

        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }
}
