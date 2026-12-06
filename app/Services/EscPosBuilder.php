<?php

namespace App\Services;

use App\Http\Controllers\Api\V1\SettingsController;

class EscPosBuilder
{
    private const ESC = "\x1B";
    private const GS = "\x1D";

    /**
     * Build raw ESC/POS command bytes for a thermal receipt.
     */
    public static function buildReceipt(object $sale, iterable $lines): string
    {
        $settings = SettingsController::allSettings();
        $width = ($settings['receipt_paper_size'] ?? '80mm') === '58mm' ? 32 : 48;
        $divider = str_repeat('-', $width) . "\n";

        $buf = self::ESC . '@'; // Initialize printer
        $buf .= self::ESC . 'a' . "\x01"; // Center align
        $buf .= self::ESC . 'E' . "\x01"; // Bold ON
        $buf .= ($settings['store_name'] ?? 'POS Store') . "\n";
        $buf .= self::ESC . 'E' . "\x00"; // Bold OFF

        if (!empty($settings['store_address'])) {
            $buf .= $settings['store_address'] . "\n";
        }
        if (!empty($settings['store_phone'])) {
            $buf .= 'Tel: ' . $settings['store_phone'] . "\n";
        }
        if (($settings['receipt_show_tax_id'] ?? '1') === '1' && !empty($settings['tax_id'])) {
            $buf .= 'VAT TIN: ' . $settings['tax_id'] . "\n";
        }
        if (!empty($settings['receipt_header'])) {
            $buf .= $settings['receipt_header'] . "\n";
        }

        $buf .= self::ESC . 'a' . "\x00"; // Left align
        $buf .= $divider;
        $buf .= self::padLine('Receipt:', (string) $sale->receipt_number, $width);
        $buf .= self::padLine('Date:', (string) $sale->created_at, $width);
        $buf .= self::padLine('Status:', strtoupper((string) $sale->status), $width);
        $buf .= $divider;

        foreach ($lines as $line) {
            $buf .= (string) $line->product_name . "\n";
            $left = sprintf('  %s x $%.2f', $line->quantity, (float) $line->unit_price);
            $right = sprintf('$%.2f', (float) $line->subtotal);
            $buf .= self::padLine($left, $right, $width);
        }

        $buf .= $divider;
        $buf .= self::padLine('Subtotal', sprintf('$%.2f', (float) $sale->subtotal), $width);
        $buf .= self::padLine('Discount', sprintf('-$%.2f', (float) $sale->discount_total), $width);
        $taxLabel = $settings['tax_label'] ?? 'VAT';
        $buf .= self::padLine($taxLabel, sprintf('$%.2f', (float) $sale->tax_total), $width);

        $buf .= self::ESC . 'E' . "\x01";
        $buf .= self::padLine('TOTAL', sprintf('$%.2f', (float) $sale->grand_total), $width);
        $buf .= self::ESC . 'E' . "\x00";

        if (($settings['receipt_show_khr'] ?? '1') === '1') {
            $khrRate = (float) ($settings['khr_exchange_rate'] ?? 4100);
            $khrTotal = (int) round((float) $sale->grand_total * $khrRate);
            $buf .= self::padLine("KHR (@{$khrRate})", number_format($khrTotal) . ' KHR', $width);
        }

        $buf .= $divider;
        $buf .= self::ESC . 'a' . "\x01";
        if (!empty($settings['receipt_footer'])) {
            $buf .= $settings['receipt_footer'] . "\n";
        }
        $buf .= "\n\n\n";
        $buf .= self::GS . 'V' . "\x42" . "\x00"; // Partial paper cut

        return $buf;
    }

    /**
     * Kick cash drawer via ESC/POS pulse command.
     */
    public static function buildDrawerKick(): string
    {
        return self::ESC . 'p' . "\x00" . "\x19" . "\xFA";
    }

    /**
     * Send raw bytes to a networked ESC/POS thermal printer over TCP (port 9100).
     */
    public static function sendToNetworkPrinter(string $host, int $port, string $rawBytes, int $timeoutSeconds = 3): array
    {
        $errno = 0;
        $errstr = '';
        $socket = @fsockopen($host, $port, $errno, $errstr, $timeoutSeconds);
        if (!$socket) {
            return [
                'sent' => false,
                'error' => "Printer connection failed ({$host}:{$port}): {$errstr} ({$errno})",
            ];
        }

        fwrite($socket, $rawBytes);
        fclose($socket);

        return [
            'sent' => true,
            'bytes' => strlen($rawBytes),
        ];
    }

    private static function padLine(string $left, string $right, int $width): string
    {
        $spaces = max(1, $width - strlen($left) - strlen($right));
        return $left . str_repeat(' ', $spaces) . $right . "\n";
    }
}
