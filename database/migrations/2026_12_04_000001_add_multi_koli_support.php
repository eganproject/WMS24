<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi isi/koli per SKU.
 *
 * Hanya menambah tabel/kolom baru. Stok (item_stocks) dan mutasi (stock_mutations) tidak disentuh.
 * Data lama:
 * - Sesi scan inbound yang sudah ada otomatis bermode "legacy" (default kolom), jadi alurnya tidak berubah.
 * - Inbound yang QR kolinya sudah pernah dibuat dianggap sudah dicetak (qr_printed_at).
 * - Rincian koli transfer lama dikunci dari isi/koli master saat migrasi, supaya tampilannya tetap sama.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('item_koli_sizes')) {
            Schema::create('item_koli_sizes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('item_id')->constrained('items')->cascadeOnDelete();
                $table->unsignedInteger('qty_per_koli');
                $table->decimal('weight_per_koli', 10, 3)->nullable();
                $table->decimal('length_per_koli', 8, 2)->nullable();
                $table->decimal('width_per_koli', 8, 2)->nullable();
                $table->decimal('height_per_koli', 8, 2)->nullable();
                $table->decimal('cbm_per_koli', 12, 6)->nullable();
                $table->timestamps();

                $table->unique(['item_id', 'qty_per_koli'], 'uq_item_koli_size');
            });
        }

        if (! Schema::hasColumn('inbound_items', 'koli_breakdown')) {
            Schema::table('inbound_items', function (Blueprint $table) {
                $table->json('koli_breakdown')->nullable()->after('koli');
            });
        }

        if (! Schema::hasColumn('inbound_transactions', 'qr_printed_at')) {
            Schema::table('inbound_transactions', function (Blueprint $table) {
                $table->timestamp('qr_printed_at')->nullable();
            });
        }

        if (! Schema::hasColumn('inbound_scan_sessions', 'scan_mode')) {
            Schema::table('inbound_scan_sessions', function (Blueprint $table) {
                // Sesi lama = legacy. Sesi baru dibuat eksplisit dengan mode "qr".
                $table->string('scan_mode', 10)->default('legacy');
            });
        }

        if (! Schema::hasColumn('inbound_koli_units', 'scanned_at')) {
            Schema::table('inbound_koli_units', function (Blueprint $table) {
                $table->timestamp('scanned_at')->nullable();
                $table->foreignId('scanned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('reserved_outbound_id')->nullable()->constrained('outbound_transactions')->nullOnDelete();
                // QR koli yang dusnya dinyatakan sudah tidak ada di gudang (pembersihan data lama). Stok tidak diubah.
                $table->string('missing_reason', 500)->nullable();
                $table->timestamp('missing_at')->nullable();
                $table->foreignId('missing_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('stock_transfer_items', 'koli_breakdown')) {
            Schema::table('stock_transfer_items', function (Blueprint $table) {
                $table->json('koli_breakdown')->nullable();
            });
        }

        if (! Schema::hasTable('outbound_koli_scans')) {
            Schema::create('outbound_koli_scans', function (Blueprint $table) {
                $table->id();
                $table->foreignId('outbound_transaction_id')->constrained('outbound_transactions')->cascadeOnDelete();
                $table->foreignId('inbound_koli_unit_id')->constrained('inbound_koli_units')->cascadeOnDelete();
                $table->foreignId('item_id')->constrained('items')->cascadeOnDelete();
                $table->unsignedInteger('unit_qty');
                $table->unsignedInteger('qty');
                $table->boolean('is_opened')->default(false);
                $table->foreignId('scanned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('scanned_at')->nullable();
                $table->timestamps();

                $table->unique(['outbound_transaction_id', 'inbound_koli_unit_id'], 'uq_outbound_koli_scan');
            });
        }

        $this->backfillQrPrintedAt();
        $this->backfillTransferBreakdown();
    }

    public function down(): void
    {
        Schema::dropIfExists('outbound_koli_scans');

        if (Schema::hasColumn('stock_transfer_items', 'koli_breakdown')) {
            Schema::table('stock_transfer_items', function (Blueprint $table) {
                $table->dropColumn('koli_breakdown');
            });
        }

        if (Schema::hasColumn('inbound_koli_units', 'scanned_at')) {
            Schema::table('inbound_koli_units', function (Blueprint $table) {
                $table->dropConstrainedForeignId('missing_by');
                $table->dropColumn(['missing_reason', 'missing_at']);
                $table->dropConstrainedForeignId('reserved_outbound_id');
                $table->dropConstrainedForeignId('scanned_by');
                $table->dropColumn('scanned_at');
            });
        }

        if (Schema::hasColumn('inbound_scan_sessions', 'scan_mode')) {
            Schema::table('inbound_scan_sessions', function (Blueprint $table) {
                $table->dropColumn('scan_mode');
            });
        }

        if (Schema::hasColumn('inbound_transactions', 'qr_printed_at')) {
            Schema::table('inbound_transactions', function (Blueprint $table) {
                $table->dropColumn('qr_printed_at');
            });
        }

        if (Schema::hasColumn('inbound_items', 'koli_breakdown')) {
            Schema::table('inbound_items', function (Blueprint $table) {
                $table->dropColumn('koli_breakdown');
            });
        }

        Schema::dropIfExists('item_koli_sizes');
    }

    private function backfillQrPrintedAt(): void
    {
        $rows = DB::table('inbound_koli_units')
            ->select('inbound_transaction_id')
            ->selectRaw('MIN(created_at) as first_created_at')
            ->groupBy('inbound_transaction_id')
            ->get();

        foreach ($rows as $row) {
            DB::table('inbound_transactions')
                ->where('id', $row->inbound_transaction_id)
                ->whereNull('qr_printed_at')
                ->update(['qr_printed_at' => $row->first_created_at ?? now()]);
        }
    }

    private function backfillTransferBreakdown(): void
    {
        DB::table('stock_transfer_items as sti')
            ->join('items as i', 'i.id', '=', 'sti.item_id')
            ->whereNull('sti.koli_breakdown')
            ->where('i.koli_qty', '>', 0)
            ->select(['sti.id', 'sti.qty', 'i.koli_qty'])
            ->orderBy('sti.id')
            ->chunk(500, function ($rows) {
                foreach ($rows as $row) {
                    $perKoli = (int) $row->koli_qty;
                    $koli = intdiv((int) $row->qty, $perKoli);
                    if ($koli < 1) {
                        continue;
                    }
                    DB::table('stock_transfer_items')
                        ->where('id', $row->id)
                        ->update(['koli_breakdown' => json_encode([['qty_per_koli' => $perKoli, 'koli' => $koli]])]);
                }
            });
    }
};
