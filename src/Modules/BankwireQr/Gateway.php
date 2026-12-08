<?php

declare(strict_types=1);

namespace Shaim\BankwireQr\WcSuite\Modules\BankwireQr;

use PHPMailer\PHPMailer\PHPMailer;
use Shaim\BankwireQr\WcCore\Bank\Iban;
use Shaim\BankwireQr\WcCore\ExchangeRate;
use Shaim\BankwireQr\WcCore\Payment\Gateway as BaseGateway;
use Shaim\BankwireQr\WcCore\Payment\QrRenderer;
use Shaim\BankwireQr\WcCore\Payment\Spayd;
use Shaim\BankwireQr\WcCore\Payment\SurchargeFee;
use Shaim\BankwireQr\WcCore\VariableSymbol;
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
 * E-mails link to a PNG stored in the shop uploads. CID remains a fallback when
 * uploads are unavailable; Brevo transactional mail does not support CID images.
 *
 * Discount: registered via SurchargeFee with a negative amount so the cart
 * totals update live on the checkout page.
 */
class Gateway extends BaseGateway
{
    private static bool $displayHooksRegistered = false;

    /** @var array<string,string> PNG QR kody pro e-maily tohoto requestu, klic = Content-ID */
    private static array $emailImages = [];

    /** @var string[] docasne PNG soubory prave odesilaneho e-mailu */
    private static array $emailImageFiles = [];

    public function __construct()
    {
        $this->id                 = 'shaim_bankwire';
        $this->method_title       = __('Shaim - Bank transfer + QR', 'bankglyph-qr-payments');
        $this->method_description = __('Payment by bank transfer with QR payment display (CZ QR Platba / SK Pay by square).', 'bankglyph-qr-payments');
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
            add_action('phpmailer_init', [self::class, 'embedEmailImages']);
            add_action('wp_mail_succeeded', [self::class, 'deleteEmailImageFiles'], 10, 0);
            add_action('wp_mail_failed', [self::class, 'deleteEmailImageFiles'], 10, 0);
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
                    __('This account builds the IBAN: %s', 'bankglyph-qr-payments'),
                    Iban::format(Iban::fromCzechAccount($account, $bank))
                );
            } catch (Throwable $e) {
                $czHint = __('Account number or bank code is not valid - IBAN cannot be built.', 'bankglyph-qr-payments');
            }
        }

        $this->form_fields = [
            'enabled' => [
                'title'   => __('Enabled', 'bankglyph-qr-payments'),
                'type'    => 'checkbox',
                'label'   => __('Enable bank transfer with QR code', 'bankglyph-qr-payments'),
                'default' => 'no',
            ],
            'title' => [
                'title'   => __('Title in checkout', 'bankglyph-qr-payments'),
                'type'    => 'text',
                'default' => __('Bank transfer (QR payment)', 'bankglyph-qr-payments'),
            ],
            'description' => [
                'title'   => __('Description in checkout', 'bankglyph-qr-payments'),
                'type'    => 'textarea',
                'default' => __('Pay by bank transfer or by scanning the QR code. You will find the payment details after placing the order and in the e-mail.', 'bankglyph-qr-payments'),
            ],
            'iban' => [
                'title'       => __('IBAN', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'placeholder' => 'CZ65 0800 0000 1920 0014 5399',
                'desc_tip'    => false,
                'description' => __('Main account for CZK. If left empty, the IBAN is built from the account number and bank code below.', 'bankglyph-qr-payments'),
            ],
            'cz_account' => [
                'title'       => __('Account number (CZ)', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'placeholder' => '19-2000145399',
                'desc_tip'    => true,
                'description' => __('Used only when the IBAN field above is empty. Enter together with the bank code.', 'bankglyph-qr-payments'),
            ],
            'cz_bank' => [
                'title'       => __('Bank code (CZ)', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'placeholder' => '0800',
                'desc_tip'    => false,
                'description' => $czHint,
            ],
            'bic' => [
                'title'   => __('BIC / SWIFT (optional)', 'bankglyph-qr-payments'),
                'type'    => 'text',
                'default' => '',
            ],
            'eur_iban' => [
                'title'       => __('IBAN for foreign currency (e.g. EUR / SK)', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'placeholder' => 'SK00 0000 0000 0000 0000 0000',
                'desc_tip'    => true,
                'description' => __('Used for QR/payment details when the order is not in CZK. SK IBAN = automatic Pay by square QR. Empty = main account is used.', 'bankglyph-qr-payments'),
            ],
            'eur_bic' => [
                'title'       => __('BIC / SWIFT for foreign currency (optional)', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'default'     => '',
                'desc_tip'    => true,
                'description' => __('Used only for foreign currency together with the foreign-currency IBAN.', 'bankglyph-qr-payments'),
            ],
            'currency_accounts' => [
                'title'       => __('Accounts by currency', 'bankglyph-qr-payments'),
                'type'        => 'textarea',
                'default'     => '',
                'description' => __('Optional, one line CURRENCY|IBAN|BIC. Empty will retain the current CZK/EUR settings.', 'bankglyph-qr-payments'),
            ],
            'creditor_name' => [
                'title'       => __('Recipient name for EPC QR', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'default'     => '',
                'description' => __('Mandatory only for European EPC QR.', 'bankglyph-qr-payments'),
            ],
            'qr_country_routing' => [
                'title'   => __('QR by customer\'s country', 'bankglyph-qr-payments'),
                'type'    => 'checkbox',
                'label'   => __('CZ = SPAYD, SK = Pay by square, other countries = EPC for EUR', 'bankglyph-qr-payments'),
                'default' => 'no',
            ],
            'vs_source' => [
                'title'       => __('Variable symbol', 'bankglyph-qr-payments'),
                'type'        => 'select',
                'options'     => [
                    'order_number'   => __('Order number', 'bankglyph-qr-payments'),
                    'order_id'       => __('Order ID', 'bankglyph-qr-payments'),
                    'invoice_number' => __('Invoice number', 'bankglyph-qr-payments'),
                ],
                'default'     => 'order_number',
                'description' => __('Invoice number is used only when the order already has an invoice the first time the payment details are shown, usually in the order e-mail: the invoice must be issued at the status set in Order status after selecting payment. With PDF Invoices & Packing Slips, the invoice must exist before the first order e-mail; an invoice created only as an attachment of that e-mail is too late. Otherwise the order number is used. Once shown, the symbol of the order does not change.', 'bankglyph-qr-payments'),
            ],
            'message' => [
                'title'       => __('Message to recipient', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'default'     => __('Order {order_number}', 'bankglyph-qr-payments'),
                'desc_tip'    => true,
                'description' => __('{order_number} will be replaced with the order number.', 'bankglyph-qr-payments'),
            ],
            'discount_fixed' => [
                'title'       => __('Bank transfer discount - fixed amount', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'default'     => '0',
                'desc_tip'    => true,
                'description' => __('Discounts are negative - enter the number without a minus sign (e.g. 20). Applied as a discount = negative surcharge. 0 = none.', 'bankglyph-qr-payments'),
            ],
            'discount_percent' => [
                'title'       => __('Bank transfer discount - percentage', 'bankglyph-qr-payments'),
                'type'        => 'text',
                'default'     => '0',
                'desc_tip'    => true,
                'description' => __('Percentage of cart subtotal (excluding shipping). 0 = none. Combined with fixed amount.', 'bankglyph-qr-payments'),
            ],
            'discount_min_total' => ['title' => __('Minimum order value for discount', 'bankglyph-qr-payments'), 'type' => 'text', 'default' => '0'],
            'discount_max_amount' => ['title' => __('Maximum discount amount', 'bankglyph-qr-payments'), 'type' => 'text', 'default' => '0'],
            'discount_excluded_roles' => ['title' => __('Roles without a discount', 'bankglyph-qr-payments'), 'type' => 'textarea', 'default' => '', 'description' => __('One slug per line.', 'bankglyph-qr-payments')],
            'order_status' => ['title' => __('Order status after selecting payment', 'bankglyph-qr-payments'), 'type' => 'select', 'options' => $this->orderStatusOptions(), 'default' => 'on-hold'],
        ];

        $this->form_fields = $this->parityFields($this->form_fields, false);
    }

    /**
     * 2026-11-04 - pevna castka je v zakladni mene obchodu, kosik v mene zakaznika. S WOOCS v rezimu vice men by jinak 20 Kc slo jako 20 EUR (RC-11).
     */
    public function discountFixed(): float
    {
        return abs((float) str_replace(',', '.', (string) $this->get_option('discount_fixed'))) * ExchangeRate::woocsRate();
    }

    public function discountPercent(): float
    {
        return abs((float) str_replace(',', '.', (string) $this->get_option('discount_percent')));
    }

    /**
     * Vraci zapornou castku vcetne DPH pro SurchargeFee (sleva = zaporny priplatek, zaklad dopocita SurchargeFee).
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
        // 2026-11-19 - Woo#215 (jako zaokrouhleni dobirky): prvni prepocet po zmene dopravy bezi s prevodem jeste v session;
        // sleva plati jen u dopravy, kde se prevod nabizi (pole Povolene dopravni metody brany, is_available())
        if (!$this->shippingMethodAllowed((string) $this->get_option('allowed_shipping_methods', ''))) {
            return 0.0;
        }

        // 2026-10-24 - sleva je vcetne DPH (PAY-C-06), procento proto z mezisouctu zbozi s DPH; minimum jako v PS proti
        // celkove castce s dopravou - get_total('edit') je v hooku poplatku 0, sleva s minimem by nikdy neplatila.
        $base     = (float) $cart->get_subtotal() + (float) $cart->get_subtotal_tax();
        $minimum = max(0.0, (float) str_replace(',', '.', (string) $this->get_option('discount_min_total', '0'))) * ExchangeRate::woocsRate();
        if ($minimum > 0.0 && SurchargeFee::cartTotal($cart) < $minimum) {
            return 0.0;
        }
        $excludedRoles = array_filter(array_map('sanitize_key', preg_split('/[\s,;]+/', (string) $this->get_option('discount_excluded_roles', '')) ?: []));
        if ($excludedRoles !== [] && function_exists('wp_get_current_user')) {
            $roles = (array) wp_get_current_user()->roles;
            if (array_intersect($roles, $excludedRoles) !== []) {
                return 0.0;
            }
        }
        $discount = $fixed + ($base * $percent / 100);
        $maximum = max(0.0, (float) str_replace(',', '.', (string) $this->get_option('discount_max_amount', '0'))) * ExchangeRate::woocsRate();
        if ($maximum > 0.0) {
            $discount = min($discount, $maximum);
        }
        $discount = min($discount, max(0.0, $base - 0.01));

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

        // Cislo faktury vznikne az zmenou stavu v completeOffline() (modul Faktura ji vystavuje na woocommerce_order_status_<stav>),
        // proto ho variableSymbol() zamrazi az pri prvnim pouziti: v e-mailu ze zmeny stavu, bez nej hned za completeOffline().
        if ($this->get_option('vs_source') !== 'invoice_number') {
            $order->update_meta_data('_shaim_bankwire_variable_symbol', $this->variableSymbol($order));
            $order->save();
        }

        $result = $this->completeOffline($order, $this->targetOrderStatus(), __('Awaiting bank transfer payment.', 'bankglyph-qr-payments'));
        $this->variableSymbol($order);

        return $result;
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

        echo $this->qrHtml($order, true); // phpcs:ignore WordPress.Security.EscapeOutput -- trusted SVG/PNG + escaped fields
    }

    /**
     * phpmailer_init: prilozi QR obrazky, na ktere odkazuje telo prave odesilaneho e-mailu.
     * PNG jde do PHPMaileru jako docasny soubor, ne jako retezec: odesilace pres API (FluentSMTP)
     * ctou kazdou prilohu jako soubor z cesty a nad binarnim retezcem spadnou. Kdyz se soubor
     * zapsat nepodari, e-mail odejde bez obrazku a platebni udaje v nem zustanou textem.
     *
     * @param mixed $phpmailer PHPMailer\PHPMailer\PHPMailer
     *
     * @return void
     */
    public static function embedEmailImages($phpmailer): void
    {
        if (!$phpmailer instanceof PHPMailer) {
            return;
        }

        foreach (self::$emailImages as $cid => $png) {
            $path = get_temp_dir() . $cid . '.png';
            if (strpos((string) $phpmailer->Body, 'cid:' . $cid) !== false && file_put_contents($path, $png) !== false) {
                self::$emailImageFiles[] = $path;
                $phpmailer->addEmbeddedImage($path, $cid, 'qr-platba.png', 'base64', 'image/png');
            }
        }
    }

    /**
     * wp_mail_succeeded, wp_mail_failed: smaze docasne PNG odeslaneho e-mailu. Dalsi e-mail tehoz
     * requestu (zakaznik i administrator) si je v embedEmailImages() zapise znovu.
     *
     * @return void
     */
    public static function deleteEmailImageFiles(): void
    {
        foreach (self::$emailImageFiles as $path) {
            wp_delete_file($path);
        }
        self::$emailImageFiles = [];
    }

    /**
     * PNG zustava v uploads i po odeslani, aby ho klient mohl nacist pozdeji. Nazev je
     * vazany na tajemstvi e-shopu, ne na verejne platebni udaje. Bez uploads zustane CID.
     *
     * @param string $dataUri
     *
     * @return string
     */
    private static function emailImageSrc(string $dataUri): string
    {
        $prefix = 'data:image/png;base64,';
        $png    = strncmp($dataUri, $prefix, strlen($prefix)) === 0 ? base64_decode(substr($dataUri, strlen($prefix)), true) : false;
        if ($png === false || $png === '') {
            return '';
        }

        $uploads = wp_upload_dir(null, false);
        if (empty($uploads['error'])) {
            $directory = $uploads['basedir'] . '/shaim-bankwire-qr';
            $filename = hash_hmac('sha256', $png, wp_salt('auth')) . '.png';
            $path = $directory . '/' . $filename;
            if (!is_file($path) && wp_mkdir_p($directory)) {
                if (!class_exists('WP_Filesystem_Direct')) {
                    require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
                    require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
                }
                $filesystem = new \WP_Filesystem_Direct(null);
                $temporary = tempnam($directory, 'qr-');
                if ($temporary !== false) {
                    if (file_put_contents($temporary, $png) === strlen($png)) {
                        // tempnam vytvori 0600; staticky obrazek musi precist take webovy server. Prava se berou
                        // z adresare jako pri nahravani do uploads; kdyz stat() selze, plati 0644 (vychozi prava
                        // souboru WordPressu) - z false['mode'] by vyslo chmod 0 a PNG by zustal navzdy necitelny.
                        $stat = stat($directory);
                        $mode = is_array($stat) ? $stat['mode'] & 0000666 : 0644;
                        chmod($temporary, $mode); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- WP_Filesystem_Direct::chmod skips changing 0600 to 0644.
                        $filesystem->move($temporary, $path);
                    }
                    if (is_file($temporary)) {
                        wp_delete_file($temporary);
                    }
                }
            }
            if (is_file($path)) {
                return $uploads['baseurl'] . '/shaim-bankwire-qr/' . $filename;
            }
        }

        $cid = 'shaim-bankwire-qr-' . substr(hash('sha256', $png), 0, 20);
        self::$emailImages[$cid] = $png;

        return 'cid:' . $cid;
    }

    /**
     * Vrati IBAN pro danou menu. Pro cizi menu (jine nez CZK) pouzije ucet
     * `eur_iban`, je-li vyplneny; jinak spadne na hlavni (CZK) ucet -> zpetne
     * kompatibilni chovani.
     */
    private function resolveIban(string $currency = 'CZK'): string
    {
        $account = $this->currencyAccount($currency);
        if ($account !== null) {
            return $account['iban'];
        }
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
        $account = $this->currencyAccount($currency);
        if ($account !== null) {
            return $account['bic'];
        }
        if ($currency !== 'CZK'
            && trim((string) $this->get_option('eur_iban')) !== ''
        ) {
            return trim((string) $this->get_option('eur_bic'));
        }

        return trim((string) $this->get_option('bic'));
    }

    private function variableSymbol(WC_Order $order): string
    {
        $stored = VariableSymbol::exact((string) $order->get_meta('_shaim_bankwire_variable_symbol'));
        if ($stored !== '') {
            return $stored;
        }

        if ($this->get_option('vs_source') === 'order_id') {
            return VariableSymbol::resolve((int) $order->get_id());
        }

        if ($this->get_option('vs_source') === 'invoice_number') {
            // 2026-11-05 - fakturu vystavuje modul Faktura (nebo PDF Invoices & Packing Slips) na vlastni instanci objednavky
            // a e-mail ze zmeny stavu dostava instanci z process_payment() bez jeji meta, proto se cislo cte z cerstve nactene
            // objednavky (poradi meta jako ucetni exporty). Symbol se zamrazi hned, takze faktura vystavena az pozdeji nezmeni
            // e-mail, QR, upominku ani parovani (parita PS shaim_bankwire 2.6.22).
            $fresh         = wc_get_order($order->get_id());
            $invoiceNumber = '';
            foreach (['_shaim_faktura_number', '_wcpdf_invoice_number'] as $metaKey) {
                $invoiceNumber = $fresh instanceof WC_Order ? trim((string) $fresh->get_meta($metaKey)) : '';
                if ($invoiceNumber !== '') {
                    break;
                }
            }
            $vs = VariableSymbol::resolve((int) $order->get_id(), $invoiceNumber, (string) $order->get_order_number());
            $order->update_meta_data('_shaim_bankwire_variable_symbol', $vs);
            $order->save();

            return $vs;
        }

        return VariableSymbol::resolve((int) $order->get_id(), (string) $order->get_order_number());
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
     * @param string $currency
     * @param string $iban
     *
     * @return bool
     */
    private function qrCurrencyMismatch(string $currency, string $iban): bool
    {
        // 2026-10-24 - QR jen v mene uctu: bez uctu zadaneho pro menu je ucet s ceskym IBANem korunovy a jiny eurovy, jinak by Kc sly na eurovy ucet (RCK-INV-100, jako faktura)
        $currency = strtoupper($currency);
        if ($this->currencyAccount($currency) !== null || ($currency !== 'CZK' && trim((string) $this->get_option('eur_iban')) !== '')) {
            return false;
        }

        return $currency !== (strncmp(strtoupper(ltrim($iban)), 'CZ', 2) === 0 ? 'CZK' : 'EUR');
    }

    /**
     * Sestavi SPAYD string (CZ QR Platba) pres jadro Spayd.
     */
    private function buildSpayd(WC_Order $order): ?string
    {
        $currency = $order->get_currency();
        $iban     = $this->resolveIban($currency);
        if ($iban === '' || $this->qrCurrencyMismatch($currency, $iban)) {
            return null;
        }

        $bic     = $this->resolveBic($currency);
        $message = str_replace('{order_number}', $order->get_order_number(), (string) $this->get_option('message'));

        $spayd = (new Spayd($iban, $bic !== '' ? $bic : null))
            ->amount((float) $order->get_total())
            ->currency($order->get_currency())
            ->recipientName((string) $this->get_option('creditor_name', ''))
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
        if ($this->qrCurrencyMismatch((string) $order->get_currency(), $iban)) {
            return '';
        }
        $normalizedIban = strtoupper(preg_replace('/\s+/', '', $iban) ?? '');
        $amount         = number_format((float) $order->get_total(), 2, '.', '');
        $vs             = $this->variableSymbol($order);
        $cacheContext   = hash('sha256', $normalizedIban . '|' . $amount . '|' . $vs);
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
        // 2026-10-24 - prijemce (BeneficiaryName, v PAY by square 1.2.0 povinny) je majitel uctu z pole Recipient name, ne
        // nazev webu (PAY-C-07; PS bu_owner, Forga ownerName). Nazev webu zustava jen obchodu, ktery jmeno nevyplnil.
        $beneficiary = trim((string) $this->get_option('creditor_name', ''));
        $params  = [
            'iban'               => $iban,
            'amount'             => number_format((float) $order->get_total(), 2, '.', ''),
            'currency'           => $order->get_currency(),
            'due_date'           => current_time('Y-m-d'),
            'vs'                 => $vs,
            'ss'                 => '',
            'cs'                 => '0',
            'payment_note'       => $message,
            'beneficiary_name'   => $beneficiary !== '' ? $beneficiary : get_bloginfo('name'),
            'beneficiary_address1' => '',
            'beneficiary_address2' => '',
            'mode'               => 'full',
            // API bere jen 64/128/256/512, jinou velikost odmitne HTTP 400; zobrazujeme 180 px, proto nejblizsi vetsi.
            'size'               => 256,
            'transparent'        => 'false',
        ];
        // 2026-10-24 - WordPress uklada nazev webu escapovany, banka by prijemce v QR ukazala jako "Bob &amp; Co"
        $params['beneficiary_name'] = html_entity_decode((string) $params['beneficiary_name'], ENT_QUOTES, 'UTF-8');

        $url = 'https://api.qrgenerator.sk/by-square/pay/qr.png?' . http_build_query($params);

        // WP HTTP API misto syroveho curl - jednotny timeout 5 s a chybove stavy.
        $response = wp_remote_get($url, [
            'timeout'    => 5,
            'user-agent' => \Shaim\BankwireQr\WcCore\Module::USER_AGENT,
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

    private function qrHtml(WC_Order $order, bool $email = false): string
    {
        $currency = $order->get_currency();
        $iban     = $this->resolveIban($currency);
        if ($iban === '') {
            return '';
        }

        $bic = $this->resolveBic($currency);
        $vs  = $this->variableSymbol($order);

        $customerCountry = self::routingCountry($order);
        $routing = $this->get_option('qr_country_routing', 'no') === 'yes';
        $payload     = '';
        $qrDataUri   = '';
        $payBySquare = false;
        // 2026-10-24 - objednavka v cizi mene bez uctu v te mene spadne na hlavni ucet, ktery je pro CZK. Cesky hlavni ucet by
        // dostal QR v EUR (SPAYD s CC:EUR, ktere banky v tuzemsku zpracovat nemusi, nebo EPC); PS ani Forga QR bez uctu v mene
        // nedaji (PAY-C-10). Platebni udaje zustanou, slovensky (eurovy) a jiny zahranicni hlavni ucet QR dostava dal.
        $czkAccountOnly = $currency !== 'CZK' && strncmp($iban, 'CZ', 2) === 0 && $this->currencyAccount($currency) === null
            && trim((string) $this->get_option('eur_iban')) === '';
        if ($czkAccountOnly) {
            $payload = '';
        } elseif ($routing && $customerCountry !== '' && !in_array($customerCountry, ['CZ', 'SK'], true)) {
            $payload = $this->epcPayload(
                $iban,
                $bic,
                (string) $this->get_option('creditor_name', ''),
                $order->get_currency(),
                (float) $order->get_total(),
                str_replace('{order_number}', $order->get_order_number(), (string) $this->get_option('message'))
            );
        } elseif (($routing && $customerCountry === 'SK') || (!$routing && $this->isSkIban($iban))) {
            $qrDataUri   = $this->cachedSkQrDataUri($order, $iban, $bic);
            $payBySquare = true;
        } else {
            $payload = (string) $this->buildSpayd($order);
        }

        // Bez GD zustane v e-mailu SVG jako driv.
        if ($email && $payload !== '') {
            $qrDataUri = QrRenderer::pngDataUri($payload, 8);
        }
        $qrContent = ($payload !== '' && $qrDataUri === '') ? QrRenderer::svg($payload, 5) : '';
        $qrSrc     = ($email && $qrDataUri !== '') ? self::emailImageSrc($qrDataUri) : $qrDataUri;

        ob_start();
        ?>
        <div class="shaim-qr-payment" style="margin:16px 0;padding:16px;border:1px solid #e0e0e0;border-radius:8px;max-width:420px;">
            <h3 style="margin:0 0 8px;"><?php esc_html_e('Payment details', 'bankglyph-qr-payments'); ?></h3>
            <p style="margin:0 0 4px;"><strong>IBAN:</strong> <?php echo esc_html(Iban::format($iban)); ?></p>
            <?php if ($bic !== '') : ?>
                <p style="margin:0 0 4px;"><strong>BIC/SWIFT:</strong> <?php echo esc_html($bic); ?></p>
            <?php endif; ?>
            <p style="margin:0 0 4px;"><strong><?php esc_html_e('Amount', 'bankglyph-qr-payments'); ?>:</strong> <?php echo wp_kses_post(wc_price($order->get_total(), ['currency' => $order->get_currency()])); ?></p>
            <p style="margin:0 0 8px;"><strong><?php esc_html_e('Variable symbol', 'bankglyph-qr-payments'); ?>:</strong> <?php echo esc_html($vs); ?></p>
            <?php if ($qrSrc !== '' && $payBySquare) : ?>
                <?php // Zamerne bez vysky: obrazek API ma pomer 128:150 (dole popisny pruh), ve ctverci by se zdeformoval.?>
                <div style="width:180px;"><img src="<?php echo esc_attr($qrSrc); ?>" width="180" alt="<?php esc_attr_e('Pay by square', 'bankglyph-qr-payments'); ?>" style="width:180px;height:auto;" /></div>
                <p style="margin:8px 0 0;font-size:12px;color:#777;"><?php esc_html_e('Scan the QR code (Pay by square) in your banking app.', 'bankglyph-qr-payments'); ?></p>
            <?php elseif ($qrSrc !== '') : ?>
                <div style="width:180px;height:180px;"><img src="<?php echo esc_attr($qrSrc); ?>" width="180" height="180" alt="QR" style="width:180px;height:180px;" /></div>
                <p style="margin:8px 0 0;font-size:12px;color:#777;"><?php esc_html_e('Scan the QR code in your banking app.', 'bankglyph-qr-payments'); ?></p>
            <?php elseif ($qrContent !== '') : ?>
                <div style="width:180px;height:180px;"><?php echo $qrContent; // phpcs:ignore WordPress.Security.EscapeOutput -- generated SVG from QR library?></div>
                <p style="margin:8px 0 0;font-size:12px;color:#777;"><?php esc_html_e('Scan the QR code in your banking app.', 'bankglyph-qr-payments'); ?></p>
            <?php elseif ($payload !== '' && !QrRenderer::isAvailable()) : ?>
                <p style="margin:0;font-size:12px;color:#777;"><?php esc_html_e('To display the QR code, install the QR library (composer install).', 'bankglyph-qr-payments'); ?></p>
            <?php endif; ?>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    private static function routingCountry(WC_Order $order): string
    {
        $billingCountry = method_exists($order, 'get_billing_country')
            ? strtoupper(trim((string) $order->get_billing_country()))
            : '';
        if ($billingCountry !== '') {
            return $billingCountry;
        }

        return method_exists($order, 'get_shipping_country')
            ? strtoupper(trim((string) $order->get_shipping_country()))
            : '';
    }

    /** @return array{iban:string,bic:string}|null */
    private function currencyAccount(string $currency): ?array
    {
        $currency = strtoupper(trim($currency));
        foreach (preg_split('/\r\n|\r|\n/', (string) $this->get_option('currency_accounts', '')) ?: [] as $line) {
            $parts = array_map('trim', explode('|', $line, 3));
            if (count($parts) < 2 || strtoupper($parts[0]) !== $currency) {
                continue;
            }
            $iban = strtoupper(preg_replace('/\s+/', '', $parts[1]) ?? '');
            $bic = strtoupper(preg_replace('/\s+/', '', $parts[2] ?? '') ?? '');
            if (Iban::isValid($iban) && ($bic === '' || preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic) === 1)) {
                return ['iban' => $iban, 'bic' => $bic];
            }
        }

        return null;
    }

    public static function epcPayload(string $iban, string $bic, string $name, string $currency, float $amount, string $message): string
    {
        $iban = strtoupper(preg_replace('/\s+/', '', $iban) ?? '');
        $bic = strtoupper(preg_replace('/\s+/', '', $bic) ?? '');
        $clean = static function (string $value, int $limit): string {
            $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', trim($value)) ?? '';

            return mb_substr($value, 0, $limit);
        };
        $name = $clean($name, 70);
        if (!Iban::isValid($iban) || $name === '' || strtoupper($currency) !== 'EUR' || $amount <= 0.0) {
            return '';
        }
        $version = '001';
        if (preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic) !== 1) {
            $eea = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IS', 'IT', 'LI', 'LT', 'LU', 'LV', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];
            if ($bic !== '' || !in_array(substr($iban, 0, 2), $eea, true)) {
                return '';
            }
            $version = '002';
            $bic = '';
        }
        $fields = ['BCD', $version, '1', 'SCT', $bic, $name, $iban, 'EUR' . number_format($amount, 2, '.', ''), '', '', $clean($message, 140), ''];

        return rtrim(implode("\n", $fields), "\n");
    }

    /** @return array<string,string> */
    private function orderStatusOptions(): array
    {
        $statuses = function_exists('wc_get_order_statuses') ? (array) wc_get_order_statuses() : ['wc-on-hold' => __('Waiting for payment', 'bankglyph-qr-payments')];
        $result = [];
        foreach ($statuses as $status => $label) {
            $result[preg_replace('/^wc-/', '', (string) $status)] = (string) $label;
        }

        return $result;
    }

    private function targetOrderStatus(): string
    {
        $selected = sanitize_key((string) $this->get_option('order_status', 'on-hold'));

        return array_key_exists($selected, $this->orderStatusOptions()) ? $selected : 'on-hold';
    }
}
