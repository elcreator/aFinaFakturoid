<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Documents;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFinaFakturoid\Subjects\Buyer;

/**
 * Which K44 role the invoice PDF takes (spec §15.3). An original is never replaced, so a wrong one cannot be
 * corrected later; the choice is made here only:
 *
 * - CZ: the PDF as issued is the invoice (with its ISDOC layer): `original`;
 * - SK, buyer is a company: Peppol may apply, and then the UBL is the original, which Fakturoid offers only in its UI
 *   (FK10). The PDF is kept as a `visual` rendering until that is decided;
 * - SK, private buyer, and any other country: `original`.
 */
final class LegalOriginal
{
    public static function role(?string $accountCountry, OrderSnapshot $order): string
    {
        return strtoupper((string) $accountCountry) === 'SK' && Buyer::isCompany($order) ? DocumentFile::VISUAL : DocumentFile::ORIGINAL;
    }
}
