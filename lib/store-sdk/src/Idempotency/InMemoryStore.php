<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk\Idempotency;

/** Para pruebas y para un proceso que vive mucho; se pierde al reiniciar. */
final class InMemoryStore implements IdempotencyStore
{
    /** @var array<string, true> */
    private array $seen = [];

    public function has(string $eventId): bool
    {
        return isset($this->seen[$eventId]);
    }

    public function remember(string $eventId): void
    {
        $this->seen[$eventId] = true;
    }
}
