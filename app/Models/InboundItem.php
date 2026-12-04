<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class InboundItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'inbound_transaction_id',
        'item_id',
        'qty',
        'koli',
        'koli_breakdown',
        'input_unit',
        'note',
    ];

    protected $casts = [
        'qty' => 'integer',
        'koli' => 'integer',
        'koli_breakdown' => 'array',
    ];

    /**
     * Rincian koli baris ini. Data lama tanpa rincian dihitung dari qty ÷ koli (satu isi/koli).
     *
     * @return array<int, array{qty_per_koli:int,koli:int}>|null
     */
    public function koliBreakdown(): ?array
    {
        if (is_array($this->koli_breakdown) && $this->koli_breakdown !== []) {
            return \App\Support\KoliBreakdown::normalize($this->koli_breakdown);
        }

        return \App\Support\KoliBreakdown::fromQtyAndKoli((int) $this->qty, $this->koli);
    }

    public function transaction()
    {
        return $this->belongsTo(InboundTransaction::class, 'inbound_transaction_id');
    }

    public function item()
    {
        return $this->belongsTo(Item::class, 'item_id');
    }

    public function koliUnits()
    {
        return $this->hasMany(InboundKoliUnit::class, 'inbound_item_id');
    }
}
