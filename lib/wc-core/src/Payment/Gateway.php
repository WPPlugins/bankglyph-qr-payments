<?php

declare(strict_types=1);

namespace Shaim\BankwireQr\WcCore\Payment;

use Shaim\BankwireQr\WcCore\VariableSymbol;
use WC_Order;
use WC_Payment_Gateway;

/**
 * Base class for all suite payment gateways.
 *
 * Holds the bits every gateway repeats: a logger, a currency guard, and the
 * common "offline" completion flow (bank transfer, COD, cash) that just moves
 * an order to a waiting status and returns the redirect. Real online gateways
 * (Comgate, GoPay) extend this and override process_payment().
 */
abstract class Gateway extends WC_Payment_Gateway
{
    /**
     * Append opt-in parity controls shared by hosted payment providers.
     *
     * @param array<string,mixed> $fields
     * @return array<string,mixed>
     */
    protected function parityFields(array $fields, bool $providerMethods = true): array
    {
        $fields['allowed_shipping_methods'] = [
            'title'       => __('Allowed shipping methods', 'bankglyph-qr-payments'),
            'type'        => 'textarea',
            'description' => __('Optional, one Woo method_id or method_id:instance_id per line. Empty = no restrictions.', 'bankglyph-qr-payments'),
            'default'     => '',
        ];
        $fields['test_ip_allowlist'] = [
            'title'       => __('Allowed IP addresses in test mode', 'bankglyph-qr-payments'),
            'type'        => 'textarea',
            'description' => __('Optional, one valid IPv4 or IPv6 address per line. Empty will retain the current availability.', 'bankglyph-qr-payments'),
            'default'     => '',
        ];
        if ($providerMethods) {
            $fields['provider_methods'] = [
                'title'       => __('Provider payment methods', 'bankglyph-qr-payments'),
                'type'        => 'textarea',
                'description' => __('Optional, one line in the format code|name. Line order determines the order at checkout; leave empty to let the provider handle the selection.', 'bankglyph-qr-payments'),
                'default'     => '',
            ];
        }

        return $fields;
    }

    /** @return array<string,mixed> */
    protected function variableSymbolField(): array
    {
        return [
            'title'       => __('Variable symbol', 'bankglyph-qr-payments'),
            'type'        => 'select',
            'options'     => [
                'reference' => __('Order number', 'bankglyph-qr-payments'),
                'id_order'  => __('Order ID', 'bankglyph-qr-payments'),
            ],
            'default'     => 'reference',
        ];
    }

    /**
     * Zachova zdroj VS na instalaci, ktera uz mela ulozene nastaveni brany.
     * Nova instalace dostane form default, existujici bez vs_source svuj
     * provider-specific legacy zdroj. Zapis je deterministicky a idempotentni.
     */
    protected function migrateVariableSymbolSource(string $legacySource): bool
    {
        if (!in_array($legacySource, ['reference', 'id_order'], true)
            || $this->settings === []
            || array_key_exists('vs_source', $this->settings)) {
            return false;
        }

        $this->settings['vs_source'] = $legacySource;
        if (function_exists('update_option')) {
            $optionKey = method_exists($this, 'get_option_key')
                ? $this->get_option_key()
                : 'woocommerce_' . $this->id . '_settings';
            update_option($optionKey, $this->settings);
        }

        return true;
    }

    /**
     * Sjednoti PS volbu zdroje s presnym vystupnim kontraktem WcCore.
     * Alias order_id zachovava kompatibilitu s drivejsim Woo nastavenim bankwire.
     */
    protected function configuredVariableSymbol(WC_Order $order): string
    {
        $source = (string) $this->get_option('vs_source', 'reference');
        if (in_array($source, ['id_order', 'order_id'], true)) {
            return VariableSymbol::resolve($order->get_id());
        }

        return VariableSymbol::resolve($order->get_id(), (string) $order->get_order_number());
    }

    /**
     * Ulozi presnou merchant referenci podle nemenne provider identity pokusu.
     * Provider ID zustava pro callback, refundaci a idempotenci oddelene od VS.
     */
    protected function rememberProviderReference(
        WC_Order $order,
        string $metaKey,
        string $providerId,
        string $reference
    ): void {
        if ($providerId === '') {
            return;
        }

        $stored = $order->get_meta($metaKey);
        $references = is_array($stored) ? $stored : [];
        $recordKey = hash('sha256', $providerId);
        if (array_key_exists($recordKey, $references)) {
            return;
        }

        $references[$recordKey] = [
            'provider_id' => $providerId,
            'reference'   => $reference,
        ];
        $order->update_meta_data($metaKey, $references);
    }

    /** Vrati presnou merchant referenci konkretniho pokusu, nebo null pro legacy data. */
    protected function storedProviderReference(
        WC_Order $order,
        string $metaKey,
        string $providerId
    ): ?string {
        if ($providerId === '') {
            return null;
        }

        $stored = $order->get_meta($metaKey);
        if (!is_array($stored)) {
            return null;
        }

        $record = $stored[hash('sha256', $providerId)] ?? null;
        if (!is_array($record)
            || !isset($record['provider_id'], $record['reference'])
            || !is_scalar($record['provider_id'])
            || !is_scalar($record['reference'])) {
            return null;
        }

        $storedProviderId = (string) $record['provider_id'];
        $reference = (string) $record['reference'];

        if ($storedProviderId === '' || !hash_equals($storedProviderId, $providerId)) {
            return null;
        }

        return $reference;
    }

    /**
     * Restrict availability to a set of currencies, or [] for any.
     *
     * @return string[]
     */
    protected function allowedCurrencies(): array
    {
        return [];
    }

    public function is_available(): bool
    {
        if (!parent::is_available()) {
            return false;
        }

        $allowed = $this->allowedCurrencies();
        if ($allowed !== [] && !in_array(get_woocommerce_currency(), $allowed, true)) {
            return false;
        }
        if (!$this->shippingMethodAllowed((string) $this->get_option('allowed_shipping_methods', ''))) {
            return false;
        }
        if ($this->testModeActive()
            && !$this->testVisitorAllowed((string) $this->get_option('test_ip_allowlist', ''))) {
            return false;
        }

        return true;
    }

    /** @return array<string,string> ordered provider method map */
    public static function parseProviderMethods(string $raw): array
    {
        $methods = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $parts = explode('|', trim($line), 2);
            $code = trim((string) ($parts[0] ?? ''));
            $rawLabel = (string) ($parts[1] ?? '');
            $label = trim(wp_strip_all_tags($rawLabel));
            if (preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $code) !== 1 || $label === '') {
                continue;
            }
            $methods[$code] = function_exists('mb_substr') ? mb_substr($label, 0, 80) : substr($label, 0, 80);
        }

        return $methods;
    }

    /** @return array<string,string> */
    protected function providerMethods(): array
    {
        return self::parseProviderMethods((string) $this->get_option('provider_methods', ''));
    }

    protected function enableManagedProviderMethods(): void
    {
        $this->has_fields = $this->providerMethods() !== [];
    }

    public function payment_fields(): void
    {
        if ($this->description !== '') {
            echo wp_kses_post(wpautop($this->description));
        }
        $methods = $this->providerMethods();
        if ($methods === []) {
            return;
        }
        $field = 'shaim_provider_method_' . $this->id;
        $selected = $this->selectedProviderMethod();
        echo '<fieldset class="shaim-provider-methods">';
        foreach ($methods as $code => $label) {
            echo '<label><input type="radio" name="' . esc_attr($field) . '" value="' . esc_attr($code) . '" '
                . checked($selected, $code, false) . '> ' . esc_html($label) . '</label><br>';
        }
        echo '</fieldset>';
    }

    public function validate_fields(): bool
    {
        $methods = $this->providerMethods();
        if ($methods === []) {
            return true;
        }
        $field = 'shaim_provider_method_' . $this->id;
        if (isset($_POST[$field])) {
            $selected = is_scalar($_POST[$field])
                ? sanitize_text_field(wp_unslash((string) $_POST[$field]))
                : '';
        } else {
            $selected = (string) array_key_first($methods);
        }
        if (!array_key_exists($selected, $methods)) {
            wc_add_notice(__('Select a valid payment method.', 'bankglyph-qr-payments'), 'error');

            return false;
        }

        return true;
    }

    protected function selectedProviderMethod(): string
    {
        $methods = $this->providerMethods();
        if ($methods === []) {
            return '';
        }
        $field = 'shaim_provider_method_' . $this->id;
        $selected = isset($_POST[$field]) && is_scalar($_POST[$field])
            ? sanitize_text_field(wp_unslash((string) $_POST[$field]))
            : '';

        return array_key_exists($selected, $methods) ? $selected : (string) array_key_first($methods);
    }

    protected function recordProviderMethod(WC_Order $order): string
    {
        $method = $this->selectedProviderMethod();
        if ($method !== '') {
            $order->update_meta_data('_shaim_provider_method', $method);
        }

        return $method;
    }

    /** @return string[] */
    public static function parseShippingMethods(string $raw): array
    {
        $values = preg_split('/[\s,;]+/', trim($raw)) ?: [];

        return array_values(array_unique(array_filter(array_map(static function ($value): string {
            $value = trim((string) $value);

            return preg_match('/^[A-Za-z0-9_.-]+(?::[0-9]+)?$/', $value) === 1 ? $value : '';
        }, $values))));
    }

    protected function shippingMethodAllowed(string $raw): bool
    {
        $allowed = self::parseShippingMethods($raw);
        if ($allowed === []) {
            return true;
        }
        $chosen = [];
        if (function_exists('WC') && WC() && isset(WC()->session) && WC()->session) {
            $chosen = (array) WC()->session->get('chosen_shipping_methods', []);
        }
        if ($chosen === []) {
            return true;
        }
        foreach ($chosen as $method) {
            $method = (string) $method;
            if ($method === '') {
                continue;
            }
            $base = explode(':', $method, 2)[0];
            if (!in_array($method, $allowed, true) && !in_array($base, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    public static function ipAllowed(string $remoteAddress, string $rawAllowlist): bool
    {
        $tokens = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $rawAllowlist) ?: [])));
        if ($tokens === []) {
            return true;
        }
        foreach ($tokens as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                return false;
            }
        }

        return filter_var($remoteAddress, FILTER_VALIDATE_IP) !== false
            && in_array($remoteAddress, $tokens, true);
    }

    public static function visitorIp(): string
    {
        return isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
            ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']))
            : '';
    }

    protected function testVisitorAllowed(string $rawAllowlist): bool
    {
        return self::ipAllowed(self::visitorIp(), $rawAllowlist);
    }

    protected function testModeActive(): bool
    {
        if ($this->get_option('test', 'no') === 'yes' || $this->get_option('sandbox', 'no') === 'yes') {
            return true;
        }
        $apiUrl = strtolower((string) $this->get_option('api_url', ''));

        return $apiUrl !== '' && strpos($apiUrl, 'demo.') !== false;
    }

    /**
     * Shared completion for offline-style payments.
     *
     * @return array{result:string,redirect:string}
     */
    protected function completeOffline(WC_Order $order, string $status = 'on-hold', string $note = ''): array
    {
        $order->update_status($status, $note);

        wc_reduce_stock_levels($order->get_id());

        if (function_exists('WC') && WC()->cart) {
            WC()->cart->empty_cart();
        }

        return [
            'result'   => 'success',
            'redirect' => $this->get_return_url($order),
        ];
    }
}
