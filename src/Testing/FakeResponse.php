<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Testing;

/** What the fake answers. A timeout carries no answer the client may see. */
final class FakeResponse
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
        public readonly ?Fault $timeout = null,
    ) {
    }

    /** @param array<array-key, mixed> $body */
    public static function json(int $status, array $body, array $headers = []): self
    {
        return new self(
            $status,
            (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            $headers + ['Content-Type' => 'application/json; charset=utf-8'],
        );
    }

    /** Fakturoid's `{error, error_description}` body. */
    public static function error(int $status, string $error, string $description): self
    {
        return self::json($status, ['error' => $error, 'error_description' => $description]);
    }

    /** Fakturoid's `{errors: {field: [..]}}` body (HTTP 422). */
    public static function invalid(string $field, string $message): self
    {
        return self::json(422, ['errors' => [$field => [$message]]]);
    }

    /** @param array<string, string> $headers */
    public function withHeaders(array $headers): self
    {
        return new self($this->status, $this->body, $headers + $this->headers, $this->timeout);
    }

    public function withTimeout(Fault $fault): self
    {
        return new self($this->status, $this->body, $this->headers, $fault);
    }

    /** @return array<array-key, mixed> */
    public function data(): array
    {
        $data = json_decode($this->body, true);

        return is_array($data) ? $data : [];
    }
}
