<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk;

/**
 * Un aviso de NVF ERP ya verificado.
 *
 * type: product, stock, price, order o message. Uno desconocido conviene responderlo 2xx
 * sin aplicarlo: puede ser de una versión más nueva del ERP.
 */
final class Notice
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        public readonly string $type,
        public readonly array $data,
        public readonly string $eventId,
        public readonly int $timestamp,
    ) {
    }
}
