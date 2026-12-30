<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

/**
 * The delivery waits for a known condition (a usable connection for the order, ...): a park of the kernel, which costs
 * no attempt. `wakeOn` lists the event subjects that wake it (`source`, `entity_type`, `entity_id`); an empty list
 * leaves it to the kernel's recheck and to `wakeParked` after a connection or config change. `wakeAt` replaces the next
 * recheck, for a wait with a limit of its own; `remedyKey` the text of the code, for a wait on a decision of aFina.
 */
final class WaitingFor extends FakturoidException
{
    public const ROUTING_NO_CONNECTION = 'ROUTING_NO_CONNECTION';
    public const ROUTING_RULES_INVALID = 'ROUTING_RULES_INVALID';
    public const AWAITING_FULL_PAYMENT = 'AWAITING_FULL_PAYMENT';
    public const AWAITING_INVOICE = 'AWAITING_INVOICE';
    /** aFina 0.1.96 or newer is installed and its migrations have not run. */
    public const AWAITING_AFINA_MIGRATION = 'AWAITING_AFINA_MIGRATION';
    public const AWAITING_PDF = 'AWAITING_PDF';
    public const AWAITING_REVIEW = 'AWAITING_REVIEW';
    public const AWAITING_ADVANCE_DOCUMENTS = 'AWAITING_ADVANCE_DOCUMENTS';
    public const AWAITING_PAYMENT_OUTCOME = 'AWAITING_PAYMENT_OUTCOME';

    /** @param list<array{source: string, entity_type: string, entity_id: string}> $wakeOn */
    public function __construct(string $errorCode, string $message, public readonly array $wakeOn = [], public readonly ?\DateTimeInterface $wakeAt = null,
        private readonly ?string $remedyKey = null)
    {
        parent::__construct($errorCode, $message);
    }

    public function retryable(): bool
    {
        return true;
    }

    public function remedy(): ?string
    {
        return $this->remedyKey ?? parent::remedy();
    }
}
