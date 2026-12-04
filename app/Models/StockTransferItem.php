<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class StockTransferItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'stock_transfer_id',
        'item_id',
        'qty',
        'qty_ok',
        'qty_reject',
        'qty_short',
        'note',
        'qc_note',
        'koli_breakdown',
    ];

    protected $casts = [
        'koli_breakdown' => 'array',
    ];

    /**
     * Rincian koli transfer. Transfer tanpa rincian tersimpan memakai isi/koli standar master.
     *
     * @return array<int, array{qty_per_koli:int,koli:int}>|null
     */
    public function koliBreakdown(): ?array
    {
        if (is_array($this->koli_breakdown) && $this->koli_breakdown !== []) {
            return \App\Support\KoliBreakdown::normalize($this->koli_breakdown);
        }

        return \App\Support\KoliBreakdown::fromStandard((int) $this->qty, (int) ($this->item?->koli_qty ?? 0));
    }

    public function transfer()
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    public function item()
    {
        return $this->belongsTo(Item::class, 'item_id');
    }

    public function koliScans()
    {
        return $this->hasMany(StockTransferKoliScan::class, 'stock_transfer_item_id');
    }
}
