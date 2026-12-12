<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk\Transport;

use NvfErp\StoreSdk\Exception\TransportException;

/** POST con la extensión curl, que viene en casi todos los hostings. */
final class CurlTransport implements Transport, ReadsResponse
{
    private string $last = '';

    public function lastResponseBody(): string
    {
        return $this->last;
    }

    public function post(string $url, array $headers, string $body, int $timeoutSeconds): int
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $ch = curl_init($url);
        if ($ch === false) {
            throw new TransportException('curl_init falló');
        }
        // solo http y https (CURLOPT_PROTOCOLS_STR desde curl 7.85)
        $protocols = defined('CURLOPT_PROTOCOLS_STR')
            ? [CURLOPT_PROTOCOLS_STR => 'http,https']
            : [CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS];
        curl_setopt_array($ch, $protocols + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeoutSeconds),
            CURLOPT_TIMEOUT => $timeoutSeconds,
        ]);
        $this->last = '';
        $answer = curl_exec($ch);
        $ok = $answer !== false;
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (!$ok || $status === 0) {
            throw new TransportException('Sin respuesta de NVF ERP: ' . $error);
        }
        $this->last = is_string($answer) ? substr($answer, 0, 4096) : '';
        return $status;
    }
}
