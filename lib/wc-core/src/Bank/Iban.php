<?php

declare(strict_types=1);

namespace Shaim\BankwireQr\WcCore\Bank;

use InvalidArgumentException;

/**
 * IBAN helpers, including Czech account-number -> IBAN conversion.
 *
 * Shared CZ banking primitive: used now by the bankwire/QR gateway, later by
 * the bank-payment-pairing modules (Fio/CSOB/KB/...). This kind of reusable
 * depth is exactly where the suite beats the WooCommerce incumbents.
 */
final class Iban
{
    /**
     * Build a Czech IBAN from a domestic account number and bank code.
     *
     * @param string $account  "prefix-number" or "number" (non-digits ignored)
     * @param string $bankCode 4-digit bank code, e.g. "0800"
     */
    public static function fromCzechAccount(string $account, string $bankCode): string
    {
        $prefix = '0';
        $number = $account;

        if (strpos($account, '-') !== false) {
            [$prefix, $number] = explode('-', $account, 2);
        }

        $prefix = self::digits($prefix);
        $number = self::digits($number);
        $bank   = self::digits($bankCode);

        if ($number === '' || $bank === '') {
            throw new InvalidArgumentException('Invalid Czech account number or bank code.');
        }

        // CZ BBAN bounds: number max 10 digits, prefix max 6, bank code 4. Longer
        // input would produce a structurally invalid "CZ" IBAN (must be exactly 24
        // chars) that mod97-validates but banks/SPAYD apps reject at the customer.
        if (strlen($number) > 10 || strlen($prefix) > 6 || strlen($bank) > 4) {
            throw new InvalidArgumentException('Invalid Czech account number or bank code.');
        }

        $bban = str_pad($bank, 4, '0', STR_PAD_LEFT)
            . str_pad($prefix, 6, '0', STR_PAD_LEFT)
            . str_pad($number, 10, '0', STR_PAD_LEFT);

        $check = self::checkDigits($bban, 'CZ');

        return 'CZ' . $check . $bban;
    }

    public static function isValid(string $iban): bool
    {
        $iban = strtoupper(preg_replace('/\s+/', '', $iban) ?? '');

        if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{1,30}$/', $iban)) {
            return false;
        }

        // Move the first four chars to the end, then mod 97 must equal 1.
        $rearranged = substr($iban, 4) . substr($iban, 0, 4);

        return self::mod97($rearranged) === 1;
    }

    public static function format(string $iban): string
    {
        $iban = strtoupper(preg_replace('/\s+/', '', $iban) ?? '');

        return trim(chunk_split($iban, 4, ' '));
    }

    private static function checkDigits(string $bban, string $country): string
    {
        $remainder = self::mod97($bban . $country . '00');

        return str_pad((string) (98 - $remainder), 2, '0', STR_PAD_LEFT);
    }

    /**
     * ISO 7064 mod-97-10 over an alphanumeric string (letters -> A=10..Z=35),
     * computed in 7-digit chunks so it never overflows a 64-bit int.
     */
    private static function mod97(string $input): int
    {
        $numeric = '';

        foreach (str_split(strtoupper($input)) as $char) {
            $numeric .= ctype_alpha($char) ? (string) (ord($char) - 55) : $char;
        }

        $mod = 0;
        foreach (str_split($numeric, 7) as $chunk) {
            $mod = ((int) ((string) $mod . $chunk)) % 97;
        }

        return $mod;
    }

    private static function digits(string $value): string
    {
        return preg_replace('/\D/', '', $value) ?? '';
    }
}
