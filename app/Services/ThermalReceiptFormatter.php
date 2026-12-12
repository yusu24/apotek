<?php

namespace App\Services;

use App\Models\Sale;
use App\Models\Setting;
use Carbon\Carbon;

class ThermalReceiptFormatter
{
    /**
     * Format a Sale into fixed-width plain text suitable for Generic / Text Only thermal printers.
     */
    public static function format(Sale $sale, string $paperSize = '58mm'): string
    {
        $width = match ($paperSize) {
            'A4' => 64,
            '80mm' => 48,
            default => 32,
        };

        $ppnRate = Setting::get('pos_ppn_rate', 11);
        $storeName = Setting::get('store_name', config('app.name', 'Apotek'));
        $storeAddress = Setting::get('store_address', 'Jl. Raya Apotek No. 123');
        $storePhone = Setting::get('store_phone', '0812-3456-7890');
        $taxId = Setting::get('store_tax_id');
        $companyName = Setting::get('store_bank_holder');
        $footerNote = Setting::get('store_footer_note') ?: "Terima Kasih - Semoga Cepat Sembuh\nBarang yang sudah dibeli\ntidak dapat ditukar/dikembalikan";

        $patientName = $sale->patient_name ?: ($sale->customer->name ?? '-');
        $jenisObat = $sale->saleItems
            ->map(fn ($item) => $item->product?->category?->name)
            ->filter()
            ->unique()
            ->implode(', ') ?: 'Obat Bebas';

        $saleDateFormatted = Carbon::parse($sale->date)->format('j M Y')
            . '  '
            . ($sale->created_at ? $sale->created_at->format('H:i') : Carbon::parse($sale->date)->format('H:i'));
        $totalAfterDiscount = max(0, $sale->total_amount - $sale->discount + ($sale->ppn_mode === 'exclusive' ? $sale->tax : 0));

        $lines = [];
        $divider = str_repeat('-', $width);

        // Header (left-aligned, matches graphic receipt)
        foreach (self::wrapParagraphs((string) $storeName, $width) as $line) {
            $lines[] = $line;
        }
        foreach (self::wrapParagraphs((string) $storeAddress, $width) as $line) {
            $lines[] = $line;
        }
        foreach (self::wrapParagraphs((string) $storePhone, $width) as $line) {
            $lines[] = $line;
        }

        $lines[] = $divider;

        // Metadata
        $labelWidth = 11;
        $metaRows = [
            ['No Faktur', (string) $sale->invoice_no],
            ['Tanggal', $saleDateFormatted],
            ['Nama Pasien', mb_strtoupper((string) $patientName, 'UTF-8')],
        ];
        if ($sale->patient_doctor_name) {
            $metaRows[] = ['Dokter', (string) $sale->patient_doctor_name];
        }
        $metaRows[] = ['Jns Obat', $jenisObat];
        $metaRows[] = ['Petugas', mb_strtoupper((string) ($sale->user->name ?? '-'), 'UTF-8')];
        if ($sale->payment_method === 'tempo' && $sale->receivables && $sale->receivables->due_date) {
            $metaRows[] = ['Jatuh Tempo', $sale->receivables->due_date->format('d/m/Y')];
        }

        foreach ($metaRows as [$label, $value]) {
            foreach (self::formatKeyValue($label, $value, $labelWidth, $width) as $line) {
                $lines[] = $line;
            }
        }

        $lines[] = $divider;

        // Items Header
        if ($width >= 48) {
            $lines[] = self::padRight('NO NAMA BARANG', $width - 17)
                . self::padLeft('QTY', 6)
                . self::padLeft('TOTAL', 11);
        } else {
            $lines[] = 'NO NAMA BARANG     QTY     TOTAL';
        }
        $lines[] = $divider;

        // Items
        foreach ($sale->saleItems as $index => $item) {
            $prefix = ($index + 1) . '. ';
            $indent = str_repeat(' ', mb_strlen($prefix, 'UTF-8'));
            $nameWidth = max(10, $width - mb_strlen($prefix, 'UTF-8'));
            $nameLines = self::wrapLine((string) ($item->product->name ?? '-'), $nameWidth);

            foreach ($nameLines as $i => $nameLine) {
                $lines[] = ($i === 0 ? $prefix : $indent) . $nameLine;
            }

            if ($item->notes) {
                foreach (self::wrapLine('(' . $item->notes . ')', $nameWidth) as $noteLine) {
                    $lines[] = $indent . $noteLine;
                }
            }

            if ($item->discount_amount > 0) {
                $discText = '(Disc: -' . number_format($item->discount_amount * $item->quantity, 0, ',', '.') . ')';
                foreach (self::wrapLine($discText, $nameWidth) as $discLine) {
                    $lines[] = $indent . $discLine;
                }
            }

            $qtyFormatted = number_format($item->quantity, $item->quantity == floor($item->quantity) ? 0 : 2, ',', '.');
            $unitShort = $item->unit->name ?? '';
            $qtyStr = trim($qtyFormatted . ' ' . $unitShort);
            $subtotalStr = number_format($item->subtotal, 0, ',', '.');

            foreach (self::formatLeftRight($indent . $qtyStr, $subtotalStr, $width) as $qtyLine) {
                $lines[] = $qtyLine;
            }
        }

        $lines[] = $divider;

        // Totals
        $totalsRows = [
            ['Sub Total:', number_format($sale->total_amount, 0, ',', '.')],
            ['Diskon:', number_format($sale->discount, 0, ',', '.')],
        ];
        if ($sale->ppn_mode === 'exclusive' && $sale->tax > 0) {
            $totalsRows[] = ["PPN ({$ppnRate}%):", number_format($sale->tax, 0, ',', '.')];
        }
        $totalsRows[] = ['Total:', number_format($totalAfterDiscount, 0, ',', '.')];
        $totalsRows[] = ['Pembulatan:', number_format($sale->rounding, 0, ',', '.')];
        $totalsRows[] = ['Grand Total:', number_format($sale->grand_total, 0, ',', '.')];
        $totalsRows[] = ['Donasi:', ''];
        $totalsRows[] = ['Bayar:', number_format($sale->cash_amount, 0, ',', '.')];

        if ($sale->payment_method === 'cash') {
            if ($sale->change_amount > 0) {
                $totalsRows[] = ['Kembali:', number_format($sale->change_amount, 0, ',', '.')];
            } else {
                $totalsRows[] = ['Nomor Kartu:', 'TUNAI'];
            }
        } elseif ($sale->payment_method === 'tempo') {
            $totalsRows[] = ['Nomor Kartu:', 'TEMPO'];
            if ($sale->receivables) {
                $totalsRows[] = ['Sisa Tagihan:', number_format($sale->receivables->remaining_balance, 0, ',', '.')];
            }
        } else {
            $totalsRows[] = ['Nomor Kartu:', mb_strtoupper((string) $sale->payment_method, 'UTF-8')];
        }

        $totalLabelWidth = $width >= 48 ? 28 : 18;
        $totalValueWidth = $width - $totalLabelWidth;

        foreach ($totalsRows as [$label, $value]) {
            $lines[] = self::padLeft($label, $totalLabelWidth) . self::padLeft($value, $totalValueWidth);
        }

        $lines[] = $divider;

        // Footer (centered)
        $footerItems = [];
        if ($sale->ppn_mode !== 'exclusive') {
            $footerItems[] = 'Harga Sudah Termasuk PPN';
        }
        if ($companyName) {
            $footerItems[] = mb_strtoupper((string) $companyName, 'UTF-8');
        }
        if ($taxId) {
            $footerItems[] = 'NPWP : ' . $taxId;
        }
        $footerItems[] = (string) $storeAddress;
        $footerItems[] = (string) $footerNote;

        foreach ($footerItems as $block) {
            foreach (self::wrapParagraphs($block, $width) as $line) {
                $lines[] = self::centerLine($line, $width);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Format a key-value pair with aligned colon and hanging indent for wrapped values.
     *
     * @return array<int, string>
     */
    public static function formatKeyValue(string $label, string $value, int $labelWidth, int $totalWidth): array
    {
        $prefix = self::padRight($label, $labelWidth) . ': ';
        $prefixLen = mb_strlen($prefix, 'UTF-8');
        $valueWidth = max(8, $totalWidth - $prefixLen);
        $wrapped = self::wrapLine(trim(preg_replace('/\s+/', ' ', $value)), $valueWidth);
        $indent = str_repeat(' ', $prefixLen);

        $out = [];
        foreach ($wrapped as $i => $part) {
            $out[] = ($i === 0 ? $prefix : $indent) . $part;
        }

        return $out ?: [$prefix];
    }

    /**
     * Place left text and right text on the same line, or split if they exceed width.
     *
     * @return array<int, string>
     */
    public static function formatLeftRight(string $left, string $right, int $width): array
    {
        $leftLen = mb_strlen($left, 'UTF-8');
        $rightLen = mb_strlen($right, 'UTF-8');

        if ($leftLen + 1 + $rightLen <= $width) {
            return [$left . str_repeat(' ', $width - $leftLen - $rightLen) . $right];
        }

        return [$left, self::padLeft($right, $width)];
    }

    /**
     * Wrap multi-line text by newlines, wrapping each paragraph to max width.
     *
     * @return array<int, string>
     */
    public static function wrapParagraphs(string $text, int $width): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($text));
        if ($normalized === '') {
            return [];
        }

        $out = [];
        foreach (explode("\n", $normalized) as $paragraph) {
            $cleaned = trim(preg_replace('/\s+/', ' ', $paragraph));
            if ($cleaned === '') {
                continue;
            }
            foreach (self::wrapLine($cleaned, $width) as $line) {
                $out[] = $line;
            }
        }

        return $out;
    }

    /**
     * Word-wrap a single line to at most $width UTF-8 characters.
     *
     * @return array<int, string>
     */
    public static function wrapLine(string $text, int $width): array
    {
        $text = trim($text);
        if ($text === '') {
            return [''];
        }

        $words = preg_split('/\s+/', $text) ?: [$text];
        $lines = [];
        $current = '';

        foreach ($words as $word) {
            while (mb_strlen($word, 'UTF-8') > $width) {
                if ($current !== '') {
                    $lines[] = $current;
                    $current = '';
                }
                $lines[] = mb_substr($word, 0, $width, 'UTF-8');
                $word = mb_substr($word, $width, null, 'UTF-8');
            }

            if ($current === '') {
                $current = $word;
            } elseif (mb_strlen($current, 'UTF-8') + 1 + mb_strlen($word, 'UTF-8') <= $width) {
                $current .= ' ' . $word;
            } else {
                $lines[] = $current;
                $current = $word;
            }
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines ?: [''];
    }

    public static function centerLine(string $line, int $width): string
    {
        $len = mb_strlen($line, 'UTF-8');
        if ($len >= $width) {
            return $line;
        }

        $leftPad = (int) floor(($width - $len) / 2);

        return str_repeat(' ', $leftPad) . $line;
    }

    public static function padRight(string $text, int $width): string
    {
        $len = mb_strlen($text, 'UTF-8');
        if ($len >= $width) {
            return mb_substr($text, 0, $width, 'UTF-8');
        }

        return $text . str_repeat(' ', $width - $len);
    }

    public static function padLeft(string $text, int $width): string
    {
        $len = mb_strlen($text, 'UTF-8');
        if ($len >= $width) {
            return $text;
        }

        return str_repeat(' ', $width - $len) . $text;
    }
}
