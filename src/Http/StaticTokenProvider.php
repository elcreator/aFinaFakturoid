<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Http;

/**
 * Hands out fixed tokens, for tests and tools: one per call to invalidate(), the last one again when the list is
 * used up. Counts the invalidations and keeps the refused tokens.
 */
final class StaticTokenProvider implements TokenProvider
{
    /** @var list<string> */
    private array $tokens;

    public int $invalidations = 0;

    /** @var list<string> */
    public array $refused = [];

    public function __construct(string ...$tokens)
    {
        if ($tokens === []) {
            throw new \InvalidArgumentException('At least one token is needed.');
        }

        $this->tokens = array_values($tokens);
    }

    public function token(): string
    {
        return $this->tokens[min($this->invalidations, count($this->tokens) - 1)];
    }

    public function invalidate(): void
    {
        $this->invalidations++;
    }

    public function refused(string $token): void
    {
        $this->refused[] = $token;
    }
}
