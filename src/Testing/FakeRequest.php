<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Testing;

/** A request as a fake handler sees it: path below `/api/v3`, route parameters and the decoded body. */
final class FakeRequest
{
    /**
     * @param array<string, mixed> $query
     * @param array<array-key, mixed>|string $body
     * @param array<string, string> $headers lower-case names
     * @param array<string, string> $params route parameters such as `slug` and `id`
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array|string $body,
        public readonly array $headers,
        public readonly array $params = [],
    ) {
    }

    public function withParams(array $params): self
    {
        return new self($this->method, $this->path, $this->query, $this->body, $this->headers, $params);
    }

    /** @return array<array-key, mixed> */
    public function input(): array
    {
        return is_array($this->body) ? $this->body : [];
    }
}
