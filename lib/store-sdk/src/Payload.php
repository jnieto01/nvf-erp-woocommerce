<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk;

/**
 * Arma el sobre {"type", "data"} y revisa lo que el ERP exige antes de enviarlo, para que un
 * error de datos se vea en la tienda y no como un aviso fallido en el ERP. Los montos y
 * cantidades conviene enviarlos como texto decimal con punto ("21.00").
 *
 * @internal
 */
final class Payload
{
    /** Tope del cuerpo que acepta el ERP. */
    public const MAX_BODY = 1048576;

    /** @param array<string, mixed> $data */
    public static function envelope(string $type, array $data): string
    {
        if ($type === '' || strlen($type) > 60) {
            throw new \InvalidArgumentException('Tipo de aviso inválido');
        }
        // un objeto vacío viaja como {} y no como []
        $body = json_encode(
            ['type' => $type, 'data' => $data === [] ? new \stdClass() : $data],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        );
        if (strlen($body) > self::MAX_BODY) {
            throw new \InvalidArgumentException('El aviso supera 1 MB');
        }
        return $body;
    }

    /** @param array<string, mixed> $o */
    public static function checkOrder(array $o): void
    {
        self::text($o, 'id', 80, true);
        self::oneOf($o, 'status', Protocol::ORDER_STATUSES);
        self::oneOf($o, 'payment', Protocol::ORDER_PAYMENTS);
        self::currency($o);
        self::amount($o, 'total');
        if (isset($o['customer']) && !is_array($o['customer'])) {
            throw new \InvalidArgumentException('order.customer debe ser un objeto');
        }
        $lines = $o['lines'] ?? [];
        if (!is_array($lines) || !array_is_list($lines) || count($lines) > 500) {
            throw new \InvalidArgumentException('order.lines debe ser una lista de hasta 500 líneas');
        }
        foreach ($lines as $i => $line) {
            if (!is_array($line)) {
                throw new \InvalidArgumentException("order.lines[$i] debe ser un objeto");
            }
            self::amount($line, 'qty', "order.lines[$i].");
            self::amount($line, 'unitPrice', "order.lines[$i].");
        }
    }

    /** @param array<string, mixed> $p */
    public static function checkPayment(array $p): void
    {
        self::text($p, 'id', 160, true);
        if (!isset($p['status'])) {
            throw new \InvalidArgumentException('payment.status es obligatorio');
        }
        self::oneOf($p, 'status', Protocol::PAYMENT_STATUSES);
        self::currency($p);
        self::amount($p, 'amount');
        self::amount($p, 'fee');
        if (isset($p['mobile'])) {
            self::checkMobile($p);
        }
    }

    /**
     * Pago Móvil (Venezuela): el teléfono desde el que pagó el cliente y la referencia del
     * banco; el ERP lo busca en el banco antes de darlo por pagado. Nunca la clave del cliente.
     *
     * @param array<string, mixed> $p
     */
    private static function checkMobile(array $p): void
    {
        $m = $p['mobile'];
        if (!is_array($m)) {
            throw new \InvalidArgumentException('payment.mobile debe ser un objeto con phone y reference');
        }
        if (isset($p['currency']) && strtoupper((string) $p['currency']) !== 'VES') {
            throw new \InvalidArgumentException('payment.mobile: el Pago Móvil se cobra en VES');
        }
        $phone = preg_replace('/\D/', '', is_string($m['phone'] ?? null) ? $m['phone'] : '');
        if (strlen((string) $phone) < 10 || strlen((string) $phone) > 13) {
            throw new \InvalidArgumentException('payment.mobile.phone: el teléfono del pagador, como "0414-123.45.67"');
        }
        $ref = preg_replace('/\D/', '', is_string($m['reference'] ?? null) ? $m['reference'] : '');
        if (strlen((string) $ref) < 4 || strlen((string) $ref) > 20) {
            throw new \InvalidArgumentException('payment.mobile.reference: la referencia del banco, de 4 a 20 dígitos');
        }
    }

    /** @param array<string, mixed> $m */
    public static function checkMessage(array $m): void
    {
        self::text($m, 'conversationId', 120, true);
        self::text($m, 'id', 160, true);
        self::text($m, 'body', 0, true);
    }

    /** @param array<string, mixed> $a */
    private static function text(array $a, string $key, int $max, bool $required): void
    {
        $v = $a[$key] ?? null;
        if ($v === null && !$required) {
            return;
        }
        if (!is_string($v) || trim($v) === '' || ($max > 0 && strlen(trim($v)) > $max)) {
            $limit = $max > 0 ? " de hasta $max caracteres" : '';
            throw new \InvalidArgumentException("$key es obligatorio: un texto$limit");
        }
    }

    /**
     * @param array<string, mixed> $a
     * @param list<string> $allowed
     */
    private static function oneOf(array $a, string $key, array $allowed): void
    {
        if (isset($a[$key]) && !in_array($a[$key], $allowed, true)) {
            throw new \InvalidArgumentException("$key debe ser uno de: " . implode(', ', $allowed));
        }
    }

    /** @param array<string, mixed> $a */
    private static function currency(array $a): void
    {
        if (isset($a['currency']) && (!is_string($a['currency']) || preg_match('/^[A-Za-z]{3}$/', $a['currency']) !== 1)) {
            throw new \InvalidArgumentException('currency debe ser un código ISO de 3 letras');
        }
    }

    /** @param array<string, mixed> $a */
    private static function amount(array $a, string $key, string $path = ''): void
    {
        if (!isset($a[$key])) {
            return;
        }
        $v = $a[$key];
        if (is_float($v)) {
            throw new \InvalidArgumentException("$path$key: usar un texto decimal (\"21.00\"), no un float");
        }
        if (!is_int($v) && (!is_string($v) || preg_match('/^-?\d+(\.\d+)?$/', $v) !== 1)) {
            throw new \InvalidArgumentException("$path$key debe ser un número decimal con punto, como \"21.00\"");
        }
    }
}
