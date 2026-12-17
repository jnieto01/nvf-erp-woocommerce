<?php

declare(strict_types=1);

namespace NvfErp\WooCommerce;

defined('ABSPATH') || exit;

/** Un pedido de WooCommerce con la forma del protocolo de NVF ERP (versión 1). */
final class Mapper
{
    /** Campos de documento que suelen agregar los plugins de facturación de VE y AR. */
    private const DOC_META = [
        '_billing_rif' => 'RIF', 'billing_rif' => 'RIF',
        '_billing_cedula' => 'CI', 'billing_cedula' => 'CI',
        '_billing_cuit' => 'CUIT', 'billing_cuit' => 'CUIT',
        '_billing_dni' => 'DNI', 'billing_dni' => 'DNI',
        '_billing_document' => '', 'billing_document' => '',
    ];

    /** @return array<string, mixed>|null null: no se envía (borrador del checkout) */
    public static function order(\WC_Order $o): ?array
    {
        $status = self::status($o);
        if ($status === null) {
            return null;
        }
        $lines = [];
        foreach ($o->get_items('line_item') as $item) {
            if (!$item instanceof \WC_Order_Item_Product) {
                continue;
            }
            $qty = (float) $item->get_quantity();
            if ($qty <= 0) {
                continue;
            }
            $product = $item->get_product();
            $paid = (float) $item->get_total() + (float) $item->get_total_tax();
            $lines[] = [
                'id' => (string) $item->get_product_id(),
                'variantId' => $item->get_variation_id() ? (string) $item->get_variation_id() : '',
                'sku' => $product instanceof \WC_Product ? (string) $product->get_sku() : '',
                'title' => $item->get_name(),
                'qty' => self::dec($qty, 3),
                // lo que pagó el cliente por unidad, con descuentos e impuestos
                'unitPrice' => self::dec($paid / $qty, 4),
            ];
        }
        $data = [
            'id' => (string) $o->get_id(),
            'status' => $status,
            'payment' => self::paid($o),
            'currency' => $o->get_currency(),
            'total' => self::dec((float) $o->get_total(), wc_get_price_decimals()),
            'customer' => self::customer($o),
            'shipping' => self::shipping($o),
            'lines' => array_slice($lines, 0, 500),
            'updatedAt' => self::when($o->get_date_modified() ?? $o->get_date_created()),
        ];
        $note = trim((string) $o->get_customer_note());
        if ($note !== '') {
            $data['notes'] = $note;
        }
        /** Para sumar o cambiar datos del pedido antes de enviarlo. */
        return apply_filters('nvf_erp_wc_order_data', $data, $o);
    }

    /** El pago del pedido: cuando se pagó, o cuando se reembolsó entero. */
    public static function payment(\WC_Order $o): ?array
    {
        $refunded = $o->get_status() === 'refunded';
        $mobile = PagoMovil::reported($o);
        if ($mobile !== null && !$refunded && !in_array($o->get_status(), ['cancelled', 'failed'], true)) {
            // Pago Móvil: el ERP lo busca en el banco antes de darlo por pagado
            $data = [
                'id' => 'pm-' . $o->get_id(),
                'orderId' => (string) $o->get_id(),
                'status' => 'approved',
                'currency' => $o->get_currency(),
                'amount' => self::dec((float) $o->get_total(), wc_get_price_decimals()),
                'at' => self::when($o->get_date_created()),
                'mobile' => $mobile,
            ];
            return apply_filters('nvf_erp_wc_payment_data', $data, $o);
        }
        if (!$refunded && !$o->is_paid()) {
            return null;
        }
        $tx = trim((string) $o->get_transaction_id());
        $data = [
            'id' => $tx !== '' ? $tx : 'order-' . $o->get_id(),
            'orderId' => (string) $o->get_id(),
            'status' => $refunded ? 'refunded' : 'approved',
            'currency' => $o->get_currency(),
            'amount' => self::dec((float) $o->get_total(), wc_get_price_decimals()),
            'at' => self::when($o->get_date_paid() ?? $o->get_date_modified()),
        ];
        return apply_filters('nvf_erp_wc_payment_data', $data, $o);
    }

    /**
     * La nota que dejó el cliente en el checkout, como mensaje: abre en NVF ERP una
     * conversación del pedido, y lo que se responda desde ahí le llega por correo.
     */
    public static function note(\WC_Order $o): ?array
    {
        $note = trim((string) $o->get_customer_note());
        if ($note === '') {
            return null;
        }
        $name = trim($o->get_formatted_billing_full_name());
        $data = [
            'conversationId' => self::conversation($o),
            'id' => 'order-' . $o->get_id() . '-note',
            'contactName' => $name !== '' ? $name : null,
            'contactHandle' => $o->get_billing_email() ?: null,
            'subject' => sprintf(__('Pedido #%s', 'nvf-erp-woocommerce'), $o->get_order_number()),
            'orderId' => (string) $o->get_id(),
            'body' => $note,
            'at' => self::when($o->get_date_created()),
        ];
        return array_filter($data, static fn ($v) => $v !== null);
    }

    public static function conversation(\WC_Order $o): string
    {
        return 'order-' . $o->get_id();
    }

    /** El id del pedido de una conversación «order-<id>», o 0. */
    public static function order_of_conversation(string $conversationId): int
    {
        return preg_match('/^order-(\d+)$/', $conversationId, $m) === 1 ? (int) $m[1] : 0;
    }

    private static function status(\WC_Order $o): ?string
    {
        return match ($o->get_status()) {
            'checkout-draft', 'trash' => null,
            'pending', 'on-hold', 'processing' => 'received',
            'completed' => 'delivered',
            'cancelled', 'failed', 'refunded' => 'cancelled',
            default => 'received', // estados agregados por otros plugins
        };
    }

    private static function paid(\WC_Order $o): string
    {
        if ($o->get_status() === 'refunded') {
            return 'refunded';
        }
        return $o->is_paid() ? 'paid' : 'pending';
    }

    /** @return array<string, string> */
    private static function customer(\WC_Order $o): array
    {
        $c = array_filter([
            'name' => trim($o->get_formatted_billing_full_name()) ?: trim((string) $o->get_billing_company()),
            'email' => (string) $o->get_billing_email(),
            'phone' => (string) $o->get_billing_phone(),
        ], static fn ($v) => $v !== '');
        $c['name'] ??= $c['email'] ?? __('Cliente de la tienda', 'nvf-erp-woocommerce');
        $billing = implode(', ', array_filter([$o->get_billing_address_1(), $o->get_billing_city(), $o->get_billing_state(), $o->get_billing_country()]));
        if ($billing !== '') {
            $c['address'] = $billing;
        }
        foreach (self::DOC_META as $key => $type) {
            $doc = trim((string) $o->get_meta($key));
            if ($doc !== '') {
                $c['doc'] = $doc;
                if ($type !== '') {
                    $c['docType'] = $type;
                }
                break;
            }
        }
        return apply_filters('nvf_erp_wc_customer', $c, $o);
    }

    /** @return array<string, mixed> */
    private static function shipping(\WC_Order $o): array
    {
        $s = [];
        $method = trim($o->get_shipping_method());
        if ($method !== '') {
            $s['method'] = $method;
        }
        foreach ($o->get_shipping_methods() as $m) {
            if (in_array($m->get_method_id(), ['local_pickup', 'pickup_location'], true)) {
                $s['pickup'] = true;
            }
        }
        $address = $o->has_shipping_address()
            ? implode(', ', array_filter([$o->get_shipping_address_1(), $o->get_shipping_address_2(), $o->get_shipping_city(), $o->get_shipping_state(), $o->get_shipping_postcode(), $o->get_shipping_country()]))
            : '';
        if ($address !== '') {
            $s['address'] = $address;
        }
        return $s;
    }

    private static function when(?\WC_DateTime $d): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $d ? $d->getTimestamp() : time());
    }

    /** Un número como texto decimal con punto, sin ceros de más («2», «10.5»). */
    public static function dec(float $v, int $decimals): string
    {
        $s = number_format(round($v, $decimals), $decimals, '.', '');
        if (str_contains($s, '.')) {
            $s = rtrim(rtrim($s, '0'), '.');
        }
        return $s === '-0' ? '0' : $s;
    }
}
