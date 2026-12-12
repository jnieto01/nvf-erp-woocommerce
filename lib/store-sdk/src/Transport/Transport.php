<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk\Transport;

use NvfErp\StoreSdk\Exception\TransportException;

/**
 * Cómo sale el POST. La librería trae dos (curl y streams de PHP); un sitio puede usar el
 * suyo, por ejemplo wp_remote_post en WordPress.
 */
interface Transport
{
    /**
     * @param array<string, string> $headers
     *
     * @return int el código HTTP de la respuesta
     *
     * @throws TransportException si no hubo respuesta
     */
    public function post(string $url, array $headers, string $body, int $timeoutSeconds): int;
}
