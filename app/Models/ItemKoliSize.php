<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Isi/koli lain sebuah SKU selain isi/koli standar (items.koli_qty), beserta berat & dimensinya.
 */
class ItemKoliSize extends Model
{
    protected $fillable = [
        'item_id',
        'qty_per_koli',
        'weight_per_koli',
        'length_per_koli',
        'width_per_koli',
        'height_per_koli',
        'cbm_per_koli',
    ];

    protected $casts = [
        'qty_per_koli' => 'integer',
        'weight_per_koli' => 'decimal:3',
        'length_per_koli' => 'decimal:2',
        'width_per_koli' => 'decimal:2',
        'height_per_koli' => 'decimal:2',
        'cbm_per_koli' => 'decimal:6',
    ];

    public function item()
    {
        return $this->belongsTo(Item::class, 'item_id');
    }

    public function volumePerKoliCm3(): ?int
    {
        return $this->cbm_per_koli === null ? null : (int) round((float) $this->cbm_per_koli * Item::CM3_PER_M3);
    }

    /**
     * Catat isi/koli yang dipakai di dokumen supaya muncul di master item. Isi standar tidak dicatat ulang.
     *
     * @param  iterable<int>  $sizes
     */
    public static function registerSizes(Item $item, iterable $sizes): void
    {
        $standard = (int) ($item->koli_qty ?? 0);
        foreach ($sizes as $size) {
            $size = (int) $size;
            if ($size < 1 || $size === $standard) {
                continue;
            }
            self::firstOrCreate(['item_id' => $item->id, 'qty_per_koli' => $size]);
        }
    }
}
