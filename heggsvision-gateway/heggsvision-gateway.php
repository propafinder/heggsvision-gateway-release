<?php
/**
 * Plugin Name: heggsvision Gateway for WooCommerce
 * Description: WooCommerce payment gateway that routes orders through heggsvision.
 * Version: 0.1.7
 * Author: heggsvision
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 9.6
 * Update URI: https://github.com/propafinder/heggsvision-gateway-release
 * Text Domain: heggsvision-gateway
 */

if (!defined('ABSPATH')) {
    exit;
}

define('HEGGSVISION_GATEWAY_VERSION', '0.1.7');
define('HEGGSVISION_GATEWAY_FILE', __FILE__);
define('HEGGSVISION_GATEWAY_PATH', plugin_dir_path(__FILE__));
define('HEGGSVISION_GATEWAY_URL', plugin_dir_url(__FILE__));

require_once HEGGSVISION_GATEWAY_PATH . 'includes/class-heggsvision-updater.php';
Heggsvision_Updater::init();

add_action('before_woocommerce_init', static function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            HEGGSVISION_GATEWAY_FILE,
            true
        );
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'cart_checkout_blocks',
            HEGGSVISION_GATEWAY_FILE,
            false
        );
    }
});

add_action('plugins_loaded', function () {
    if (!class_exists('WC_Payment_Gateway')) {
        add_action('admin_notices', static function () {
            echo '<div class="notice notice-error"><p>';
            echo esc_html__('heggsvision Gateway requires WooCommerce to be installed and active.', 'heggsvision-gateway');
            echo '</p></div>';
        });
        return;
    }

    load_plugin_textdomain('heggsvision-gateway', false, dirname(plugin_basename(__FILE__)) . '/languages');

    require_once HEGGSVISION_GATEWAY_PATH . 'includes/class-heggsvision-logger.php';
    require_once HEGGSVISION_GATEWAY_PATH . 'includes/class-heggsvision-signature.php';
    require_once HEGGSVISION_GATEWAY_PATH . 'includes/class-heggsvision-api-client.php';
    require_once HEGGSVISION_GATEWAY_PATH . 'includes/class-heggsvision-webhook-handler.php';
    require_once HEGGSVISION_GATEWAY_PATH . 'includes/class-wc-gateway-heggsvision.php';

    add_filter('woocommerce_payment_gateways', function ($gateways) {
        $gateways[] = 'WC_Gateway_Heggsvision';
        return $gateways;
    });

    new Heggsvision_Webhook_Handler();
}, 20);

register_activation_hook(__FILE__, static function (): void {
    if (!class_exists('WooCommerce')) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die(
            esc_html__('heggsvision Gateway requires WooCommerce. Please install and activate WooCommerce first.', 'heggsvision-gateway'),
            'Plugin dependency check',
            ['back_link' => true]
        );
    }
});

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    $settings_url = admin_url('admin.php?page=wc-settings&tab=checkout&section=heggsvision');
    array_unshift($links, '<a href="' . esc_url($settings_url) . '">' . esc_html__('Settings', 'heggsvision-gateway') . '</a>');
    return $links;
});
