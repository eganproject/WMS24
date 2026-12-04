<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * QR koli inbound yang discan saat QC order manual Gudang Besar.
 * qty = jumlah pcs yang diambil dari dus; is_opened = dus dibuka (qty < isi dus).
 */
class OutboundKoliScan extends Model
{
    protected $fillable = [
        'outbound_transaction_id',
        'inbound_koli_unit_id',
        'item_id',
        'unit_qty',
        'qty',
        'is_opened',
        'scanned_by',
        'scanned_at',
    ];

    protected $casts = [
        'unit_qty' => 'integer',
        'qty' => 'integer',
        'is_opened' => 'boolean',
        'scanned_at' => 'datetime',
    ];

    public function transaction()
    {
        return $this->belongsTo(OutboundTransaction::class, 'outbound_transaction_id');
    }

    public function unit()
    {
        return $this->belongsTo(InboundKoliUnit::class, 'inbound_koli_unit_id');
    }

    public function item()
    {
        return $this->belongsTo(Item::class, 'item_id');
    }
}
