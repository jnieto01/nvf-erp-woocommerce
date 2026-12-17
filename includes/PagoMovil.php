<?php

declare(strict_types=1);

namespace NvfErp\WooCommerce;

defined('ABSPATH') || exit;

/**
 * Pago Móvil (Venezuela) verificado por NVF ERP. El cliente paga desde la app de su banco a
 * los datos que muestra el checkout y escribe el teléfono desde el que pagó y la referencia;
 * el pedido queda «en espera» y el ERP busca ese pago en el banco de la empresa. Cuando el
 * banco lo confirma, el ERP avisa y el pedido pasa a pagado. Nunca se pide la clave del cliente.
 */
final class PagoMovil extends \WC_Payment_Gateway
{
    public const ID = 'nvf_erp_pago_movil';
    public const META_PHONE = '_nvf_erp_pm_phone';
    public const META_REFERENCE = '_nvf_erp_pm_reference';

    public static function register(): void
    {
        add_filter('woocommerce_payment_gateways', static function (array $gateways): array {
            $gateways[] = self::class;
            return $gateways;
        });
    }

    public function __construct()
    {
        $this->id = self::ID;
        $this->method_title = __('Pago Móvil (NVF ERP)', 'nvf-erp-woocommerce');
        $this->method_description = __('El cliente paga desde la app de su banco e informa el teléfono y la referencia. NVF ERP verifica el pago en el banco de la empresa (Mercantil conectado en Medios de pago) y recién entonces el pedido pasa a pagado. Solo para pedidos en bolívares (VES).', 'nvf-erp-woocommerce');
        $this->has_fields = true;
        $this->supports = ['products'];
        $this->init_form_fields();
        $this->init_settings();
        $this->title = (string) $this->get_option('title');
        $this->description = (string) $this->get_option('description');
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
    }

    public function init_form_fields(): void
    {
        $this->form_fields = [
            'enabled' => ['title' => __('Activar', 'nvf-erp-woocommerce'), 'type' => 'checkbox',
                'label' => __('Ofrecer Pago Móvil en el checkout', 'nvf-erp-woocommerce'), 'default' => 'no'],
            'title' => ['title' => __('Nombre en el checkout', 'nvf-erp-woocommerce'), 'type' => 'text',
                'default' => __('Pago Móvil', 'nvf-erp-woocommerce')],
            'description' => ['title' => __('Datos para pagar', 'nvf-erp-woocommerce'), 'type' => 'textarea',
                'description' => __('Lo que ve el cliente: banco, teléfono y RIF de la empresa a los que paga.', 'nvf-erp-woocommerce'),
                'default' => __('Paga desde la app de tu banco a: Banco Mercantil (0105), teléfono 0412-000.00.00, RIF J-00000000-0. Después escribe el teléfono desde el que pagaste y la referencia.', 'nvf-erp-woocommerce')],
        ];
    }

    /** Solo en bolívares: el Pago Móvil se cobra en VES. */
    public function is_available(): bool
    {
        return parent::is_available() && get_woocommerce_currency() === 'VES';
    }

    public function payment_fields(): void
    {
        if ($this->description !== '') {
            echo wpautop(wp_kses_post($this->description));
        }
        $phone = esc_attr(self::posted('nvf_erp_pm_phone'));
        $ref = esc_attr(self::posted('nvf_erp_pm_reference'));
        echo '<p class="form-row form-row-wide"><label for="nvf_erp_pm_phone">' . esc_html__('Teléfono desde el que pagaste', 'nvf-erp-woocommerce')
            . ' <span class="required">*</span></label><input id="nvf_erp_pm_phone" name="nvf_erp_pm_phone" type="tel" inputmode="tel" autocomplete="tel" placeholder="0414-123.45.67" value="' . $phone . '" /></p>';
        echo '<p class="form-row form-row-wide"><label for="nvf_erp_pm_reference">' . esc_html__('Referencia del pago', 'nvf-erp-woocommerce')
            . ' <span class="required">*</span></label><input id="nvf_erp_pm_reference" name="nvf_erp_pm_reference" type="text" inputmode="numeric" autocomplete="off" placeholder="123456" value="' . $ref . '" /></p>';
    }

    public function validate_fields(): bool
    {
        $ok = true;
        if (self::phone(self::posted('nvf_erp_pm_phone')) === null) {
            wc_add_notice(__('Escribe el teléfono desde el que pagaste, como 0414-123.45.67.', 'nvf-erp-woocommerce'), 'error');
            $ok = false;
        }
        if (self::reference(self::posted('nvf_erp_pm_reference')) === null) {
            wc_add_notice(__('Escribe la referencia del pago: de 4 a 20 dígitos, como aparece en tu banco.', 'nvf-erp-woocommerce'), 'error');
            $ok = false;
        }
        return $ok;
    }

    /** @return array{result: string, redirect?: string} */
    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);
        $phone = self::phone(self::posted('nvf_erp_pm_phone'));
        $ref = self::reference(self::posted('nvf_erp_pm_reference'));
        if (!$order instanceof \WC_Order || $phone === null || $ref === null) {
            return ['result' => 'failure'];
        }
        self::hold($order, $phone, $ref);
        WC()->cart?->empty_cart();
        return ['result' => 'success', 'redirect' => $this->get_return_url($order)];
    }

    /** El pedido espera al banco con lo que informó el cliente; el pago sale hacia el ERP. */
    public static function hold(\WC_Order $order, string $phone, string $reference): void
    {
        $order->update_meta_data(self::META_PHONE, $phone);
        $order->update_meta_data(self::META_REFERENCE, $reference);
        $order->update_status('on-hold', sprintf(
            /* translators: %s: la referencia del pago */
            __('Pago Móvil informado (ref. %s): NVF ERP lo está verificando en el banco.', 'nvf-erp-woocommerce'), $reference));
        wc_maybe_reduce_stock_levels($order->get_id());
        Outbound::queue_payment($order->get_id());
    }

    /** Lo que el cliente informó, para el aviso de pago; null si el pedido no es de Pago Móvil. */
    public static function reported(\WC_Order $o): ?array
    {
        if ($o->get_payment_method() !== self::ID) {
            return null;
        }
        $phone = (string) $o->get_meta(self::META_PHONE);
        $ref = (string) $o->get_meta(self::META_REFERENCE);
        return $phone !== '' && $ref !== '' ? ['phone' => $phone, 'reference' => $ref] : null;
    }

    /** El teléfono como lo escribió el cliente, si tiene de 10 a 13 dígitos. */
    public static function phone(string $v): ?string
    {
        $v = trim($v);
        $n = strlen((string) preg_replace('/\D/', '', $v));
        return $n >= 10 && $n <= 13 && strlen($v) <= 20 ? $v : null;
    }

    /** Solo los dígitos de la referencia (4 a 20). */
    public static function reference(string $v): ?string
    {
        $d = (string) preg_replace('/\D/', '', $v);
        return strlen($d) >= 4 && strlen($d) <= 20 ? $d : null;
    }

    private static function posted(string $key): string
    {
        // WooCommerce ya verificó el nonce del checkout
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        return isset($_POST[$key]) ? sanitize_text_field(wp_unslash((string) $_POST[$key])) : '';
    }
}
