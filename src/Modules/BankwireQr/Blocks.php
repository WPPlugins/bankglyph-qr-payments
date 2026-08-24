<?php

declare(strict_types=1);

namespace Shaim\BankwireQr\WcSuite\Modules\BankwireQr;

use Shaim\BankwireQr\WcCore\Payment\BlocksSupport;

/**
 * Cart/Checkout Blocks integration for the bankwire+QR gateway.
 *
 * Registers the front-end script and exposes the gateway's title/description to
 * the block checkout so the method renders natively (not only in the classic
 * shortcode checkout).
 */
final class Blocks extends BlocksSupport
{
    protected $name = 'shaim_bankwire';

    public function initialize(): void
    {
        $this->settings = $this->gatewaySettings('shaim_bankwire');
    }

    public function is_active(): bool
    {
        return ($this->settings['enabled'] ?? 'no') === 'yes';
    }

    public function get_payment_method_script_handles(): array
    {
        $handle = 'shaim-bankwire-qr-blocks';

        wp_register_script(
            $handle,
            \Shaim\BankwireQr\WcCore\Suite::instance()->assetUrl(static::class, 'assets/js/bankwire-qr-blocks.js'),
            ['wc-blocks-registry', 'wp-element', 'wp-html-entities', 'wp-i18n'],
            SHAIM_BANKWIRE_VERSION,
            true
        );

        if (function_exists('wp_set_script_translations')) {
            wp_set_script_translations($handle, 'bankglyph-qr-payments');
        }

        return [$handle];
    }

    /** @return array<string, mixed> */
    public function get_payment_method_data(): array
    {
        return [
            'title'       => $this->settings['title'] ?? __('Bankovni prevod (QR platba)', 'bankglyph-qr-payments'),
            'description' => $this->settings['description'] ?? '',
            'supports'    => ['products'],
        ];
    }
}
