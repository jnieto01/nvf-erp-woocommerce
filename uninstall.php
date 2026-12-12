<?php
/**
 * Al borrar el plugin (no al desactivarlo): sus tablas, sus ajustes con el secreto y sus
 * tareas. Los productos y pedidos de la tienda quedan como están.
 *
 * @package NvfErp\WooCommerce
 */

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

global $wpdb;
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}nvf_erp_events");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}nvf_erp_log");
foreach (['nvf_erp_wc_db_version', 'nvf_erp_wc_secret', 'nvf_erp_wc_webhook_url', 'nvf_erp_wc_settings'] as $option) {
    delete_option($option);
}
if (function_exists('as_unschedule_all_actions')) {
    foreach (['nvf_erp_wc_send', 'nvf_erp_wc_images', 'nvf_erp_wc_cleanup'] as $hook) {
        as_unschedule_all_actions($hook);
    }
}
