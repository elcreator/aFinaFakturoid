<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

use Elcreator\aFinaFakturoid\Http\Redactor;
use Elcreator\aFinaFakturoid\Support\Lang;

/**
 * Base of every aFinaFakturoid error. `errorCode` is stable and upper-case (`RATE_LIMITED`, `VALIDATION_LINES`);
 * the message is redacted on construction, so it is safe for logs, the delivery error and the UI.
 *
 * No exception keeps the transport exception as `previous`: it carries the request with its Authorization header.
 */
abstract class FakturoidException extends \RuntimeException
{
    /**
     * @param string $errorCode upper-case code, the prefix of the delivery reason
     * @param int|null $httpStatus Fakturoid's HTTP status, when there was an answer
     * @param list<string> $secrets credential values to remove from the message
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?int $httpStatus = null,
        array $secrets = [],
    ) {
        parent::__construct(Redactor::text($message, $secrets));
    }

    /** Whether the same request may simply be sent again later. */
    abstract public function retryable(): bool;

    /** Translation key of the operator text for this error. */
    public function messageKey(): string
    {
        return Lang::key('error_' . strtolower($this->errorCode));
    }

    /** Translation key telling the operator what to change, for permanent failures; null when none applies. */
    public function remedy(): ?string
    {
        $key = Lang::key('remedy_' . strtolower($this->errorCode));

        return Lang::has($key) ? $key : null;
    }

    /** `CODE: message`, the form the kernel reads its error code column from. */
    public function deliveryReason(): string
    {
        return $this->errorCode . ': ' . $this->getMessage();
    }
}
