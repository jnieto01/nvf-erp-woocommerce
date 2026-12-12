<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk\Exception;

/**
 * El ERP rechazó el aviso con un 4xx (salvo 408 y 429). Reintentarlo igual no sirve:
 * 401 es la firma, la hora o la versión (revisar el secreto y el reloj del servidor),
 * 404 el canal y 413 un cuerpo de más de 1 MB.
 */
final class RejectedException extends NvfException
{
    public function __construct(public readonly int $status, public readonly string $eventId)
    {
        parent::__construct("NVF ERP rechazó el aviso $eventId con $status");
    }
}
