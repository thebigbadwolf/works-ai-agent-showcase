<?php
// src/Model/AIPendingAction.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\Model;

defined('ABSPATH') || exit;

use TSSG\Works\Repository\AIPendingActionRepository;

/**
 * A committed action proposed by the model and waiting on a person.
 * The stored params are the source of truth for execution; the live
 * conversation is never consulted at confirm time.
 *
 * grant_id is left out of fieldTypes on purpose: it is 0 on the web
 * and SMS channels, and the positive_int sanitizer would store that
 * as null.
 */
class AIPendingAction extends AbstractModel
{
    public const CHANNEL_WEB = 'web';
    public const CHANNEL_SMS = 'sms';
    public const CHANNEL_MCP = 'mcp';

    protected function fieldTypes(): array
    {
        return [
            'user_id'       => 'positive_int',
            'channel'       => 'plaintext',
            'tool_name'     => 'plaintext',
            'summary'       => 'plaintext',
            'confirm_token' => 'plaintext',
        ];
    }

    protected function meetsMinimumCriteria(): bool
    {
        return (int) ($this->user_id ?? 0) > 0
            && (string) ($this->tool_name ?? '') !== '';
    }

    public function params(): array
    {
        $raw = $this->params;

        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function isExpired(): bool
    {
        $expires = (string) $this->expires_at;

        // Compared in the site's local time, the form the row is
        // stored in and deleteExpired() filters by.
        return $expires === '' || $expires < current_time('mysql');
    }

    protected static function repositoryClass(): string
    {
        return AIPendingActionRepository::class;
    }
}
