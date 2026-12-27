<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Http;

use Elcreator\aFina\Security\SecretMask;

/**
 * Redaction for everything the package logs, throws or stores (spec §26.1), on top of the kernel's SecretMask: the
 * Authorization header, `client_secret`, `access_token` and the other OAuth keys, any credential value of the
 * connection the caller names (including its base64 form, which HTTP Basic carries) and email addresses in text.
 */
final class Redactor
{
    public const MASK = SecretMask::MASK;

    /** Keys masked at any depth, compared case-insensitively. */
    public const KEYS = ['authorization', 'access_token', 'refresh_token', 'client_secret', 'client_id', 'token', 'auth_header', 'webhook_token', 'webhook_token_next', 'password', 'public_html_url'];

    /** A Fakturoid public page `/{slug}/p/{token}/…`: the path itself opens the document. */
    private const PUBLIC_PAGE = '~(fakturoid\.cz/[^/\s"\']+/p/)[^\s"\'<>]+~i';

    private const EMAIL = '~[\w.+\-]+(?:@|%40)[\w\-]+(?:\.[\w\-]+)+~i';

    /**
     * Free text such as an exception message or a Fakturoid error message.
     *
     * @param list<string> $secrets credential values to remove
     */
    public static function text(string $text, array $secrets = [], int $limit = 1000): string
    {
        $text = SecretMask::scrub($text, self::variants($secrets));
        $text = (string) preg_replace_callback('~\bhttps?://\S+~i', static fn (array $m) => self::url($m[0]), $text);
        $text = (string) preg_replace(self::EMAIL, self::MASK, $text);

        return SecretMask::redact($text, $limit);
    }

    /** A URL with secret query values masked. */
    public static function url(string $url): string
    {
        $url = (string) preg_replace(self::PUBLIC_PAGE, '$1' . self::MASK, $url);

        return (string) preg_replace_callback('~([?&])([^=&#]+)=([^&#]*)~', static function (array $m): string {
            return in_array(strtolower(urldecode($m[2])), self::KEYS, true) ? $m[1] . $m[2] . '=' . self::MASK : $m[0];
        }, $url);
    }

    /**
     * A nested structure such as a request body.
     *
     * @param array<array-key, mixed> $values
     * @param list<string> $secrets
     * @return array<array-key, mixed>
     */
    public static function tree(array $values, array $secrets = []): array
    {
        $variants = self::variants($secrets);

        array_walk_recursive($values, static function (mixed &$value) use ($variants): void {
            if (is_string($value)) {
                $value = SecretMask::scrub($value, $variants);
            }
        });

        return SecretMask::tree($values, self::KEYS);
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @return array<string, string|list<string>>
     */
    public static function headers(array $headers): array
    {
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'authorization') {
                $headers[$name] = self::MASK;
            }
        }

        return $headers;
    }

    /**
     * Each secret as it may appear: raw, URL-encoded and base64. For HTTP Basic the caller also passes the whole
     * `id:secret` pair, whose base64 does not contain the base64 of the secret alone.
     *
     * @param list<string> $secrets
     * @return list<string>
     */
    private static function variants(array $secrets): array
    {
        $out = [];

        foreach ($secrets as $secret) {
            if (!is_string($secret) || strlen($secret) < 4) {
                continue;
            }

            array_push($out, $secret, rawurlencode($secret), base64_encode($secret));
        }

        // Longest first, so a secret that contains another is masked whole.
        $out = array_values(array_unique($out));
        usort($out, static fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return $out;
    }
}
