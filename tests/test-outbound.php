<?php

declare(strict_types=1);

use NvfErp\StoreSdk\Signature;
use NvfErp\WooCommerce\Outbound;
use NvfErp\WooCommerce\PagoMovil;
use NvfErp\WooCommerce\Plugin;

function new_order(string $note = ''): WC_Order
{
    $p = new WC_Product_Simple();
    $p->set_name('Yerba mate 1 kg');
    $p->set_sku(sku('VENTA-' . bin2hex(random_bytes(2))));
    $p->set_regular_price('10.50');
    $p->save();
    $o = wc_create_order();
    $o->add_product($p, 2);
    $o->set_billing_first_name('Ana');
    $o->set_billing_last_name('Pérez');
    $o->set_billing_email('ana@example.com');
    $o->set_billing_phone('+584120000000');
    $o->set_shipping_address_1('Av. Principal 123');
    $o->set_shipping_city('Caracas');
    $o->set_customer_note($note);
    $o->update_meta_data('_billing_cedula', 'V12345678');
    $o->calculate_totals();
    $o->set_status('on-hold'); // esperando el pago
    $o->save();
    return $o;
}

/** @return array<string, mixed> el último envío de ese tipo, verificado */
function last_sent(string $type): ?array
{
    foreach (array_reverse(fake_requests()) as $r) {
        $env = json_decode($r['body'], true);
        if (($env['type'] ?? '') === $type) {
            check(Signature::matches($GLOBALS['nvf_secret'], $r['headers']['X-NVF-TIMESTAMP'] ?? '', $r['body'], $r['headers']['X-NVF-SIGNATURE'] ?? ''), "$type: firma válida");
            same('1', $r['headers']['X-NVF-VERSION'] ?? null, "$type: versión 1");
            return $env['data'] + ['_event' => $r['headers']['X-NVF-EVENT-ID'] ?? '', '_path' => $r['path']];
        }
    }
    return null;
}

function test_outbound_order(): void
{
    $o = new_order();
    check(queued('order', $o->get_id()), 'el pedido queda en cola, sin esperar al ERP');
    run_queue();
    $d = last_sent('order');
    check($d !== null, 'el ERP recibió el pedido');
    same('/api/erp/public/v1/hooks/webstore/canal-de-prueba', $d['_path'] ?? null, 'a la dirección del canal');
    same((string) $o->get_id(), $d['id'] ?? null, 'id');
    same('received', $d['status'] ?? null, 'en espera: recibido');
    same('pending', $d['payment'] ?? null, 'sin pagar');
    same('21', $d['total'] ?? null, 'total');
    same(['name' => 'Ana Pérez', 'email' => 'ana@example.com', 'phone' => '+584120000000', 'doc' => 'V12345678', 'docType' => 'CI'], array_intersect_key($d['customer'] ?? [], array_flip(['name', 'email', 'phone', 'doc', 'docType'])), 'cliente con su cédula');
    same('2', $d['lines'][0]['qty'] ?? null, 'cantidad');
    same('10.5', $d['lines'][0]['unitPrice'] ?? null, 'precio por unidad');
    check(str_starts_with($d['_event'] ?? '', 'ev_'), 'id de evento por contenido');

    // El mismo pedido sin cambios: el mismo id de evento (el ERP lo descarta)
    fake_answers();
    Outbound::run('order', $o->get_id(), 0);
    same($d['_event'], last_sent('order')['_event'] ?? null, 'sin cambios: mismo id de evento');
    $o = wc_get_order($o->get_id());
    $o->update_status('completed');
    run_queue();
    same('delivered', last_sent('order')['status'] ?? null, 'completado: entregado');
}

function test_outbound_retry_and_reject(): void
{
    $o = new_order();
    clear_queue();
    fake_answers(503);
    Outbound::run('order', $o->get_id(), 0);
    $next = as_next_scheduled_action('nvf_erp_wc_send', ['order', $o->get_id(), 1], 'nvf-erp');
    check(queued('order', $o->get_id(), 1) && is_int($next) && $next > time() + 30, '503: se reintenta en un minuto');
    clear_queue();
    fake_answers(401);
    Outbound::run('order', $o->get_id(), 0);
    check(!queued('order', $o->get_id(), 1), '401: no se reintenta');
    $log = NvfErp\WooCommerce\Store::recent(1)[0] ?? [];
    same('rejected', $log['status'] ?? null, 'y queda en el registro como rechazado');
    fake_answers(503);
    Outbound::run('order', $o->get_id(), 7);
    check(!queued('order', $o->get_id(), 8), 'después del último reintento se deja');
    same('failed', NvfErp\WooCommerce\Store::recent(1)[0]['status'] ?? null, 'y queda como fallido');
}

function test_outbound_note_and_payment(): void
{
    $o = new_order('Tocar timbre');
    do_action('woocommerce_checkout_order_processed', $o->get_id(), [], $o);
    $o->payment_complete('pay_9f2c');
    run_queue();
    $m = last_sent('message');
    same('order-' . $o->get_id(), $m['conversationId'] ?? null, 'la nota abre la conversación del pedido');
    same('Tocar timbre', $m['body'] ?? null, 'con el texto');
    $p = last_sent('payment');
    same('pay_9f2c', $p['id'] ?? null, 'pago con el id de la pasarela');
    same('approved', $p['status'] ?? null, 'aprobado');
    same('paid', last_sent('order')['payment'] ?? null, 'y el pedido va como pagado');
}

function test_outbound_ping(): void
{
    same('erp', Plugin::client()->ping(), 'el ERP responde sin modo');
    $r = fake_requests()[0] ?? null;
    same('{"type":"ping","data":{}}', $r['body'] ?? null, 'prueba de conexión');
    fake_answers('200 sandbox');
    same('sandbox', Plugin::client()->ping(), 'el sandbox lo dice (WpTransport lee la respuesta)');
}

function test_outbound_pago_movil(): void
{
    $o = new_order();
    $o->set_currency('VES');
    $o->set_payment_method(PagoMovil::ID);
    $o->save();
    clear_queue();
    same(null, PagoMovil::phone('0414'), 'teléfono corto: no');
    same(null, PagoMovil::reference('12'), 'referencia corta: no');
    same('123456', PagoMovil::reference('12-34 56'), 'la referencia queda en dígitos');
    PagoMovil::hold($o, '0414-123.45.67', '123456');
    run_queue();
    $o = wc_get_order($o->get_id());
    same('on-hold', $o->get_status(), 'el pedido espera al banco');
    $p = last_sent('payment');
    same('pm-' . $o->get_id(), $p['id'] ?? null, 'sale el pago del pedido');
    same('VES', $p['currency'] ?? null, 'en bolívares');
    same(['phone' => '0414-123.45.67', 'reference' => '123456'], $p['mobile'] ?? null, 'con el teléfono y la referencia, nunca una clave');
    same('pending', last_sent('order')['payment'] ?? null, 'el pedido va pendiente');

    // el ERP avisa que el banco lo confirmó
    clear_queue();
    same(200, push('order', ['externalId' => (string) $o->get_id(), 'number' => 'WEB-000009', 'status' => 'accepted', 'payment' => 'paid', 'at' => gmdate('c')])->get_status(), 'aviso: 200');
    $o = wc_get_order($o->get_id());
    check($o->is_paid(), 'el pedido queda pagado');
    same('processing', $o->get_status(), 'y en preparación');
    same('123456', $o->get_transaction_id(), 'con la referencia como transacción');
    same('WEB-000009', $o->get_meta('_nvf_erp_number'), 'guarda también el número del ERP');
    check(!queued('payment', $o->get_id()), 'lo que confirma el ERP no vuelve al ERP');

    // un pedido que no es de Pago Móvil no se marca pagado por el aviso
    $other = new_order();
    push('order', ['externalId' => (string) $other->get_id(), 'status' => 'accepted', 'payment' => 'paid', 'at' => gmdate('c')]);
    check(!wc_get_order($other->get_id())->is_paid(), 'otro medio: el aviso no lo paga');
}
