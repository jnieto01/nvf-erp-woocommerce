<?php

declare(strict_types=1);

namespace NvfErp\WooCommerce;

defined('ABSPATH') || exit;

/**
 * El secreto del canal, cifrado en la base con AES-256-GCM y una clave que sale de las
 * claves secretas del sitio (wp-config.php). Una copia de la base no alcanza para leerlo.
 * Si cambian esas claves, el secreto deja de abrirse y hay que volver a pegarlo.
 */
final class SecretBox
{
    private const OPTION = 'nvf_erp_wc_secret';

    public static function put(#[\SensitiveParameter] string $secret): void
    {
        if ($secret === '') {
            delete_option(self::OPTION);
            return;
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($secret, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new \RuntimeException('No se pudo cifrar el secreto');
        }
        update_option(self::OPTION, 'v1:' . base64_encode($iv . $tag . $cipher), false);
    }

    /** El secreto, o '' si no hay o ya no se puede abrir. */
    public static function get(): string
    {
        $raw = get_option(self::OPTION, '');
        if (!is_string($raw) || !str_starts_with($raw, 'v1:')) {
            return '';
        }
        $bin = base64_decode(substr($raw, 3), true);
        if ($bin === false || strlen($bin) < 29) {
            return '';
        }
        $plain = openssl_decrypt(substr($bin, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($bin, 0, 12), substr($bin, 12, 16));
        return $plain === false ? '' : $plain;
    }

    public static function stored(): bool
    {
        return get_option(self::OPTION, '') !== '';
    }

    public static function delete(): void
    {
        delete_option(self::OPTION);
    }

    private static function key(): string
    {
        return hash('sha256', wp_salt('auth') . '|nvf-erp-woocommerce|secret', true);
    }
}
