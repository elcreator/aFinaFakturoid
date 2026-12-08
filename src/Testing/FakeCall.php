<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Testing;

/** One journal entry: what reached the fake, what it answered and when (fake clock). Secrets are masked. */
final class FakeCall
{
    /**
     * @param array<string, string> $query
     * @param array<array-key, mixed>|string $body decoded JSON or form body; the raw string otherwise
     * @param string|null $auth `bearer`, `basic` or null: the scheme only, never the credentials
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array|string $body,
        public readonly int $status,
        public readonly string $at,
        public readonly ?string $auth = null,
        public readonly ?string $fault = null,
    ) {
    }

    public function isWrite(): bool
    {
        return $this->method !== 'GET';
    }

    /** The fake applied the request (the client may still not have seen the answer). */
    public function applied(): bool
    {
        return ($this->fault === null || in_array($this->fault, Fault::APPLYING, true)) && $this->status >= 200 && $this->status < 300;
    }

    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['method'],
            (string) $data['path'],
            (array) ($data['query'] ?? []),
            is_array($data['body'] ?? null) ? $data['body'] : (string) ($data['body'] ?? ''),
            (int) $data['status'],
            (string) $data['at'],
            isset($data['auth']) ? (string) $data['auth'] : null,
            isset($data['fault']) ? (string) $data['fault'] : null,
        );
    }
}
