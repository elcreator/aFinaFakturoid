<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aFinaFakturoid\Auth;

use Elcreator\aFinaFakturoid\Support\Clock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The `state` of the connect flow (CSRF protection of the callback): 32 random bytes, base64url, stored as sha256
 * only, bound to the connection, the manager who started it and the redirect URI, valid for TTL seconds and usable
 * once. Consumption is one conditional UPDATE, so two callbacks racing with the same state cannot both pass; an
 * expired state is consumed too. Rows older than a day are removed when a new state is created.
 */
final class OAuthStates
{
    public const TABLE = 'fakturoid_oauth_states';

    /** Fakturoid's code lives 5 minutes; the owner gets twice that to approve on Fakturoid's page. */
    public const TTL = 600;

    public const INVALID = 'state_invalid';
    public const USED = 'state_used';
    public const EXPIRED = 'state_expired';

    private const FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly Clock $clock = new Clock(), private readonly ?string $db = null)
    {
    }

    /** @return string the raw state for the authorize URL; never stored */
    public function create(string $connectionId, int $userId, string $redirectUri): string
    {
        $state = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = $this->clock->now();
        $this->db()->table(self::TABLE)->where('created_at', '<', $now->modify('-1 day')->format(self::FORMAT))->delete();

        $this->db()->table(self::TABLE)->insert([
            'state_hash' => hash('sha256', $state),
            'connection_id' => $connectionId,
            'user_id' => $userId,
            'redirect_uri' => $redirectUri,
            'expires_at' => $now->modify('+' . self::TTL . ' seconds')->format(self::FORMAT),
            'created_at' => $now->format(self::FORMAT),
        ]);

        return $state;
    }

    /**
     * Marks the state used and returns what it is bound to.
     *
     * @return array{connection_id: string, user_id: int, redirect_uri: string}|string the binding, or INVALID, USED or EXPIRED
     */
    public function consume(string $state): array|string
    {
        if (preg_match('~^[A-Za-z0-9_-]{43}$~', $state) !== 1) {
            return self::INVALID;
        }

        $row = $this->db()->table(self::TABLE)->where('state_hash', hash('sha256', $state))->first();

        if ($row === null) {
            return self::INVALID;
        }

        $now = $this->clock->now()->format(self::FORMAT);

        if ($this->db()->table(self::TABLE)->where('id', $row->id)->whereNull('consumed_at')->update(['consumed_at' => $now]) !== 1) {
            return self::USED;
        }

        if ((string) $row->expires_at <= $now) {
            return self::EXPIRED;
        }

        return ['connection_id' => (string) $row->connection_id, 'user_id' => (int) $row->user_id, 'redirect_uri' => (string) $row->redirect_uri];
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->db);
    }
}
