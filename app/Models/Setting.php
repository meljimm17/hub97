<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

#[Fillable(['key', 'value'])]
class Setting extends Model
{
    public static function getValue(string $key, ?string $default = null): ?string
    {
        $val = self::query()->where('key', $key)->value('value');

        return $val !== null ? $val : $default;
    }

    public static function setValue(string $key, ?string $value): void
    {
        self::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value]
        );
    }

    /**
     * @return list<array{id: string, label: string, account_name: string, account_number: string, instructions: string, qr_path: ?string, qr_url: ?string, is_active: bool}>
     */
    public static function paymentChannels(): array
    {
        $raw = self::getValue('payment_channels');
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        if (! is_array($decoded) || $decoded === []) {
            $decoded = [
                [
                    'id' => 'gcash',
                    'label' => 'GCash',
                    'account_name' => (string) self::getValue('gcash_account_name', 'Hub 97 Billiards & Restobar'),
                    'account_number' => (string) self::getValue('gcash_account_number', '0917 555 0097'),
                    'instructions' => (string) self::getValue('gcash_instructions', 'Scan the QR code or send via GCash Express Send, then enter your reference number and upload a clear screenshot.'),
                    'qr_path' => null,
                    'is_active' => true,
                ],
                [
                    'id' => 'maribank',
                    'label' => 'MariBank',
                    'account_name' => (string) self::getValue('gcash_account_name', 'Hub 97 Billiards & Restobar'),
                    'account_number' => '',
                    'instructions' => 'Scan the MariBank / QRPh code to pay the exact amount, then enter your reference number and upload a clear screenshot.',
                    'qr_path' => null,
                    'is_active' => true,
                ],
            ];
        }

        $channels = [];
        foreach ($decoded as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $qrPath = isset($row['qr_path']) && is_string($row['qr_path']) && $row['qr_path'] !== ''
                ? $row['qr_path']
                : null;

            $channels[] = [
                'id' => (string) ($row['id'] ?? 'channel-'.$index),
                'label' => trim((string) ($row['label'] ?? 'Payment')) ?: 'Payment',
                'account_name' => trim((string) ($row['account_name'] ?? '')),
                'account_number' => trim((string) ($row['account_number'] ?? '')),
                'instructions' => trim((string) ($row['instructions'] ?? '')),
                'qr_path' => $qrPath,
                'qr_url' => $qrPath ? Storage::disk('public')->url($qrPath) : null,
                'is_active' => (bool) ($row['is_active'] ?? true),
            ];
        }

        return $channels;
    }

    /**
     * @param  array<int, array<string, mixed>>  $channels
     */
    public static function savePaymentChannels(array $channels): void
    {
        $normalized = [];
        foreach (array_values($channels) as $index => $row) {
            $qrPath = isset($row['qr_path']) && is_string($row['qr_path']) && $row['qr_path'] !== ''
                ? $row['qr_path']
                : null;

            $normalized[] = [
                'id' => (string) ($row['id'] ?? 'channel-'.$index),
                'label' => trim((string) ($row['label'] ?? 'Payment')) ?: 'Payment',
                'account_name' => trim((string) ($row['account_name'] ?? '')),
                'account_number' => trim((string) ($row['account_number'] ?? '')),
                'instructions' => trim((string) ($row['instructions'] ?? '')),
                'qr_path' => $qrPath,
                'is_active' => (bool) ($row['is_active'] ?? true),
            ];
        }

        self::setValue('payment_channels', json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $primary = collect($normalized)->firstWhere('id', 'gcash') ?? ($normalized[0] ?? null);
        if (is_array($primary)) {
            self::setValue('gcash_account_name', $primary['account_name']);
            self::setValue('gcash_account_number', $primary['account_number']);
            self::setValue('gcash_instructions', $primary['instructions']);
        }
    }
}
