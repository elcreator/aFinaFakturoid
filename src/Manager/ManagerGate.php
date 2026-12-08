<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Manager;

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Security\Permissions;

/**
 * Who a manager request acts for and whether that manager may change aFina connections: the kernel's own gate
 * (`Access`, permission `afina_manage`), so connecting a Fakturoid account needs what saving the connection in
 * aFina's Connections tab needs. Replaceable in tests.
 */
class ManagerGate
{
    public const VIEW = Permissions::VIEW;
    public const MANAGE = Permissions::MANAGE;

    /** The signed-in manager of the session, 0 for none. */
    public function userId(): int
    {
        return Access::current(Access::MANAGER)->userId;
    }

    public function can(string $permission): bool
    {
        return Access::current(Access::MANAGER)->can($permission);
    }
}
