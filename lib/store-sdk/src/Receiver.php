<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk;

use NvfErp\StoreSdk\Exception\InvalidNoticeException;
use NvfErp\StoreSdk\Idempotency\IdempotencyStore;

/**
 * Recibe lo que manda NVF ERP a la dirección de la tienda («Dirección de la tienda para
 * recibir cambios»): ficha, stock y precio de lo publicado, cambios del pedido y respuestas.
 *
 *     // https://<tu tienda>/nvf/push
 *     $receiver = new Receiver(getenv('NVF_WEBHOOK_SECRET'));
 *     http_response_code($receiver->handle(function (Notice $n): void {
 *         match ($n->type) {
 *             'stock' => actualizarStock($n->data['sku'], $n->data['qty']),
 *             default => null,
 *         };
 *     }, $miTablaDeEventos));
 */
final class Receiver
{
    /** @var callable(): int */
    private $clock;

    /**
     * @param callable(): int|null $clock hora actual en segundos Unix
     */
    public function __construct(#[\SensitiveParameter] private readonly string $secret, ?callable $clock = null)
    {
        if ($secret === '') {
            throw new \InvalidArgumentException('Falta el secreto del canal');
        }
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Verifica un aviso. $body son los bytes tal como llegaron: la firma es de esos bytes, no
     * de un JSON vuelto a armar.
     *
     * @param array<string, string|list<string>> $headers en cualquier mayúscula o minúscula
     *
     * @throws InvalidNoticeException
     */
    public function verify(array $headers, string $body): Notice
    {
        $h = [];
        foreach ($headers as $name => $value) {
            $h[strtolower((string) $name)] = is_array($value) ? (string) ($value[0] ?? '') : (string) $value;
        }
        $version = trim($h[strtolower(Protocol::HEADER_VERSION)] ?? '');
        if ($version !== '' && $version !== Protocol::VERSION) {
            throw new InvalidNoticeException(InvalidNoticeException::VERSION);
        }
        $timestamp = trim($h[strtolower(Protocol::HEADER_TIMESTAMP)] ?? '');
        if (preg_match('/^\d{1,12}$/', $timestamp) !== 1 || abs(($this->clock)() - (int) $timestamp) > Protocol::MAX_SKEW) {
            throw new InvalidNoticeException(InvalidNoticeException::TIMESTAMP);
        }
        if (!Signature::matches($this->secret, $timestamp, $body, trim($h[strtolower(Protocol::HEADER_SIGNATURE)] ?? ''))) {
            throw new InvalidNoticeException(InvalidNoticeException::SIGNATURE);
        }
        $eventId = trim($h[strtolower(Protocol::HEADER_EVENT)] ?? '');
        try {
            $env = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidNoticeException(InvalidNoticeException::BODY);
        }
        if ($eventId === '' || !is_array($env) || !is_string($env['type'] ?? null) || $env['type'] === '' || !is_array($env['data'] ?? null)) {
            throw new InvalidNoticeException(InvalidNoticeException::BODY);
        }
        return new Notice($env['type'], $env['data'], $eventId, (int) $timestamp);
    }

    /** Verifica el pedido HTTP en curso (php://input y los encabezados de $_SERVER). */
    public function verifyCurrentRequest(): Notice
    {
        return $this->verify(self::headersFromServer($_SERVER), (string) file_get_contents('php://input'));
    }

    /**
     * Verifica, descarta los repetidos y aplica. Devuelve el código HTTP que hay que responder:
     * 200 aplicado (o ya aplicado antes), 401 no viene del ERP, 405 no es un POST, 500 falló
     * $apply (el ERP lo vuelve a enviar más tarde).
     *
     * Sin $headers ni $body usa el pedido HTTP en curso.
     *
     * @param callable(Notice): void $apply
     * @param array<string, string|list<string>>|null $headers
     */
    public function handle(callable $apply, ?IdempotencyStore $store = null, ?array $headers = null, ?string $body = null): int
    {
        if ($headers === null && ($_SERVER['REQUEST_METHOD'] ?? 'POST') !== 'POST') {
            return 405;
        }
        try {
            $notice = $headers === null ? $this->verifyCurrentRequest() : $this->verify($headers, $body ?? '');
        } catch (InvalidNoticeException) {
            return 401;
        }
        if ($store !== null && $store->has($notice->eventId)) {
            return 200;
        }
        try {
            $apply($notice);
        } catch (\Throwable $e) {
            error_log('nvf-erp-store-sdk: ' . $e->getMessage());
            return 500;
        }
        $store?->remember($notice->eventId);
        return 200;
    }

    /**
     * Los encabezados X-NVF-* de un $_SERVER (HTTP_X_NVF_EVENT_ID…).
     *
     * @param array<string, mixed> $server
     *
     * @return array<string, string>
     */
    public static function headersFromServer(array $server): array
    {
        $out = [];
        foreach ([Protocol::HEADER_EVENT, Protocol::HEADER_TIMESTAMP, Protocol::HEADER_SIGNATURE, Protocol::HEADER_VERSION] as $name) {
            $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
            if (isset($server[$key]) && is_string($server[$key])) {
                $out[$name] = $server[$key];
            }
        }
        return $out;
    }
}
