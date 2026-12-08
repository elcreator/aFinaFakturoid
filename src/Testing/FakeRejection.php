<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Testing;

/** @internal a Fakturoid error answer, thrown from deep inside a fake handler */
final class FakeRejection extends \RuntimeException
{
    public function __construct(public readonly FakeResponse $response)
    {
        parent::__construct('Fakturoid rejected the request.');
    }
}
