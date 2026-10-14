<?php

declare(strict_types=1);

namespace Shaim\BankwireQr\WcCore\Payment;

/**
 * Adds a cart surcharge when a given gateway is the chosen payment method
 * (e.g. cash-on-delivery fee). Works in the classic and block checkout.
 */
final class SurchargeFee
{
    private static bool $triggerHooked = false;

    private static bool $storeApiHooked = false;

    private static string $storeApiNamespace = '';

    /**
     * @param string|callable $label      popisek polozky v souhrnu kosiku. Platebni moduly
     *                                    bootuji uz na plugins_loaded (aby brana stihla naskocit
     *                                    do seznamu WooCommerce), ale jazykovy katalog se nacita
     *                                    az na init@-1, takze `__()` vyhodnocene pri jejich bootu
     *                                    vrati holy msgid ("Dobirka" misto "Dobírka") a ten se
     *                                    ulozi i do objednavky a na fakturu. Predavej proto
     *                                    fn(): string, ktera se vyhodnoti az pri prepoctu kosiku.
     * @param callable $amount            fn(\WC_Cart $cart): float
     * @param bool     $taxable           propaguje se do WC_Cart::add_fee() jako 3. parametr.
     *                                    true = WC k polozce dopocita DPH, false = polozka bez DPH
     *                                    (napr. zaokrouhleni - aby total spadl na cele Kc / krok EUR).
     * @param bool     $amountIncludesTax castka z $amount je VCETNE DPH (jen kdyz $taxable).
     *                                    Parita s PS: nakonfigurovany poplatek dobirky/hotovosti je
     *                                    cena vc. DPH, kdezto WC bere castku ve add_fee jako zaklad
     *                                    bez DPH. Pri true tedy zaklad dopocitame zpet z hrube castky
     *                                    (viz netFromGross), aby vysledny gross poplatek = nastavena
     *                                    hodnota. Vychozi false = zachovani BC (castka = zaklad).
     */
    public static function register(string $gatewayId, $label, callable $amount, bool $taxable = true, bool $amountIncludesTax = false): void
    {
        if (self::$storeApiNamespace === '') {
            self::$storeApiNamespace = 'shaim-surcharge-' . $gatewayId;
        }

        add_action('woocommerce_cart_calculate_fees', static function ($cart) use ($gatewayId, $label, $amount, $taxable, $amountIncludesTax): void {
            if (!($cart instanceof \WC_Cart) || !function_exists('WC') || WC()->session === null) {
                return;
            }

            if ((string) WC()->session->get('chosen_payment_method') !== $gatewayId) {
                return;
            }

            $fee = (float) call_user_func($amount, $cart);
            if (abs($fee) <= 0.00001) {
                return;
            }

            // Tax-inclusive polozka (PS semantika): nastavenych napr. 30 Kc = 30 Kc
            // vc. DPH. WC ale castku ve add_fee bere jako zaklad a DPH pricita navrch,
            // takze zaklad dopocitame zpet (gross -> net) sazbou WC_Tax, aby zaklad +
            // DPH == puvodni hruba castka. Standardni trida DPH ('' = stejna jako
            // vychozi 4. param add_fee, takze round-trip vychazi).
            if ($taxable && $amountIncludesTax) {
                $fee = self::netFromGross($fee);
            }

            $cart->add_fee(is_callable($label) ? (string) $label() : (string) $label, $fee, $taxable);
        });

        // Payment modules boot after woocommerce_blocks_loaded. Register the Store API
        // callback immediately in that case; otherwise wait for the documented hook.
        if (!self::$storeApiHooked) {
            self::$storeApiHooked = true;
            if (function_exists('did_action') && did_action('woocommerce_blocks_loaded')) {
                self::registerStoreApi();
            } else {
                add_action('woocommerce_blocks_loaded', [self::class, 'registerStoreApi']);
            }
        }

        // Klasicka pokladna: WC core na zmenu platebni metody NEtriggeruje prepocet
        // (jen prepina popisky bran), takze by zakaznik videl souhrn bez priplatku a
        // jiny total by se priicetl az serverove pri submitu. Trigger dodame sami;
        // jQuery je tu nutne - WC checkout.js posloucha 'update_checkout' pres
        // jQuery event system, vanilla CustomEvent k nemu nedorazi.
        if (!self::$triggerHooked) {
            self::$triggerHooked = true;
            add_action('wp_enqueue_scripts', [self::class, 'enqueueCheckoutTriggers'], 100);
        }
    }

    public static function registerStoreApi(): void
    {
        if (self::$storeApiNamespace === '' || !function_exists('woocommerce_store_api_register_update_callback')) {
            return;
        }

        woocommerce_store_api_register_update_callback([
            'namespace' => self::$storeApiNamespace,
            'callback'  => [self::class, 'updateBlocksPaymentMethod'],
        ]);
    }

    /**
     * Store API cart/extensions callback. The selected Blocks payment method must
     * reach the WC session before cart totals are recalculated and serialized.
     *
     * @param mixed $data Extension data sent by extensionCartUpdate().
     */
    public static function updateBlocksPaymentMethod($data): void
    {
        if (!is_array($data) || !isset($data['payment_method']) || !is_string($data['payment_method'])) {
            return;
        }

        $paymentMethod = sanitize_key($data['payment_method']);
        if ($paymentMethod === '' || !function_exists('WC') || WC()->session === null) {
            return;
        }

        WC()->session->set('chosen_payment_method', $paymentMethod);
    }

    public static function enqueueCheckoutTriggers(): void
    {
        $isCheckout = function_exists('is_checkout') && is_checkout();
        $hasCheckoutBlock = function_exists('has_block') && has_block('woocommerce/checkout');

        if ((!$isCheckout && !$hasCheckoutBlock)
            || (function_exists('is_order_received_page') && is_order_received_page())
        ) {
            return;
        }

        $namespace = (string) wp_json_encode(
            self::$storeApiNamespace,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        $script = '(function(w,d){'
            . 'if(!w.shaimSurchargeClassic){w.shaimSurchargeClassic=true;'
            . 'd.addEventListener("change",function(e){'
            . 'if(e.target&&e.target.name==="payment_method"&&w.jQuery){'
            . 'w.jQuery(d.body).trigger("update_checkout");}});}'
            . 'if(w.shaimSurchargeBlocks||!w.wp||!w.wp.data||!w.wc||!w.wc.blocksCheckout'
            . '||typeof w.wc.blocksCheckout.extensionCartUpdate!=="function"){return;}'
            . 'var store;try{store=w.wp.data.select("wc/store/payment");}catch(e){return;}'
            . 'if(!store||typeof store.getActivePaymentMethod!=="function"){return;}'
            . 'var wanted=null,sent=null,busy=false;w.shaimSurchargeBlocks=true;'
            . 'function flush(){if(busy||wanted===null||wanted===sent){return;}'
            . 'var method=wanted,result;sent=method;busy=true;'
            . 'function done(){busy=false;flush();}'
            . 'try{result=w.wc.blocksCheckout.extensionCartUpdate({namespace:' . $namespace . ','  // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode s JSON_HEX_* je bezpecny JS kontext
            . 'data:{payment_method:method}});'
            . 'if(result&&typeof result.then==="function"){result.then(done,done);}else{done();}'
            . '}catch(e){busy=false;}}'
            . 'function sync(){var method=store.getActivePaymentMethod();'
            . 'if(typeof method!=="string"||method===""){return;}wanted=method;flush();}'
            . 'w.wp.data.subscribe(sync);sync();'
            . '})(window,document);';

        $handle = 'shaim-surcharge-checkout';
        $dependencies = $hasCheckoutBlock
            ? ['wc-blocks-checkout', 'wp-data']
            : ['wc-checkout'];
        $version = substr(hash('sha256', $script), 0, 12);

        wp_register_script($handle, false, $dependencies, $version, true);
        wp_enqueue_script($handle);
        wp_add_inline_script($handle, $script, 'after');
    }

    /**
     * Prepocet hrube (vc. DPH) castky poplatku na zaklad bez DPH podle sazby
     * platne pro aktualni kosik. Ekvivalent PS RemoveVat() + Tax::getCarrierTaxRate:
     * z nastavene castky vc. DPH spocteme zaklad tak, aby zaklad + DPH == hruba castka.
     *
     * Sazbu i rozdeleni (vc. slozenych sazeb) necha spocitat WC_Tax pro standardni
     * tridu DPH a lokaci zakaznika. Kdyz je DPH vypnute nebo je sazba nulova,
     * vraci hrubou castku beze zmeny (zaklad == gross).
     */
    private static function netFromGross(float $gross): float
    {
        if (!function_exists('wc_tax_enabled') || !wc_tax_enabled() || !class_exists('WC_Tax')) {
            return $gross;
        }

        // Standardni trida DPH ('') - shoda s vychozim tax_class ve WC_Cart::add_fee.
        $rates = \WC_Tax::get_rates('');
        if (empty($rates)) {
            return $gross;
        }

        // DPH obsazene v hrube castce (price_includes_tax = true) -> zaklad = gross - DPH.
        $taxes = \WC_Tax::calc_tax($gross, $rates, true);

        return $gross - (float) array_sum($taxes);
    }
}
