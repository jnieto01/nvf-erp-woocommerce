<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk\Transport;

/**
 * Un transporte que además guarda el cuerpo de la última respuesta, para que ping() sepa
 * quién respondió: el sandbox de integraciones dice {"mode":"sandbox"}; el ERP responde
 * vacío. Opcional: un transporte que solo implementa Transport sigue funcionando.
 */
interface ReadsResponse
{
    /** Hasta 4 KB del cuerpo de la última respuesta ('' si no hubo). */
    public function lastResponseBody(): string;
}
