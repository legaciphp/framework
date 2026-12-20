<?php

namespace Legaci\Webhooks;

/**
 * Signs and verifies webhooks as the Standard Webhooks spec does
 * (https://www.standardwebhooks.com), so receivers can use its libraries
 * in any language: an HMAC-SHA256 of "{id}.{timestamp}.{body}", sent as
 * "v1,{base64}" in webhook-signature. A secret starting with "whsec_" is
 * the spec's base64 form; any other string is used as it is.
 */
final class Signature
{
    public static function sign(string $secret, string $id, int $timestamp, string $body): string
    {
        return 'v1,'.base64_encode(hash_hmac('sha256', "$id.$timestamp.$body", self::key($secret), true));
    }

    /**
     * Whether a delivery is genuine and recent: its webhook-signature lists a
     * signature made with $secret, and webhook-timestamp is within
     * $tolerance seconds of now, so an old delivery can't be replayed.
     *
     * @param  array<string, string|list<string>>  $headers
     */
    public static function verify(string $secret, array $headers, string $body, int $tolerance = 300): bool
    {
        $headers = array_change_key_case(array_map(fn ($value) => is_array($value) ? (string) ($value[0] ?? '') : (string) $value, $headers));
        [$id, $timestamp, $signatures] = [$headers['webhook-id'] ?? '', $headers['webhook-timestamp'] ?? '', $headers['webhook-signature'] ?? ''];

        if ($id === '' || ! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > $tolerance) {
            return false;
        }

        $expected = self::sign($secret, $id, (int) $timestamp, $body);

        foreach (explode(' ', $signatures) as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    private static function key(string $secret): string
    {
        return str_starts_with($secret, 'whsec_') ? (string) base64_decode(substr($secret, 6), true) : $secret;
    }
}
