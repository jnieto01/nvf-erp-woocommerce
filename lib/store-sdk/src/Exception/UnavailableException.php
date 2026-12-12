<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk\Exception;

/**
 * El ERP no respondió o respondió 408, 429 o 5xx en todos los intentos. El aviso no se
 * perdió: guardarlo con su id de evento y volver a enviarlo más tarde (una cola, un cron).
 */
final class UnavailableException extends NvfException
{
    /**
     * @param int $lastStatus 0 si nunca hubo respuesta
     */
    public function __construct(
        public readonly string $eventId,
        public readonly int $attempts,
        public readonly int $lastStatus,
        ?\Throwable $previous = null,
    ) {
        $why = $lastStatus > 0 ? "respondió $lastStatus" : 'no respondió';
        parent::__construct("NVF ERP $why tras $attempts intentos (aviso $eventId)", 0, $previous);
    }
}
