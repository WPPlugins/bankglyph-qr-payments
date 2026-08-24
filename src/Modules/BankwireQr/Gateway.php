<?php

declare(strict_types=1);

namespace Shaim\BankwireQr\WcSuite\Modules\BankwireQr;

use Shaim\BankwireQr\WcCore\Bank\Iban;
use Shaim\BankwireQr\WcCore\Payment\Gateway as BaseGateway;
use Shaim\BankwireQr\WcCore\Payment\QrRenderer;
use Shaim\BankwireQr\WcCore\Payment\Spayd;
use Throwable;
use WC_Order;

/**
 * Bank transfer gateway that shows a CZ/SK QR payment code on the order-received
 * page and in the order e-mail. Accepts either a full IBAN or a Czech account
 * number + bank code (converted to IBAN via the shared core helper).
 *
 * Per-currency accounts: CZK uses the primary account settings; any other
 * currency uses eur_iban/eur_bic when filled, otherwise falls back to primary.
 *
 * SK pay-by-square: when the resolved IBAN starts with "SK" the QR payload is
 * fetched from api.qrgenerator.sk (same endpoint as the PS module) and embedded
 * as a base-64 PNG data URI. Czech SPAYD is generated locally via the Spayd
 * core class and rendered with QrRenderer::svg(). The distinction is purely
 * IBAN-prefix-based -- no separate "CZ/SK mode" setting needed.
 *
 * Discount: registered via SurchargeFee with a negative amount so the cart
 * totals update live on the checkout page.
 */
class Gateway extends BaseGateway
{
    private static bool $displayHooksRegistered = false;

    public function __construct()
    {
        $this->id                 = 'shaim_bankwire';
        $this->method_title       = __('Shaim - Bankovni prevod + QR', 'bankglyph-qr-payments');
        $this->method_description = __('Platba prevodem se zobrazenim QR platby (CZ QR Platba / SK Pay by square).', 'bankglyph-qr-payments');
        $this->has_fields         = false;
        $this->supports           = ['products'];

        $this->init_form_fields();
        $this->init_settings();

        $this->title       = (string) $this->get_option('title');
        $this->description  = (string) $this->get_option('description');
        $this->enabled     = (string) $this->get_option('enabled');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        if (!self::$displayHooksRegistered) {
            add_action('woocommerce_thankyou_' . $this->id, [$this, 'renderQrOnThankyou']);
            add_action('woocommerce_email_before_order_table', [$this, 'renderQrInEmail'], 20, 4);
            self::$displayHooksRegistered = true;
        }
    }

    public function init_form_fields(): void
    {
        // Dopocitany IBAN z jiz ulozeneho cisla uctu (cteme primo WP option, protoze
        // init_settings() jeste nemusi byt hotove). Slouzi jako "generator IBANu"
        // primo v adminu + ubezpeci uzivatele, ze zadane cislo uctu modul bere.
        $saved   = get_option('woocommerce_' . $this->id . '_settings', []);
        $account = is_array($saved) ? trim((string) ($saved['cz_account'] ?? '')) : '';
        $bank    = is_array($saved) ? trim((string) ($saved['cz_bank'] ?? '')) : '';
        $czHint  = '';
        if ($account !== '' && $bank !== '') {
            try {
                $czHint = sprintf(
                    /* translators: %s = vypocteny IBAN */
                    __('Z tohoto uctu se sestavi IBAN: %s', 'bankglyph-qr-payments'),
                    Iban::format(Iban::fromCzechAccount($account, $bank))
                );
            } catch (Throwable $e) {
                $czHint = __('Cislo uctu nebo kod banky neni platne - IBAN nelze sestavit.', 'bankglyph-qr-payments');
            }
        }

        $this->form_fields = [
            'enabled' => [
                'title'   => __('Zapnuto', 'bankglyph-qr-payments'),
                'type'    => 'checkbox',
                'label'   => __('Povolit platbu prevodem s QR kodem', 'bankglyph-qr-payments'),
                'default' => 'no',
            ],
            'title' => [
                'title'   => __('Nazev v pokladne', 'bankglyph-qr-payments'),
                'type'    => 'text',
                'default' => __('Bankovni prevod (QR platba)', 'bankglyph-qr-payments'),
            ],
            'description' => [
                'title'   => __('Popis v pokladne', 'bankglyph-qr-payments'),
                'type'    => 'textarea',
                'default' => __('Zaplatte prevodem nebo nascanovanim QR kodu. Udaje najdete po dokonceni objednavky a v e-mailu.', 'bankglyph-qr-payments'),
            ],
            'iban' => [
                'title'       => __('IBAN', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'placeholder' => 'CZ65 0800 0000 1920 0014 5399',
                'desc_tip'    => false,
                'description' => __('Hlavni ucet pro CZK. Nechate-li prazdne, IBAN se sestavi z cisla uctu a kodu banky nize.', 'bankglyph-qr-payments'),
            ],
            'cz_account' => [
                'title'       => __('Cislo uctu (CZ)', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'placeholder' => '19-2000145399',
                'desc_tip'    => true,
                'description' => __('Pouzije se, jen kdyz je pole IBAN vyse prazdne. Zadejte spolu s kodem banky.', 'bankglyph-qr-payments'),
            ],
            'cz_bank' => [
                'title'       => __('Kod banky (CZ)', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'placeholder' => '0800',
                'desc_tip'    => false,
                'description' => $czHint,
            ],
            'bic' => [
                'title'   => __('BIC / SWIFT (volitelne)', 'bankglyph-qr-payments'),
                'type'    => 'text',
                'default' => '',
            ],
            'eur_iban' => [
                'title'       => __('IBAN pro cizi menu (napr. EUR / SK)', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'placeholder' => 'SK00 0000 0000 0000 0000 0000',
                'desc_tip'    => true,
                'description' => __('Pouzije se pro QR/platebni udaje, kdyz objednavka neni v CZK. SK IBAN = automaticky Pay by square QR. Prazdne = pouzije se hlavni ucet.', 'bankglyph-qr-payments'),
            ],
            'eur_bic' => [
                'title'       => __('BIC / SWIFT pro cizi menu (volitelne)', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'default'     => '',
                'desc_tip'    => true,
                'description' => __('Pouzije se jen pri cizi mene spolu s IBAN pro cizi menu.', 'bankglyph-qr-payments'),
            ],
            'vs_source' => [
                'title'   => __('Variabilni symbol', 'bankglyph-qr-payments'),
                'type'    => 'select',
                'options' => [
                    'order_number' => __('Cislo objednavky', 'bankglyph-qr-payments'),
                    'order_id'     => __('ID objednavky', 'bankglyph-qr-payments'),
                ],
                'default' => 'order_number',
            ],
            'message' => [
                'title'       => __('Zprava pro prijemce', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'default'     => __('Objednavka {order_number}', 'bankglyph-qr-payments'),
                'desc_tip'    => true,
                'description' => __('{order_number} se nahradi cislem objednavky.', 'bankglyph-qr-payments'),
            ],
            'discount_fixed' => [
                'title'       => __('Sleva za platbu prevodem - pevna castka', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'default'     => '0',
                'desc_tip'    => true,
                'description' => __('Slevy jsou zaporne, zadejte cislo bez minusu (napr. 20). Pouzije se jako sleva = zaporny priplatek. 0 = zadna.', 'bankglyph-qr-payments'),
            ],
            'discount_percent' => [
                'title'       => __('Sleva za platbu prevodem - procenta', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'default'     => '0',
                'desc_tip'    => true,
                'description' => __('Procenta z mezisouctu kosiku (bez dopravy). 0 = zadna. Kombinuje se s pevnou castkou.', 'bankglyph-qr-payments'),
            ],
        ];
    }

    public function discountFixed(): float
    {
        return abs((float) str_replace(',', '.', (string) $this->get_option('discount_fixed')));
    }

    public function discountPercent(): float
    {
        return abs((float) str_replace(',', '.', (string) $this->get_option('discount_percent')));
    }

    /**
     * Vraci zapornou castku pro SurchargeFee (sleva = zaporny priplatek).
     * Zaokrouhluje na 2 des. mista; vraci 0.0 kdyz zadna sleva neni.
     *
     * @param \WC_Cart $cart
     */
    public function calculateDiscount($cart): float
    {
        $fixed   = $this->discountFixed();
        $percent = $this->discountPercent();

        if ($fixed <= 0.0 && $percent <= 0.0) {
            return 0.0;
        }

        $base     = (float) $cart->get_subtotal();
        $discount = $fixed + ($base * $percent / 100);

        return -round($discount, 2); // zaporny = sleva
    }

    /**
     * @param int $order_id
     * @return array{result:string,redirect:string}
     */
    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return ['result' => 'failure', 'redirect' => ''];
        }

        return $this->completeOffline($order, 'on-hold', __('Ceka na platbu prevodem.', 'bankglyph-qr-payments'));
    }

    /**
     * @param int $order_id
     */
    public function renderQrOnThankyou($order_id): void
    {
        $order = wc_get_order($order_id);
        if ($order instanceof WC_Order) {
            echo $this->qrHtml($order); // phpcs:ignore WordPress.Security.EscapeOutput -- trusted SVG/PNG + escaped fields
        }
    }

    /**
     * @param WC_Order $order
     * @param bool     $sent_to_admin
     * @param bool     $plain_text
     * @param mixed    $email
     */
    public function renderQrInEmail($order, $sent_to_admin, $plain_text, $email): void
    {
        if ($plain_text || !$order instanceof WC_Order) {
            return;
        }

        if ($order->get_payment_method() !== $this->id) {
            return;
        }

        // QR jen v e-mailech, kde se jeste ceka platba (ne v dokoncene/zrusene/vracene).
        $emailId = is_object($email) && isset($email->id) ? (string) $email->id : '';
        $allowed = ['new_order', 'customer_on_hold_order', 'customer_invoice'];
        if ($emailId !== '' && !in_array($emailId, $allowed, true)) {
            return;
        }

        echo $this->qrHtml($order); // phpcs:ignore WordPress.Security.EscapeOutput -- trusted SVG/PNG + escaped fields
    }

    /**
     * Vrati IBAN pro danou menu. Pro cizi menu (jine nez CZK) pouzije ucet
     * `eur_iban`, je-li vyplneny; jinak spadne na hlavni (CZK) ucet -> zpetne
     * kompatibilni chovani.
     */
    private function resolveIban(string $currency = 'CZK'): string
    {
        if ($currency !== 'CZK') {
            $eurIban = strtoupper(preg_replace('/\s+/', '', (string) $this->get_option('eur_iban')) ?? '');
            if ($eurIban !== '') {
                return $eurIban;
            }
            // prazdne eur_iban -> fallback na hlavni ucet (chovani jako dnes)
        }

        // Hlavni (CZK) ucet: prednost ma rucne zadany IBAN; je-li prazdny, sestavi
        // se z cisla uctu + kodu banky (CZ). Zadny skryty prepinac rezimu -
        // rozhoduje proste to, co je vyplnene (oboji vyplnene = IBAN vyhrava).
        $iban = strtoupper(preg_replace('/\s+/', '', (string) $this->get_option('iban')) ?? '');
        if ($iban !== '') {
            return $iban;
        }

        $account = trim((string) $this->get_option('cz_account'));
        $bank    = trim((string) $this->get_option('cz_bank'));
        if ($account !== '' && $bank !== '') {
            try {
                return Iban::fromCzechAccount($account, $bank);
            } catch (Throwable $e) {
                return '';
            }
        }

        return '';
    }

    /**
     * Vrati BIC pro danou menu. Pro cizi menu pouzije `eur_bic`, je-li vyplneny
     * (a soucasne se pouziva `eur_iban`); jinak hlavni `bic`.
     */
    private function resolveBic(string $currency = 'CZK'): string
    {
        if ($currency !== 'CZK'
            && trim((string) $this->get_option('eur_iban')) !== ''
        ) {
            return trim((string) $this->get_option('eur_bic'));
        }

        return trim((string) $this->get_option('bic'));
    }

    private function variableSymbol(WC_Order $order): string
    {
        $orderId = substr(preg_replace('/\D/', '', (string) $order->get_id()) ?? '', 0, 10);
        if ($orderId === false) {
            $orderId = '';
        }
        if ($this->get_option('vs_source') === 'order_id') {
            return $orderId;
        }

        $vs = preg_replace('/\D/', '', (string) $order->get_order_number()) ?? '';

        return $vs !== '' && strlen($vs) <= 10 ? $vs : $orderId;
    }

    /**
     * Vraci true, pokud IBAN patri SK (Pay by square oblast).
     * Rozhodujeme jen podle prefixu IBAN - bez dalsiho nastaveni.
     */
    private function isSkIban(string $iban): bool
    {
        return strncmp(strtoupper(ltrim($iban)), 'SK', 2) === 0;
    }

    /**
     * Sestavi SPAYD string (CZ QR Platba) pres jadro Spayd.
     */
    private function buildSpayd(WC_Order $order): ?string
    {
        $currency = $order->get_currency();
        $iban     = $this->resolveIban($currency);
        if ($iban === '') {
            return null;
        }

        $bic     = $this->resolveBic($currency);
        $message = str_replace('{order_number}', $order->get_order_number(), (string) $this->get_option('message'));

        $spayd = (new Spayd($iban, $bic !== '' ? $bic : null))
            ->amount((float) $order->get_total())
            ->currency($order->get_currency())
            ->variableSymbol($this->variableSymbol($order))
            ->message($message);

        return $spayd->toString();
    }

    /**
     * SK QR jen jednou: uspesny vysledek (data URI) se ulozi do order meta, takze
     * se externi HTTP na api.qrgenerator.sk nevola opakovane pri kazdem renderu
     * dekovaci stranky / objednavkoveho e-mailu. Neuspech (chyba/timeout) se NEuklada
     * do order meta natrvalo, ale do kratke negativni cache (transient ~10 min) - po
     * dobu jeji platnosti se HTTP vubec nezkousi (zadne blokovani az do timeoutu),
     * po vyprseni se smi zkusit znovu.
     */
    private function cachedSkQrDataUri(WC_Order $order, string $iban, string $bic): string
    {
        $normalizedIban = strtoupper(preg_replace('/\s+/', '', $iban) ?? '');
        $amount         = number_format((float) $order->get_total(), 2, '.', '');
        $cacheContext   = hash('sha256', $normalizedIban . '|' . $amount);
        $cached         = (string) $order->get_meta('_shaim_bankwire_sk_qr');
        $cachedContext  = (string) $order->get_meta('_shaim_bankwire_sk_qr_context');
        if ($cached !== '' && $cachedContext === $cacheContext) {
            return $cached;
        }

        // Negativni cache: minuly pokus selhal -> nezkousime HTTP a hned vracime prazdno.
        $failKey = 'shaim_bankwireqr_skfail_' . $order->get_id() . '_' . $cacheContext;
        if (get_transient($failKey) !== false) {
            return '';
        }

        $dataUri = $this->buildSkQrDataUri($order, $iban, $bic);
        if ($dataUri !== '') {
            $order->update_meta_data('_shaim_bankwire_sk_qr', $dataUri);
            $order->update_meta_data('_shaim_bankwire_sk_qr_context', $cacheContext);
            $order->save();

            return $dataUri;
        }

        // Chyba/timeout - kratka negativni cache (NE do order meta natrvalo).
        set_transient($failKey, 1, 10 * MINUTE_IN_SECONDS);

        return '';
    }

    /**
     * Pro SK IBAN vola api.qrgenerator.sk pres WP HTTP API (wp_remote_get, ne curl
     * primo) a vraci base64 PNG data URI (stejna logika i parametry jako PS modul
     * shaim_bankwire / shaim_qr_code_sk.php). Vrati prazdny string pri chybe,
     * non-200 odpovedi nebo prazdnem tele.
     */
    private function buildSkQrDataUri(WC_Order $order, string $iban, string $bic): string
    {
        $vs      = $this->variableSymbol($order);
        $message = str_replace('{order_number}', $order->get_order_number(), (string) $this->get_option('message'));
        $params  = [
            'iban'               => $iban,
            'amount'             => number_format((float) $order->get_total(), 2, '.', ''),
            'currency'           => $order->get_currency(),
            'due_date'           => current_time('Y-m-d'),
            'vs'                 => $vs,
            'ss'                 => '',
            'cs'                 => '0',
            'payment_note'       => $message,
            'beneficiary_name'   => get_bloginfo('name'),
            'beneficiary_address1' => '',
            'beneficiary_address2' => '',
            'mode'               => 'full',
            'size'               => 180,
            'transparent'        => 'false',
        ];

        $url = 'https://api.qrgenerator.sk/by-square/pay/qr.png?' . http_build_query($params);

        // WP HTTP API misto syroveho curl - jednotny timeout 5 s a chybove stavy.
        $response = wp_remote_get($url, [
            'timeout'    => 5,
            'user-agent' => 'Mozilla/5.0 (compatible; bankglyph-qr-payments)',
        ]);

        if (is_wp_error($response)) {
            return '';
        }

        if ((int) wp_remote_retrieve_response_code($response) !== 200) {
            return '';
        }

        $png = (string) wp_remote_retrieve_body($response);
        if ($png === '') {
            return '';
        }

        return 'data:image/png;base64,' . base64_encode($png);
    }

    private function qrHtml(WC_Order $order): string
    {
        $currency = $order->get_currency();
        $iban     = $this->resolveIban($currency);
        if ($iban === '') {
            return '';
        }

        $bic = $this->resolveBic($currency);
        $vs  = $this->variableSymbol($order);

        // Rozhodujeme CZ SPAYD vs SK Pay by square dle IBAN prefixu
        if ($this->isSkIban($iban)) {
            $qrContent  = '';
            $qrDataUri  = $this->cachedSkQrDataUri($order, $iban, $bic);
            $isSvg      = false;
        } else {
            $payload    = $this->buildSpayd($order);
            $qrDataUri  = '';
            $qrContent  = ($payload !== null) ? QrRenderer::svg($payload, 5) : '';
            $isSvg      = true;
        }

        ob_start();
        ?>
        <div class="shaim-qr-payment" style="margin:16px 0;padding:16px;border:1px solid #e0e0e0;border-radius:8px;max-width:420px;">
            <h3 style="margin:0 0 8px;"><?php esc_html_e('Platebni udaje', 'bankglyph-qr-payments'); ?></h3>
            <p style="margin:0 0 4px;"><strong>IBAN:</strong> <?php echo esc_html(Iban::format($iban)); ?></p>
            <?php if ($bic !== '') : ?>
                <p style="margin:0 0 4px;"><strong>BIC/SWIFT:</strong> <?php echo esc_html($bic); ?></p>
            <?php endif; ?>
            <p style="margin:0 0 4px;"><strong><?php esc_html_e('Castka', 'bankglyph-qr-payments'); ?>:</strong> <?php echo wp_kses_post(wc_price($order->get_total(), ['currency' => $order->get_currency()])); ?></p>
            <p style="margin:0 0 8px;"><strong><?php esc_html_e('Variabilni symbol', 'bankglyph-qr-payments'); ?>:</strong> <?php echo esc_html($vs); ?></p>
            <?php if ($isSvg && $qrContent !== '') : ?>
                <div style="width:180px;height:180px;"><?php echo $qrContent; // phpcs:ignore WordPress.Security.EscapeOutput -- generated SVG from QR library?></div>
                <p style="margin:8px 0 0;font-size:12px;color:#777;"><?php esc_html_e('Nascanujte QR kod v bankovni aplikaci.', 'bankglyph-qr-payments'); ?></p>
            <?php elseif (!$isSvg && $qrDataUri !== '') : ?>
                <div style="width:180px;height:180px;"><img src="<?php echo esc_attr($qrDataUri); ?>" width="180" height="180" alt="<?php esc_attr_e('Pay by square', 'bankglyph-qr-payments'); ?>" style="width:180px;height:180px;" /></div>
                <p style="margin:8px 0 0;font-size:12px;color:#777;"><?php esc_html_e('Nascanujte QR kod (Pay by square) v bankovni aplikaci.', 'bankglyph-qr-payments'); ?></p>
            <?php elseif ($isSvg && !QrRenderer::isAvailable()) : ?>
                <p style="margin:0;font-size:12px;color:#777;"><?php esc_html_e('Pro zobrazeni QR kodu nainstalujte QR knihovnu (composer install).', 'bankglyph-qr-payments'); ?></p>
            <?php endif; ?>
        </div>
        <?php

        return (string) ob_get_clean();
    }
}
