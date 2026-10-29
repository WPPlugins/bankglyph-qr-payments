<?php

declare(strict_types=1);

namespace Shaim\BankwireQr\WcCore\Payment;

use DateTimeInterface;
use Shaim\BankwireQr\WcCore\VariableSymbol;

/**
 * Builder for the Czech "QR Platba" / SPAYD payload (Short Payment Descriptor).
 *
 * Format: SPD*1.0*ACC:<IBAN[+BIC]>*AM:<amount>*CC:<currency>*X-VS:<vs>*MSG:<text>
 * Fields are separated by "*", so "*" is stripped from all values.
 *
 * The same payload is scannable by Czech and Slovak banking apps; this is the
 * core piece of value the generic "bank transfer" method does not provide.
 */
final class Spayd
{
    /** @var array<string,string> */
    private array $fields = [];

    public function __construct(string $iban, ?string $bic = null)
    {
        $account = strtoupper(preg_replace('/\s+/', '', $iban) ?? '');
        if ($bic !== null && $bic !== '') {
            $account .= '+' . strtoupper(preg_replace('/\s+/', '', $bic) ?? '');
        }

        $this->fields['ACC'] = $this->clean($account);
    }

    public function amount(float $amount): self
    {
        $this->fields['AM'] = number_format($amount, 2, '.', '');

        return $this;
    }

    public function currency(string $currency): self
    {
        $this->fields['CC'] = strtoupper($this->clean($currency));

        return $this;
    }

    public function variableSymbol(string $vs): self
    {
        $vs = VariableSymbol::exact($vs);
        unset($this->fields['X-VS']);
        if ($vs !== '') {
            $this->fields['X-VS'] = $vs;
        }

        return $this;
    }

    public function constantSymbol(string $ks): self
    {
        $ks = preg_replace('/\D/', '', $ks) ?? '';
        if ($ks !== '') {
            $this->fields['X-KS'] = substr($ks, 0, 10);
        }

        return $this;
    }

    public function specificSymbol(string $ss): self
    {
        $ss = preg_replace('/\D/', '', $ss) ?? '';
        if ($ss !== '') {
            $this->fields['X-SS'] = substr($ss, 0, 10);
        }

        return $this;
    }

    /**
     * @param string $name
     *
     * @return self
     */
    public function recipientName(string $name): self
    {
        // 2026-10-24 - jmeno prijemce (RN, nejvys 35 znaku) ukaze bankovni aplikace u platby, ne jen cislo uctu (DRIFT-PAY-15, PS shaim_bankwire)
        $name = trim(substr($this->clean($this->transliterate(trim($name))), 0, 35));
        unset($this->fields['RN']);
        if ($name !== '') {
            $this->fields['RN'] = $name;
        }

        return $this;
    }

    public function message(string $message): self
    {
        $message = $this->transliterate($message);
        $message = $this->clean($message);
        if ($message !== '') {
            $this->fields['MSG'] = substr($message, 0, 60);
        }

        return $this;
    }

    public function dueDate(DateTimeInterface $date): self
    {
        $this->fields['DT'] = $date->format('Ymd');

        return $this;
    }

    public function toString(): string
    {
        $parts = ['SPD', '1.0'];

        foreach ($this->fields as $key => $value) {
            if ($value !== '') {
                $parts[] = $key . ':' . $value;
            }
        }

        return implode('*', $parts);
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    private function clean(string $value): string
    {
        return str_replace('*', '', $value);
    }

    private function transliterate(string $value): string
    {
        if (function_exists('transliterator_transliterate')) {
            $out = transliterator_transliterate('Any-Latin; Latin-ASCII', $value);
            if (is_string($out)) {
                return $out;
            }
        }

        if (function_exists('remove_accents')) {
            return remove_accents($value);
        }

        return $value;
    }
}
