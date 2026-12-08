<?php

declare(strict_types=1);

namespace Shaim\BankwireQr\WcCore\Payment;

/**
 * Adds a cart surcharge when a given gateway is the chosen payment method
 * (e.g. cash-on-delivery fee). Works in the classic and block checkout.
 */
final class SurchargeFee
{
    /**
     * 2026-11-11 - BAL-A-04 (#73 bod D): meta radku poplatku objednavky s ID brany, pro kterou poplatek v kosiku vznikl
     * (viz tagOrderFee). Zmena platby v panelu Zmena objednavky podle ni odebere poplatky puvodni platby i tehdy, kdyz
     * se radek jmenuje jinak nez popisek v administraci (jiny jazyk obchodu, rucne prejmenovany radek).
     */
    public const GATEWAY_META = '_shaim_fee_gateway';

    private static bool $triggerHooked = false;

    private static bool $storeApiHooked = false;

    private static string $storeApiNamespace = '';

    private static bool $untaxedHooked = false;

    /** @var array<string,true> nazvy nezdanitelnych poplatku, ktere pridal tento pozadavek */
    private static array $untaxed = [];

    private static bool $blocksGuardHooked = false;

    /**
     * 2026-11-05 - DX2-BLOK-02: platba ze session, podle ktere se v tomto pozadavku naposledy pocitaly poplatky kosiku.
     * null = poplatky se jeste nepocitaly.
     */
    private static ?string $feeMethod = null;

    /**
     * 2026-11-05 - R1E-BLOK-01: poplatky celeho kosiku (vsech kopii tridy i cizich pluginu) a platba, podle ktere vysly,
     * zachycene pred prvni kontrolou odeslani (viz snapshotBlocksCheckout). null = neni co porovnat.
     *
     * @var array{method:string,fees:array<string,string>}|null
     */
    private static ?array $checkoutFees = null;

    private static bool $orderFeeHooked = false;

    /**
     * 2026-11-11 - BAL-A-04: poplatky, ktere tato kopie tridy pridala v poslednim prepoctu kosiku: nazev => ID brany.
     * Nuluje se na zacatku kazdeho prepoctu (startFeeRun), takze odpovida poplatkum, ze kterych WooCommerce zaklada radky.
     *
     * @var array<string,string>
     */
    private static array $gatewayFees = [];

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
     *                                    Parita s PS: nakonfigurovany poplatek dobirky/hotovosti a
     *                                    sleva za prevod jsou ceny vc. DPH, kdezto WC bere castku ve
     *                                    add_fee jako zaklad bez DPH. Pri true tedy zaklad dopocitame
     *                                    zpet z hrube castky (viz netFromGross), aby vysledny gross
     *                                    poplatek = nastavena hodnota. Vychozi false = castka = zaklad.
     * @param callable|null $taxClass     fn(\WC_Cart $cart): ?string, trida DPH polozky (4. parametr
     *                                    add_fee); null misto callable = standardni trida, callable
     *                                    vracejici null = polozka bez DPH (viz shippingTaxClass).
     */
    public static function register(string $gatewayId, $label, callable $amount, bool $taxable = true, bool $amountIncludesTax = false, ?callable $taxClass = null): void
    {
        if (self::$storeApiNamespace === '') {
            self::$storeApiNamespace = 'shaim-surcharge-' . $gatewayId;
        }

        // 2026-11-05 - DX2-BLOK-02: odeslani blokove pokladny pocita poplatky podle platby ze session (viz guardBlocksCheckout).
        if (!self::$blocksGuardHooked) {
            self::$blocksGuardHooked = true;
            add_action('woocommerce_cart_calculate_fees', [self::class, 'startFeeRun'], 0);
            add_action('woocommerce_store_api_checkout_update_order_from_request', [self::class, 'snapshotBlocksCheckout'], 9, 2);
            add_action('woocommerce_store_api_checkout_update_order_from_request', [self::class, 'guardBlocksCheckout'], 10, 2);
        }

        // 2026-11-11 - BAL-A-04: radek poplatku objednavky si zapamatuje branu (klasicka i blokova pokladna zakladaji radky
        // pres WC_Checkout::create_order_fee_lines()).
        if (!self::$orderFeeHooked) {
            self::$orderFeeHooked = true;
            add_action('woocommerce_checkout_create_order_fee_item', [self::class, 'tagOrderFee'], 10, 3);
        }

        add_action('woocommerce_cart_calculate_fees', static function ($cart) use ($gatewayId, $label, $amount, $taxable, $amountIncludesTax, $taxClass): void {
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

            $class = $taxClass !== null ? call_user_func($taxClass, $cart) : '';
            // 2026-10-24 - trida null = poplatek patri k doprave, kterou WC nezdani (kosik bez polozky se zdanitelnou
            // dopravou), takze je bez DPH jako doprava (RCK-PAY-20)
            $feeTaxable = $taxable && $class !== null;
            // Tax-inclusive polozka (PS semantika): nastavenych napr. 30 Kc = 30 Kc
            // vc. DPH. WC ale castku ve add_fee bere jako zaklad a DPH pricita navrch,
            // takze zaklad dopocitame zpet (gross -> net) stejnou sazbou, jakou WC
            // polozku zdani, aby zaklad + DPH == puvodni hruba castka.
            if ($feeTaxable && $amountIncludesTax) {
                $fee = self::netFromGross($fee, $cart, (string) $class);
            }

            $name = is_callable($label) ? (string) $label() : (string) $label;
            if (!$feeTaxable) {
                self::$untaxed[$name] = true;
            }
            $cart->add_fee($name, $fee, $feeTaxable, (string) $class);
            self::$gatewayFees[$name] = $gatewayId;
        });

        // 2026-10-24 - WC_Cart_Totals rozdeli DPH kazdeho zaporneho poplatku mezi polozky kosiku i tehdy, kdyz je
        // poplatek nezdanitelny (get_fees_from_cart, WC 10.8.1). Zaporne zaokrouhleni by tak dostalo DPH a celkova
        // castka by na cele Kc nebo krok EUR nepadla (PAY-C-03); nase nezdanitelne poplatky proto DPH nemaji.
        if (!$taxable && !self::$untaxedHooked) {
            self::$untaxedHooked = true;
            add_filter('woocommerce_cart_totals_get_fees_from_cart_taxes', static function ($taxes, $fee) {
                return is_object($fee) && isset($fee->object->name) && empty($fee->object->taxable)
                    && isset(self::$untaxed[(string) $fee->object->name]) ? [] : $taxes;
            }, 10, 2);
        }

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

    /**
     * Zacatek prepoctu poplatku kosiku (woocommerce_cart_calculate_fees s prioritou 0, pred poplatky plateb).
     *
     * @param mixed $cart
     */
    public static function startFeeRun($cart): void
    {
        self::$feeMethod = function_exists('WC') && WC()->session !== null ? (string) WC()->session->get('chosen_payment_method') : '';
        self::$gatewayFees = [];
    }

    /**
     * 2026-11-11 - BAL-A-04: radku poplatku, ktery z kosiku zaklada WooCommerce (woocommerce_checkout_create_order_fee_item),
     * ulozi ID brany, kdyz poplatek v poslednim prepoctu pridala tato kopie tridy. Poplatek ciziho pluginu znacku nedostane.
     *
     * @param mixed $item
     * @param mixed $feeKey
     * @param mixed $fee
     */
    public static function tagOrderFee($item, $feeKey, $fee): void
    {
        if (!$item instanceof \WC_Order_Item_Fee || !is_object($fee) || !isset($fee->name)) {
            return;
        }

        $gatewayId = self::$gatewayFees[(string) $fee->name] ?? '';
        if ($gatewayId !== '') {
            $item->add_meta_data(self::GATEWAY_META, $gatewayId, true);
        }
    }

    /**
     * 2026-11-05 - R1E-BLOK-01: poplatky, se kterymi WooCommerce objednavku z kosiku prave vytvoril, zachytime pred
     * prvni kontrolou (priorita 9, kontroly maji 10). Kazdy samostatny plugin (Dobirka, Hotove, Prevod s QR, BankGlyph)
     * nese vlastni kopii teto tridy a prvni kontrola kosik prepocita, takze kopie, ktera by poplatky cetla az pri sve
     * kontrole, by uz videla poplatky platby z pozadavku a rozdil neposoudila.
     *
     * @param mixed $order
     * @param mixed $request
     */
    public static function snapshotBlocksCheckout($order, $request): void
    {
        self::$checkoutFees = self::$feeMethod !== null && function_exists('WC') && WC()->cart instanceof \WC_Cart
            ? ['method' => self::$feeMethod, 'fees' => self::cartFees(WC()->cart)]
            : null;
    }

    /**
     * 2026-11-05 - DX2-BLOK-02: blokova pokladna posila zvolenou platbu do WC session samostatnym pozadavkem Store API
     * a soubezny pozadavek tehoz zakaznika (ulozeni adresy, vyber vydejniho mista) ji muze prepsat predchozi platbou,
     * protoze WC_Session_Handler::save_data zapisuje celou session. Odeslani pokladny spocita poplatky podle platby ze
     * session a platbu z pozadavku nastavi az potom (CheckoutTrait::update_order_from_request), takze objednavka by odesla
     * s priplatkem jine platby (lokalne 30 ze 100 soubeznych kol, objednavka prevodem s poplatkem dobirky). Kdyz poplatky
     * kosiku pro platbu z pozadavku vychazi jinak, objednavku zastavime: odpoved 409 nese prepocitany kosik, zakaznik
     * uvidi spravnou cenu a objednavku odesle znovu. Porovnavaji se vsechny poplatky kosiku (R1E-BLOK-01), takze rozhodnuti
     * nezavisi na tom, kolik kopii tridy v obchode je a v jakem poradi bezi.
     *
     * @param mixed $order
     * @param mixed $request
     */
    public static function guardBlocksCheckout($order, $request): void
    {
        $charged = self::$checkoutFees;
        $requested = $order instanceof \WC_Order ? (string) $order->get_payment_method() : '';
        if ($requested === ''
            || $charged === null
            || $requested === $charged['method']
            || !$request instanceof \WP_REST_Request
            || $request->get_method() !== 'POST'
            || !function_exists('WC')
            || WC()->session === null
            || !(WC()->cart instanceof \WC_Cart)
        ) {
            return;
        }

        // WooCommerce 10 uz session na platbu z pozadavku prepnul sam (CheckoutTrait::update_order_from_request); prepocet
        // i dalsi odeslani musi pocitat s platbou, kterou zakaznik odeslal, i na verzi, ktera to nedela.
        WC()->session->set('chosen_payment_method', $requested);
        WC()->cart->calculate_totals();
        if (self::cartFees(WC()->cart) === $charged['fees']) {
            return;
        }

        // Anglicky msgid: trida jde i do verejneho pluginu na WordPress.org (wporg/BankwireQr/metadata.json).
        $message = __('The order price changed with the selected payment method. Please check the order summary and place the order again.', 'bankglyph-qr-payments');
        if (class_exists('Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException')) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('shaim_surcharge_payment_changed', esc_html($message), 409);
        }

        throw new \RuntimeException(esc_html($message));
    }

    /**
     * Poplatky kosiku po prepoctu (WC_Cart_Totals jim doplni total a tax): id poplatku => "castka|DPH" na 4 desetinna
     * mista, aby porovnani nezaviselo na drobnem rozdilu v plovouci carce.
     *
     * @return array<string,string>
     */
    private static function cartFees(\WC_Cart $cart): array
    {
        $fees = [];
        foreach ($cart->get_fees() as $key => $fee) {
            $props = is_object($fee) ? get_object_vars($fee) : [];
            $total = $props['total'] ?? $props['amount'] ?? 0;
            $tax = $props['tax'] ?? 0;
            $fees[(string) $key] = sprintf('%.4F|%.4F', is_numeric($total) ? (float) $total : 0.0, is_numeric($tax) ? (float) $tax : 0.0);
        }

        return $fees;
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

        // 2026-11-04 - #64: odpoved na volbu platby nese i adresu ze serveru a extensionCartUpdate by s ni prepsal pole,
        // ktera navstevnik jeste neodeslal (WC 8.2 az 9.4 vzdy, WC 10 podle priznaku, ktery shodi i starsi dobihajici ulozeni
        // zakaznika). Platba adresu nemeni, proto ji z odpovedi odebereme (middleware apiFetch nad davkou Store API); soucty s
        // priplatkem se prevezmou beze zmeny a pozadavek zustane v davce s ulozenim zakaznika, jinak by soubezne pozadavky
        // jedne WC session mohly navzajem prepsat chosen_payment_method nebo adresu.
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
            . 'function own(r){return !!r&&!!r.data&&r.data.namespace===' . $namespace . ';}'  // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode s JSON_HEX_* je bezpecny JS kontext
            . 'function drop(c){if(c){delete c.billing_address;delete c.shipping_address;}}'
            . 'if(w.wp.apiFetch&&typeof w.wp.apiFetch.use==="function"){w.wp.apiFetch.use(function(o,n){'
            . 'var q=o.data&&o.data.requests,p=n(o);if(!Array.isArray(q)||!q.some(own)){return p;}'
            . 'return p.then(function(r){var a=(r&&r.responses)||[];q.forEach(function(x,i){'
            . 'if(own(x)&&a[i]&&a[i].body){drop(a[i].body);drop(a[i].body.data&&a[i].body.data.cart);}});return r;});});}'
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
     * Celkova castka kosiku s DPH v okamziku woocommerce_cart_calculate_fees. WC_Cart_Totals nastavi total az po
     * poplatcich (get_total('edit') je tu 0, PAY-C-03), zbozi po slevach i doprava uz spocitane jsou. Poplatky
     * pridane driv se prictou s DPH, kterou jim WC dopocita az po tomto hooku: kladny sazbou sve tridy, zaporny
     * pomerne ke zbozi a doprave.
     *
     * @param \WC_Cart $cart
     *
     * @return float
     */
    public static function cartTotal(\WC_Cart $cart): float
    {
        $total = (float) $cart->get_cart_contents_total() + (float) $cart->get_cart_contents_tax()
            + (float) $cart->get_shipping_total() + (float) $cart->get_shipping_tax();
        foreach ($cart->get_fees() as $fee) {
            $amount = (float) $fee->amount;
            $total += $amount;
            if (!wc_tax_enabled() || $cart->get_customer()->get_is_vat_exempt()
                || (empty($fee->taxable) && isset(self::$untaxed[(string) $fee->name]))) {
                continue;
            }
            if ($amount < 0.0) {
                $total += $amount * self::negativeFeeRate($cart);
            } elseif (!empty($fee->taxable)) {
                $rates = \WC_Tax::get_rates((string) $fee->tax_class, $cart->get_customer());
                $total += array_sum(array_map('wc_round_tax_total', \WC_Tax::calc_tax($amount, $rates)));
            }
        }

        return round($total, wc_get_price_decimals());
    }

    /**
     * Trida DPH dopravy kosiku pro poplatek, ktery patri k doprave (dobirka - PS ji pricita do dopravy se sazbou
     * dopravce, PAY-C-04). Stejne jako WC_Tax::get_shipping_tax_rates(): pevna trida z nastaveni, u "inherit"
     * standardni trida, kdyz ji ma nektera polozka, jinak jedina trida polozek, jinak prvni v poradi trid z nastaveni.
     * Kosik bez polozky se zdanitelnou dopravou: null, WC dopravu nezdani a poplatek je bez DPH.
     *
     * @param \WC_Cart $cart
     *
     * @return string|null
     */
    public static function shippingTaxClass(\WC_Cart $cart): ?string
    {
        $class = (string) get_option('woocommerce_shipping_tax_class', 'inherit');
        if ($class !== 'inherit') {
            return $class;
        }
        $classes = $cart->get_cart_item_tax_classes_for_shipping();
        // 2026-10-24 - bez polozky se zdanitelnou dopravou WC_Tax::get_shipping_tax_class_from_cart_items() vrati null a doprava
        // je bez DPH; standardni trida tu dala dobirce 21 % (RCK-PAY-20)
        if ($classes === []) {
            return null;
        }
        if (in_array('', $classes, true)) {
            return '';
        }
        if (count($classes) === 1) {
            return (string) reset($classes);
        }
        foreach (\WC_Tax::get_tax_class_slugs() as $slug) {
            if (in_array($slug, $classes, true)) {
                return (string) $slug;
            }
        }

        return '';
    }

    /**
     * Prepocet hrube (vc. DPH) castky poplatku na zaklad bez DPH tak, aby zaklad + DPH, kterou WC polozce
     * dopocita, == hruba castka. Ekvivalent PS RemoveVat() + Tax::getCarrierTaxRate.
     *
     * Kladny poplatek WC zdani sazbou jeho tridy DPH (WC_Tax pro lokaci zakaznika, vc. slozenych sazeb). Zaporny
     * poplatek (sleva) WC zdani pomerne podle obsahu kosiku (negativeFeeRate) - jako PS u slevy za prevod
     * (castka_bez_dph = sleva * zaklad_bez_dph / zaklad_s_dph), zakaznikovi osvobozenemu od DPH ho nezdani vubec.
     * Kdyz je DPH vypnute nebo je sazba nulova, vraci hrubou castku beze zmeny (zaklad == gross).
     *
     * @param float $gross
     * @param \WC_Cart $cart
     * @param string $taxClass
     *
     * @return float
     */
    private static function netFromGross(float $gross, \WC_Cart $cart, string $taxClass): float
    {
        if (!function_exists('wc_tax_enabled') || !wc_tax_enabled() || !class_exists('WC_Tax')) {
            return $gross;
        }

        // 2026-10-24 - zakaznikovi osvobozenemu od DPH (firma z VIES) WC zaporny poplatek nezdani, sleva proto zustane v plne
        // vysi jako v PS GetSlevaData (pomer bez DPH / s DPH je u nej 1); 20 dalo 16,53 (RCK-PAY-17). Kladny poplatek naopak
        // zaklad dopocita i u nej - dobirku plati bez DPH jako v PS RemoveVat (PAY-C-05).
        if ($gross < 0.0) {
            return $cart->get_customer()->get_is_vat_exempt() ? $gross : $gross / (1.0 + self::negativeFeeRate($cart));
        }

        $rates = \WC_Tax::get_rates($taxClass, $cart->get_customer());
        if (empty($rates)) {
            return $gross;
        }

        // DPH obsazene v hrube castce (price_includes_tax = true) -> zaklad = gross - DPH.
        $taxes = \WC_Tax::calc_tax($gross, $rates, true);

        return $gross - (float) array_sum($taxes);
    }

    /**
     * Sazba DPH, kterou WC_Cart_Totals::get_fees_from_cart() zdani zaporny poplatek (WC 10.8.1): DPH se deli mezi tridy
     * v pomeru nakladu z get_tax_class_costs() - zbozi po slevach, doprava a kladne poplatky, nezdanitelne naklady
     * sazbu redi. Doprava s tridou "inherit" se pocita tridou PRVNI polozky kosiku, ne tridou, kterou WC dopravu
     * skutecne zdanil - pomer skutecne DPH kosiku by proto u smiseneho kosiku slevu o nekolik haleru minul.
     *
     * @param \WC_Cart $cart
     *
     * @return float
     */
    private static function negativeFeeRate(\WC_Cart $cart): float
    {
        $costs = [];
        $first = null;
        foreach ($cart->get_cart() as $item) {
            $product = $item['data'];
            $class = (string) $product->get_tax_class();
            $first = $first ?? $class;
            $line = (float) ($item['line_total'] ?? 0.0);
            if ($line >= 0.0) {
                $key = $product->get_tax_status() === 'taxable' ? $class : 'non-taxable';
                $costs[$key] = ($costs[$key] ?? 0.0) + $line;
            }
        }
        $shipping = (string) get_option('woocommerce_shipping_tax_class', 'inherit');
        $key = $shipping === 'inherit' ? (string) $first : $shipping;
        $costs[$key] = ($costs[$key] ?? 0.0) + (float) $cart->get_shipping_total();
        foreach ($cart->get_fees() as $fee) {
            if ((float) $fee->amount >= 0.0) {
                $key = !empty($fee->taxable) ? (string) $fee->tax_class : 'non-taxable';
                $costs[$key] = ($costs[$key] ?? 0.0) + (float) $fee->amount;
            }
        }

        $sum = array_sum($costs);
        $rate = 0.0;
        foreach ($costs as $class => $cost) {
            if ($class !== 'non-taxable' && $sum > 0.0) {
                $rate += (float) array_sum(\WC_Tax::calc_tax($cost / $sum, \WC_Tax::get_rates((string) $class)));
            }
        }

        return $rate;
    }
}
