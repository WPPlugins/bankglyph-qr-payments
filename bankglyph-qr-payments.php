<?php

/**
 * Plugin Name:       QR platba bankovním převodem pro WooCommerce (SPAYD a Pay by square)
 * Plugin URI:        https://woomoduly.cz/produkt/bankovni-prevod-qr-platba/
 * Description:       Adds bank transfer payments with locally generated SPAYD QR codes and Slovak Pay by square support.
 * Version:           1.0.7
 * Author:            WooModuly.cz
 * Author URI:        https://woomoduly.cz/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bankglyph-qr-payments
 * Requires Plugins:  woocommerce
 * Requires PHP:      7.4
 * Requires at least: 6.5
 * WC requires at least: 8.2
 * WC tested up to:   10.8
 */

if (!defined('ABSPATH')) {
    exit;
}

// The official WordPress.org build must not boot beside the legacy package.
// Compatibility builds keep the legacy directory name and intentionally skip this guard.
$shaimPublicConflict = static function () {
    if (basename(__DIR__) === 'shaim-bankwire') {
        return false;
    }

    $paidPlugin = 'shaim-bankwire/shaim-bankwire.php';
    $activePlugins = function_exists('get_option') ? (array) get_option('active_plugins', []) : [];
    $networkPlugins = function_exists('get_site_option')
        ? (array) get_site_option('active_sitewide_plugins', [])
        : [];

    return in_array($paidPlugin, $activePlugins, true) || isset($networkPlugins[$paidPlugin]);
};

if ($shaimPublicConflict()) {
    if (function_exists('add_action')) {
        add_action('admin_notices', static function () {
            echo '<div class="notice notice-error"><p>'
                . esc_html__('Deactivate the legacy WooModuly build before using this WordPress.org plugin.', 'bankglyph-qr-payments')
                . '</p></div>';
        });
    }
    unset($shaimPublicConflict);

    return;
}
unset($shaimPublicConflict);

// Per-plugin konstanty (unikatni prefix) - zrcadlo hub konstant, aby 2 solo
// pluginy vedle sebe nesdilely cesty/URL (sdilene jmeno vyhraje prvni nactene).
define('SHAIM_BANKWIRE_VERSION', '1.0.7');
define('SHAIM_BANKWIRE_FILE', __FILE__);
define('SHAIM_BANKWIRE_DIR', plugin_dir_path(__FILE__));
define('SHAIM_BANKWIRE_URL', plugin_dir_url(__FILE__));


// Mini PSR-4 autoloader. Namespace je per-plugin (Shaim\BankwireQr\...) - kazdy
// solo plugin tak ma VLASTNI kopii jadra i vendoru pod vlastnim jmenem, takze
// se dva pluginy ruznych verzi nikdy nepobiji na sdilene tride.
spl_autoload_register(static function ($class) {
    static $map = [
        'Shaim\\BankwireQr\\WcSuite\\' => __DIR__ . '/src/',
        'Shaim\\BankwireQr\\WcCore\\'  => __DIR__ . '/lib/wc-core/src/',
        'Shaim\\BankwireQr\\chillerlan\\QRCode\\' => __DIR__ . '/lib/vendor/chillerlan/php-qrcode/src/',
        'Shaim\\BankwireQr\\chillerlan\\Settings\\' => __DIR__ . '/lib/vendor/chillerlan/php-settings-container/src/',
    ];
    foreach ($map as $prefix => $base) {
        $len = strlen($prefix);
        if (strncmp($class, $prefix, $len) !== 0) {
            continue;
        }
        $file = $base . str_replace('\\', '/', substr($class, $len)) . '.php';
        if (is_file($file)) {
            require $file;
        }

        return;
    }
});

\Shaim\BankwireQr\WcCore\PublicRuntime::boot(new \Shaim\BankwireQr\WcSuite\Modules\BankwireQr\Module(), __FILE__, SHAIM_BANKWIRE_VERSION);