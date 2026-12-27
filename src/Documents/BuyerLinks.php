<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Documents;

use Elcreator\aFina\Documents\DocumentRegistry;
use Illuminate\Container\Container;

/**
 * Gives aFina the address where the buyer opens a Fakturoid document without a login (`public_html_url`), for the
 * shop's templates. Never fails what recorded the document and never logs the address; with an aFina that keeps no such
 * links it does nothing. A missing address leaves the stored one.
 */
final class BuyerLinks
{
    public static function keep(DocumentRegistry $registry, string $documentId, #[\SensitiveParameter] ?string $url): void
    {
        if ($url === null || !method_exists($registry, 'setBuyerLink')) {
            return;
        }

        try {
            $registry->setBuyerLink($documentId, $url);
        } catch (\Throwable $e) {
            self::warn($documentId, $e);
        }
    }

    private static function warn(string $documentId, \Throwable $e): void
    {
        try {
            $app = Container::getInstance();

            if ($app->bound('log')) {
                // The class only: a message could quote the address.
                $app->make('log')->warning("aFinaFakturoid: the buyer's link of document {$documentId} was not kept: " . $e::class);
            }
        } catch (\Throwable) {
        }
    }
}
