<?php

namespace App\Support;

use App\Models\InboundItem;
use App\Models\InboundKoliUnit;
use App\Models\InboundTransaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class InboundReceiptQrPdfService
{
    private const PAGE_WIDTH = 1181;
    private const PAGE_HEIGHT = 1772;
    private const PAGE_WIDTH_PT = 283.46;
    private const PAGE_HEIGHT_PT = 425.20;
    private const OUTER_MARGIN = 40;
    private const NAME_LINE_GAP = 12;

    public function __construct(
        private readonly ItemQrCodeService $itemQrCodeService,
        private readonly InboundKoliUnitService $koliUnitService,
        private readonly SimpleImagePdfBuilder $pdfBuilder,
    ) {
    }

    /** @var array<int,int> */
    private array $koliTotals = [];

    public function downloadFilename(InboundTransaction $transaction): string
    {
        $slug = preg_replace('/[^a-z0-9]+/i', '-', trim((string) $transaction->code)) ?? '';
        $slug = trim(Str::lower($slug), '-');
        $slug = $slug !== '' ? $slug : 'penerimaan-'.$transaction->id;

        return 'qr-penerimaan-'.$slug.'.pdf';
    }

    public function pdfForTransaction(InboundTransaction $transaction): string
    {
        $units = $this->koliUnitService->syncForTransaction($transaction);
        $units->each->load(['item', 'transaction']);
        if ($units->isEmpty()) {
            throw new \RuntimeException('Penerimaan barang tidak memiliki SKU yang bisa dibuat QR.');
        }

        // Jumlah koli per baris, untuk label "Koli 11/12".
        $this->koliTotals = $units->countBy('inbound_item_id')->all();

        $pages = [];
        foreach ($units->values() as $unit) {
            $pages[] = $this->renderPage($transaction, $unit);
        }

        return $this->pdfBuilder->buildFromJpegs($pages, self::PAGE_WIDTH_PT, self::PAGE_HEIGHT_PT);
    }

    /**
     * @return Collection<int,InboundItem>
     */
    private function validItems(InboundTransaction $transaction): Collection
    {
        return $transaction->items
            ->filter(fn (InboundItem $row) => $row->item !== null && trim((string) $row->item->sku) !== '')
            ->values();
    }

    private function renderPage(InboundTransaction $transaction, InboundKoliUnit $unit): string
    {
        $image = imagecreatetruecolor(self::PAGE_WIDTH, self::PAGE_HEIGHT);
        if ($image === false) {
            throw new \RuntimeException('Gagal menyiapkan halaman QR penerimaan.');
        }

        imageantialias($image, true);
        imagealphablending($image, true);
        imagesavealpha($image, false);

        $bgColor      = imagecolorallocate($image, 240, 244, 248);
        $cardColor    = imagecolorallocate($image, 255, 255, 255);
        $headerBg     = imagecolorallocate($image, 243, 250, 246);
        $green        = imagecolorallocate($image, 34, 197, 94);
        $panelColor   = imagecolorallocate($image, 248, 250, 252);
        $borderColor  = imagecolorallocate($image, 203, 213, 225);
        $textDark     = imagecolorallocate($image, 15, 23, 42);
        $textMuted    = imagecolorallocate($image, 100, 116, 139);

        $boldFont    = $this->resolveFontPath(true);
        $regularFont = $this->resolveFontPath(false);

        $item = $unit->item;
        if ($item === null) {
            imagedestroy($image);
            throw new \RuntimeException('Item penerimaan tidak ditemukan untuk QR.');
        }

        $sku      = trim((string) $item->sku);
        $name     = trim((string) $item->name);
        $qty      = number_format((float) ($unit->qty ?? 0), 0, ',', '.');
        $centerX  = (int) floor(self::PAGE_WIDTH / 2);

        $cx = self::OUTER_MARGIN;
        $cy = self::OUTER_MARGIN;
        $cw = self::PAGE_WIDTH  - (self::OUTER_MARGIN * 2);
        $ch = self::PAGE_HEIGHT - (self::OUTER_MARGIN * 2);

        // Background + card
        imagefilledrectangle($image, 0, 0, self::PAGE_WIDTH, self::PAGE_HEIGHT, $bgColor);
        imagefilledrectangle($image, $cx, $cy, $cx + $cw, $cy + $ch, $cardColor);
        imagerectangle($image, $cx, $cy, $cx + $cw, $cy + $ch, $borderColor);

        // ── SKU HEADER BAND ──────────────────────────────────────────
        // SKU is always single line (max 10 chars); fit to almost full card width
        $skuMaxW     = $cw - 60;
        $skuFontSize = $this->fitFontSize($sku, $boldFont, 500, $skuMaxW, 200);
        $skuCapH     = (int) round($skuFontSize * 0.72);
        $headerH     = $skuCapH + 120;

        imagefilledrectangle($image, $cx, $cy, $cx + $cw, $cy + $headerH, $headerBg);
        // Green left accent
        imagefilledrectangle($image, $cx, $cy, $cx + 14, $cy + $headerH, $green);
        // Bottom border for header
        imageline($image, $cx, $cy + $headerH, $cx + $cw, $cy + $headerH, $borderColor);

        // SKU value: single line, large bold dark, vertically centred in header
        $skuBaseline = $cy + (int) round(($headerH + $skuCapH) / 2);
        $this->drawCenteredText($image, $sku, $centerX, $skuBaseline, $skuFontSize, $textDark, true, $boldFont);

        // ── QR CODE PANEL ─────────────────────────────────────────────
        // Fill remaining vertical space, leaving room for name (150) + sep/gap (26) + footer (140) + gap (28+28) + bottom padding (40)
        $qrPanelX = $cx + 60;
        $qrPanelY = $cy + $headerH + 28;
        $qrPanelW = $cw - 120;
        $qrPanelH = $ch - $headerH - 28 - 28 - 150 - 26 - 140 - 40;
        imagefilledrectangle($image, $qrPanelX, $qrPanelY, $qrPanelX + $qrPanelW, $qrPanelY + $qrPanelH, $panelColor);
        imagerectangle($image, $qrPanelX, $qrPanelY, $qrPanelX + $qrPanelW, $qrPanelY + $qrPanelH, $borderColor);

        $qrBinary = $this->itemQrCodeService->rawPngForSku($unit->code, 720);
        $this->pastePngCentered($image, $qrBinary, $qrPanelX, $qrPanelY, $qrPanelW, $qrPanelH, 46);

        // ── ITEM NAME ─────────────────────────────────────────────────
        $nameSectionY = $qrPanelY + $qrPanelH + 28;
        $nameText     = $name !== '' ? $name : '-';
        $nameLines    = $this->wrapTextByWidth(Str::limit($nameText, 96), $regularFont, 36, $cw - 220, 2);
        $nameFontSize = $this->fitWrappedFontSize($nameLines, $regularFont, 38, $cw - 220, 22);
        $nameLineH    = $nameFontSize + self::NAME_LINE_GAP;
        $this->drawCenteredLines($image, $nameLines, $centerX, $nameSectionY + 48, $nameFontSize, $textMuted, false, $regularFont, $nameLineH);

        // Separator
        $sepY = $nameSectionY + 150;
        imageline($image, $cx + 80, $sepY, $cx + $cw - 80, $sepY, $borderColor);

        // ── FOOTER (QTY + receipt QR) ──────────────────────────────────
        $footerY = $sepY + 26;

        $qtyW = 260;
        $qtyH = 140;
        $qtyX = $cx + 80;
        $qtyY = $footerY;
        imagefilledrectangle($image, $qtyX, $qtyY, $qtyX + $qtyW, $qtyY + $qtyH, $panelColor);
        imagerectangle($image, $qtyX, $qtyY, $qtyX + $qtyW, $qtyY + $qtyH, $borderColor);
        // Isi koli ini (bisa berbeda antar koli untuk SKU yang sama).
        $this->drawCenteredText($image, 'ISI PCS', $qtyX + (int) floor($qtyW / 2), $qtyY + 44, 20, $textMuted, true, $boldFont);
        $this->drawCenteredText($image, $qty, $qtyX + (int) floor($qtyW / 2), $qtyY + 114, 56, $textDark, true, $boldFont);

        $koliW = 260;
        $koliH = 140;
        $koliX = $cx + $cw - 80 - $koliW;
        $koliY = $footerY;
        imagefilledrectangle($image, $koliX, $koliY, $koliX + $koliW, $koliY + $koliH, $panelColor);
        imagerectangle($image, $koliX, $koliY, $koliX + $koliW, $koliY + $koliH, $borderColor);
        $this->drawCenteredText($image, 'KOLI', $koliX + (int) floor($koliW / 2), $koliY + 44, 20, $textMuted, true, $boldFont);
        $koliTotal = (int) ($this->koliTotals[(int) $unit->inbound_item_id] ?? 0);
        $koliLabel = $koliTotal > 0 ? $unit->koli_no.'/'.$koliTotal : (string) $unit->koli_no;
        $koliFontSize = $boldFont !== null ? $this->fitFontSize($koliLabel, $boldFont, 56, $koliW - 30, 24) : 56;
        $this->drawCenteredText($image, $koliLabel, $koliX + (int) floor($koliW / 2), $koliY + 114, $koliFontSize, $textDark, true, $boldFont);

        $midX       = (int) round(($qtyX + $qtyW + $koliX) / 2);
        $midY       = $footerY + (int) round($qtyH * 0.62);
        $dateSource = $transaction->transacted_at ?? $transaction->created_at ?? now();
        $monthYear  = $dateSource->format('m.y');
        $codeFontSize = $boldFont !== null
            ? $this->fitFontSize((string) $transaction->code, $boldFont, 28, max(120, $koliX - ($qtyX + $qtyW) - 36), 14)
            : 20;
        $this->drawCenteredText($image, (string) $transaction->code, $midX, $midY - 28, $codeFontSize, $textDark, true, $boldFont);
        $this->drawCenteredText($image, $monthYear, $midX, $midY + 28, 34, $textMuted, true, $boldFont);

        ob_start();
        imagejpeg($image, null, 96);
        $binary = ob_get_clean() ?: '';
        imagedestroy($image);

        return $binary;
    }

    private function resolveFontPath(bool $bold): ?string
    {
        $projectFont = resource_path('fonts/'.($bold ? 'bold' : 'regular').'.ttf');
        if (@is_file($projectFont)) {
            return $projectFont;
        }

        $candidates = $bold
            ? [
                'C:\\Windows\\Fonts\\arialbd.ttf',
                'C:\\Windows\\Fonts\\segoeuib.ttf',
                '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
                '/usr/share/fonts/truetype/liberation2/LiberationSans-Bold.ttf',
            ]
            : [
                'C:\\Windows\\Fonts\\arial.ttf',
                'C:\\Windows\\Fonts\\segoeui.ttf',
                '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
                '/usr/share/fonts/truetype/liberation2/LiberationSans-Regular.ttf',
            ];

        foreach ($candidates as $path) {
            if (@is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    private function drawText($image, string $text, int $x, int $y, int $size, int $color, bool $bold, ?string $font): void
    {
        if ($font !== null && function_exists('imagettftext')) {
            imagettftext($image, $size, 0, $x, $y, $color, $font, $text);
            return;
        }

        $fontIndex = $bold ? 5 : 4;
        imagestring($image, $fontIndex, $x, max(0, $y - 18), $text, $color);
    }

    private function drawCenteredText($image, string $text, int $centerX, int $y, int $size, int $color, bool $bold, ?string $font): void
    {
        if ($font !== null && function_exists('imagettfbbox')) {
            $box = imagettfbbox($size, 0, $font, $text);
            if ($box !== false) {
                $width = abs($box[2] - $box[0]);
                $x = (int) round($centerX - ($width / 2));
                $this->drawText($image, $text, $x, $y, $size, $color, $bold, $font);
                return;
            }
        }

        $fontIndex = $bold ? 5 : 4;
        $width = strlen($text) * imagefontwidth($fontIndex);
        imagestring($image, $fontIndex, max(0, (int) round($centerX - ($width / 2))), max(0, $y - 18), $text, $color);
    }

    private function drawCenteredLines($image, array $lines, int $centerX, int $topY, int $size, int $color, bool $bold, ?string $font, int $lineHeight): void
    {
        $currentY = $topY;
        foreach ($lines as $line) {
            $this->drawCenteredText($image, $line, $centerX, $currentY, $size, $color, $bold, $font);
            $currentY += $lineHeight;
        }
    }

    private function pastePngCentered($image, string $pngBinary, int $x, int $y, int $width, int $height, int $padding): void
    {
        $png = imagecreatefromstring($pngBinary);
        if ($png === false) {
            return;
        }

        $sourceWidth = imagesx($png);
        $sourceHeight = imagesy($png);
        $targetMaxWidth = max(1, $width - ($padding * 2));
        $targetMaxHeight = max(1, $height - ($padding * 2));
        $scale = min(
            $targetMaxWidth / max(1, $sourceWidth),
            $targetMaxHeight / max(1, $sourceHeight)
        );

        $targetWidth = (int) max(1, floor($sourceWidth * $scale));
        $targetHeight = (int) max(1, floor($sourceHeight * $scale));
        $targetX = $x + (int) floor(($width - $targetWidth) / 2);
        $targetY = $y + (int) floor(($height - $targetHeight) / 2);

        imagecopyresampled(
            $image,
            $png,
            $targetX,
            $targetY,
            0,
            0,
            $targetWidth,
            $targetHeight,
            $sourceWidth,
            $sourceHeight
        );

        imagedestroy($png);
    }

    private function fitFontSize(string $text, ?string $font, int $startSize, int $maxWidth, int $minSize): int
    {
        if ($font === null || !function_exists('imagettfbbox')) {
            return $startSize;
        }

        for ($size = $startSize; $size >= $minSize; $size--) {
            $box = imagettfbbox($size, 0, $font, $text);
            if ($box === false) {
                return $startSize;
            }

            $width = abs($box[2] - $box[0]);
            if ($width <= $maxWidth) {
                return $size;
            }
        }

        return $minSize;
    }

    private function fitWrappedFontSize(array $lines, ?string $font, int $startSize, int $maxWidth, int $minSize): int
    {
        if ($font === null || !function_exists('imagettfbbox')) {
            return $startSize;
        }

        for ($size = $startSize; $size >= $minSize; $size--) {
            $fits = true;
            foreach ($lines as $line) {
                $box = imagettfbbox($size, 0, $font, $line);
                if ($box === false) {
                    return $startSize;
                }

                $width = abs($box[2] - $box[0]);
                if ($width > $maxWidth) {
                    $fits = false;
                    break;
                }
            }

            if ($fits) {
                return $size;
            }
        }

        return $minSize;
    }

    private function wrapTextByWidth(string $text, ?string $font, int $fontSize, int $maxWidth, int $maxLines): array
    {
        $text = trim($text);
        if ($text === '') {
            return ['-'];
        }

        $words = preg_split('/\s+/', $text) ?: [];
        if ($font === null || !function_exists('imagettfbbox') || count($words) <= 1) {
            return [Str::limit($text, 48)];
        }

        $lines = [];
        $current = '';
        $index = 0;
        $wordCount = count($words);

        while ($index < $wordCount) {
            $word = $words[$index];
            $candidate = $current === '' ? $word : $current.' '.$word;
            $box = imagettfbbox($fontSize, 0, $font, $candidate);
            $width = $box !== false ? abs($box[2] - $box[0]) : 0;

            if ($current !== '' && $width > $maxWidth) {
                $lines[] = $current;
                $current = $word;
                if (count($lines) === $maxLines - 1) {
                    $index++;
                    break;
                }
            } else {
                $current = $candidate;
                $index++;
            }
        }

        if ($current !== '') {
            $remainingText = trim($current.' '.implode(' ', array_slice($words, $index)));
            if (count($lines) === $maxLines - 1) {
                $current = Str::limit($remainingText, 42);
            }
            $lines[] = $current;
        }

        return array_slice($lines, 0, $maxLines);
    }
}
