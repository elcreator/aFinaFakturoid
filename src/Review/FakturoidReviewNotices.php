<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Review;

use Elcreator\aFina\Review\ResolvesWithNotice;
use Elcreator\aFina\Review\ReviewDecision;
use Elcreator\aFina\Review\ReviewNotice;
use Elcreator\aFinaFakturoid\Refunds\CorrectionAdoptions;

/**
 * The review source on an aFina that shows a notice after an action (ResolvesWithNotice, 0.1.86): a correction recorded
 * while its settlement stays open says so at once, with where to settle it.
 */
final class FakturoidReviewNotices extends FakturoidReviewInputs implements ResolvesWithNotice
{
    public function resolveWithNotice(ReviewDecision $decision): ?ReviewNotice
    {
        $closed = ($this->actions)()->decideWithInputs(self::id($decision->id), $decision->action, $decision->actor, $decision->reason, $decision->inputs, false);
        $text = CorrectionAdoptions::notice($closed);

        return $text === null ? null : new ReviewNotice(ReviewNotice::WARNING, $text);
    }
}
