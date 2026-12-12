<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk;

/** El id de evento (X-NVF-Event-Id) de un aviso. */
final class EventId
{
    /**
     * Un id que sale del contenido: el mismo aviso da siempre el mismo id, también después
     * de reiniciar el servidor, y un cambio del pedido (otro updatedAt, otro estado) da otro.
     */
    public static function of(string $type, string $body): string
    {
        return 'ev_' . hash('sha256', $type . "\n" . $body);
    }

    /** Un id al azar, para quien prefiere guardar el suyo junto al aviso. */
    public static function random(): string
    {
        return 'ev_' . bin2hex(random_bytes(16));
    }

    /** Va en un encabezado: solo caracteres visibles, sin espacios, hasta 160. */
    public static function check(string $id): void
    {
        if ($id === '' || strlen($id) > Protocol::MAX_EVENT_ID || preg_match('/^[\x21-\x7E]+$/', $id) !== 1) {
            throw new \InvalidArgumentException('Id de evento inválido: de 1 a 160 caracteres visibles, sin espacios');
        }
    }
}
