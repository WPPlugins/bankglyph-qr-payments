<?php

declare(strict_types=1);

namespace Shaim\BankwireQr\WcCore;

/**
 * Kanonicky, solo-safe helper pro prepocty men.
 *
 * Ceny (perUnit) bere z marzovych kurzu modulu Cnb - pocet jednotek meny za
 * 1 jednotku zakladni meny e-shopu, stejne jako ceny na webu. Doklady
 * a ucetni exporty (perUnitOn) prevadeji cistym kurzem CNB/ECB bez marze
 * (ZDPH par. 4 odst. 8): k datu z historie modulu Cnb, jinak aktualnim
 * kurzem z raw mapy "CZK za jednotku meny" v option shaim_kurz_cnb_rates.
 * Ta je i fallbackem perUnit() pro starsi instalace bez marzovych kurzu.
 *
 * WC-core je bundlovan v kazdem solo pluginu, takze tento helper je vzdy
 * dostupny bez zavislosti na treti class (Cnb::class atd.).
 */
final class ExchangeRate
{
    private const OPTION = 'shaim_kurz_cnb_rates';

    private const OPTION_ALL_FROM_BASE = 'shaim_kurz_cnb_all_from_base';

    private const OPTION_BASE = 'shaim_kurz_cnb_base';

    /**
     * Tabulka denni historie kurzu, kterou plni modul Cnb (History::record()).
     * Nazev je literal ze stejneho duvodu jako nazvy option vyse - solo build
     * prejmenovava jmenne prostory, ne retezce, takze na tabulku dosahne kazdy
     * plugin bez zavislosti na tride modulu Cnb.
     */
    private const HISTORY_TABLE = 'shaim_kurz_cnb_history';

    /** @var array<string,array<string,float>> kurzy k datu, memo v ramci requestu */
    private static array $historyCache = [];

    /** Tabulka historie neexistuje (instalace bez modulu Cnb) - dal se na ni neptame. */
    private static bool $historyUnavailable = false;

    /**
     * Vraci pocet jednotek cilove meny za 1 jednotku zdrojove meny.
     * Priklad: perUnit('EUR', 'CZK') => 25.40.
     *
     * Aktualni kurz pro ceny (feedy, poplatky, limity): marze je uz obsazena
     * v kurzech vuci zakladni mene a aplikuje se pred vypoctem krizoveho
     * kurzu. Doklad prevadi perUnitOn(). Neznamy kurz vraci 0.0.
     */
    public static function perUnit(string $from, string $to = 'CZK'): float
    {
        $from = strtoupper(trim($from));
        $to = strtoupper(trim($to));
        $rate = 0.0;

        if ($from !== '' && $to !== '') {
            if ($from === $to) {
                $rate = 1.0;
            } else {
                $rate = self::adjustedRate($from, $to);
                if ($rate <= 0.0) {
                    $rate = self::legacyRate($from, $to);
                }
            }
        }

        /**
         * Filtruje pocet jednotek cilove meny za 1 jednotku zdrojove meny.
         *
         * @param float  $rate Vypocteny kurz; 0.0 kdyz kurz neni znamy.
         * @param string $from ISO kod zdrojove meny.
         * @param string $to   ISO kod cilove meny.
         */
        if (function_exists('apply_filters')) {
            return (float) \apply_filters('shaim_wc_exchange_rate_per_unit', $rate, $from, $to);
        }

        return $rate;
    }

    /**
     * Prepocitava WOOCS i ceny v kosiku? V rezimu vice men ano a aktualni mena je skutecna mena kosiku.
     * Jinak WOOCS jen zobrazuje prepoctene ceny a kosik zustava v zakladni mene obchodu.
     */
    public static function woocsConvertsCart(): bool
    {
        global $WOOCS;

        return is_object($WOOCS) && !empty($WOOCS->is_multiple_allowed);
    }

    /**
     * Jednotek aktualni meny WOOCS za 1 jednotku zakladni meny obchodu, pro castky zadane v zakladni mene.
     * 1.0 bez WOOCS a kdyz kosik zustava v zakladni mene. Stejny vypocet jako WOOCS::woocs_exchange_value().
     */
    public static function woocsRate(): float
    {
        global $WOOCS;

        return self::woocsConvertsCart() ? (float) $WOOCS->get_currencies()[$WOOCS->current_currency]['rate'] : 1.0;
    }

    /**
     * Pocet jednotek meny feedu $to za 1 jednotku zakladni meny $from. Zakaznik z odkazu s menou vidi na strance cenu
     * pocitanou kurzem WOOCS, ne CNB, i bez rezimu vice men (tam v zakladni mene zustava jen pokladna), takze feed pocita
     * stejne. Bez WOOCS a kdyz WOOCS menu nema nebo ma bez kurzu, perUnit().
     */
    public static function feedRate(string $from, string $to): float
    {
        global $WOOCS;
        $rate = is_object($WOOCS) && method_exists($WOOCS, 'get_currencies') ? (float) ($WOOCS->get_currencies()[$to]['rate'] ?? 0.0) : 0.0;

        return $rate > 0.0 ? $rate : self::perUnit($from, $to);
    }

    /**
     * Prepne WOOCS jen pro tento beh na zakladni menu obchodu, do uloziste navstevnika se nezapisuje.
     *
     * @return string|null puvodni mena pro restoreWoocs(), null = nebylo co prepinat
     */
    public static function forceWoocsDefault(): ?string
    {
        global $WOOCS;
        if (!is_object($WOOCS) || !isset($WOOCS->current_currency, $WOOCS->default_currency)) {
            return null;
        }
        $previous = (string) $WOOCS->current_currency;
        $WOOCS->current_currency = $WOOCS->default_currency;

        return $previous;
    }

    public static function restoreWoocs(?string $currency): void
    {
        global $WOOCS;
        if ($currency !== null && is_object($WOOCS) && isset($WOOCS->current_currency)) {
            $WOOCS->current_currency = $currency;
        }
    }

    /**
     * Vraci kolik CZK odpovida 1 jednotce $currency.
     * Priklad: czkPerUnit('EUR') => 25.40
     *
     * @param string $currency ISO kod cizi meny (napr. 'EUR', 'USD').
     * @param string $base     ISO kod domaci meny (vychozi 'CZK').
     * @return float Kladna hodnota = kurz; 0.0 = kurz neznamy.
     */
    public static function czkPerUnit(string $currency, string $base = 'CZK'): float
    {
        return self::perUnit($currency, $base);
    }

    /**
     * Kurz pro doklady a ucetni exporty: cisty kurz CNB/ECB bez marze
     * z nastaveni modulu Cnb, platny K DANEMU DNI. Doklad k objednavce musi
     * pouzit kurz z okamziku objednavky, ne kurz ze dne, kdy se doklad
     * vystavuje - jinak se kazda faktura v cizi mene preceni. Marze patri jen
     * cenam (perUnit()); v dokladu by DPH v Kc prepocetla jinym kurzem, nez
     * pripousti ZDPH par. 4 odst. 8 (audit 2026-10-24, OTH-B-01).
     *
     * Zdrojem je denni historie modulu Cnb ("kolik jednotek meny za 1 jednotku
     * zakladni meny", bez marze). Kdyz pro dany den zaznam neni (starsi
     * objednavka nez historie, chybejici modul Cnb) nebo datum chybi, vraci se
     * aktualni cisty kurz z option shaim_kurz_cnb_rates.
     *
     * @param string $from ISO kod zdrojove meny
     * @param string $to   ISO kod cilove meny
     * @param string $date datum Y-m-d; prazdne = aktualni kurz
     *
     * @return float Kladna hodnota = kurz; 0.0 = kurz neznamy.
     */
    public static function perUnitOn(string $from, string $to, string $date): float
    {
        $from = strtoupper(trim($from));
        $to = strtoupper(trim($to));
        $date = trim($date);
        $rate = 0.0;

        if ($from !== '' && $to !== '') {
            if ($from === $to) {
                $rate = 1.0;
            } else {
                $rate = $date !== '' ? self::historicRate($from, $to, $date) : 0.0;
                if ($rate <= 0.0) {
                    $rate = self::legacyRate($from, $to);
                }
            }
        }

        // Stejny dokumentovany filtr jako u perUnit() - prepis kurzu na e-shopu
        // musi platit i pro doklady.
        if (function_exists('apply_filters')) {
            return (float) \apply_filters('shaim_wc_exchange_rate_per_unit', $rate, $from, $to);
        }

        return $rate;
    }

    /**
     * Vraci kolik CZK odpovidalo 1 jednotce $currency k danemu dni.
     *
     * @param string $currency ISO kod cizi meny (napr. 'EUR', 'USD')
     * @param string $date     datum Y-m-d; prazdne = aktualni kurz
     * @param string $base     ISO kod domaci meny (vychozi 'CZK')
     *
     * @return float Kladna hodnota = kurz; 0.0 = kurz neznamy.
     */
    public static function czkPerUnitOn(string $currency, string $date, string $base = 'CZK'): float
    {
        return self::perUnitOn($currency, $base, $date);
    }

    private static function adjustedRate(string $from, string $to): float
    {
        $base = strtoupper(trim((string) get_option(self::OPTION_BASE, '')));
        $rates = (array) get_option(self::OPTION_ALL_FROM_BASE, []);
        if ($base === '' || $rates === []) {
            return 0.0;
        }

        $fromBase = $from === $base ? 1.0 : (float) ($rates[$from] ?? 0.0);
        $toBase = $to === $base ? 1.0 : (float) ($rates[$to] ?? 0.0);
        if ($fromBase <= 0.0 || $toBase <= 0.0) {
            return 0.0;
        }

        return $toBase / $fromBase;
    }

    /**
     * @param string $from ISO kod zdrojove meny
     * @param string $to   ISO kod cilove meny
     * @param string $date datum Y-m-d
     *
     * @return float 0.0 = pro dany den kurz neznamy
     */
    private static function historicRate(string $from, string $to, string $date): float
    {
        $rates = self::historicRates($date);
        if ($rates === []) {
            return 0.0;
        }

        $base = strtoupper(trim((string) get_option(self::OPTION_BASE, '')));
        if ($base === '') {
            return 0.0;
        }

        $fromBase = $from === $base ? 1.0 : (float) ($rates[$from] ?? 0.0);
        $toBase = $to === $base ? 1.0 : (float) ($rates[$to] ?? 0.0);
        if ($fromBase <= 0.0 || $toBase <= 0.0) {
            return 0.0;
        }

        return $toBase / $fromBase;
    }

    /**
     * Kurzy vsech men k danemu dni - pro kazdou menu nejblizsi starsi nebo
     * rovny zaznam (kdyz se v dany den listek nezverejnil, plati posledni znamy).
     *
     * @param string $date datum Y-m-d
     *
     * @return array<string,float>
     */
    private static function historicRates(string $date): array
    {
        if (self::$historyUnavailable) {
            return [];
        }

        if (isset(self::$historyCache[$date])) {
            return self::$historyCache[$date];
        }

        global $wpdb;
        if (!$wpdb instanceof \wpdb) {
            return [];
        }

        $table = $wpdb->prefix . self::HISTORY_TABLE;

        // Tabulku zaklada az modul Cnb. Bez nej dotaz skonci chybou, kterou
        // potlacime a uz se neopakuje - jinak by kazdy doklad hlasil chybu SQL.
        $suppressed = $wpdb->suppress_errors(true);
        // Nazev tabulky jde do prepare() jako %i (identifier, WP 6.2+), takze cely dotaz
        // zustava literalni retezec - jinak ho staticka analyza pravem hlasi jako
        // slozeny z promennych a nelze u nej dokazat, ze v nem neni cizi vstup.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT h.currency AS currency, h.rate AS rate
                 FROM %i h
                 INNER JOIN (
                     SELECT currency, MAX(rate_date) AS max_date
                     FROM %i
                     WHERE rate_date <= %s
                     GROUP BY currency
                 ) latest
                 ON latest.currency = h.currency AND latest.max_date = h.rate_date',
                $table,
                $table,
                $date
            ),
            ARRAY_A
        );
        $failed = (string) $wpdb->last_error !== '';
        $wpdb->suppress_errors($suppressed);

        if ($failed) {
            self::$historyUnavailable = true;

            return [];
        }

        $result = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                $code = strtoupper((string) ($row['currency'] ?? ''));
                $rate = (float) ($row['rate'] ?? 0.0);
                if ($code !== '' && $rate > 0.0) {
                    $result[$code] = $rate;
                }
            }
        }

        self::$historyCache[$date] = $result;

        return $result;
    }

    /**
     * Aktualni cisty kurz zdroje bez marze z mapy "CZK za jednotku meny"
     * (option shaim_kurz_cnb_rates plni modul Cnb pri kazdem stazeni listku).
     *
     * @param string $from ISO kod zdrojove meny
     * @param string $to   ISO kod cilove meny
     *
     * @return float 0.0 = kurz neznamy
     */
    private static function legacyRate(string $from, string $to): float
    {
        $rates = (array) get_option(self::OPTION, []);
        $fromCzk = $from === 'CZK' ? 1.0 : (float) ($rates[$from] ?? 0.0);
        $toCzk = $to === 'CZK' ? 1.0 : (float) ($rates[$to] ?? 0.0);
        if ($fromCzk <= 0.0 || $toCzk <= 0.0) {
            return 0.0;
        }

        return $fromCzk / $toCzk;
    }
}
