<?php

declare(strict_types=1);

namespace NvfErp\WooCommerce;

use NvfErp\StoreSdk\Exception\RejectedException;
use NvfErp\StoreSdk\Exception\UnavailableException;

defined('ABSPATH') || exit;

/**
 * Tienda → ERP. Cada cambio de un pedido deja una tarea en el Action Scheduler (una sola por
 * pedido a la vez); la tarea arma el pedido como está en ese momento y lo envía, así el
 * cliente nunca espera al ERP. Si el ERP no responde, se reintenta durante un día.
 */
final class Outbound
{
    public const ACTION = 'nvf_erp_wc_send';

    /** Espera antes de cada reintento, en segundos (1 min … 12 h: algo más de un día en total). */
    private const BACKOFF = [60, 300, 900, 3600, 3 * 3600, 6 * 3600, 12 * 3600];

    /** Mientras se aplica un aviso del ERP: lo que cambia no vuelve al ERP como eco. */
    private static bool $applyingErp = false;

    public function register(): void
    {
        add_action('woocommerce_new_order', [self::class, 'queue_order'], 20);
        add_action('woocommerce_update_order', [self::class, 'queue_order'], 20);
        add_action('woocommerce_order_status_changed', [self::class, 'queue_order'], 20);
        add_action('woocommerce_payment_complete', [self::class, 'queue_payment'], 20);
        add_action('woocommerce_order_fully_refunded', [self::class, 'queue_payment'], 20);
        add_action('woocommerce_checkout_order_processed', [self::class, 'queue_note'], 20);
        add_action('woocommerce_store_api_checkout_order_processed', static function ($order): void {
            self::queue_note($order instanceof \WC_Order ? $order->get_id() : (int) $order);
        }, 20);
        add_action(self::ACTION, [self::class, 'run'], 10, 3);
    }

    /** @template T @param callable(): T $fn @return T */
    public static function as_erp(callable $fn): mixed
    {
        self::$applyingErp = true;
        try {
            return $fn();
        } finally {
            self::$applyingErp = false;
        }
    }

    public static function queue_order(int|string $orderId): void
    {
        self::queue('order', (int) $orderId);
    }

    public static function queue_payment(int|string $orderId): void
    {
        self::queue('payment', (int) $orderId);
    }

    public static function queue_note(int|string $orderId): void
    {
        self::queue('message', (int) $orderId);
    }

    private static function queue(string $type, int $orderId): void
    {
        if (self::$applyingErp || $orderId <= 0 || Settings::webhook_url() === '' || !function_exists('as_enqueue_async_action')) {
            return;
        }
        $args = [$type, $orderId, 0];
        // Una tarea pendiente por pedido y tipo: varios cambios seguidos salen en un envío.
        // Solo si está esperando: si ya está corriendo, puede haber leído el pedido antes de
        // este cambio y hace falta otra.
        if (self::pending($args)) {
            return;
        }
        as_enqueue_async_action(self::ACTION, $args, Plugin::GROUP, true);
    }

    /** @param list<mixed> $args */
    public static function pending(array $args): bool
    {
        return as_get_scheduled_actions(['hook' => self::ACTION, 'args' => $args, 'group' => Plugin::GROUP,
            'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1], 'ids') !== [];
    }

    /** La tarea: arma el aviso con el pedido actual y lo envía. */
    public static function run(string $type, int $orderId, int $attempt = 0): void
    {
        $order = wc_get_order($orderId);
        if (!$order instanceof \WC_Order || $order instanceof \WC_Order_Refund) {
            return;
        }
        $data = match ($type) {
            'order' => Mapper::order($order),
            'payment' => Mapper::payment($order),
            'message' => Mapper::note($order),
            default => null,
        };
        $ref = '#' . $order->get_order_number();
        if ($data === null) {
            return; // nada que enviar (un borrador, un pedido sin pago o sin nota)
        }
        $client = Plugin::client();
        if ($client === null) {
            Store::log('out', $type, $ref, 'failed', __('Falta la dirección del webhook o el secreto.', 'nvf-erp-woocommerce'));
            return;
        }
        try {
            $client->send($type, $data);
            Store::log('out', $type, $ref, 'ok');
        } catch (RejectedException $e) {
            // 4xx: reintentar no lo arregla (secreto, canal o datos)
            Store::log('out', $type, $ref, 'rejected', sprintf('HTTP %d', $e->status));
        } catch (\InvalidArgumentException $e) {
            Store::log('out', $type, $ref, 'rejected', $e->getMessage());
        } catch (UnavailableException $e) {
            if ($attempt >= count(self::BACKOFF)) {
                Store::log('out', $type, $ref, 'failed', $e->getMessage());
                return;
            }
            // Se vuelve a armar en el reintento: si el pedido cambió, sale lo último
            as_schedule_single_action(time() + self::BACKOFF[$attempt], self::ACTION, [$type, $orderId, $attempt + 1], Plugin::GROUP);
            Store::log('out', $type, $ref, 'retry', $e->getMessage());
        }
    }
}
