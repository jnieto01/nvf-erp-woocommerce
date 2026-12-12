<?php

declare(strict_types=1);

use NvfErp\WooCommerce\Mapper;

function sku(string $s): string
{
    return $GLOBALS['nvf_run'] . '-' . $s;
}

function product_by_sku(string $sku): ?WC_Product
{
    $id = wc_get_product_id_by_sku($sku);
    return $id ? wc_get_product($id) : null;
}

function card(string $sku, array $over = []): array
{
    return $over + [
        'externalId' => '', 'externalVariantId' => '', 'sku' => $sku, 'title' => 'Yerba mate 1 kg',
        'description' => 'Con palo.', 'barcodes' => ['7790000000017'], 'unit' => 'UN', 'soldByWeight' => false,
        'category' => ['Almacén', 'Infusiones'], 'taxRate' => '21', 'active' => true, 'images' => [], 'hash' => 'h1-' . $sku,
    ];
}

function test_inbound_product_created(): void
{
    $sku = sku('YERBA');
    $r = push('product', card($sku, ['barcodes' => []]));
    same(200, $r->get_status(), 'ficha nueva: 200');
    $p = product_by_sku($sku);
    check($p instanceof WC_Product_Simple, 'crea un producto simple');
    same('Yerba mate 1 kg', $p?->get_name(), 'nombre');
    same('publish', $p?->get_status(), 'publicado');
    $cats = $p ? wp_get_post_terms($p->get_id(), 'product_cat') : [];
    same('Infusiones', $cats[0]->name ?? null, 'categoría hoja');
    same('Almacén', $cats ? get_term($cats[0]->parent)->name : null, 'con su categoría padre');

    // Misma huella: nada cambia aunque venga otro nombre
    push('product', card($sku, ['title' => 'Otro nombre', 'barcodes' => []]));
    same('Yerba mate 1 kg', wc_get_product($p->get_id())->get_name(), 'misma huella: sin cambios');
    // Huella nueva: se actualiza
    push('product', card($sku, ['title' => 'Yerba mate 1 kg suave', 'hash' => 'h2', 'barcodes' => []]));
    same('Yerba mate 1 kg suave', wc_get_product($p->get_id())->get_name(), 'huella nueva: actualiza');
}

function test_inbound_by_listing_id(): void
{
    $p = new WC_Product_Simple();
    $p->set_name('Producto de la tienda');
    $p->set_sku(sku('TIENDA'));
    $p->set_status('publish');
    $id = $p->save();
    // El «Id en el canal» de la publicación manda sobre el SKU
    push('price', ['externalId' => (string) $id, 'externalVariantId' => '', 'sku' => 'OTRO-SKU', 'price' => '7.25', 'currency' => 'USD']);
    same('7.25', wc_get_product($id)->get_regular_price(), 'precio por id de publicación');
}

function test_inbound_listing_id_is_a_sku(): void
{
    // NVF ERP propone el SKU como «Id en el canal»: un SKU numérico choca con los ids
    $otro = new WC_Product_Simple();
    $otro->set_name('Otro producto');
    $otro->set_sku(sku('OTRO'));
    $otroId = $otro->save();
    $mio = new WC_Product_Simple();
    $mio->set_name('Yerba');
    $mio->set_sku(sku('Y'));
    $mioId = $mio->save();
    push('price', ['externalId' => (string) $otroId, 'externalVariantId' => '', 'sku' => sku('Y'), 'price' => '3.50', 'currency' => 'USD']);
    same('3.50', wc_get_product($mioId)->get_regular_price(), 'el SKU manda sobre un id que es de otro producto');
    same('', wc_get_product($otroId)->get_regular_price(), 'y el otro no se toca');
    push('price', ['externalId' => sku('Y'), 'externalVariantId' => '', 'sku' => '', 'price' => '4', 'currency' => 'USD']);
    same('4', wc_get_product($mioId)->get_regular_price(), 'un id de publicación que es un SKU');
}

function test_inbound_stock_and_price(): void
{
    $sku = sku('STOCK');
    push('product', card($sku, ['barcodes' => []]));
    $id = product_by_sku($sku)->get_id();
    same(200, push('stock', ['externalId' => '', 'externalVariantId' => '', 'sku' => $sku, 'qty' => '48'])->get_status(), 'stock: 200');
    $p = wc_get_product($id);
    check($p->get_manage_stock(), 'activa el control de stock');
    same(48, (int) $p->get_stock_quantity(), 'stock 48');

    push('price', ['externalId' => '', 'externalVariantId' => '', 'sku' => $sku, 'price' => '10.50', 'currency' => 'USD']);
    same('10.50', wc_get_product($id)->get_regular_price(), 'precio');
    push('price', ['externalId' => '', 'externalVariantId' => '', 'sku' => $sku, 'price' => '999', 'currency' => 'VES']);
    same('10.50', wc_get_product($id)->get_regular_price(), 'otra moneda: no lo toca');

    // Una oferta que ya no es más barata se quita
    $p = wc_get_product($id);
    $p->set_sale_price('9');
    $p->save();
    push('price', ['externalId' => '', 'externalVariantId' => '', 'sku' => $sku, 'price' => '8.00', 'currency' => 'USD']);
    same('', wc_get_product($id)->get_sale_price('edit'), 'oferta más cara: se quita');

    // Lo que no está en la tienda no se crea con stock ni precio
    same(200, push('stock', ['externalId' => '', 'externalVariantId' => '', 'sku' => sku('NO-EXISTE'), 'qty' => '5'])->get_status(), 'stock de algo que no está: 200');
    same(0, wc_get_product_id_by_sku(sku('NO-EXISTE')), 'y no lo crea');
}

function test_inbound_signature_and_repeats(): void
{
    $sku = sku('FIRMA');
    same(401, push('product', card($sku), ['secret' => 'whsec_otro'])->get_status(), 'otro secreto: 401');
    same(401, push('product', card($sku), ['ts' => time() - 400])->get_status(), 'hora vieja: 401');
    $req = new WP_REST_Request('POST', '/nvf-erp/v1/push');
    $req->set_body('{"type":"product","data":{}}');
    same(401, rest_do_request($req)->get_status(), 'sin firma: 401');
    same(0, wc_get_product_id_by_sku($sku), 'nada se aplicó');

    $ev = 'ev-repetido-' . $GLOBALS['nvf_run'];
    push('product', card($sku, ['barcodes' => []]), ['event' => $ev]);
    $id = product_by_sku($sku)->get_id();
    same(200, push('product', card($sku, ['title' => 'Cambio', 'hash' => 'h9', 'barcodes' => []]), ['event' => $ev])->get_status(), 'repetido: 200');
    same('Yerba mate 1 kg', wc_get_product($id)->get_name(), 'repetido: no se aplica de nuevo');
}

function test_inbound_inactive_and_back(): void
{
    $sku = sku('BAJA');
    push('product', card($sku, ['barcodes' => []]));
    $id = product_by_sku($sku)->get_id();
    push('product', card($sku, ['active' => false, 'hash' => 'h-off', 'barcodes' => []]));
    same('draft', wc_get_product($id)->get_status(), 'fuera del canal: borrador');
    push('product', card($sku, ['active' => true, 'hash' => 'h-on', 'barcodes' => []]));
    same('publish', wc_get_product($id)->get_status(), 'vuelve: publicado');

    // Uno que ocultó el dueño de la tienda no lo publica el ERP
    $p = wc_get_product($id);
    $p->set_status('draft');
    $p->save();
    push('product', card($sku, ['active' => true, 'hash' => 'h-on2', 'barcodes' => []]));
    same('draft', wc_get_product($id)->get_status(), 'oculto por la tienda: sigue oculto');
}

function test_inbound_variants(): void
{
    $base = sku('REMERA');
    foreach (['M', 'L'] as $talla) {
        push('product', card("$base-$talla", ['title' => "Remera $talla", 'parentSku' => $base, 'variant' => ['Talla' => $talla], 'category' => [], 'barcodes' => []]));
    }
    $parent = product_by_sku($base);
    check($parent instanceof WC_Product_Variable, 'crea el producto variable');
    same(['M', 'L'], $parent?->get_attributes()['talla']?->get_options(), 'con las dos tallas');
    $v = product_by_sku("$base-L");
    check($v instanceof WC_Product_Variation, 'la variante es una variación');
    same(['talla' => 'L'], $v?->get_attributes(), 'con su atributo');
    push('price', ['externalId' => '', 'externalVariantId' => '', 'sku' => "$base-L", 'price' => '12', 'currency' => 'USD']);
    same('12', wc_get_product($v->get_id())->get_regular_price(), 'precio de la variación');
}

function test_inbound_settings_off(): void
{
    $sku = sku('AJUSTES');
    update_option('nvf_erp_wc_settings', ['create' => false, 'card' => true, 'images' => true, 'price' => true, 'stock' => false, 'orders' => true]);
    push('product', card($sku));
    same(0, wc_get_product_id_by_sku($sku), 'crear desactivado: no crea');
    delete_option('nvf_erp_wc_settings');
    push('product', card($sku, ['barcodes' => []]));
    update_option('nvf_erp_wc_settings', ['stock' => false] + ['create' => true, 'card' => true, 'images' => true, 'price' => true, 'orders' => true]);
    push('stock', ['externalId' => '', 'externalVariantId' => '', 'sku' => $sku, 'qty' => '3']);
    check(!wc_get_product(wc_get_product_id_by_sku($sku))->get_manage_stock(), 'stock desactivado: no lo toca');
    delete_option('nvf_erp_wc_settings');
}

function test_inbound_images(): void
{
    $img = imagecreatetruecolor(40, 40);
    imagefill($img, 0, 0, imagecolorallocate($img, 31, 122, 77));
    $png = getenv('NVF_FAKE_ERP_DIR') . '/media.png';
    imagepng($img, $png);
    $sha = hash_file('sha256', $png);
    $sku = sku('FOTO');
    push('product', card($sku, ['barcodes' => [], 'images' => [['path' => '/api/erp/public/v1/media/canal/foto.png?s=firma', 'sha256' => $sha, 'contentType' => 'image/png', 'width' => 40, 'height' => 40]]]));
    $p = product_by_sku($sku);
    same(0, (int) $p->get_image_id(), 'la foto no frena la respuesta: va en cola');
    run_queue();
    $p = wc_get_product($p->get_id());
    check($p->get_image_id() > 0, 'foto bajada del ERP');
    same($sha, get_post_meta($p->get_image_id(), '_nvf_erp_sha256', true), 'con su huella');

    // Otro producto con la misma foto: se reusa, no se baja de nuevo
    push('product', card(sku('FOTO2'), ['barcodes' => [], 'images' => [['path' => '/api/erp/public/v1/media/canal/foto.png?s=x', 'sha256' => $sha]]]));
    run_queue();
    same($p->get_image_id(), product_by_sku(sku('FOTO2'))->get_image_id(), 'misma huella: misma foto');

    // Una foto que no coincide con su huella no entra; una ruta fuera de los medios ni se pide
    push('product', card(sku('FOTO3'), ['barcodes' => [], 'images' => [['path' => '/api/erp/public/v1/media/canal/otra.png', 'sha256' => str_repeat('a', 64)], ['path' => '/etc/passwd', 'sha256' => $sha]]]));
    run_queue();
    same(0, (int) product_by_sku(sku('FOTO3'))->get_image_id(), 'huella distinta: no entra');
    same(1, count(array_filter(fake_requests(), fn ($r) => str_contains($r['path'], 'otra.png'))) + count(array_filter(fake_requests(), fn ($r) => str_contains($r['path'], 'passwd'))), 'solo pide rutas de medios');
}

function test_inbound_order_and_message(): void
{
    $order = wc_create_order();
    $order->set_billing_email('cliente@example.com');
    $order->set_status('processing');
    $order->save();
    clear_queue();
    $id = $order->get_id();
    same(200, push('order', ['externalId' => (string) $id, 'number' => 'WEB-000007', 'status' => 'invoiced', 'at' => gmdate('c'), 'invoice' => '00000123'])->get_status(), 'pedido: 200');
    $o = wc_get_order($id);
    same('00000123', $o->get_meta('_nvf_erp_invoice'), 'guarda la factura');
    same('WEB-000007', $o->get_meta('_nvf_erp_number'), 'y el número del ERP');
    same('processing', $o->get_status(), 'facturado: el estado de la tienda no cambia');
    $notes = wc_get_order_notes(['order_id' => $id]);
    check(str_contains($notes[0]->content ?? '', 'Factura 00000123'), 'deja una nota con la factura');

    push('order', ['externalId' => (string) $id, 'number' => 'WEB-000007', 'status' => 'delivered', 'at' => gmdate('c')]);
    same('completed', wc_get_order($id)->get_status(), 'entregado: completado');
    check(!queued('order', $id), 'lo que cambia el ERP no vuelve al ERP');

    same(200, push('message', ['conversationExternalId' => Mapper::conversation($o), 'messageId' => '0193b6d2-7c1e-7a51-9d1e-2f4b8c0a1e55', 'body' => 'Sale hoy.'])->get_status(), 'mensaje: 200');
    $customer = wc_get_order_notes(['order_id' => $id, 'type' => 'customer']);
    same('Sale hoy.', $customer[0]->content ?? null, 'llega como nota para el cliente');
    same(200, push('message', ['conversationExternalId' => 'conv-de-otro-lado', 'messageId' => 'x', 'body' => 'Hola'])->get_status(), 'conversación ajena: 200 sin hacer nada');
}
