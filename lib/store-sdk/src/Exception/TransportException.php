<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk\Exception;

/** No hubo respuesta HTTP: red, DNS, TLS o tiempo agotado. El cliente lo reintenta. */
final class TransportException extends NvfException
{
}
