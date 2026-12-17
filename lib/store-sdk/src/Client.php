<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk;

use NvfErp\StoreSdk\Exception\RejectedException;
use NvfErp\StoreSdk\Exception\TransportException;
use NvfErp\StoreSdk\Exception\UnavailableException;
use NvfErp\StoreSdk\Transport\CurlTransport;
use NvfErp\StoreSdk\Transport\ReadsResponse;
use NvfErp\StoreSdk\Transport\StreamTransport;
use NvfErp\StoreSdk\Transport\Transport;

/**
 * Envía a NVF ERP los pedidos, pagos y mensajes de la tienda, firmados con el secreto del
 * canal. Corre en el servidor: el secreto nunca va al navegador.
 *
 *     $nvf = new Client(getenv('NVF_WEBHOOK_URL'), getenv('NVF_WEBHOOK_SECRET'));
 *     $nvf->sendOrder(['id' => '1001', 'total' => '21.00', 'lines' => [...]]);
 *
 * Cada envío reintenta ante 408, 429, 5xx o falta de respuesta, firmando de nuevo con la
 * hora actual y repitiendo el mismo id de evento. Si se agotan los intentos lanza
 * UnavailableException: guardar el aviso y reenviarlo después con resend().
 */
final class Client
{
    private readonly Transport $transport;

    /** @var callable(int): void */
    private $sleep;

    /** @var callable(): int */
    private $clock;

    /**
     * @param string $webhookUrl «Dirección del webhook» del canal
     * @param string $secret «Secreto» del canal
     * @param int $maxAttempts intentos por envío (1 = sin reintentos, para encolar afuera)
     * @param callable(int): void|null $sleep espera entre intentos, en segundos
     * @param callable(): int|null $clock hora actual en segundos Unix
     */
    public function __construct(
        private readonly string $webhookUrl,
        #[\SensitiveParameter] private readonly string $secret,
        ?Transport $transport = null,
        private readonly int $maxAttempts = 3,
        private readonly int $timeoutSeconds = 15,
        ?callable $sleep = null,
        ?callable $clock = null,
    ) {
        $scheme = strtolower((string) parse_url($webhookUrl, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true) || (string) parse_url($webhookUrl, PHP_URL_HOST) === '') {
            throw new \InvalidArgumentException('La dirección del webhook debe ser http(s)://…');
        }
        if ($secret === '') {
            throw new \InvalidArgumentException('Falta el secreto del canal');
        }
        if ($maxAttempts < 1 || $timeoutSeconds < 1) {
            throw new \InvalidArgumentException('maxAttempts y timeoutSeconds deben ser al menos 1');
        }
        $this->transport = $transport ?? (function_exists('curl_init') ? new CurlTransport() : new StreamTransport());
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Un pedido nuevo o un cambio de un pedido: siempre con el mismo "id".
     *
     * @param array<string, mixed> $order id, status, payment, currency, total, customer,
     *                                    shipping, lines, updatedAt, notes
     *
     * @return string el id de evento enviado
     */
    public function sendOrder(array $order, ?string $eventId = null): string
    {
        Payload::checkOrder($order);
        return $this->send(Protocol::TYPE_ORDER, $order, $eventId);
    }

    /**
     * @param array<string, mixed> $payment id, orderId, status, currency, amount, fee, at; mobile
     *        (Pago Móvil: phone, reference) para que el ERP lo verifique en el banco
     */
    public function sendPayment(array $payment, ?string $eventId = null): string
    {
        Payload::checkPayment($payment);
        return $this->send(Protocol::TYPE_PAYMENT, $payment, $eventId);
    }

    /**
     * @param array<string, mixed> $message conversationId, id, body, contactName,
     *                                      contactHandle, subject, orderId, at
     */
    public function sendMessage(array $message, ?string $eventId = null): string
    {
        Payload::checkMessage($message);
        return $this->send(Protocol::TYPE_MESSAGE, $message, $eventId);
    }

    /**
     * Prueba la conexión: el ERP responde 200 sin cambiar nada si la dirección, el secreto
     * y el reloj del servidor están bien. Un solo intento, con un id nuevo cada vez.
     *
     * Devuelve Protocol::MODE_SANDBOX si respondió el sandbox de integraciones ({"mode":"sandbox"})
     * o Protocol::MODE_ERP si respondió NVF ERP (o el transporte no guarda la respuesta).
     *
     * @return 'sandbox'|'erp'
     *
     * @throws RejectedException 401 secreto o reloj, 404 canal
     * @throws UnavailableException el ERP no respondió
     */
    public function ping(): string
    {
        $body = Payload::envelope(Protocol::TYPE_PING, []);
        $answer = $this->deliver(EventId::random(), $body, 1);
        $decoded = json_decode($answer, true);
        return is_array($decoded) && ($decoded['mode'] ?? null) === Protocol::MODE_SANDBOX ? Protocol::MODE_SANDBOX : Protocol::MODE_ERP;
    }

    /**
     * Arma el sobre y lo envía. Sin $eventId, el id sale del contenido (EventId::of): el
     * mismo cambio enviado dos veces lleva el mismo id y el ERP lo aplica una vez.
     *
     * @param array<string, mixed> $data
     *
     * @return string el id de evento enviado
     *
     * @throws RejectedException si el ERP lo rechaza (no reintentar sin corregir)
     * @throws UnavailableException si no se pudo entregar (guardarlo y reenviarlo después)
     */
    public function send(string $type, array $data, ?string $eventId = null): string
    {
        $body = Payload::envelope($type, $data);
        $eventId ??= EventId::of($type, $body);
        $this->deliver($eventId, $body);
        return $eventId;
    }

    /**
     * Reenvía un aviso guardado tras un UnavailableException, con el mismo id y el mismo
     * cuerpo: si en realidad había llegado, el ERP no lo aplica dos veces.
     */
    public function resend(string $eventId, string $body): void
    {
        $this->deliver($eventId, $body);
    }

    /** El cuerpo exacto que send() enviaría, para guardarlo en una cola propia. */
    public static function body(string $type, array $data): string
    {
        return Payload::envelope($type, $data);
    }

    /** @return string el cuerpo de la respuesta, si el transporte lo guarda */
    private function deliver(string $eventId, string $body, ?int $maxAttempts = null): string
    {
        EventId::check($eventId);
        $maxAttempts ??= $this->maxAttempts;
        $lastStatus = 0;
        $lastError = null;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $timestamp = (string) ($this->clock)();
            $headers = [
                'Content-Type' => 'application/json',
                Protocol::HEADER_EVENT => $eventId,
                Protocol::HEADER_TIMESTAMP => $timestamp,
                Protocol::HEADER_SIGNATURE => Signature::sign($this->secret, $timestamp, $body),
                Protocol::HEADER_VERSION => Protocol::VERSION,
                'User-Agent' => 'nvf-erp-store-sdk-php/' . Version::SDK,
            ];
            try {
                $status = $this->transport->post($this->webhookUrl, $headers, $body, $this->timeoutSeconds);
                $lastStatus = $status;
                $lastError = null;
                if ($status >= 200 && $status < 300) {
                    return $this->transport instanceof ReadsResponse ? $this->transport->lastResponseBody() : '';
                }
                if (!self::retryable($status)) {
                    throw new RejectedException($status, $eventId);
                }
            } catch (TransportException $e) {
                $lastError = $e;
            }
            if ($attempt < $maxAttempts) {
                ($this->sleep)(2 * $attempt);
            }
        }
        throw new UnavailableException($eventId, $maxAttempts, $lastStatus, $lastError);
    }

    private static function retryable(int $status): bool
    {
        return $status === 408 || $status === 429 || $status >= 500;
    }
}
