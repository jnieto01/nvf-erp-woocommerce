<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk\Idempotency;

/**
 * Dónde la tienda recuerda los avisos del ERP ya aplicados, para no aplicar dos veces uno
 * que llega repetido (un reintento después de un corte). En producción, una tabla con el
 * id de evento como clave; alcanza con guardar los de los últimos 30 días.
 */
interface IdempotencyStore
{
    public function has(string $eventId): bool;

    public function remember(string $eventId): void;
}
