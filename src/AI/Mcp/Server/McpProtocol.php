<?php
// src/AI/Mcp/Server/McpProtocol.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Mcp\Server;

defined('ABSPATH') || exit;

use InvalidArgumentException;
use TSSG\Works\Bootstrap\Edition;

/**
 * The Model Context Protocol as this server speaks it: the revisions
 * it serves, the JSON-RPC envelopes, the error codes, and the rules
 * for telling a JSON object from a JSON list in PHP, where both
 * decode to an array. The endpoint owns the HTTP side.
 *
 * Two eras share the endpoint. The 2025 revisions open with an
 * initialize handshake and allow batches on the oldest of them. The
 * 2026-07-28 revision has no handshake, carries the protocol version
 * and client capabilities in each request's _meta, repeats the method
 * and tool name in headers, and expects a resultType on every result.
 * A request is read as modern when it says so and as legacy
 * otherwise, so a client that never read the new revision keeps
 * working.
 */
final class McpProtocol
{
    public const MODERN           = '2026-07-28';
    public const SUPPORTED_MODERN = ['2026-07-28'];

    /**
     * The 2025 revisions, plus 2024-11-05, which some clients still
     * send. It is served through the 2025-11-25 shapes, which that
     * revision reads without complaint.
     */
    public const SUPPORTED_LEGACY = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    /**
     * The version a legacy request without a header is read as, per
     * the 2025-11-25 transport rules.
     */
    public const LEGACY_DEFAULT = '2025-03-26';

    /** The only legacy revision on which a batch is still allowed. */
    public const BATCH_VERSION = '2025-03-26';

    public const META_VERSION      = 'io.modelcontextprotocol/protocolVersion';
    public const META_CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';
    public const META_SERVER_INFO  = 'io.modelcontextprotocol/serverInfo';

    public const ERR_PARSE           = -32700;
    public const ERR_INVALID_REQUEST = -32600;
    public const ERR_METHOD          = -32601;
    public const ERR_PARAMS          = -32602;
    public const ERR_INTERNAL        = -32603;
    public const ERR_HEADER          = -32020;
    public const ERR_VERSION         = -32022;
    public const ERR_RATE            = -31000;

    public const SERVER_NAME   = 'solo-software-group-works';
    public const LIST_TTL_MS   = 300000;
    public const PAUSED_TTL_MS = 60000;
    public const MAX_BATCH     = 10;

    public static function all(): array
    {
        return array_merge(self::SUPPORTED_MODERN, self::SUPPORTED_LEGACY);
    }

    /**
     * The body as PHP, or false when it is not JSON. A JSON
     * object and a JSON list both come back as arrays; isList()
     * tells them apart where it matters.
     */
    public static function decode(string $raw): mixed
    {
        $decoded = json_decode($raw, true, 64);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : false;
    }

    /**
     * A non-empty JSON list, which is a batch at the top level and a
     * refused value as params.
     */
    public static function isList(mixed $value): bool
    {
        return is_array($value) && $value !== [] && array_is_list($value);
    }

    public static function isRequestShape(mixed $msg): bool
    {
        return is_array($msg)
            && ($msg['jsonrpc'] ?? null) === '2.0'
            && isset($msg['method'])
            && is_string($msg['method'])
            && $msg['method'] !== '';
    }

    /**
     * A request with no id at all is a notification; an id of null is
     * a malformed request.
     */
    public static function isNotification(array $msg): bool
    {
        return !array_key_exists('id', $msg);
    }

    public static function idValid(mixed $id): bool
    {
        return is_int($id) || is_float($id) || is_string($id);
    }

    /**
     * Whether a request speaks the 2026-07-28 revision: it says so in
     * _meta, or names a modern version in the header. A header naming
     * an unknown version is read on the legacy path, which answers
     * with the supported list.
     */
    public static function isModern(array $msg, string $header): bool
    {
        if (($msg['method'] ?? '') === 'initialize') {
            return false;
        }

        if (self::metaVersion($msg) !== null) {
            return true;
        }

        return in_array($header, self::SUPPORTED_MODERN, true);
    }

    public static function metaVersion(array $msg): ?string
    {
        $meta = $msg['params']['_meta'] ?? null;

        if (!is_array($meta) || !isset($meta[self::META_VERSION]) || !is_string($meta[self::META_VERSION])) {
            return null;
        }

        return $meta[self::META_VERSION];
    }

    /** Present when the key exists, an empty object included. */
    public static function hasClientCapabilities(array $msg): bool
    {
        $meta = $msg['params']['_meta'] ?? null;

        return is_array($meta) && array_key_exists(self::META_CAPABILITIES, $meta);
    }

    /**
     * The request's params as a map. Absent, null and empty all read as
     * no params; only a scalar or a non-empty list is refused.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException
     */
    public static function params(array $msg): array
    {
        return self::map($msg['params'] ?? null, 'params');
    }

    public static function arguments(array $params): array
    {
        return self::map($params['arguments'] ?? null, 'arguments');
    }

    private static function map(mixed $value, string $what): array
    {
        if ($value === null || $value === []) {
            return [];
        }

        if (!is_array($value) || array_is_list($value)) {
            throw new InvalidArgumentException($what . ' must be an object.');
        }

        return $value;
    }

    /**
     * The tool name as the Mcp-Name header carries it: as is, or
     * base64 inside the =?base64?...?= wrapper a name outside
     * ASCII is sent in.
     */
    public static function decodeName(string $header): string
    {
        if (preg_match('/^=\?base64\?([A-Za-z0-9+\/=]+)\?=$/', $header, $m)) {
            $decoded = base64_decode($m[1], true);

            return is_string($decoded) ? $decoded : '';
        }

        return $header;
    }

    public static function result(mixed $id, array|\stdClass $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * An error envelope. The id is left out, not sent as null, when the
     * request's own id could not be read.
     */
    public static function error(mixed $id, bool $hasId, int $code, string $message, array $data = []): array
    {
        $error = ['code' => $code, 'message' => $message];

        if ($data !== []) {
            $error['data'] = $data;
        }

        $envelope = ['jsonrpc' => '2.0'];

        if ($hasId) {
            $envelope['id'] = $id;
        }

        $envelope['error'] = $error;

        return $envelope;
    }

    /** @return array{name: string, title: string, version: string} */
    public static function serverInfo(): array
    {
        return [
            'name'    => self::SERVER_NAME,
            'title'   => Edition::proName(),
            'version' => defined('TSSG_WORKS_VERSION') ? (string) TSSG_WORKS_VERSION : '0',
        ];
    }

    public static function emptyObject(): \stdClass
    {
        return new \stdClass();
    }
}
