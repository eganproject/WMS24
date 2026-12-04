<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class InboundKoliUnit extends Model
{
    use HasFactory;

    public const STATUS_AVAILABLE = 'available';
    public const STATUS_RESERVED = 'reserved';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_NOT_RECEIVED = 'not_received';
    /** Keluar utuh lewat order manual Gudang Besar. */
    public const STATUS_SHIPPED = 'shipped';
    /** Dus dibuka saat order manual Gudang Besar; sisanya menjadi stok tanpa rincian koli. */
    public const STATUS_OPENED = 'opened';
    /** Dus dinyatakan sudah tidak ada di gudang (cek fisik); hanya status QR, stok pcs tidak diubah. */
    public const STATUS_MISSING = 'missing';

    protected $fillable = [
        'code',
        'inbound_transaction_id',
        'inbound_item_id',
        'item_id',
        'sku',
        'koli_no',
        'qty_per_koli',
        'qty',
        'status',
        'reserved_transfer_id',
        'reserved_outbound_id',
        'scanned_at',
        'scanned_by',
        'missing_reason',
        'missing_at',
        'missing_by',
    ];

    protected $casts = [
        'koli_no' => 'integer',
        'qty_per_koli' => 'integer',
        'qty' => 'integer',
        'scanned_at' => 'datetime',
        'missing_at' => 'datetime',
    ];

    public function transaction()
    {
        return $this->belongsTo(InboundTransaction::class, 'inbound_transaction_id');
    }

    public function inboundItem()
    {
        return $this->belongsTo(InboundItem::class, 'inbound_item_id');
    }

    public function item()
    {
        return $this->belongsTo(Item::class, 'item_id');
    }

    public function transferScan()
    {
        return $this->hasOne(StockTransferKoliScan::class, 'inbound_koli_unit_id');
    }
}
