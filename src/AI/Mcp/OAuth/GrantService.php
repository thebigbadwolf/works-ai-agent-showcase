<?php
// src/AI/Mcp/OAuth/GrantService.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Mcp\OAuth;

defined('ABSPATH') || exit;

use TSSG\Works\AI\AISettings;
use TSSG\Works\AI\Mcp\ConnectorNotice;
use TSSG\Works\AI\Mcp\McpState;
use TSSG\Works\AI\Mcp\McpUrls;
use TSSG\Works\AI\Mcp\Server\McpAuthContext;
use TSSG\Works\Bootstrap\Access;
use TSSG\Works\Bootstrap\UpgradeRunner;
use TSSG\Works\Model\AIOAuthClient;
use TSSG\Works\Model\AIOAuthGrant;
use TSSG\Works\Model\AIOAuthToken;
use TSSG\Works\Repository\AIOAuthCodeRepository;
use TSSG\Works\Repository\AIOAuthClientRepository;
use TSSG\Works\Repository\AIOAuthGrantRepository;
use TSSG\Works\Repository\AIOAuthTokenRepository;
use TSSG\Works\Utils\Crypt;

/**
 * Grants and the tokens that prove them. A grant is one person's
 * standing permission for one app. It starts when they choose Allow
 * on the consent page, or create a sign-in key, and ends when they
 * disconnect, when an administrator does, when their password changes
 * or their access goes, or after 180 days.
 *
 * Tokens are opaque random strings. Only their hashes are stored, and
 * a presented token is found by hash and never logged. An access
 * token lasts an hour. A refresh token rotates: each use retires it
 * and issues a successor, with one allowance for a lost response.
 * Within sixty seconds of a rotation the retired token may be
 * presented once more and gets a second successor, a sibling of the
 * first; both stay valid until one is used, which retires the other.
 * Any other reuse of a retired token is a replay of a stolen one and
 * revokes the grant.
 *
 * A sign-in key is a long-lived access token a person creates by hand
 * for an app whose sign-in does not complete. It has no refresh token
 * and is listed, counted and revoked like any other grant.
 */
final class GrantService
{
    public const SCOPE = 'crm';

    public const ACCESS_TTL       = HOUR_IN_SECONDS;
    public const REFRESH_IDLE_TTL = 30 * DAY_IN_SECONDS;
    public const GRANT_TTL        = 180 * DAY_IN_SECONDS;
    public const GRACE_SECONDS    = 60;
    public const MAX_PER_CLIENT   = 3;

    private const ACCESS_PREFIX  = 'tssg_at_';
    private const REFRESH_PREFIX = 'tssg_rt_';
    private const KEY_PREFIX     = 'tssg_ak_';
    private const ACCESS_LENGTH  = 40;
    private const REFRESH_LENGTH = 48;
    private const KEY_LENGTH     = 48;

    // -- Issuing

    /**
     * Creates the grant a consent decided on, and its first tokens. A
     * person keeps at most three live grants per app; a fourth
     * retires the least recently used, so an app connected again and
     * again never piles them up.
     *
     * @return array{grant: AIOAuthGrant, response: array}
     */
    public static function issueForConsent(
        int $userId,
        AIOAuthClient $client,
        string $vendor,
        string $label,
        string $redirectHost,
        string $scope
    ): array {
        $grants   = new AIOAuthGrantRepository();
        $existing = $grants->activeForUserClient($userId, (int) $client->id);

        while (count($existing) >= self::MAX_PER_CLIENT) {
            $oldest = array_shift($existing);
            $grants->revoke((int) $oldest->id, AIOAuthGrant::REASON_REPLACED);
        }

        $refresh = $client->wantsRefresh();

        $grant = new AIOAuthGrant([
            'user_id'       => $userId,
            'client_row_id' => (int) $client->id,
            'vendor'        => $vendor,
            'label'         => $label,
            'redirect_host' => $redirectHost,
            'scope'         => $scope,
            'resource'      => McpUrls::canonicalize(McpUrls::resource()),
            'refresh'       => $refresh ? 1 : 0,
            'expires_at'    => gmdate('Y-m-d H:i:s', time() + self::GRANT_TTL),
        ]);
        $grant->save();

        (new AIOAuthClientRepository())->touchUsed($client);

        return [
            'grant'    => $grant,
            'response' => self::issueTokens($grant, $refresh, null),
        ];
    }

    /**
     * A person's own sign-in key: a grant with one long-lived access
     * token, returned in the clear this once.
     *
     * @return array{grant: AIOAuthGrant, key: string}
     */
    public static function createKey(int $userId, string $label): array
    {
        $client = ClientResolver::keyClientRow();

        $grant = new AIOAuthGrant([
            'user_id'       => $userId,
            'client_row_id' => (int) $client->id,
            'vendor'        => ClientPolicy::VENDOR_KEY,
            'label'         => $label,
            'redirect_host' => '',
            'scope'         => self::SCOPE,
            'resource'      => McpUrls::canonicalize(McpUrls::resource()),
            'refresh'       => 0,
            'expires_at'    => gmdate('Y-m-d H:i:s', time() + self::GRANT_TTL),
        ]);
        $grant->save();

        $key = self::KEY_PREFIX . Crypt::urlToken(self::KEY_LENGTH);

        (new AIOAuthToken([
            'grant_id'   => (int) $grant->id,
            'kind'       => AIOAuthToken::KIND_KEY,
            'token_hash' => AIOAuthTokenRepository::hashOf($key),
            'expires_at' => (string) $grant->expires_at,
        ]))->save();

        return ['grant' => $grant, 'key' => $key];
    }

    // -- Refresh

    /**
     * Exchanges a refresh token for a new pair. The grant's client
     * must be the one asking, the resource this site, and the scope
     * no wider than the grant's.
     *
     * @throws OAuthError invalid_grant, invalid_client, invalid_scope or invalid_target
     */
    public static function rotate(string $refreshToken, ?AIOAuthClient $client, ?string $resource, ?string $scope): array
    {
        $invalid = static fn (string $why) => new OAuthError('invalid_grant', $why);

        if (!preg_match('/^' . self::REFRESH_PREFIX . '[A-Za-z0-9]{' . self::REFRESH_LENGTH . '}$/', $refreshToken)) {
            throw $invalid('The refresh token is not valid.');
        }

        $tokens = new AIOAuthTokenRepository();
        $grants = new AIOAuthGrantRepository();

        $token = $tokens->byHash(AIOAuthTokenRepository::hashOf($refreshToken));

        if ($token === null || (string) $token->kind !== AIOAuthToken::KIND_REFRESH) {
            throw $invalid('The refresh token is not valid.');
        }

        $grant = $grants->find((int) $token->grant_id);

        if (!$grant instanceof AIOAuthGrant || !$grant->isActive()) {
            throw $invalid('The connection has ended. Sign in again.');
        }

        if ($client !== null && (int) $client->id !== (int) $grant->client_row_id) {
            throw new OAuthError('invalid_client', 'That refresh token belongs to another app.', 401);
        }

        if ($resource !== null && $resource !== '' && !McpUrls::isOurResource($resource)) {
            throw new OAuthError('invalid_target', 'The resource is not this site\'s connection address.');
        }

        $requested = self::scopesFrom($scope);

        if (array_diff($requested, $grant->scopes()) !== []) {
            throw new OAuthError('invalid_scope', 'The scope is wider than the connection\'s.');
        }

        if (!self::userStillAllowed((int) $grant->user_id)) {
            if (UpgradeRunner::isCurrent()) {
                $grants->revoke((int) $grant->id, AIOAuthGrant::REASON_ACCESS_REMOVED);
            }

            throw $invalid('The connection has ended. Sign in again.');
        }

        if ($token->isSuperseded()) {
            self::reuse($grant, $grants);
            throw $invalid('The refresh token was already used. Sign in again.');
        }

        // An unrotated token past its idle life is refused before it
        // is claimed, so a retry reads as expired again rather than
        // as the replay of a rotation that issued nothing.
        if (!$token->isRotated() && $token->isExpired()) {
            throw $invalid('The connection expired after thirty days unused. Sign in again.');
        }

        if ($token->isRotated() || !$tokens->claimRotation($token)) {
            // Rotated already, by an earlier request or one racing
            // this one. Within the grace this is a lost response when
            // its one successor is unused, or a request still in
            // flight when there is no successor yet, since the claim
            // is taken before the successor is written. Either way a
            // sibling is issued. Anything else is a replay.
            $fresh    = $tokens->find((int) $token->id);
            $children = $tokens->children((int) $token->id);
            $rotated  = $fresh instanceof AIOAuthToken ? (string) $fresh->rotated_at : '';
            $recent   = $rotated !== '' && (time() - (int) strtotime($rotated . ' UTC')) <= self::GRACE_SECONDS;
            $pending  = $children === []
                || (count($children) === 1 && !$children[0]->isRotated() && !$children[0]->isSuperseded());

            if (!$recent || !$pending) {
                self::reuse($grant, $grants);
                throw $invalid('The refresh token was already used. Sign in again.');
            }

            return self::issueTokens($grant, true, (int) $token->id);
        }

        if (!empty($token->parent_id)) {
            $tokens->supersedeSiblings((int) $token->parent_id, (int) $token->id);
        }

        $grants->touchUsed($grant);

        return self::issueTokens($grant, true, (int) $token->id);
    }

    // -- Presenting

    /**
     * Who a bearer token speaks for. Every refusal is the same
     * invalid_token, whatever the cause, so a token cannot be
     * probed for the shape of what it once was.
     *
     * @throws OAuthError invalid_token (401)
     */
    public static function authenticate(string $bearer): McpAuthContext
    {
        $refuse = static fn () => new OAuthError('invalid_token', 'The token is not valid. Sign in again.', 401);

        $isKey = (bool) preg_match('/^' . self::KEY_PREFIX . '[A-Za-z0-9]{' . self::KEY_LENGTH . '}$/', $bearer);

        if (!$isKey && !preg_match('/^' . self::ACCESS_PREFIX . '[A-Za-z0-9]{' . self::ACCESS_LENGTH . '}$/', $bearer)) {
            throw $refuse();
        }

        $tokens = new AIOAuthTokenRepository();
        $token  = $tokens->byHash(AIOAuthTokenRepository::hashOf($bearer));
        $kind   = $isKey ? AIOAuthToken::KIND_KEY : AIOAuthToken::KIND_ACCESS;

        if ($token === null || (string) $token->kind !== $kind || $token->isExpired()) {
            throw $refuse();
        }

        // A key is accepted only while an administrator allows
        // them; switching them off pauses every key at once.
        if ($isKey && !AISettings::connectorKeysEnabled()) {
            throw $refuse();
        }

        $grants = new AIOAuthGrantRepository();
        $grant  = $grants->find((int) $token->grant_id);

        if (!$grant instanceof AIOAuthGrant || !$grant->isActive()) {
            throw $refuse();
        }

        if (!hash_equals(McpUrls::canonicalize(McpUrls::resource()), (string) $grant->resource)) {
            throw $refuse();
        }

        if (!in_array(self::SCOPE, $grant->scopes(), true)) {
            throw $refuse();
        }

        if (!get_userdata((int) $grant->user_id)) {
            $grants->revoke((int) $grant->id, AIOAuthGrant::REASON_USER_DELETED);
            throw $refuse();
        }

        $client = (new AIOAuthClientRepository())->find((int) $grant->client_row_id);

        if (!$client instanceof AIOAuthClient) {
            throw $refuse();
        }

        $grants->touchUsed($grant);

        return new McpAuthContext(
            (int) $grant->user_id,
            (int) $grant->id,
            (int) $client->id,
            (string) $grant->vendor,
            (string) $grant->label,
            $grant->scopes(),
            $kind
        );
    }

    // -- Ending

    public static function revokeGrant(int $grantId, string $reason): bool
    {
        return (new AIOAuthGrantRepository())->revoke($grantId, $reason);
    }

    /**
     * Revokes every live grant of a person and returns how many.
     * Returns none before the tables exist, since the account hooks
     * that call this also fire on a site mid-update.
     */
    public static function revokeAllForUser(int $userId, string $reason): int
    {
        if (!McpState::hasSchema()) {
            return 0;
        }

        return (new AIOAuthGrantRepository())->revokeForUser($userId, $reason);
    }

    public static function revokeAll(string $reason): int
    {
        if (!McpState::hasSchema()) {
            return 0;
        }

        return (new AIOAuthGrantRepository())->revokeAll($reason);
    }

    /** Remove every trace of a deleted account's connections. */
    public static function forgetUser(int $userId): void
    {
        if (!McpState::hasSchema()) {
            return;
        }

        (new AIOAuthGrantRepository())->deleteForUser($userId);
        (new AIOAuthCodeRepository())->deleteForUser($userId);
    }

    /**
     * RFC 7009: an app ending a token it holds. A refresh token
     * ends the grant; an access token or key ends itself. The
     * token has to belong to the app asking, when one is named.
     * Nothing is said about a token that is unknown.
     */
    public static function revokeByToken(string $token, ?AIOAuthClient $client): void
    {
        $tokens = new AIOAuthTokenRepository();
        $row    = $tokens->byHash(AIOAuthTokenRepository::hashOf($token));

        if ($row === null) {
            return;
        }

        $grants = new AIOAuthGrantRepository();
        $grant  = $grants->find((int) $row->grant_id);

        if (!$grant instanceof AIOAuthGrant) {
            return;
        }

        if ($client !== null && (int) $client->id !== (int) $grant->client_row_id) {
            return;
        }

        if ((string) $row->kind === AIOAuthToken::KIND_REFRESH) {
            $grants->revoke((int) $grant->id, AIOAuthGrant::REASON_USER);

            return;
        }

        $tokens->expireNow($row);
    }

    // -- Internals

    /**
     * A new access token, and a refresh token when the app takes
     * them, as the token response body. The refresh token's idle
     * life never runs past the grant's end.
     */
    private static function issueTokens(AIOAuthGrant $grant, bool $withRefresh, ?int $parentId): array
    {
        $access = self::ACCESS_PREFIX . Crypt::urlToken(self::ACCESS_LENGTH);

        (new AIOAuthToken([
            'grant_id'   => (int) $grant->id,
            'kind'       => AIOAuthToken::KIND_ACCESS,
            'token_hash' => AIOAuthTokenRepository::hashOf($access),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + self::ACCESS_TTL),
        ]))->save();

        $response = [
            'access_token' => $access,
            'token_type'   => 'Bearer',
            'expires_in'   => self::ACCESS_TTL,
        ];

        if ($withRefresh) {
            $refresh = self::REFRESH_PREFIX . Crypt::urlToken(self::REFRESH_LENGTH);
            $idle    = gmdate('Y-m-d H:i:s', time() + self::REFRESH_IDLE_TTL);
            $end     = (string) $grant->expires_at;

            (new AIOAuthToken([
                'grant_id'   => (int) $grant->id,
                'kind'       => AIOAuthToken::KIND_REFRESH,
                'token_hash' => AIOAuthTokenRepository::hashOf($refresh),
                'parent_id'  => $parentId,
                'expires_at' => $idle < $end ? $idle : $end,
            ]))->save();

            $response['refresh_token'] = $refresh;
        }

        $response['scope'] = (string) $grant->scope;

        return $response;
    }

    /** A replayed refresh token ends the grant and tells its owner. */
    private static function reuse(AIOAuthGrant $grant, AIOAuthGrantRepository $grants): void
    {
        if ($grants->revoke((int) $grant->id, AIOAuthGrant::REASON_REFRESH_REUSE)) {
            ConnectorNotice::reuse($grant);
        }
    }

    private static function userStillAllowed(int $userId): bool
    {
        return get_userdata($userId) !== false && Access::isCrmUser($userId);
    }

    public static function scopesFrom(?string $scope): array
    {
        if ($scope === null || trim($scope) === '') {
            return [];
        }

        return array_values(array_unique(array_filter(preg_split('/\s+/', trim($scope)) ?: [])));
    }
}
