=== QR platba bankovním převodem pro WooCommerce (SPAYD a Pay by square) ===
Contributors: dominikshaim
Tags: QR platba, bankovní převod, spayd, pay by square, woocommerce
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 8.2
WC tested up to: 10.8
Stable tag: 1.0.9
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds bank transfer payments with locally generated SPAYD QR codes and Slovak Pay by square support.

== Description ==

BankGlyph QR Payments for WooCommerce adds an offline bank transfer gateway to the classic and block checkout. After an order is placed, the plugin shows the payment details and a QR code on the order-received page and in supported HTML order emails.

For the main account, enter either an IBAN or a Czech domestic account number together with its bank code. A Czech domestic account is converted to a CZ IBAN locally. You can also configure an optional BIC/SWIFT code, a fallback IBAN for non-CZK orders, and individual IBAN/BIC rules for selected currencies.

By default, an IBAN beginning with SK uses Slovak Pay by square and every other IBAN uses a locally rendered Czech SPAYD payload. Optional customer-country routing can instead use SPAYD for Czech customers, Pay by square for Slovak customers, and an EPC QR code for other customers paying in EUR.

The variable symbol can use the order number or order ID. The recipient message supports the `{order_number}` placeholder. An optional fixed discount, percentage discount, or both can be applied when the customer selects this payment method. The discount can have a minimum order value, a maximum amount, and excluded customer roles. The gateway can also be limited to selected shipping methods and can move new orders to a chosen WooCommerce status.

The gateway places the order on hold while waiting for payment. The plugin declares compatibility with HPOS and the WooCommerce block checkout.

The public plugin does not contact WooModuly.cz for licensing, telemetry, or updates. WordPress.org provides updates for this version.

== External service: QRGenerator.sk ==

The plugin calls `https://api.qrgenerator.sk/by-square/pay/qr.png` only when WooCommerce renders payment instructions routed to Slovak Pay by square and no reusable result is cached. This happens for an SK IBAN with the default routing, or for a Slovak customer when optional customer-country routing is enabled.

The GET query contains the IBAN, order amount and currency, the current due date, variable symbol, an empty specific symbol, constant symbol `0`, recipient message, the store name as beneficiary name, and image rendering options. The merchant-defined recipient message is sent after `{order_number}` is replaced. The service returns a Pay by square PNG. BIC/SWIFT and separate customer name, email, billing, or shipping fields are not added to the request.

Like any server-side HTTP request, the service receives the shop server IP address. The request uses a fixed web browser User-Agent.

A successful PNG is stored in the WooCommerce order and reused while the IBAN and amount remain unchanged. A failed request is cached for 10 minutes before another request can be attempted. The request timeout is 5 seconds.

QRGenerator.sk requires no account or API key. Its documentation states that API data is processed to create the response and is not stored, shared, or forwarded. The same page states that free use is subject to its Fair Use Policy.

[Service documentation, data-handling statement, and Fair Use Policy](https://www.qrgenerator.sk/)

No payment details are sent to QRGenerator.sk when the payment is routed to SPAYD or EPC; those QR codes are generated locally.

== Installation ==

1. Install and activate the plugin in WordPress.
2. Open WooCommerce > Settings > Payments and open the bank transfer QR payment gateway.
3. Enable the gateway and enter the main IBAN, or a Czech account number and bank code.
4. Optionally configure currency accounts, QR routing, the recipient message, payment discount rules, shipping restrictions, and the resulting order status.

WooCommerce must be active.

== Frequently Asked Questions ==

= Which QR formats are supported? =

By default, an IBAN beginning with `SK` uses Slovak Pay by square through QRGenerator.sk and every other IBAN uses locally rendered SPAYD. Optional customer-country routing adds locally rendered EPC QR for eligible EUR orders outside the Czech Republic and Slovakia.

= Which bank details can I configure? =

You can enter a primary IBAN and optional BIC/SWIFT, or generate the primary CZ IBAN from a Czech account number and four-digit bank code. A fallback account can be used for non-CZK orders, and individual currencies can have their own IBAN and BIC/SWIFT.

= Where is the QR code displayed? =

It is displayed on the order-received page and in the new order, customer on-hold, and customer invoice HTML emails. Plain-text emails contain no QR image.

= Does the plugin support HPOS and the block checkout? =

Yes. It declares compatibility with HPOS and registers the payment method for the WooCommerce block checkout as well as the classic checkout.

= Do I need a license key? =

No. This public version is free and WordPress.org provides its updates.

== Screenshots ==

1. Gateway settings with the primary account, optional non-CZK account, variable symbol, recipient message, and payment discount.
2. BankGlyph QR Payments available in the classic WooCommerce checkout.
3. BankGlyph QR Payments available in the WooCommerce block checkout.
4. Payment instructions and the generated SPAYD QR code after an order is placed.

== Changelog ==

= 1.0.9 =
* Fixed the bank transfer discount being applied when the selected shipping method is not one of those for which the payment method is offered.
* The help text names the payment method as it appears in the WooCommerce payment settings.
* The Czech language pack now includes the texts added in version 1.0.8.

= 1.0.8 =
* Fixed the bank transfer discount with the WOOCS currency switcher: the fixed discount, the minimum order total and the maximum discount are set in the shop base currency and are now converted to the currency of the customer's cart.
* Fixed the block checkout: when a parallel request of the same customer (for example saving the address) overwrote the selected payment method, the order could be placed with the discount or fee of a different payment method. The order is now stopped, the order summary shows the total for the selected payment method and the customer places the order again.
* Added the invoice number as a variable symbol option. It is used when the order already has an invoice the first time the payment details are shown, for example when the invoice is issued at the order status set after selecting the payment. With PDF Invoices & Packing Slips the invoice must exist before the first order e-mail. Otherwise the order number is used.

= 1.0.7 =
* Fixed missing QR images in transactional e-mails sent through Brevo: the e-mail now links to a PNG stored on the shop server.

= 1.0.6 =
* Added the recipient name to the Czech QR Payment code.
* Added the recipient to the Slovak PAY by square code; no QR code is shown when no bank account is set up in the order currency (for example a CZK order with only a EUR account).
* Fixed shop names with special characters such as & being shown as HTML entities in the QR payment.
* Fixed the tax and minimum amount of the bank transfer discount; VAT-exempt customers now get the full discount.

= 1.0.5 =
* Switched the source strings to English; Czech and Slovak are regular translations now.
* Added a link to rate the plugin on WordPress.org to the settings page.

= 1.0.4 =
* Fixed the Slovak Pay by square QR code for SK bank accounts: the QR service rejected the requested image size, so the thank-you page and order e-mails showed no QR code.

= 1.0.3 =
* Fixed order e-mails with the QR code on stores that send mail through FluentSMTP API connections (Brevo, Amazon SES, Mailgun, SendGrid, Postmark and others): in 1.0.2 such an e-mail was not sent and the checkout ended with an error.

= 1.0.2 =
* Fixed the QR code in order e-mails: it is now an embedded PNG image, so Gmail, Outlook and Seznam.cz webmail show it instead of an empty space.

= 1.0.1 =
* Added currency-specific accounts and optional SPAYD, Pay by square, and EPC routing.
* Added shipping-method restrictions, selectable order status, and more precise discount rules.

= 1.0.0 =
* Initial public release as a standalone free plugin.
