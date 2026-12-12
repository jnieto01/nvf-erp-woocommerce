<?php

declare(strict_types=1);

namespace NvfErp\WooCommerce;

use NvfErp\StoreSdk\Exception\TransportException;
use NvfErp\StoreSdk\Transport\ReadsResponse;
use NvfErp\StoreSdk\Transport\Transport;

defined('ABSPATH') || exit;

/** Los envíos al ERP con la API HTTP de WordPress (respeta el proxy y los ajustes del sitio). */
final class WpTransport implements Transport, ReadsResponse
{
    private string $last = '';

    public function lastResponseBody(): string
    {
        return $this->last;
    }

    public function post(string $url, array $headers, string $body, int $timeoutSeconds): int
    {
        $res = wp_remote_post($url, [
            'headers' => $headers,
            'body' => $body,
            'timeout' => $timeoutSeconds,
            'redirection' => 0,
            'blocking' => true,
            'data_format' => 'body',
        ]);
        if (is_wp_error($res)) {
            throw new TransportException('Sin respuesta de NVF ERP: ' . $res->get_error_message());
        }
        $this->last = substr((string) wp_remote_retrieve_body($res), 0, 4096);
        $status = (int) wp_remote_retrieve_response_code($res);
        if ($status === 0) {
            throw new TransportException('Respuesta de NVF ERP sin código HTTP');
        }
        return $status;
    }
}
