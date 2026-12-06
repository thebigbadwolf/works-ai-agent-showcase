<?php
// src/AI/AIUndoTokenService.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI;

defined('ABSPATH') || exit;

use TSSG\Works\Model\AIConversation;
use TSSG\Works\Utils\Crypt;

/**
 * Short-lived record of what a reviewable change replaced, so the
 * person can undo it while the token lives.
 *
 * A field update stores the prior values and the values it wrote;
 * the undo writes the prior values back only while the record still
 * holds what was written. A sub-record removal stores only its intent
 * and restores the soft-deleted row.
 *
 * Tokens are transients, so they expire without a cleanup job: sixty
 * seconds on the web, the life of the Undo chip, and ten minutes over
 * MCP, where the person asks for the undo in words a turn or two
 * later. Creates, sends and committed actions never mint one.
 */
final class AIUndoTokenService
{
    private const PREFIX  = 'tssg_ai_undo_';
    private const TTL_WEB = 60;
    private const TTL_MCP = 600;

    public const ACTION_FIELDS  = 'fields';
    public const ACTION_RESTORE = 'restore';

    /**
     * @param array<string, mixed>  $before Field => prior value.
     * @param array<string, string> $after  Field => written value, as comparable().
     */
    public static function create(int $userId, string $entity, int $id, array $before, array $after = []): string
    {
        return self::store($userId, $entity, $id, self::ACTION_FIELDS, $before, $after);
    }

    /** Stores no values: the row is intact behind its deleted_at stamp. */
    public static function createRestore(int $userId, string $entity, int $id): string
    {
        return self::store($userId, $entity, $id, self::ACTION_RESTORE, [], []);
    }

    public static function ttlFor(string $channel): int
    {
        return $channel === AIConversation::CHANNEL_MCP ? self::TTL_MCP : self::TTL_WEB;
    }

    /**
     * The one form in which two readings of a field can be compared:
     * null and false read as empty, numbers as their decimal string, an
     * array as its JSON.
     */
    public static function comparable(mixed $value): string
    {
        if ($value === null || $value === false) {
            return '';
        }

        if ($value === true) {
            return '1';
        }

        if (is_array($value)) {
            return (string) wp_json_encode($value);
        }

        return trim((string) $value);
    }

    private static function store(
        int $userId,
        string $entity,
        int $id,
        string $action,
        array $before,
        array $after
    ): string {
        $token   = 'u_' . Crypt::urlToken(24);
        $channel = AIService::activeChannel();

        set_transient(self::PREFIX . $token, [
            'user_id'  => $userId,
            'channel'  => $channel,
            'grant_id' => AIService::activeGrantId(),
            'entity'   => $entity,
            'id'       => $id,
            'action'   => $action,
            'before'   => $before,
            'after'    => $after,
        ], self::ttlFor($channel));

        return $token;
    }

    public static function read(string $token): ?array
    {
        $data = get_transient(self::PREFIX . $token);

        return is_array($data) ? $data : null;
    }

    public static function delete(string $token): void
    {
        delete_transient(self::PREFIX . $token);
    }
}
