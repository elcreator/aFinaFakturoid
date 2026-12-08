<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Manager;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Manager\Shell;
use Elcreator\aFinaFakturoid\Auth\Authorization;
use Elcreator\aFinaFakturoid\Auth\AuthorizationCodeTokens;
use Elcreator\aFinaFakturoid\Auth\OAuthStates;
use Elcreator\aFinaFakturoid\Connections\FakturoidConnections;
use Elcreator\aFinaFakturoid\Support\Lang;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The package's manager module (routes/manager.php, behind the manager session, CSRF and the module ACL): the
 * Fakturoid connections with their Connect buttons and the redirect URI to register, the connect start and the
 * OAuth callback. The page needs `afina_view`; connecting and the callback need `afina_manage`, as saving a
 * connection in aFina does. Settings and secrets are edited in aFina's Connections tab, never here.
 */
final class ConnectController
{
    /** Outcome codes the page explains; anything else in the query is ignored. */
    public const OUTCOMES = [
        Authorization::CONNECTED, Authorization::USER_MISMATCH, Authorization::ACCESS_DENIED, Authorization::NOT_FOUND,
        Authorization::DISABLED, Authorization::MISSING_CLIENT, Authorization::CODE_REFUSED, Authorization::UNREACHABLE,
        Authorization::FAILED, Authorization::NO_SITE_URL, Authorization::CONFIGURATION, OAuthStates::INVALID, OAuthStates::USED, OAuthStates::EXPIRED, 'forbidden',
    ];

    public function __construct(
        private readonly FakturoidConnections $connections,
        private readonly Authorization $authorization,
        private readonly ManagerGate $gate,
        private readonly ManagerUrls $urls = new ManagerUrls(),
    ) {
    }

    public function index(Request $request): Response
    {
        if (!$this->gate->can(ManagerGate::VIEW)) {
            return self::html(403, '<p>' . self::e(Lang::get('oauth_forbidden')) . '</p>');
        }

        $outcome = $request->query('oauth');
        $notice = is_string($outcome) && in_array($outcome, self::OUTCOMES, true) ? '<p class="notice">' . self::e(Lang::get('oauth_' . $outcome)) . '</p>' : '';
        $manage = $this->gate->can(ManagerGate::MANAGE);
        $token = Shell::csrfToken();
        $rows = '';

        foreach ($this->connections->all() as $connection) {
            $button = $manage && $connection->status() !== 'disabled'
                ? '<form method="post" action="' . self::e($this->urls->module() . '/connections/' . $connection->id() . '/connect') . '">'
                    . '<input type="hidden" name="_token" value="' . self::e($token) . '">'
                    . '<button type="submit">' . self::e(Lang::get($this->connected($connection) ? 'oauth_reconnect' : 'oauth_connect')) . '</button></form>'
                : '';
            $rows .= '<tr><td>' . self::e((string) ($connection->config()['label'] ?? '') ?: $connection->accountKey()) . '</td>'
                . '<td>' . self::e($connection->accountKey()) . '</td><td>' . self::e($connection->environment()) . '</td>'
                . '<td>' . self::e($connection->status()) . '</td><td>' . $button . '</td></tr>';
        }

        $body = '<h1>' . self::e(Lang::get('oauth_title')) . '</h1>' . $notice
            . '<p>' . self::e(Lang::get('oauth_redirect_uri')) . ' <code>' . self::e($this->urls->callback()) . '</code></p>'
            . ($rows === '' ? '<p>' . self::e(Lang::get('console_no_connection')) . '</p>'
                : '<table><thead><tr><th>' . self::e(Lang::get('field_label')) . '</th><th>' . self::e(Lang::get('field_account_slug'))
                    . '</th><th>' . self::e(Lang::get('oauth_environment')) . '</th><th>' . self::e(Lang::get('oauth_status')) . '</th><th></th></tr></thead><tbody>'
                    . $rows . '</tbody></table>');

        return self::html(200, $body);
    }

    /** POST: off to Fakturoid's authorize page, or back to the module page with the reason. */
    public function connect(Request $request, string $id): RedirectResponse
    {
        if (!$this->gate->can(ManagerGate::MANAGE)) {
            return $this->back($id, 'forbidden');
        }

        $started = $this->authorization->start($id, $this->gate->userId());

        return $started['url'] !== null ? self::redirect($started['url']) : $this->back($id, (string) $started['error']);
    }

    /** GET from Fakturoid: never echoes its query, always back to the fixed module page. */
    public function callback(Request $request): RedirectResponse
    {
        if (!$this->gate->can(ManagerGate::MANAGE)) {
            return $this->back(null, 'forbidden');
        }

        $result = $this->authorization->callback($request->query->all(), $this->gate->userId());

        return $this->back($result['connection_id'], $result['outcome']);
    }

    private function connected(Connection $connection): bool
    {
        $credentials = $connection->hasCredentials() ? $this->connections->repository()->credentials($connection->id()) : [];

        return ($credentials['refresh_token'] ?? '') !== ''
            && hash_equals((string) ($credentials['grant_client'] ?? ''), AuthorizationCodeTokens::appKey((string) ($credentials['client_id'] ?? '')));
    }

    private function back(?string $connectionId, string $outcome): RedirectResponse
    {
        return self::redirect($this->urls->afterCallback($connectionId, $outcome));
    }

    private static function redirect(string $url): RedirectResponse
    {
        $response = new RedirectResponse($url);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    private static function html(int $status, string $body): Response
    {
        return new Response('<!DOCTYPE html><html><head><meta charset="utf-8"><title>aFinaFakturoid</title></head><body>' . $body . '</body></html>', $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
