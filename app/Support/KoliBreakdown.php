<?php

namespace App\Support;

/**
 * Rincian koli sebuah baris dokumen, contoh 10 koli isi 24 + 2 koli isi 20.
 *
 * Bentuk data: list of ['qty_per_koli' => int, 'koli' => int]. Stok tetap dihitung dalam pcs;
 * rincian ini hanya keterangan isi dus yang ikut tersimpan di dokumen.
 */
class KoliBreakdown
{
    /**
     * Gabungkan baris dengan isi/koli yang sama dan buang baris tidak valid. Urutan input dipertahankan.
     *
     * @param  iterable<array{qty_per_koli?:mixed,koli?:mixed}>|null  $groups
     * @return array<int, array{qty_per_koli:int,koli:int}>
     */
    public static function normalize(?iterable $groups): array
    {
        $merged = [];
        foreach ($groups ?? [] as $group) {
            $perKoli = (int) ($group['qty_per_koli'] ?? 0);
            $koli = (int) ($group['koli'] ?? 0);
            if ($perKoli < 1 || $koli < 1) {
                continue;
            }
            $merged[$perKoli] = ($merged[$perKoli] ?? 0) + $koli;
        }

        $result = [];
        foreach ($merged as $perKoli => $koli) {
            $result[] = ['qty_per_koli' => (int) $perKoli, 'koli' => (int) $koli];
        }

        return $result;
    }

    /**
     * Rincian satu isi/koli dari qty dan jumlah koli (data lama). Null bila tidak habis dibagi.
     *
     * @return array<int, array{qty_per_koli:int,koli:int}>|null
     */
    public static function fromQtyAndKoli(int $qty, ?int $koli): ?array
    {
        $koli = (int) $koli;
        if ($qty < 1 || $koli < 1 || $qty % $koli !== 0) {
            return null;
        }

        return [['qty_per_koli' => intdiv($qty, $koli), 'koli' => $koli]];
    }

    /**
     * Rincian berdasarkan isi/koli standar: koli utuh saja, sisa pcs tidak masuk rincian.
     *
     * @return array<int, array{qty_per_koli:int,koli:int}>|null
     */
    public static function fromStandard(int $qty, int $qtyPerKoli): ?array
    {
        if ($qty < 1 || $qtyPerKoli < 1 || intdiv($qty, $qtyPerKoli) < 1) {
            return null;
        }

        return [['qty_per_koli' => $qtyPerKoli, 'koli' => intdiv($qty, $qtyPerKoli)]];
    }

    /** @param  array<int, array{qty_per_koli:int,koli:int}>|null  $groups */
    public static function totalQty(?array $groups): int
    {
        return (int) collect($groups ?? [])->sum(fn ($g) => (int) $g['qty_per_koli'] * (int) $g['koli']);
    }

    /** @param  array<int, array{qty_per_koli:int,koli:int}>|null  $groups */
    public static function totalKoli(?array $groups): int
    {
        return (int) collect($groups ?? [])->sum(fn ($g) => (int) $g['koli']);
    }

    /** @param  array<int, array{qty_per_koli:int,koli:int}>|null  $groups */
    public static function isMixed(?array $groups): bool
    {
        return count(self::normalize($groups)) > 1;
    }

    /**
     * Daftar isi/koli per unit koli secara berurutan (koli ke-1, ke-2, dst).
     *
     * @param  array<int, array{qty_per_koli:int,koli:int}>|null  $groups
     * @return array<int, int>
     */
    public static function unitSizes(?array $groups): array
    {
        $sizes = [];
        foreach (self::normalize($groups) as $group) {
            for ($i = 0; $i < $group['koli']; $i++) {
                $sizes[] = $group['qty_per_koli'];
            }
        }

        return $sizes;
    }

    /**
     * Label ringkas, contoh "10 koli × 24 + 2 koli × 20". Sisa pcs di luar rincian ditambahkan bila $qty diisi.
     *
     * @param  array<int, array{qty_per_koli:int,koli:int}>|null  $groups
     */
    public static function label(?array $groups, ?int $qty = null): string
    {
        $groups = self::normalize($groups);
        $parts = array_map(
            fn ($g) => number_format($g['koli'], 0, ',', '.').' koli × '.number_format($g['qty_per_koli'], 0, ',', '.'),
            $groups
        );

        if ($qty !== null) {
            $loose = $qty - self::totalQty($groups);
            if ($loose > 0) {
                $parts[] = number_format($loose, 0, ',', '.').' pcs';
            }
        }

        return $parts === [] ? '-' : implode(' + ', $parts);
    }

    /** Isi/koli bila seragam (satu ukuran), selain itu 0. */
    public static function uniformSize(?array $groups): int
    {
        $groups = self::normalize($groups);

        return count($groups) === 1 ? (int) $groups[0]['qty_per_koli'] : 0;
    }

    /**
     * Label untuk dokumen: isi seragam memakai format lama ("10 koli + 4 pcs x 24"),
     * isi campur memakai label() ("10 koli × 24 + 2 koli × 20 + 4 pcs").
     *
     * @param  array<int, array{qty_per_koli:int,koli:int}>|null  $groups
     */
    public static function documentLabel(?array $groups, int $qty): string
    {
        $groups = self::normalize($groups);
        if ($groups === [] || $qty <= 0) {
            return '';
        }

        $uniform = self::uniformSize($groups);
        if ($uniform > 0 && (int) $groups[0]['koli'] === intdiv($qty, $uniform)) {
            return self::legacyLabel($qty, $uniform);
        }

        return self::label($groups, $qty);
    }

    /** Format lama berdasarkan satu isi/koli: "10 koli + 4 pcs x 24". */
    public static function legacyLabel(int $qty, int $qtyPerKoli): string
    {
        if ($qty <= 0 || $qtyPerKoli <= 0) {
            return '';
        }

        $koli = intdiv($qty, $qtyPerKoli);
        $remainder = $qty % $qtyPerKoli;

        return $koli.' koli'.($remainder > 0 ? ' + '.$remainder.' pcs' : '').' x '.$qtyPerKoli;
    }
}
