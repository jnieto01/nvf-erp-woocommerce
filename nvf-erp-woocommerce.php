<?php
/**
 * Plugin Name:          NVF ERP para WooCommerce
 * Plugin URI:           https://github.com/jnieto01/nvf-erp-woocommerce
 * Description:          Conecta la tienda con NVF ERP: le envía los pedidos, pagos y notas de los clientes, y recibe del ERP los productos, el stock, los precios y los estados de los pedidos.
 * Version:              0.3.0
 * Requires at least:    6.4
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * Author:               NVF Solutions
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          nvf-erp-woocommerce
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 *
 * @package NvfErp\WooCommerce
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

define('NVF_ERP_WC_VERSION', '0.3.0');
define('NVF_ERP_WC_FILE', __FILE__);

// La librería de NVF ERP (MIT) viaja dentro del plugin, en lib/store-sdk; si el sitio ya la
// carga por Composer, se usa esa.
spl_autoload_register(static function (string $class): void {
    $map = [
        'NvfErp\\StoreSdk\\' => __DIR__ . '/lib/store-sdk/src/',
        'NvfErp\\WooCommerce\\' => __DIR__ . '/includes/',
    ];
    foreach ($map as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});

NvfErp\WooCommerce\Plugin::boot(__FILE__);
