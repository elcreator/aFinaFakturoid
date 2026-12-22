<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

/** A person's split of a refund that cannot be issued as given (RefundAllocation); `$lineNumber` names the line at fault. */
final class AllocationRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly ?int $lineNumber)
    {
        parent::__construct($reason . ($lineNumber === null ? '' : ' (line ' . $lineNumber . ')'));
    }
}
