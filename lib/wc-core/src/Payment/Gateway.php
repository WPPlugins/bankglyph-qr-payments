<?php

declare(strict_types=1);

namespace Shaim\BankwireQr\WcCore\Payment;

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

        return true;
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
