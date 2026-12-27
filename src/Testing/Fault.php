<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Testing;

/**
 * A failure the fake answers with instead of (or after) handling a request.
 *
 * - `rate_limited`: 429 with `X-RateLimit` r=0 and the given reset time;
 * - `server_error`: a 5xx (503 is Fakturoid's maintenance answer);
 * - `account_blocked`: 402;
 * - `grant_revoked`: 400 `invalid_grant` (meant for `oauth/token`: a revoked authorization);
 * - `unauthorized`: 401 on an API call, as for an access token Fakturoid no longer accepts;
 * - `timeout`: the request never reaches Fakturoid (in-process: a connect timeout);
 * - `timeout_after_write`: Fakturoid applies the request, then the answer is lost. In-process the client gets a
 *   read timeout; over HTTP the fake sleeps `delaySeconds` before answering, past the client's timeout;
 * - `pdf_not_ready`: 204 from `download.pdf` while the PDF "renders";
 * - `duplicate_custom_id`: the create is applied twice, as if a second process had raced it, so a lookup by
 *   custom_id finds two records;
 * - `refused`: 422 with `errors: {<field>: [<message>]}`, nothing applied (e.g. "Tax document cannot be created");
 * - `forbidden`: 403 with `error: <code>`, nothing applied (e.g. `quota_exhausted` of the emails).
 */
final class Fault
{
    public const RATE_LIMITED = 'rate_limited';
    public const SERVER_ERROR = 'server_error';
    public const ACCOUNT_BLOCKED = 'account_blocked';
    public const GRANT_REVOKED = 'grant_revoked';
    public const UNAUTHORIZED = 'unauthorized';
    public const TIMEOUT = 'timeout';
    public const TIMEOUT_AFTER_WRITE = 'timeout_after_write';
    public const PDF_NOT_READY = 'pdf_not_ready';
    public const DUPLICATE_CUSTOM_ID = 'duplicate_custom_id';
    public const REFUSED = 'refused';
    public const FORBIDDEN = 'forbidden';

    /** Kinds that let the request through to the handler. */
    public const APPLYING = [self::TIMEOUT_AFTER_WRITE, self::DUPLICATE_CUSTOM_ID];

    private function __construct(
        public readonly string $kind,
        public readonly int $status = 0,
        public readonly int $reset = 0,
        public readonly float $delaySeconds = 0.0,
        public readonly string $field = '',
        public readonly string $message = '',
    ) {
    }

    public static function rateLimited(int $reset = 30): self
    {
        return new self(self::RATE_LIMITED, 429, max(0, $reset));
    }

    public static function serverError(int $status = 500, string $message = ''): self
    {
        if ($status < 500 || $status > 599) {
            throw new \InvalidArgumentException('A server error needs a 5xx status.');
        }

        return new self(self::SERVER_ERROR, $status, message: $message);
    }

    public static function accountBlocked(): self
    {
        return new self(self::ACCOUNT_BLOCKED, 402);
    }

    /** The refresh token (or code) is refused: the owner revoked the access in Fakturoid. For `oauth/token`. */
    public static function grantRevoked(): self
    {
        return new self(self::GRANT_REVOKED, 400);
    }

    /** An API call refused with 401, whatever its access token. */
    public static function unauthorized(): self
    {
        return new self(self::UNAUTHORIZED, 401);
    }

    public static function timeout(float $delaySeconds = 31.0): self
    {
        return new self(self::TIMEOUT, 0, 0, $delaySeconds);
    }

    public static function timeoutAfterWrite(float $delaySeconds = 31.0): self
    {
        return new self(self::TIMEOUT_AFTER_WRITE, 0, 0, $delaySeconds);
    }

    public static function pdfNotReady(): self
    {
        return new self(self::PDF_NOT_READY, 204);
    }

    public static function duplicateCustomId(): self
    {
        return new self(self::DUPLICATE_CUSTOM_ID);
    }

    public static function refused(string $field, string $message): self
    {
        return new self(self::REFUSED, 422, 0, 0.0, $field, $message);
    }

    public static function forbidden(string $error): self
    {
        return new self(self::FORBIDDEN, 403, message: $error);
    }

    public function appliesRequest(): bool
    {
        return in_array($this->kind, self::APPLYING, true);
    }

    public function isTimeout(): bool
    {
        return $this->kind === self::TIMEOUT || $this->kind === self::TIMEOUT_AFTER_WRITE;
    }

    public function toArray(): array
    {
        return ['kind' => $this->kind, 'status' => $this->status, 'reset' => $this->reset, 'delay' => $this->delaySeconds]
            + ($this->kind === self::REFUSED ? ['field' => $this->field, 'message' => $this->message] : [])
            + ($this->kind === self::FORBIDDEN || ($this->kind === self::SERVER_ERROR && $this->message !== '') ? ['message' => $this->message] : []);
    }

    public static function fromArray(array $data): self
    {
        $delay = isset($data['delay']) ? (float) $data['delay'] : 31.0;

        return match ($data['kind'] ?? null) {
            self::RATE_LIMITED => self::rateLimited((int) ($data['reset'] ?? 30)),
            self::SERVER_ERROR => self::serverError((int) ($data['status'] ?? 500), (string) ($data['message'] ?? '')),
            self::ACCOUNT_BLOCKED => self::accountBlocked(),
            self::GRANT_REVOKED => self::grantRevoked(),
            self::UNAUTHORIZED => self::unauthorized(),
            self::TIMEOUT => self::timeout($delay),
            self::TIMEOUT_AFTER_WRITE => self::timeoutAfterWrite($delay),
            self::PDF_NOT_READY => self::pdfNotReady(),
            self::DUPLICATE_CUSTOM_ID => self::duplicateCustomId(),
            self::REFUSED => self::refused((string) ($data['field'] ?? 'base'), (string) ($data['message'] ?? 'is invalid')),
            self::FORBIDDEN => self::forbidden((string) ($data['message'] ?? 'forbidden')),
            default => throw new \InvalidArgumentException('Unknown fault kind.'),
        };
    }
}
