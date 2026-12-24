<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Review;

use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFinaFakturoid\Support\Lang;

/**
 * The review source on an aFina whose review actions take values a person fills in (ResolvesWithActionInputs):
 * `allocate` gets the split of a refund over the invoice's lines (ReviewActions::decideWithInputs()). An older aFina
 * gets FakturoidReviewSource, and the split is given in `fakturoid:reviews`; a newer one FakturoidReviewNotices.
 */
class FakturoidReviewInputs extends FakturoidReviewSource implements ResolvesWithActionInputs
{
    public function resolveWithInputs(string $id, string $action, string $actor, string $reason, array $inputs): void
    {
        if (preg_match('~^[1-9]\d{0,17}$~', $id) !== 1) {
            throw new ReviewException(Lang::get('review_not_open', ['id' => '-']));
        }

        ($this->actions)()->decideWithInputs((int) $id, $action, $actor, $reason, $inputs, false);
    }
}
