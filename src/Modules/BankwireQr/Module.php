<?php

declare(strict_types=1);

namespace Shaim\BankwireQr\WcSuite\Modules\BankwireQr;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Shaim\BankwireQr\WcCore\Module as CoreModule;
use Shaim\BankwireQr\WcCore\Payment\SurchargeFee;

/**
 * Pilot module: bank transfer with a Czech/Slovak QR payment code.
 *
 * Self-contained (no third-party contract), high install volume on the
 * PrestaShop side, and it exercises the whole core end to end: gateway base,
 * block-checkout integration, the shared SPAYD/IBAN/QR primitives.
 *
 * Optional discount: when discount_fixed or discount_percent is set > 0 in the
 * gateway settings, SurchargeFee is registered with a negative amount so that
 * the cart total updates live when the customer selects bank transfer.
 */
final class Module extends CoreModule
{
    public function id(): string
    {
        return 'bankwire';
    }

    public function name(): string
    {
        return __('Bankovni prevod + QR platba', 'bankglyph-qr-payments');
    }

    public function description(): string
    {
        return __('Platba prevodem se scannovatelnym QR kodem (CZ QR Platba / SK Pay by square).', 'bankglyph-qr-payments');
    }

    public function group(): string
    {
        return 'payment';
    }

    public function paymentGatewayId(): string
    {
        return 'shaim_bankwire';
    }

    public function defaultEnabled(): bool
    {
        return true;
    }

    /**
     * @return string[]
     */
    public function usage(): array
    {
        return [
            __('Prida do pokladny platbu bankovnim prevodem a k ni QR kod, podle ktereho zakaznik zaplati z mobilni banky bez prepisovani cisla uctu.', 'bankglyph-qr-payments'),
            __('Vlastni stranku nastaveni modul nema - vse najdete ve WooCommerce - Nastaveni - Platby - Bankovni prevod (QR platba), kde platbu take musite zapnout (vychozi je vypnuta).', 'bankglyph-qr-payments'),
            __('Aby se QR kod vykreslil, vyplnte IBAN, nebo cislo uctu a kod banky; bez nich se platba nabidne, ale kod chybi.', 'bankglyph-qr-payments'),
            __('Zakaznik QR kod uvidi na dekovaci strance po objednavce a v e-mailu s objednavkou.', 'bankglyph-qr-payments'),
            __('Slevu za platbu prevodem zapnete zadanim pevne castky nebo procent - v kosiku se prepocita hned po vyberu teto platby.', 'bankglyph-qr-payments'),
        ];
    }

    public function boot(): void
    {
        add_filter('woocommerce_payment_gateways', static function (array $gateways): array {
            $gateways[] = Gateway::class;

            return $gateways;
        });

        add_action('woocommerce_blocks_payment_method_type_registration', static function ($registry): void {
            if (class_exists(AbstractPaymentMethodType::class)) {
                $registry->register(new Blocks());
            }
        });

        // Sleva za platbu prevodem: SurchargeFee s zapornou hodnotou.
        // Label zobrazujeme jen kdyz je skutecne sleva nenulova.
        SurchargeFee::register(
            'shaim_bankwire',
            static function (): string {
                return __('Sleva za platbu prevodem', 'bankglyph-qr-payments');
            },
            static function ($cart): float {
                return (new Gateway())->calculateDiscount($cart);
            }
        );
    }
}
