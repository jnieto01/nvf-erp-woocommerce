<?php

declare(strict_types=1);

namespace NvfErp\WooCommerce;

use NvfErp\StoreSdk\Client;
use NvfErp\StoreSdk\Receiver;

defined('ABSPATH') || exit;

/** Arranque: une los ajustes, los envíos al ERP y la dirección que recibe sus avisos. */
final class Plugin
{
    /** Grupo de las tareas en el Action Scheduler de WooCommerce. */
    public const GROUP = 'nvf-erp';

    public static function boot(string $file): void
    {
        register_activation_hook($file, [Store::class, 'install']);
        add_action('before_woocommerce_init', static function () use ($file): void {
            // Usa solo la API de pedidos de WooCommerce: compatible con HPOS
            if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', $file, true);
            }
        });
        add_action('plugins_loaded', static function (): void {
            if (!class_exists('WooCommerce')) {
                add_action('admin_notices', static function (): void {
                    echo '<div class="notice notice-error"><p>' . esc_html__('NVF ERP para WooCommerce necesita WooCommerce activo.', 'nvf-erp-woocommerce') . '</p></div>';
                });
                return;
            }
            Store::maybe_upgrade();
            (new Settings())->register();
            (new Outbound())->register();
            (new Inbound())->register();
            (new Catalog())->register();
            PagoMovil::register();
            Store::register_cleanup();
        });
    }

    /**
     * El cliente para enviar al ERP, o null si falta la dirección o el secreto. Un intento por
     * vez: los reintentos los agenda el Action Scheduler, sin frenar a nadie.
     */
    public static function client(int $maxAttempts = 1): ?Client
    {
        $url = Settings::webhook_url();
        $secret = SecretBox::get();
        if ($url === '' || $secret === '') {
            return null;
        }
        return new Client($url, $secret, new WpTransport(), $maxAttempts, 15);
    }

    public static function receiver(): ?Receiver
    {
        $secret = SecretBox::get();
        return $secret === '' ? null : new Receiver($secret);
    }
}
