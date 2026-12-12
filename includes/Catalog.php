<?php

declare(strict_types=1);

namespace NvfErp\WooCommerce;

defined('ABSPATH') || exit;

/**
 * Ficha, stock y precio que manda el ERP. El producto se busca por el id de la publicación
 * («Id en el canal» en NVF ERP: el id del producto o de la variación en WooCommerce) y, si no
 * está, por SKU. Si no existe y los ajustes lo permiten, se crea.
 */
final class Catalog
{
    public const IMAGES_ACTION = 'nvf_erp_wc_images';
    private const MEDIA_PREFIX = '/api/erp/public/v1/media/';

    public function register(): void
    {
        add_action(self::IMAGES_ACTION, [self::class, 'sync_images'], 10, 2);
        if (in_array(wp_get_environment_type(), ['local', 'development'], true)) {
            // En una red de pruebas el ERP está en una dirección privada: se permite solo esa
            add_filter('http_request_host_is_external', static function (bool $external, string $host): bool {
                return $external || $host === (string) wp_parse_url(Settings::erp_origin(), PHP_URL_HOST);
            }, 10, 2);
            add_filter('http_allowed_safe_ports', static function (array $ports, string $host): array {
                $erp = wp_parse_url(Settings::erp_origin());
                if (is_array($erp) && ($erp['host'] ?? '') === $host && isset($erp['port'])) {
                    $ports[] = (int) $erp['port'];
                }
                return $ports;
            }, 10, 2);
        }
    }

    /** @param array<string, mixed> $d */
    public static function apply_product(array $d): array
    {
        $sku = trim((string) ($d['sku'] ?? ''));
        $ref = $sku !== '' ? $sku : (string) ($d['externalId'] ?? '');
        $active = (bool) ($d['active'] ?? true);
        $p = self::find($d);
        $created = false;
        if ($p === null) {
            if (!$active) {
                return [$ref, 'skipped', 'no está en la tienda'];
            }
            if (!Settings::enabled('create')) {
                return [$ref, 'skipped', 'no está en la tienda y crear productos está desactivado'];
            }
            $p = self::create($d);
            $created = true;
        }
        $hash = (string) ($d['hash'] ?? '');
        if (!$created && $hash !== '' && $p->get_meta('_nvf_erp_hash') === $hash) {
            return [$ref, 'skipped', 'la ficha no cambió'];
        }
        if ($created || Settings::enabled('card')) {
            $p->set_name((string) ($d['title'] ?? $p->get_name()));
            if (array_key_exists('description', $d) && !$p instanceof \WC_Product_Variation) {
                $p->set_description(wp_kses_post((string) $d['description']));
            } elseif (array_key_exists('description', $d)) {
                $p->set_description(sanitize_textarea_field((string) $d['description']));
            }
            if ($sku !== '' && $p->get_sku() === '') {
                $p->set_sku($sku);
            }
            $barcodes = array_values(array_filter(array_map('strval', (array) ($d['barcodes'] ?? []))));
            if ($barcodes !== [] && method_exists($p, 'set_global_unique_id') && preg_match('/^[0-9-]{1,}$/', $barcodes[0]) === 1) {
                try {
                    $p->set_global_unique_id($barcodes[0]);
                } catch (\WC_Data_Exception) {
                    // el código ya lo usa otro producto de la tienda: se deja el que estaba
                }
            }
            if (!$p instanceof \WC_Product_Variation && !empty($d['category']) && is_array($d['category'])) {
                $cat = self::category(array_map('strval', $d['category']));
                if ($cat > 0) {
                    $p->set_category_ids([$cat]);
                }
            }
            $p->update_meta_data('_nvf_erp_unit', (string) ($d['unit'] ?? ''));
            $p->update_meta_data('_nvf_erp_sold_by_weight', !empty($d['soldByWeight']) ? 'yes' : 'no');
        }
        // Fuera del canal: se oculta (borrador) y vuelve cuando el ERP lo publica de nuevo,
        // solo si lo había ocultado el ERP
        if (!$active && $p->get_status() !== 'draft' && !$p instanceof \WC_Product_Variation) {
            $p->set_status('draft');
            $p->update_meta_data('_nvf_erp_hidden', 'yes');
        } elseif (!$active && $p instanceof \WC_Product_Variation) {
            $p->set_status('private');
            $p->update_meta_data('_nvf_erp_hidden', 'yes');
        } elseif ($active && ($created || $p->get_meta('_nvf_erp_hidden') === 'yes')) {
            $p->set_status('publish');
            $p->delete_meta_data('_nvf_erp_hidden');
        }
        $p->update_meta_data('_nvf_erp_hash', $hash);
        $id = $p->save();
        if ($p instanceof \WC_Product_Variation) {
            \WC_Product_Variable::sync($p->get_parent_id());
        }
        $images = self::images($d['images'] ?? []);
        if (($created || Settings::enabled('images')) && $images !== [] && self::images_key($images) !== $p->get_meta('_nvf_erp_images')
            && function_exists('as_enqueue_async_action')) {
            as_enqueue_async_action(self::IMAGES_ACTION, [$id, $images], Plugin::GROUP);
        }
        return [$ref, 'ok', $created ? 'creado (#' . $id . ')' : 'actualizado (#' . $id . ')'];
    }

    /** @param array<string, mixed> $d */
    public static function apply_stock(array $d): array
    {
        $ref = (string) ($d['sku'] ?? $d['externalId'] ?? '');
        if (!Settings::enabled('stock')) {
            return [$ref, 'skipped', 'desactivado en los ajustes'];
        }
        $p = self::find($d);
        if ($p === null) {
            return [$ref, 'skipped', 'no está en la tienda'];
        }
        $qty = (float) ($d['qty'] ?? 0);
        if (!$p->get_manage_stock()) {
            $p->set_manage_stock(true);
        }
        $p->set_stock_quantity(wc_stock_amount($qty));
        $p->save();
        return [$ref, 'ok', 'stock ' . Mapper::dec($qty, 3)];
    }

    /** @param array<string, mixed> $d */
    public static function apply_price(array $d): array
    {
        $ref = (string) ($d['sku'] ?? $d['externalId'] ?? '');
        if (!Settings::enabled('price')) {
            return [$ref, 'skipped', 'desactivado en los ajustes'];
        }
        $p = self::find($d);
        if ($p === null) {
            return [$ref, 'skipped', 'no está en la tienda'];
        }
        $currency = strtoupper((string) ($d['currency'] ?? ''));
        if ($currency !== '' && $currency !== get_woocommerce_currency()) {
            return [$ref, 'skipped', sprintf('el precio viene en %s y la tienda vende en %s', $currency, get_woocommerce_currency())];
        }
        $price = wc_format_decimal((string) ($d['price'] ?? ''));
        if ($price === '' || (float) $price < 0) {
            return [$ref, 'skipped', 'precio inválido'];
        }
        $p->set_regular_price($price);
        $sale = $p->get_sale_price('edit');
        if ($sale !== '' && (float) $sale >= (float) $price) {
            $p->set_sale_price(''); // una oferta que ya no es más barata
        }
        $p->save();
        if ($p instanceof \WC_Product_Variation) {
            \WC_Product_Variable::sync($p->get_parent_id());
        }
        return [$ref, 'ok', 'precio ' . $price];
    }

    /**
     * El producto de la tienda de un aviso. NVF ERP propone como «Id en el canal» el SKU del
     * producto, y en WooCommerce los ids son números: un SKU «123» puede coincidir con el id
     * de otro producto. Por eso el id cuenta solo si ese producto no tiene otro SKU, o si
     * ningún producto tiene el SKU del aviso.
     *
     * @param array<string, mixed> $d
     */
    public static function find(array $d): ?\WC_Product
    {
        $sku = trim((string) ($d['sku'] ?? ''));
        $bySku = $sku !== '' ? wc_get_product_id_by_sku($sku) : 0;
        $variant = trim((string) ($d['externalVariantId'] ?? ''));
        $listing = $variant !== '' ? $variant : trim((string) ($d['externalId'] ?? ''));
        if (ctype_digit($listing) && (int) $listing > 0) {
            $p = wc_get_product((int) $listing);
            if ($p instanceof \WC_Product && ($bySku === 0 || $bySku === $p->get_id() || $p->get_sku() === '' || $p->get_sku() === $sku)) {
                return $p;
            }
        }
        if ($bySku === 0 && $listing !== '' && $listing !== $sku) {
            $bySku = wc_get_product_id_by_sku($listing); // un «Id en el canal» que es un SKU
        }
        $p = $bySku > 0 ? wc_get_product($bySku) : null;
        return $p instanceof \WC_Product ? $p : null;
    }

    /** @param array<string, mixed> $d */
    private static function create(array $d): \WC_Product
    {
        $parentSku = trim((string) ($d['parentSku'] ?? ''));
        $attrs = is_array($d['variant'] ?? null) ? array_map('strval', $d['variant']) : [];
        if ($parentSku === '' || $attrs === []) {
            $p = new \WC_Product_Simple();
            $p->set_status('publish');
            return $p;
        }
        // Una variante: el producto base se busca por SKU o se crea como variable
        $parentId = wc_get_product_id_by_sku($parentSku);
        $parent = $parentId > 0 ? wc_get_product($parentId) : null;
        if (!$parent instanceof \WC_Product_Variable) {
            $parent = new \WC_Product_Variable();
            $parent->set_name((string) ($d['title'] ?? $parentSku));
            $parent->set_sku($parentSku);
            $parent->set_status('publish');
        }
        $have = $parent->get_attributes();
        foreach ($attrs as $name => $value) {
            $key = sanitize_title($name);
            // Una copia: WooCommerce guarda los atributos solo si ve que cambiaron
            $attr = isset($have[$key]) ? clone $have[$key] : null;
            if (!$attr instanceof \WC_Product_Attribute) {
                $attr = new \WC_Product_Attribute();
                $attr->set_name($name);
                $attr->set_visible(true);
                $attr->set_variation(true);
                $attr->set_options([]);
            }
            $options = $attr->get_options();
            if (!in_array($value, $options, true)) {
                $options[] = $value;
                $attr->set_options($options);
            }
            $have[$key] = $attr;
        }
        $parent->set_attributes($have);
        $parent->save();
        $v = new \WC_Product_Variation();
        $v->set_parent_id($parent->get_id());
        $v->set_attributes(array_combine(array_map('sanitize_title', array_keys($attrs)), array_values($attrs)));
        $v->set_status('publish');
        return $v;
    }

    /** La categoría hoja de un camino («Bebidas › Gaseosas»), creando lo que falte. */
    private static function category(array $path): int
    {
        $parent = 0;
        foreach (array_slice(array_filter(array_map('trim', $path)), 0, 6) as $name) {
            $term = term_exists($name, 'product_cat', $parent);
            if (!$term) {
                $term = wp_insert_term($name, 'product_cat', ['parent' => $parent]);
            }
            if (is_wp_error($term)) {
                return $parent;
            }
            $parent = (int) (is_array($term) ? $term['term_id'] : $term);
        }
        return $parent;
    }

    /**
     * Solo fotos del ERP: rutas de su carpeta de medios, con su huella.
     *
     * @return list<array{path: string, sha256: string}>
     */
    private static function images(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? array_slice($raw, 0, 20) : [] as $img) {
            $path = is_array($img) ? (string) ($img['path'] ?? '') : '';
            $sha = is_array($img) ? strtolower((string) ($img['sha256'] ?? '')) : '';
            if (str_starts_with($path, self::MEDIA_PREFIX) && !str_contains($path, '..') && preg_match('/^[0-9a-f]{64}$/', $sha) === 1) {
                $out[] = ['path' => $path, 'sha256' => $sha];
            }
        }
        return $out;
    }

    /** @param list<array{path: string, sha256: string}> $images */
    private static function images_key(array $images): string
    {
        return implode(',', array_column($images, 'sha256'));
    }

    /**
     * La tarea de las fotos: baja las que falten (una foto ya bajada se reconoce por su huella
     * y no se baja de nuevo), y las pone en el orden del ERP, la principal primero.
     *
     * @param list<array{path: string, sha256: string}> $images
     */
    public static function sync_images(int $productId, array $images): void
    {
        $p = wc_get_product($productId);
        $origin = Settings::erp_origin();
        if (!$p instanceof \WC_Product || $origin === '') {
            return;
        }
        $images = self::images($images);
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $ids = [];
        foreach ($images as $i => $img) {
            $existing = get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'meta_key' => '_nvf_erp_sha256', 'meta_value' => $img['sha256'], 'fields' => 'ids', 'numberposts' => 1]);
            if ($existing !== []) {
                $ids[] = (int) $existing[0];
                continue;
            }
            $tmp = download_url($origin . $img['path'], 30);
            if (is_wp_error($tmp)) {
                Store::log('in', 'image', $p->get_sku(), 'failed', $tmp->get_error_message());
                continue;
            }
            if (hash_file('sha256', $tmp) !== $img['sha256']) {
                wp_delete_file($tmp);
                Store::log('in', 'image', $p->get_sku(), 'rejected', 'la foto no coincide con su huella');
                continue;
            }
            $ext = wp_get_image_mime($tmp) === 'image/png' ? 'png' : (wp_get_image_mime($tmp) === 'image/webp' ? 'webp' : 'jpg');
            $name = sanitize_file_name(($p->get_sku() ?: 'producto-' . $productId) . '-' . ($i + 1) . '.' . $ext);
            $att = media_handle_sideload(['name' => $name, 'tmp_name' => $tmp], $p instanceof \WC_Product_Variation ? $p->get_parent_id() : $productId, $p->get_name());
            if (is_wp_error($att)) {
                wp_delete_file($tmp);
                Store::log('in', 'image', $p->get_sku(), 'failed', $att->get_error_message());
                continue;
            }
            update_post_meta($att, '_nvf_erp_sha256', $img['sha256']);
            $ids[] = (int) $att;
        }
        if ($ids === []) {
            return;
        }
        $p->set_image_id($ids[0]);
        if (!$p instanceof \WC_Product_Variation) {
            $p->set_gallery_image_ids(array_slice($ids, 1));
        }
        if (count($ids) === count($images)) {
            $p->update_meta_data('_nvf_erp_images', self::images_key($images));
        }
        $p->save();
        Store::log('in', 'image', $p->get_sku(), 'ok', count($ids) . ' fotos');
    }
}
