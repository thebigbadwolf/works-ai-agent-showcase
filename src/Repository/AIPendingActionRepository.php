<?php
// src/Repository/AIPendingActionRepository.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\Repository;

defined('ABSPATH') || exit;

use TSSG\Works\Model\AIPendingAction;

/**
 * Pending committed actions. Keeps one row per user per channel by
 * replacement, finds a row by its confirm token, and sweeps expired
 * rows.
 */
final class AIPendingActionRepository extends AbstractRepository
{
    private const EXPIRY_MINUTES = 10;

    protected string $table = 'tssg_works_ai_pending_actions';
    protected ?string $modelClass = AIPendingAction::class;

    protected function scopeForViewMode(QueryBuilder $query, string $viewMode): void
    {
        // Pending actions are not listed in admin views.
    }

    public function forUserChannel(int $userId, string $channel): ?AIPendingAction
    {
        $query = $this->query()
            ->filter('user_id', $userId)
            ->filter('channel', $channel)
            ->limit(1);

        $rows = $this->execute($query);

        return $rows[0] ?? null;
    }

    public function byToken(string $token): ?AIPendingAction
    {
        // An empty token is nobody's; '' would read as "is null".
        if ($token === '') {
            return null;
        }

        $query = $this->query()
            ->filter('confirm_token', $token)
            ->limit(1);

        $rows = $this->execute($query);

        return $rows[0] ?? null;
    }

    /**
     * Writes a fresh pending action and removes any other for this user
     * and channel, so only one is ever live. grant_id is the MCP
     * connection that staged the row, zero on other channels.
     */
    public function replaceFor(
        int    $userId,
        string $channel,
        string $toolName,
        array  $params,
        string $summary,
        string $token,
        int    $grantId = 0
    ): AIPendingAction {
        $existing = $this->forUserChannel($userId, $channel);
        if ($existing) {
            $this->hardDelete((int) $existing->id);
        }

        $now = current_time('mysql');

        $action = new AIPendingAction([
            'user_id'       => $userId,
            'channel'       => $channel,
            'grant_id'      => $grantId,
            'tool_name'     => $toolName,
            'params'        => wp_json_encode($params),
            'summary'       => $summary,
            'confirm_token' => $token,
            'expires_at'    => gmdate('Y-m-d H:i:s', current_time('timestamp') + (self::EXPIRY_MINUTES * 60)),
            'created_at'    => $now,
        ]);

        $action->save();

        return $action;
    }

    public function deleteRow(AIPendingAction $action): bool
    {
        return $this->hardDelete((int) $action->id);
    }

    /**
     * Claims the row for execution by deleting it by id and token in
     * one statement, so of two requests racing to confirm the same
     * proposal exactly one wins. True for the winner.
     */
    public function claim(AIPendingAction $action): bool
    {
        $query = $this->query()
            ->filter('id', (int) $action->id)
            ->filter('confirm_token', (string) $action->confirm_token);

        return $this->executeDelete($query) === 1;
    }

    public function deleteExpired(): int
    {
        return $this->executeDelete(
            $this->query()->wherePrepared('expires_at < %s', current_time('mysql'))
        );
    }
}
