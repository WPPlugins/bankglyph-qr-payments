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
        return __('Bank transfer + QR payment', 'bankglyph-qr-payments');
    }

    public function description(): string
    {
        return __('Payment by bank transfer with a scannable QR code (CZ QR Platba / SK Pay by square).', 'bankglyph-qr-payments');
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
            __('It adds bank transfer payment to checkout with a QR code that the customer can use to pay from a mobile banking app without retyping the account number.', 'bankglyph-qr-payments'),
            __('The module has no settings page of its own - everything is under WooCommerce - Settings - Payments - Bank transfer (QR payment), where you must also enable the payment method (it is disabled by default).', 'bankglyph-qr-payments'),
            __('For the QR code to be generated, enter an IBAN, or an account number and bank code; without them, the payment method is offered but the code is missing.', 'bankglyph-qr-payments'),
            __('The customer sees the QR code on the order confirmation page and in the order e-mail.', 'bankglyph-qr-payments'),
            __('Enable a bank transfer discount by entering a fixed amount or percentage - it is recalculated in the cart as soon as this payment method is selected.', 'bankglyph-qr-payments'),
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
        // 2026-10-24 - sleva se zadava vcetne DPH jako v PS: pevnych 20 = o 20 mene, ne 24,20 (PAY-C-06).
        SurchargeFee::register(
            'shaim_bankwire',
            static function (): string {
                return __('Bank transfer discount', 'bankglyph-qr-payments');
            },
            static function ($cart): float {
                return (new Gateway())->calculateDiscount($cart);
            },
            true,
            true
        );
    }
}
