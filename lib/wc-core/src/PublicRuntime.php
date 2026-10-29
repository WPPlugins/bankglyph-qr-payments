<?php

declare(strict_types=1);

namespace Shaim\BankwireQr\WcCore;

/**
 * Runtime for public standalone plugins distributed through WordPress.org.
 *
 * It intentionally contains only the common solo lifecycle: activation,
 * compatibility declarations, upgrades, module boot and settings. Licensing
 * and self-hosted updates are not part of this runtime, so WordPress can manage
 * updates from the public plugin directory.
 */
final class PublicRuntime
{
    public static function boot(Module $module, string $pluginFile, string $version): void
    {
        register_activation_hook($pluginFile, static function () use ($module) {
            $module->install();
            self::flushRewriteRules($module);
        });

        add_action('before_woocommerce_init', static function () use ($pluginFile) {
            if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', $pluginFile, true);
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', $pluginFile, true);
            }
        });

        add_action('plugins_loaded', static function () use ($module, $pluginFile, $version) {
            if (!class_exists('WooCommerce')) {
                add_action('admin_notices', static function () use ($module) {
                    echo '<div class="notice notice-error"><p><strong>' . esc_html($module->name()) . '</strong> ' . esc_html__('requires WooCommerce to be active.', 'bankglyph-qr-payments') . '</p></div>';
                });

                return;
            }

            $suite = Suite::instance();
            $base = plugin_dir_url($pluginFile);
            $moduleClass = get_class($module);
            $pos = strrpos($moduleClass, '\\');
            $suite->registerAssetBase($pos !== false ? substr($moduleClass, 0, $pos) : $moduleClass, $base);
            $suite->registerAssetBase('Shaim\\BankwireQr\\WcSuite\\Pickup', $base);
            $suite->registerAssetBase('Shaim\\BankwireQr\\WcSuite\\Admin', $base);

            self::maybeUpgrade($module, $pluginFile, $version);

            if ($module->group() === 'payment') {
                $module->boot();
            } else {
                add_action('woocommerce_init', [$module, 'boot']);
            }

            add_action('admin_menu', static function () use ($module, $pluginFile) {
                self::registerAdmin($module, $pluginFile);
            });

            add_filter('plugin_action_links_' . plugin_basename($pluginFile), static function ($links) use ($module) {
                return array_merge(self::actionLinks($module), (array) $links);
            });
        });
    }

    private static function maybeUpgrade(Module $module, string $pluginFile, string $version): void
    {
        $slug = dirname(plugin_basename($pluginFile));
        $option = 'shaim_schema_ver_' . str_replace('-', '_', $slug);
        if ((string) get_option($option, '') === $version) {
            return;
        }

        $module->install();
        // plugins_loaded bezi driv, nez WordPress vytvori globalni WP_Rewrite.
        // Registraci endpointu i flush proto odlozime na init (jako SoloRuntime).
        add_action('init', static function () use ($module) {
            self::flushRewriteRules($module);
        }, 99);
        self::migrateSettings($module);
        update_option($option, $version, false);
    }

    private static function flushRewriteRules(Module $module): void
    {
        if ($module->registerRewriteRules()) {
            flush_rewrite_rules(false);
        }
    }

    private static function migrateSettings(Module $module): void
    {
        try {
            $page = $module->settingsPage();
            if ($page !== null) {
                $page->migrateSecrets();
                $page->migrateValues();
            }
        } catch (\Throwable $e) {
            return;
        }
    }

    /**
     * @return string[]
     */
    private static function actionLinks(Module $module): array
    {
        $links = [];

        $page = $module->settingsPage();
        $gatewayId = $module->paymentGatewayId();
        if ($page !== null) {
            $links[] = '<a href="' . esc_url(admin_url('admin.php?page=' . $page->menuSlug())) . '">' . esc_html__('Settings', 'bankglyph-qr-payments') . '</a>';
        } elseif ($gatewayId !== null) {
            $links[] = '<a href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=' . $gatewayId)) . '">' . esc_html__('Settings', 'bankglyph-qr-payments') . '</a>';
        } elseif ($module->group() === 'shipping') {
            $links[] = '<a href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=shipping')) . '">' . esc_html__('Settings', 'bankglyph-qr-payments') . '</a>';
        }

        foreach ($module->adminPages() as $adminPage) {
            if (isset($adminPage['slug'], $adminPage['title'])) {
                $links[] = '<a href="' . esc_url(admin_url('admin.php?page=' . (string) $adminPage['slug'])) . '">' . esc_html((string) $adminPage['title']) . '</a>';
            }
        }

        return $links;
    }

    /**
     * Adresa formulare hodnoceni na WordPress.org. Kompatibilni build na nasich webech
     * nese historicky adresar shaim-* a vlastni stranku na WordPress.org nema.
     *
     * @param string $slug
     *
     * @return string
     */
    public static function reviewUrl(string $slug): string
    {
        if ($slug === '' || $slug === '.' || strncmp($slug, 'shaim-', 6) === 0) {
            return '';
        }

        return 'https://wordpress.org/support/plugin/' . rawurlencode($slug) . '/reviews/#new-post';
    }

    private static function registerAdmin(Module $module, string $pluginFile): void
    {
        Admin\UsageBlock::setReviewUrl(self::reviewUrl(dirname(plugin_basename($pluginFile))));

        $page = $module->settingsPage();
        if ($page !== null) {
            $module->registerSettingsNotices();
            $page->setUsage($module->usage());
            add_submenu_page('', $page->title(), $page->title(), 'manage_woocommerce', $page->menuSlug(), [$page, 'render']);
        }

        // Navod na obrazovkach, ktere nase SettingsPage nepouzivaji (nativni
        // nastaveni platebni brany, WooCommerce - Doprava).
        Admin\UsageBlock::hook($module);

        foreach ($module->adminPages() as $adminPage) {
            if (!isset($adminPage['slug'], $adminPage['title'], $adminPage['callback'])) {
                continue;
            }

            $parentSlug = isset($adminPage['parent_slug']) ? (string) $adminPage['parent_slug'] : '';
            // Modul bez vlastni SettingsPage nema navod kde ukazat - dostane ho
            // nad svoji jedinou obrazovku.
            $callback = $page === null
                ? Admin\UsageBlock::wrap($adminPage['callback'], $module->usage())
                : $adminPage['callback'];
            add_submenu_page($parentSlug, (string) $adminPage['title'], (string) $adminPage['title'], 'manage_woocommerce', (string) $adminPage['slug'], $callback);
        }
    }
}
