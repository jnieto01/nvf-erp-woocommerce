<?php

declare(strict_types=1);

namespace NvfErp\WooCommerce;

use NvfErp\StoreSdk\Exception\RejectedException;
use NvfErp\StoreSdk\Exception\UnavailableException;

defined('ABSPATH') || exit;

/** WooCommerce › NVF ERP: la conexión, qué se recibe del ERP y el registro. */
final class Settings
{
    private const PAGE = 'nvf-erp';
    private const OPT = 'nvf_erp_wc_settings';

    /** @var array<string, bool> qué cambia el ERP en la tienda */
    private const DEFAULTS = ['create' => true, 'card' => true, 'images' => true, 'price' => true, 'stock' => true, 'orders' => true];

    public function register(): void
    {
        add_action('admin_menu', function (): void {
            add_submenu_page('woocommerce', 'NVF ERP', 'NVF ERP', 'manage_woocommerce', self::PAGE, [$this, 'render']);
        }, 99);
        add_action('admin_post_nvf_erp_wc_save', [$this, 'save']);
        add_action('admin_post_nvf_erp_wc_ping', [$this, 'ping']);
        add_action('admin_post_nvf_erp_wc_backfill', [$this, 'backfill']);
        add_filter('plugin_action_links_' . plugin_basename(NVF_ERP_WC_FILE), static function (array $links): array {
            array_unshift($links, '<a href="' . esc_url(self::url()) . '">' . esc_html__('Ajustes', 'nvf-erp-woocommerce') . '</a>');
            return $links;
        });
    }

    public static function webhook_url(): string
    {
        $v = get_option('nvf_erp_wc_webhook_url', '');
        return is_string($v) ? $v : '';
    }

    /** El origen del ERP (las fotos llegan con rutas relativas a él). */
    public static function erp_origin(): string
    {
        $p = wp_parse_url(self::webhook_url());
        if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) {
            return '';
        }
        return $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    }

    public static function enabled(string $what): bool
    {
        $o = get_option(self::OPT, []);
        $o = is_array($o) ? $o : [];
        return (bool) ($o[$what] ?? self::DEFAULTS[$what] ?? false);
    }

    public static function push_url(): string
    {
        return rest_url(Inbound::NS . Inbound::ROUTE);
    }

    private static function url(array $args = []): string
    {
        return add_query_arg(['page' => self::PAGE] + $args, admin_url('admin.php'));
    }

    public function save(): void
    {
        $this->guard('nvf_erp_wc_save');
        $url = trim(sanitize_text_field(wp_unslash($_POST['webhook_url'] ?? '')));
        if ($url !== '' && !self::valid_webhook($url)) {
            $this->back('bad-url');
        }
        update_option('nvf_erp_wc_webhook_url', $url, false);
        $secret = trim((string) wp_unslash($_POST['secret'] ?? ''));
        if ($secret !== '') {
            SecretBox::put($secret);
        } elseif (!empty($_POST['forget_secret'])) {
            SecretBox::delete();
        }
        $o = [];
        foreach (array_keys(self::DEFAULTS) as $k) {
            $o[$k] = !empty($_POST['opt'][$k]);
        }
        update_option(self::OPT, $o, false);
        $this->back('saved');
    }

    /** La dirección del canal en NVF ERP: https (http solo en una red local de pruebas). */
    public static function valid_webhook(string $url): bool
    {
        $p = wp_parse_url($url);
        if (!is_array($p) || empty($p['host']) || isset($p['user']) || strlen($url) > 500) {
            return false;
        }
        $scheme = strtolower($p['scheme'] ?? '');
        return $scheme === 'https' || ($scheme === 'http' && (wp_get_environment_type() === 'local' || wp_get_environment_type() === 'development'));
    }

    public function ping(): void
    {
        $this->guard('nvf_erp_wc_ping');
        $client = Plugin::client();
        if ($client === null) {
            $this->back('missing');
        }
        try {
            $mode = $client->ping();
            Store::log('out', 'ping', '', 'ok', $mode === 'sandbox' ? 'sandbox' : '');
            $this->back($mode === 'sandbox' ? 'ping-sandbox' : 'ping-ok');
        } catch (RejectedException $e) {
            Store::log('out', 'ping', '', 'rejected', (string) $e->status);
            $this->back($e->status === 404 ? 'ping-404' : ($e->status === 401 ? 'ping-401' : 'ping-rejected'), ['code' => $e->status]);
        } catch (UnavailableException $e) {
            Store::log('out', 'ping', '', 'failed', $e->getMessage());
            $this->back('ping-down');
        } catch (\InvalidArgumentException $e) {
            $this->back('bad-url');
        }
    }

    /** Vuelve a enviar los pedidos de los últimos días (por ejemplo, al conectar la tienda). */
    public function backfill(): void
    {
        $this->guard('nvf_erp_wc_backfill');
        $days = max(1, min(90, (int) ($_POST['days'] ?? 7)));
        $ids = wc_get_orders([
            'type' => 'shop_order',
            'status' => array_keys(wc_get_order_statuses()),
            'date_modified' => '>' . (time() - $days * DAY_IN_SECONDS),
            'limit' => 2000,
            'return' => 'ids',
        ]);
        foreach ($ids as $id) {
            Outbound::queue_order((int) $id);
        }
        $this->back('backfill', ['n' => count($ids)]);
    }

    private function guard(string $action): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Sin permiso para cambiar esto.', 'nvf-erp-woocommerce'), 403);
        }
        check_admin_referer($action);
    }

    /** @param array<string, scalar> $extra */
    private function back(string $msg, array $extra = []): never
    {
        wp_safe_redirect(self::url(['msg' => $msg] + $extra));
        exit;
    }

    public function render(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        $msg = sanitize_key($_GET['msg'] ?? '');
        $notices = [
            'saved' => ['success', __('Cambios guardados.', 'nvf-erp-woocommerce')],
            'bad-url' => ['error', __('La dirección no es válida. Hay que copiar la «Dirección del webhook» del canal en NVF ERP (Integraciones › el canal › Conexión); empieza con https://.', 'nvf-erp-woocommerce')],
            'missing' => ['error', __('Falta la dirección del webhook o el secreto: hay que pegar los dos y guardar antes de probar.', 'nvf-erp-woocommerce')],
            'ping-ok' => ['success', __('Conexión correcta: NVF ERP recibió la prueba y la firma coincide.', 'nvf-erp-woocommerce')],
            'ping-sandbox' => ['warning', __('Conectado al sandbox de NVF ERP: la firma coincide, pero es el ambiente de pruebas. Los pedidos no llegan a la empresa real; para salir a producción, pegar la dirección y el secreto del canal en NVF ERP.', 'nvf-erp-woocommerce')],
            'ping-401' => ['error', __('NVF ERP rechazó la firma. Revisar que el secreto sea el del canal (en NVF ERP, «Ver secreto») y que la hora del servidor de la tienda esté bien.', 'nvf-erp-woocommerce')],
            'ping-404' => ['error', __('NVF ERP no encuentra el canal. Revisar la dirección del webhook y que el canal esté activo.', 'nvf-erp-woocommerce')],
            'ping-rejected' => ['error', sprintf(__('NVF ERP respondió %d. Revisar la dirección del webhook.', 'nvf-erp-woocommerce'), (int) ($_GET['code'] ?? 0))],
            'ping-down' => ['error', __('NVF ERP no respondió. Revisar la dirección y que el servidor de la tienda pueda salir a internet. Los pedidos quedan en cola y se reintentan solos.', 'nvf-erp-woocommerce')],
            'backfill' => ['success', sprintf(__('%d pedidos en cola para enviar.', 'nvf-erp-woocommerce'), (int) ($_GET['n'] ?? 0))],
        ];
        $secretBroken = SecretBox::stored() && SecretBox::get() === '';
        $labels = [
            'create' => __('Crear en la tienda los productos que todavía no están', 'nvf-erp-woocommerce'),
            'card' => __('Actualizar nombre, descripción, categorías y códigos', 'nvf-erp-woocommerce'),
            'images' => __('Actualizar las fotos', 'nvf-erp-woocommerce'),
            'price' => __('Actualizar los precios', 'nvf-erp-woocommerce'),
            'stock' => __('Actualizar el stock', 'nvf-erp-woocommerce'),
            'orders' => __('Actualizar el estado de los pedidos (facturado, entregado, cancelado)', 'nvf-erp-woocommerce'),
        ];
        $status = ['ok' => __('Hecho', 'nvf-erp-woocommerce'), 'queued' => __('En cola', 'nvf-erp-woocommerce'), 'retry' => __('Se reintenta', 'nvf-erp-woocommerce'),
            'failed' => __('Falló', 'nvf-erp-woocommerce'), 'rejected' => __('Rechazado', 'nvf-erp-woocommerce'), 'skipped' => __('Sin cambios', 'nvf-erp-woocommerce')];
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('NVF ERP', 'nvf-erp-woocommerce'); ?></h1>
            <?php if (isset($notices[$msg])) : ?>
                <div class="notice notice-<?php echo esc_attr($notices[$msg][0]); ?> is-dismissible"><p><?php echo esc_html($notices[$msg][1]); ?></p></div>
            <?php endif; ?>
            <?php if ($secretBroken) : ?>
                <div class="notice notice-warning"><p><?php esc_html_e('El secreto guardado ya no se puede leer porque cambiaron las claves de wp-config.php: hay que pegarlo de nuevo.', 'nvf-erp-woocommerce'); ?></p></div>
            <?php endif; ?>

            <h2><?php esc_html_e('1. Conexión', 'nvf-erp-woocommerce'); ?></h2>
            <p><?php esc_html_e('En NVF ERP, en Integraciones, se crea un canal «Tienda web propia». En su pestaña Conexión están la dirección del webhook y el secreto, que se pegan acá.', 'nvf-erp-woocommerce'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="nvf_erp_wc_save">
                <?php wp_nonce_field('nvf_erp_wc_save'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="nvf-webhook"><?php esc_html_e('Dirección del webhook', 'nvf-erp-woocommerce'); ?></label></th>
                        <td><input id="nvf-webhook" name="webhook_url" type="url" class="large-text code" value="<?php echo esc_attr(self::webhook_url()); ?>" placeholder="https://…/api/erp/public/v1/hooks/webstore/…"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="nvf-secret"><?php esc_html_e('Secreto del canal', 'nvf-erp-woocommerce'); ?></label></th>
                        <td>
                            <input id="nvf-secret" name="secret" type="password" class="regular-text" autocomplete="new-password" value=""
                                placeholder="<?php echo esc_attr(SecretBox::stored() ? __('Guardado: vacío para no cambiarlo', 'nvf-erp-woocommerce') : ''); ?>">
                            <?php if (SecretBox::stored()) : ?>
                                <label><input type="checkbox" name="forget_secret" value="1"> <?php esc_html_e('Borrar el secreto guardado', 'nvf-erp-woocommerce'); ?></label>
                            <?php endif; ?>
                            <p class="description"><?php esc_html_e('Se guarda cifrado. Nadie, ni siquiera un administrador, lo puede volver a ver desde acá.', 'nvf-erp-woocommerce'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Dirección para recibir cambios', 'nvf-erp-woocommerce'); ?></th>
                        <td>
                            <code id="nvf-push"><?php echo esc_html(self::push_url()); ?></code>
                            <p class="description"><?php esc_html_e('Se copia en el canal de NVF ERP, en «Dirección para recibir cambios». Por ahí llegan productos, stock, precios y estados de pedidos.', 'nvf-erp-woocommerce'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Qué cambia el ERP en la tienda', 'nvf-erp-woocommerce'); ?></th>
                        <td><fieldset>
                            <?php foreach ($labels as $k => $label) : ?>
                                <label><input type="checkbox" name="opt[<?php echo esc_attr($k); ?>]" value="1" <?php checked(self::enabled($k)); ?>> <?php echo esc_html($label); ?></label><br>
                            <?php endforeach; ?>
                        </fieldset></td>
                    </tr>
                </table>
                <?php submit_button(__('Guardar', 'nvf-erp-woocommerce')); ?>
            </form>

            <h2><?php esc_html_e('2. Probar', 'nvf-erp-woocommerce'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;margin-right:1em">
                <input type="hidden" name="action" value="nvf_erp_wc_ping">
                <?php wp_nonce_field('nvf_erp_wc_ping'); ?>
                <?php submit_button(__('Probar conexión', 'nvf-erp-woocommerce'), 'primary large', 'submit', false); ?>
            </form>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block">
                <input type="hidden" name="action" value="nvf_erp_wc_backfill">
                <?php wp_nonce_field('nvf_erp_wc_backfill'); ?>
                <label><?php esc_html_e('Enviar los pedidos de los últimos', 'nvf-erp-woocommerce'); ?>
                    <input type="number" name="days" min="1" max="90" value="7" style="width:5em" inputmode="numeric"> <?php esc_html_e('días', 'nvf-erp-woocommerce'); ?></label>
                <?php submit_button(__('Enviar', 'nvf-erp-woocommerce'), 'secondary', 'submit', false); ?>
            </form>

            <h2><?php esc_html_e('3. Registro', 'nvf-erp-woocommerce'); ?></h2>
            <p class="description"><?php esc_html_e('Los últimos 50 envíos y recepciones. Lo que no se pudo enviar se reintenta solo, durante un día.', 'nvf-erp-woocommerce'); ?></p>
            <table class="widefat striped">
                <thead><tr>
                    <th><?php esc_html_e('Fecha (UTC)', 'nvf-erp-woocommerce'); ?></th>
                    <th><?php esc_html_e('Sentido', 'nvf-erp-woocommerce'); ?></th>
                    <th><?php esc_html_e('Tipo', 'nvf-erp-woocommerce'); ?></th>
                    <th><?php esc_html_e('Referencia', 'nvf-erp-woocommerce'); ?></th>
                    <th><?php esc_html_e('Estado', 'nvf-erp-woocommerce'); ?></th>
                    <th><?php esc_html_e('Detalle', 'nvf-erp-woocommerce'); ?></th>
                </tr></thead>
                <tbody>
                <?php $rows = Store::recent(); ?>
                <?php if ($rows === []) : ?>
                    <tr><td colspan="6"><?php esc_html_e('Todavía no hay movimientos: probar la conexión o hacer un pedido de prueba.', 'nvf-erp-woocommerce'); ?></td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $r) : ?>
                    <tr>
                        <td><?php echo esc_html($r['created_at']); ?></td>
                        <td><?php echo esc_html($r['direction'] === 'out' ? __('A NVF ERP', 'nvf-erp-woocommerce') : __('Desde NVF ERP', 'nvf-erp-woocommerce')); ?></td>
                        <td><?php echo esc_html($r['type']); ?></td>
                        <td><?php echo esc_html($r['ref']); ?></td>
                        <td><?php echo esc_html($status[$r['status']] ?? $r['status']); ?></td>
                        <td><?php echo esc_html((string) $r['detail']); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }
}
