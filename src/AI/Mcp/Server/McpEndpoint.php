<?php
// src/AI/Mcp/Server/McpEndpoint.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Mcp\Server;

defined('ABSPATH') || exit;

use InvalidArgumentException;
use TSSG\Works\AI\Mcp\McpHttp;
use TSSG\Works\AI\Mcp\McpState;
use TSSG\Works\AI\Mcp\McpUrls;
use TSSG\Works\AI\Mcp\OAuth\ClientPolicy;
use TSSG\Works\AI\Mcp\OAuth\GrantService;
use TSSG\Works\AI\Mcp\OAuth\OAuthError;
use TSSG\Works\Bootstrap\Access;
use TSSG\Works\Utils\Throttle;

/**
 * The connection address: where an AI app sends its requests once it
 * holds a token. Every request passes the same gates in the same
 * order. The Origin header, when there is one, must be an app's or
 * this site's. The bearer token names a person, and a request without
 * one gets the 401 that starts the app's sign-in. The person must
 * still be staff. Then come the per-connection rate ceiling, the body
 * size, the JSON, the protocol era and at last the method.
 *
 * Cookies are never consulted. The current user is cleared first and
 * set only from the token, so a browser tab signed in to this site
 * cannot be driven through this address by a page it visits. Every
 * answer is one JSON document with its length declared; no stream is
 * opened and no session issued, which the stateless transport allows.
 */
final class McpEndpoint
{
    private const REQUESTS_PER_MINUTE = 120;

    private const ALLOWED_ORIGINS = [
        'https://claude.ai',
        'https://claude.com',
        'https://chatgpt.com',
        'https://chat.openai.com',
        'https://grok.com',
    ];

    private const CORS_METHODS = 'POST, GET, DELETE, OPTIONS';
    private const CORS_ALLOW   = 'Authorization, Content-Type, Accept, MCP-Protocol-Version, Mcp-Method, Mcp-Name, Mcp-Session-Id, Last-Event-ID';
    private const CORS_EXPOSE  = 'WWW-Authenticate, MCP-Protocol-Version';

    /**
     * CORS headers for the allowed origin, none when no Origin was sent.
     *
     * @var array<string, string>
     */
    private static array $cors = [];

    /** The protocol version echoed on a modern response. */
    private static string $version = '';

    public static function handle(): never
    {
        wp_set_current_user(0);

        $origin = McpHttp::origin();

        if ($origin !== '' && !self::originAllowed($origin)) {
            McpHttp::send(403, McpProtocol::error(null, false, McpProtocol::ERR_INVALID_REQUEST, 'Origin not allowed'));
        }

        self::$cors = $origin !== ''
            ? McpHttp::corsHeaders($origin, self::CORS_METHODS, self::CORS_ALLOW, self::CORS_EXPOSE)
            : [];

        $method = McpHttp::method();

        if ($method === 'OPTIONS') {
            McpHttp::sendEmpty(204, self::$cors);
        }

        $slash  = McpUrls::requestHasTrailingSlash();
        $bearer = McpHttp::bearerToken();

        if ($bearer === '') {
            self::unauthorized('', 'Sign in to use this CRM from an AI app.', $slash);
        }

        if (!McpState::hasSchema()) {
            self::unauthorized('invalid_token', McpState::sentence(McpState::SCHEMA), $slash);
        }

        try {
            $ctx = GrantService::authenticate($bearer);
        } catch (OAuthError $e) {
            self::unauthorized('invalid_token', $e->description, $slash);
        }

        wp_set_current_user($ctx->userId);

        if (!Access::isCrmUser($ctx->userId)) {
            self::unauthorized('invalid_token', 'This account no longer has CRM access.', $slash);
        }

        if ($method !== 'POST') {
            McpHttp::sendEmpty(405, array_merge(self::$cors, ['Allow' => 'POST, OPTIONS']));
        }

        if (!Throttle::hit('mcp_grant_' . $ctx->grantId, self::REQUESTS_PER_MINUTE, MINUTE_IN_SECONDS)) {
            self::answer(429, McpProtocol::error(null, false, McpProtocol::ERR_RATE, 'Too many requests'), ['Retry-After' => '60']);
        }

        $raw = McpHttp::body();

        if ($raw === null) {
            self::answer(413, McpProtocol::error(null, false, McpProtocol::ERR_INVALID_REQUEST, 'Request body too large'));
        }

        $decoded = McpProtocol::decode($raw);

        if ($decoded === false) {
            self::answer(400, McpProtocol::error(null, false, McpProtocol::ERR_PARSE, 'Parse error'));
        }

        $header = McpHttp::header('MCP-Protocol-Version');

        if (McpProtocol::isList($decoded)) {
            self::batch($decoded, $header, $ctx);
        }

        if (!is_array($decoded) || $decoded === []) {
            self::answer(400, McpProtocol::error(null, false, McpProtocol::ERR_INVALID_REQUEST, 'Invalid request'));
        }

        self::single($decoded, $header, $ctx);
    }

    // -- One request

    private static function single(array $msg, string $header, McpAuthContext $ctx): never
    {
        if (!McpProtocol::isRequestShape($msg)) {
            $hasId = array_key_exists('id', $msg) && McpProtocol::idValid($msg['id']);

            self::answer(400, McpProtocol::error($hasId ? $msg['id'] : null, $hasId, McpProtocol::ERR_INVALID_REQUEST, 'Invalid request'));
        }

        if (McpProtocol::isNotification($msg)) {
            McpHttp::sendEmpty(202, self::$cors);
        }

        if (!McpProtocol::idValid($msg['id'])) {
            self::answer(400, McpProtocol::error(null, false, McpProtocol::ERR_INVALID_REQUEST, 'Invalid request id'));
        }

        $id = $msg['id'];

        // A notification sent with an id, which some clients send,
        // gets an empty result rather than a refusal.
        if (str_starts_with((string) $msg['method'], 'notifications/')) {
            self::answer(200, McpProtocol::result($id, McpProtocol::emptyObject()));
        }

        $modern = McpProtocol::isModern($msg, $header);

        if ($modern) {
            self::validateModern($msg, $header, $id);
            self::$version = McpProtocol::MODERN;
        } elseif ($header !== '' && !in_array($header, McpProtocol::SUPPORTED_LEGACY, true)) {
            self::answer(400, McpProtocol::error($id, true, McpProtocol::ERR_INVALID_REQUEST, 'Unsupported protocol version', ['supported' => McpProtocol::all()]));
        }

        [$status, $envelope] = self::dispatch($msg, $modern, $ctx, null);

        self::answer($status, $envelope);
    }

    /**
     * The header rules of the 2026-07-28 revision, each answered with
     * its own code.
     */
    private static function validateModern(array $msg, string $header, mixed $id): void
    {
        $version = McpProtocol::metaVersion($msg);

        if ($version === null || !McpProtocol::hasClientCapabilities($msg)) {
            self::answer(400, McpProtocol::error($id, true, McpProtocol::ERR_PARAMS, 'params._meta must carry the protocol version and client capabilities'));
        }

        if ($header === '' || $header !== $version) {
            self::answer(400, McpProtocol::error($id, true, McpProtocol::ERR_HEADER, 'MCP-Protocol-Version header must match params._meta'));
        }

        $methodHeader = McpHttp::header('Mcp-Method');

        if ($methodHeader === '' || $methodHeader !== (string) $msg['method']) {
            self::answer(400, McpProtocol::error($id, true, McpProtocol::ERR_HEADER, 'Mcp-Method header must match the request method'));
        }

        if ($msg['method'] === 'tools/call') {
            $name = $msg['params']['name'] ?? null;

            if (!is_string($name) || McpProtocol::decodeName(McpHttp::header('Mcp-Name')) !== $name) {
                self::answer(400, McpProtocol::error($id, true, McpProtocol::ERR_HEADER, 'Mcp-Name header must match params.name'));
            }
        }

        if (!in_array($version, McpProtocol::SUPPORTED_MODERN, true)) {
            self::answer(400, McpProtocol::error($id, true, McpProtocol::ERR_VERSION, 'Unsupported protocol version', [
                'supported' => McpProtocol::all(),
                'requested' => $version,
            ]));
        }
    }

    // -- A batch

    /**
     * A JSON list of requests, which only the 2025-03-26 revision still
     * allows. Entries run in order; tool calls stop starting once the
     * request's time budget is spent, and each one not reached says so.
     * Notifications get no entry in the answer.
     *
     * @param array<int, mixed> $list
     */
    private static function batch(array $list, string $header, McpAuthContext $ctx): never
    {
        if ($header !== '' && $header !== McpProtocol::BATCH_VERSION) {
            self::answer(400, McpProtocol::error(null, false, McpProtocol::ERR_INVALID_REQUEST, 'Batches are not supported in this protocol version'));
        }

        if (count($list) > McpProtocol::MAX_BATCH) {
            self::answer(400, McpProtocol::error(null, false, McpProtocol::ERR_INVALID_REQUEST, 'At most ' . McpProtocol::MAX_BATCH . ' requests per batch'));
        }

        $deadline  = microtime(true) + McpToolRunner::budgetSeconds();
        $responses = [];

        foreach ($list as $msg) {
            if (!McpProtocol::isRequestShape($msg)) {
                $hasId = is_array($msg) && array_key_exists('id', $msg) && McpProtocol::idValid($msg['id']);

                $responses[] = McpProtocol::error($hasId ? $msg['id'] : null, $hasId, McpProtocol::ERR_INVALID_REQUEST, 'Invalid request');
                continue;
            }

            if (McpProtocol::isNotification($msg)) {
                continue;
            }

            if (!McpProtocol::idValid($msg['id'])) {
                $responses[] = McpProtocol::error(null, false, McpProtocol::ERR_INVALID_REQUEST, 'Invalid request id');
                continue;
            }

            if (str_starts_with((string) $msg['method'], 'notifications/')) {
                $responses[] = McpProtocol::result($msg['id'], McpProtocol::emptyObject());
                continue;
            }

            [, $envelope] = self::dispatch($msg, false, $ctx, $deadline);

            $responses[] = $envelope;
        }

        if ($responses === []) {
            McpHttp::sendEmpty(202, self::$cors);
        }

        self::answer(200, $responses);
    }

    // -- Methods

    /**
     * One request to its answer: the HTTP status and the envelope.
     *
     * @return array{0: int, 1: array}
     */
    private static function dispatch(array $msg, bool $modern, McpAuthContext $ctx, ?float $deadline): array
    {
        $id     = $msg['id'];
        $method = (string) $msg['method'];
        $paused = !McpState::isReady();

        try {
            $params = McpProtocol::params($msg);
        } catch (InvalidArgumentException $e) {
            return [200, McpProtocol::error($id, true, McpProtocol::ERR_PARAMS, $e->getMessage())];
        }

        if ($modern) {
            $meta = [McpProtocol::META_SERVER_INFO => McpProtocol::serverInfo()];
            $ttl  = $paused ? McpProtocol::PAUSED_TTL_MS : McpProtocol::LIST_TTL_MS;

            switch ($method) {
                case 'server/discover':
                    return [200, McpProtocol::result($id, [
                        'resultType'        => 'complete',
                        'supportedVersions' => McpProtocol::all(),
                        'capabilities'      => ['tools' => McpProtocol::emptyObject()],
                        'instructions'      => McpInstructions::build($ctx, $paused),
                        'ttlMs'             => $ttl,
                        'cacheScope'        => 'private',
                        '_meta'             => $meta,
                    ])];

                case 'tools/list':
                    return [200, McpProtocol::result($id, [
                        'resultType' => 'complete',
                        'tools'      => McpToolCatalog::listFor($ctx, $paused),
                        'ttlMs'      => $ttl,
                        'cacheScope' => 'private',
                        '_meta'      => $meta,
                    ])];

                case 'tools/call':
                    [$status, $envelope] = self::call($id, $params, $ctx, $paused, $deadline);

                    if (isset($envelope['result']) && is_array($envelope['result'])) {
                        $envelope['result']['resultType'] = 'complete';
                        $envelope['result']['_meta']      = $meta;
                    }

                    return [$status, $envelope];

                default:
                    return [404, McpProtocol::error($id, true, McpProtocol::ERR_METHOD, 'Method not found')];
            }
        }

        switch ($method) {
            case 'initialize':
                $requested = $params['protocolVersion'] ?? null;

                return [200, McpProtocol::result($id, [
                    'protocolVersion' => is_string($requested) && in_array($requested, McpProtocol::SUPPORTED_LEGACY, true)
                        ? $requested
                        : McpProtocol::SUPPORTED_LEGACY[0],
                    'capabilities'    => ['tools' => ['listChanged' => false]],
                    'serverInfo'      => McpProtocol::serverInfo(),
                    'instructions'    => McpInstructions::build($ctx, $paused),
                ])];

            case 'ping':
                return [200, McpProtocol::result($id, McpProtocol::emptyObject())];

            case 'tools/list':
                return [200, McpProtocol::result($id, ['tools' => McpToolCatalog::listFor($ctx, $paused)])];

            case 'tools/call':
                return self::call($id, $params, $ctx, $paused, $deadline);

            default:
                return [200, McpProtocol::error($id, true, McpProtocol::ERR_METHOD, 'Method not found')];
        }
    }

    /**
     * @return array{0: int, 1: array}
     */
    private static function call(mixed $id, array $params, McpAuthContext $ctx, bool $paused, ?float $deadline): array
    {
        $name = $params['name'] ?? null;

        if (!is_string($name) || $name === '') {
            return [200, McpProtocol::error($id, true, McpProtocol::ERR_PARAMS, 'params.name is required')];
        }

        if ($deadline !== null && microtime(true) >= $deadline) {
            return [200, McpProtocol::error($id, true, McpProtocol::ERR_INTERNAL, 'Not run: time budget')];
        }

        try {
            $arguments = McpProtocol::arguments($params);
            $result    = McpToolRunner::call($name, $arguments, $ctx, $paused);
        } catch (InvalidArgumentException $e) {
            return [200, McpProtocol::error($id, true, McpProtocol::ERR_PARAMS, $e->getMessage())];
        }

        return [200, McpProtocol::result($id, $result)];
    }

    // -- Answers

    /**
     * The 401 that starts an app's sign-in, or ends a dead one. The
     * challenge names the document that says where to sign in, spelled
     * as the address the app used.
     */
    private static function unauthorized(string $error, string $description, bool $slash): never
    {
        $challenge = 'Bearer ';

        if ($error !== '') {
            $challenge .= 'error="' . $error . '", error_description="' . addcslashes($description, '"\\') . '", ';
        }

        $challenge .= 'resource_metadata="' . McpUrls::protectedResource($slash) . '", scope="' . GrantService::SCOPE . '"';

        McpHttp::send(
            401,
            ['error' => $error !== '' ? $error : 'unauthorized', 'error_description' => $description],
            array_merge(self::$cors, ['WWW-Authenticate' => $challenge])
        );
    }

    private static function answer(int $status, array $payload, array $headers = []): never
    {
        $headers = array_merge(self::$cors, $headers);

        if (self::$version !== '') {
            $headers['MCP-Protocol-Version'] = self::$version;
        }

        McpHttp::send($status, $payload, $headers);
    }

    /**
     * The origins a browser-based app may call from: this site, the
     * recognised apps' sites and, when other apps are allowed, any
     * https origin or a local program.
     */
    private static function originAllowed(string $origin): bool
    {
        $origin = strtolower(rtrim($origin, '/'));

        if ($origin === strtolower(McpUrls::origin())) {
            return true;
        }

        $home = wp_parse_url((string) get_option('home'));

        if (is_array($home) && !empty($home['host'])) {
            $stored = strtolower(($home['scheme'] ?? 'http') . '://' . $home['host'] . (!empty($home['port']) ? ':' . $home['port'] : ''));

            if ($origin === $stored) {
                return true;
            }
        }

        if (in_array($origin, self::ALLOWED_ORIGINS, true)) {
            return true;
        }

        if (!ClientPolicy::otherAllowed()) {
            return false;
        }

        return str_starts_with($origin, 'https://')
            || (bool) preg_match('#^http://(localhost|127\.0\.0\.1)(:\d+)?$#', $origin);
    }
}
