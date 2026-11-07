<?php

declare(strict_types=1);

namespace Shaim\BankwireQr\WcCore\Payment;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Base integration for the WooCommerce Cart/Checkout Blocks (the new block
 * checkout). Concrete gateways extend this, set $name to their gateway id and
 * register their front-end script.
 *
 * Building this in from day one - for every module, not "most" - is one of the
 * concrete edges over the incumbents, whose block-checkout support is partial
 * or still buggy.
 */
abstract class BlocksSupport extends AbstractPaymentMethodType
{
    /**
     * Load the underlying gateway's WC settings array.
     *
     * @return array<string,mixed>
     */
    protected function gatewaySettings(string $gatewayId): array
    {
        return get_option('woocommerce_' . $gatewayId . '_settings', []);
    }

    /**
     * Shared server-side part of the parity availability contract.
     *
     * @param array<string,mixed> $settings
     */
    protected function parityIsActive(array $settings): bool
    {
        if (($settings['enabled'] ?? 'no') !== 'yes') {
            return false;
        }

        $testMode = ($settings['test'] ?? 'no') === 'yes'
            || ($settings['sandbox'] ?? 'no') === 'yes'
            || stripos((string) ($settings['api_url'] ?? ''), 'demo.') !== false;

        return !$testMode || Gateway::ipAllowed(
            Gateway::visitorIp(),
            (string) ($settings['test_ip_allowlist'] ?? '')
        );
    }

    /**
     * @param array<string,mixed> $settings
     * @return array{allowedMethods:string[],providerMethods:array<string,string>,paymentMethodLabel:string}
     */
    protected function parityData(array $settings): array
    {
        // Anglicky msgid: trida jde i do verejneho pluginu na WordPress.org (wporg/BankwireQr/metadata.json).
        return [
            'allowedMethods'     => Gateway::parseShippingMethods((string) ($settings['allowed_shipping_methods'] ?? '')),
            'providerMethods'    => Gateway::parseProviderMethods((string) ($settings['provider_methods'] ?? '')),
            'paymentMethodLabel' => __('Payment method', 'bankglyph-qr-payments'),
        ];
    }

    /**
     * Register the shared Blocks selector/restriction runtime and return its handle.
     *
     * @param non-empty-string $url
     * @return non-empty-string
     */
    protected function parityScript(string $url, string $version): string
    {
        $handle = 'shaim-payment-parity-blocks';
        wp_register_script(
            $handle,
            $url,
            ['wc-blocks-registry', 'wp-element', 'wp-html-entities'],
            $version,
            true
        );

        return $handle;
    }
}
