<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Manager\ConnectController;
use Illuminate\Support\Facades\Route;

/**
 * The manager module's routes, included by `registerRoutingModule()` inside the `modules/{md5('aFinaFakturoid')}`
 * prefix, the `mgr` middleware (manager session, CSRF on every POST) and the module ACL. The OAuth callback is a GET
 * here too: Fakturoid sends the manager's browser back with the session cookie (SameSite=Lax), so the callback runs
 * as the manager who started the connect, and the one-time state must belong to that manager.
 */

Route::get('/', [ConnectController::class, 'index'])->name('afinafakturoid.manager.index');
Route::post('/connections/{id}/connect', [ConnectController::class, 'connect'])
    ->where('id', '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}')
    ->name('afinafakturoid.manager.connect');
Route::get('/oauth/callback', [ConnectController::class, 'callback'])->name('afinafakturoid.manager.oauth_callback');
