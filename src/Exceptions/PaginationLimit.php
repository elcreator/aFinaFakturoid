<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Exceptions;

/** A list has more pages than the client reads in one call (`http.max_pages`). */
final class PaginationLimit extends FakturoidException
{
    public const CODE = 'PAGINATION_LIMIT';

    public function __construct(string $message)
    {
        parent::__construct(self::CODE, $message);
    }

    public function retryable(): bool
    {
        return false;
    }
}
