<?php

declare(strict_types=1);

namespace NvfErp\WooCommerce;

use NvfErp\StoreSdk\Exception\InvalidNoticeException;
use NvfErp\StoreSdk\Notice;

defined('ABSPATH') || exit;

/**
 * ERP → tienda: POST /wp-json/nvf-erp/v1/push. Se verifica la firma con el secreto del canal
 * (sin firma válida no se toca nada), se descarta lo repetido y se aplica.
 * Respuestas: 200 aplicado (o repetido, o sin nada que cambiar), 401 firma, hora o versión,
 * 503 sin secreto configurado, 500 error al aplicar (el ERP reintenta).
 */
final class Inbound
{
    public const NS = 'nvf-erp/v1';
    public const ROUTE = '/push';

    public function register(): void
    {
        add_action('rest_api_init', function (): void {
            register_rest_route(self::NS, self::ROUTE, [
                'methods' => 'POST',
                'callback' => [$this, 'receive'],
                // Pública a propósito: quien llama se identifica con la firma, no con un usuario
                'permission_callback' => '__return_true',
            ]);
        });
    }

    public function receive(\WP_REST_Request $request): \WP_REST_Response
    {
        $receiver = Plugin::receiver();
        if ($receiver === null) {
            return new \WP_REST_Response(['error' => 'not-configured'], 503);
        }
        $headers = [];
        foreach (['X-NVF-Event-Id', 'X-NVF-Timestamp', 'X-NVF-Signature', 'X-NVF-Version'] as $h) {
            $v = $request->get_header($h);
            if ($v !== null) {
                $headers[$h] = $v;
            }
        }
        try {
            $notice = $receiver->verify($headers, $request->get_body());
        } catch (InvalidNoticeException $e) {
            Store::log('in', 'push', '', 'rejected', $e->reason);
            return new \WP_REST_Response(['error' => $e->reason], 401);
        }
        $store = new Store();
        if ($store->has($notice->eventId)) {
            return new \WP_REST_Response(['ok' => true, 'repeated' => true], 200);
        }
        try {
            [$ref, $status, $detail] = Outbound::as_erp(fn () => self::apply($notice));
        } catch (\Throwable $e) {
            Store::log('in', $notice->type, '', 'failed', $e->getMessage());
            return new \WP_REST_Response(['error' => 'apply'], 500);
        }
        $store->remember($notice->eventId);
        Store::log('in', $notice->type, $ref, $status, $detail);
        return new \WP_REST_Response(['ok' => true], 200);
    }

    /** @return array{0: string, 1: string, 2: string} referencia, estado y detalle para el registro */
    public static function apply(Notice $n): array
    {
        $d = $n->data;
        return match ($n->type) {
            'product' => Catalog::apply_product($d),
            'stock' => Catalog::apply_stock($d),
            'price' => Catalog::apply_price($d),
            'order' => self::order($d),
            'message' => self::message($d),
            default => ['', 'skipped', 'tipo desconocido: ' . $n->type],
        };
    }

    /** @param array<string, mixed> $d */
    private static function order(array $d): array
    {
        $order = wc_get_order((int) ($d['externalId'] ?? 0));
        $ref = (string) ($d['number'] ?? $d['externalId'] ?? '');
        if (!$order instanceof \WC_Order || $order instanceof \WC_Order_Refund) {
            return [$ref, 'skipped', 'el pedido no está en la tienda'];
        }
        $ref = '#' . $order->get_order_number() . ($ref !== '' ? ' · ' . $ref : '');
        if (!Settings::enabled('orders')) {
            return [$ref, 'skipped', 'desactivado en los ajustes'];
        }
        $status = (string) ($d['status'] ?? '');
        $number = (string) ($d['number'] ?? '');
        $invoice = (string) ($d['invoice'] ?? '');
        $tracking = isset($d['tracking']) ? (string) $d['tracking'] : '';
        if ($number !== '') {
            $order->update_meta_data('_nvf_erp_number', $number);
        }
        if ($invoice !== '') {
            $order->update_meta_data('_nvf_erp_invoice', $invoice);
        }
        if ($tracking !== '') {
            $order->update_meta_data('_nvf_erp_tracking', $tracking);
        }
        $last = (string) $order->get_meta('_nvf_erp_status');
        $order->update_meta_data('_nvf_erp_status', $status);
        $label = [
            'received' => __('recibido', 'nvf-erp-woocommerce'), 'accepted' => __('aceptado', 'nvf-erp-woocommerce'),
            'invoiced' => __('facturado', 'nvf-erp-woocommerce'), 'shipped' => __('enviado', 'nvf-erp-woocommerce'),
            'delivered' => __('entregado', 'nvf-erp-woocommerce'), 'cancelled' => __('cancelado', 'nvf-erp-woocommerce'),
            'returned' => __('devuelto', 'nvf-erp-woocommerce'),
        ][$status] ?? $status;
        $note = $number !== ''
            ? sprintf(__('NVF ERP: pedido %1$s %2$s.', 'nvf-erp-woocommerce'), $number, $label)
            : sprintf(__('NVF ERP: pedido %s.', 'nvf-erp-woocommerce'), $label);
        if ($invoice !== '') {
            $note .= ' ' . sprintf(__('Factura %s.', 'nvf-erp-woocommerce'), $invoice);
        }
        if ($tracking !== '') {
            $note .= ' ' . sprintf(__('Seguimiento: %s.', 'nvf-erp-woocommerce'), $tracking);
        }
        if (!empty($d['creditNotes']) && is_array($d['creditNotes'])) {
            $note .= ' ' . sprintf(__('Notas de crédito: %s.', 'nvf-erp-woocommerce'), implode(', ', array_map('strval', $d['creditNotes'])));
        }
        // El banco confirmó el Pago Móvil que informó el cliente: el pedido queda pagado
        if (($d['payment'] ?? '') === 'paid' && PagoMovil::reported($order) !== null && !$order->is_paid()) {
            $order->add_order_note(__('NVF ERP: el banco confirmó el Pago Móvil.', 'nvf-erp-woocommerce'));
            // guarda también lo anotado arriba (número, factura) y pasa a «procesando»
            $order->payment_complete((string) $order->get_meta(PagoMovil::META_REFERENCE));
        }
        // Lo que cambia el estado en WooCommerce: cancelado (si no se completó) y entregado
        $wc = $order->get_status();
        $to = match (true) {
            $status === 'cancelled' && !in_array($wc, ['completed', 'refunded', 'cancelled'], true) => 'cancelled',
            $status === 'delivered' && in_array($wc, ['pending', 'on-hold', 'processing'], true) => 'completed',
            default => null,
        };
        if ($to !== null) {
            $order->update_status($to, $note);
        } elseif ($last !== $status) {
            $order->add_order_note($note);
        }
        $order->save();
        return [$ref, 'ok', $status . ($to !== null ? ' → ' . $to : '')];
    }

    /** Una respuesta escrita en NVF ERP: le llega al cliente como nota del pedido, por correo. */
    private static function message(array $d): array
    {
        $conv = (string) ($d['conversationExternalId'] ?? '');
        $order = wc_get_order(Mapper::order_of_conversation($conv));
        if (!$order instanceof \WC_Order || $order instanceof \WC_Order_Refund) {
            return [$conv, 'skipped', 'la conversación no es de un pedido de la tienda'];
        }
        $body = trim(wp_strip_all_tags((string) ($d['body'] ?? '')));
        if ($body === '') {
            return [$conv, 'skipped', 'mensaje vacío'];
        }
        $order->add_order_note($body, 1, false);
        return ['#' . $order->get_order_number(), 'ok', ''];
    }
}
