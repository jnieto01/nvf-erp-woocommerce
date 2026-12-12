<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk;

/**
 * La firma del protocolo: "sha256=" + HMAC-SHA256 en hexadecimal, con el secreto del canal,
 * de timestamp + "." + cuerpo. Es la misma en los dos sentidos.
 */
final class Signature
{
    public const PREFIX = 'sha256=';

    public static function sign(string $secret, string $timestamp, string $body): string
    {
        return self::PREFIX . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /** Compara en tiempo constante. */
    public static function matches(string $secret, string $timestamp, string $body, string $signature): bool
    {
        return hash_equals(self::sign($secret, $timestamp, $body), $signature);
    }
}
