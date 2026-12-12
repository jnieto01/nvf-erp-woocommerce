<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk\Transport;

use NvfErp\StoreSdk\Exception\TransportException;

/** POST con los streams de PHP, para un servidor sin la extensión curl. */
final class StreamTransport implements Transport
{
    public function post(string $url, array $headers, string $body, int $timeoutSeconds): int
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $lines[] = 'Content-Length: ' . strlen($body);
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $lines),
                'content' => $body,
                'timeout' => $timeoutSeconds,
                'ignore_errors' => true, // un 4xx o 5xx también es una respuesta
                'follow_location' => 0,
            ],
        ]);
        $stream = @fopen($url, 'r', false, $context);
        if ($stream === false) {
            $error = error_get_last()['message'] ?? 'sin detalle';
            throw new TransportException('Sin respuesta de NVF ERP: ' . $error);
        }
        $meta = stream_get_meta_data($stream);
        fclose($stream);
        $wrapper = $meta['wrapper_data'] ?? [];
        $statusLine = is_array($wrapper) ? ($wrapper[0] ?? '') : '';
        if (!is_string($statusLine) || preg_match('#^HTTP/\S+\s+(\d{3})#', $statusLine, $m) !== 1) {
            throw new TransportException('Respuesta de NVF ERP sin código HTTP');
        }
        return (int) $m[1];
    }
}
