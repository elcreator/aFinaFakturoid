<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

use Elcreator\aFina\Documents\Issuers\IssuerDecision;
use Elcreator\aFinaFakturoid\Support\Lang;

/**
 * aFina gives the order to another invoicing service (OTHER_ISSUER), or has not decided yet (its ISSUER_* code): no
 * document is created for it here. A delivery ends with the decision's own outcome: skipped, or parked until decided.
 */
final class NotOurOrder extends FakturoidException
{
    public const OTHER_ISSUER = 'OTHER_ISSUER';

    public function __construct(public readonly IssuerDecision $decision)
    {
        parent::__construct($decision->status === IssuerDecision::OTHER ? self::OTHER_ISSUER : $decision->code, $decision->message);
    }

    /** Nobody is chosen yet; false: another service, or nobody by an operator's decision, issues for the order. */
    public function undecided(): bool
    {
        return $this->decision->status === IssuerDecision::UNRESOLVED;
    }

    public function retryable(): bool
    {
        return $this->undecided();
    }

    /** aFina's own text for an undecided order. */
    public function remedy(): ?string
    {
        return $this->undecided() ? $this->decision->outcome()?->remedy : Lang::key('remedy_other_issuer');
    }

    /** The undecided order as a wait, for a delivery of several orders that parks on all of them. */
    public function wait(): WaitingFor
    {
        return new WaitingFor($this->errorCode, $this->getMessage(), $this->decision->wakeOn(), remedyKey: $this->remedy());
    }
}
