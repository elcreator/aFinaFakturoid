<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Refunds;

use Carbon\Carbon;

/** What CancellationOrigins found out about the cancellation of an order. */
final readonly class CancellationOrigin
{
    /** Fresh, or begun by this package: its documents are cancelled or corrected, dated by `$at`. */
    public const RUN = 'run';
    /** An event still to be handled decides; nothing to do for this one. */
    public const LATER = 'later';
    /** Old, or not known to be fresh: a person decides. */
    public const ASK = 'ask';

    /**
     * @param Carbon|null $at when the order was cancelled, to the second; never null for RUN
     * @param bool $recorded whether `$at` is aFina's record of the change; false: what the package kept or sent
     */
    public function __construct(public string $verdict, public ?Carbon $at = null, public bool $recorded = true)
    {
    }
}
