<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk\Exception;

/**
 * Un aviso recibido que no viene del ERP o no se puede usar: firma, hora, versión o
 * cuerpo. Se responde 401 y no se aplica.
 */
final class InvalidNoticeException extends NvfException
{
    public const SIGNATURE = 'signature';
    public const TIMESTAMP = 'timestamp';
    public const VERSION = 'version';
    public const BODY = 'body';

    public function __construct(public readonly string $reason)
    {
        parent::__construct("Aviso de NVF ERP rechazado: $reason");
    }
}
