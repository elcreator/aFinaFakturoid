<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Subjects;

/** The Fakturoid subject of an order's buyer and how it was found. */
final readonly class SubjectMatch
{
    public const REFERENCE = 'reference';
    public const CUSTOM_ID = 'custom_id';
    public const REGISTRATION_NO = 'registration_no';
    public const EMAIL = 'email';
    public const CREATED = 'created';
    public const CATCH_ALL = 'catch_all';

    public function __construct(public int $subjectId, public string $via, public ?string $customId = null)
    {
    }
}
