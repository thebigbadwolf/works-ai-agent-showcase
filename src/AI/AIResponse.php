<?php
// src/AI/AIResponse.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI;

defined('ABSPATH') || exit;

/**
 * The pipeline's answer to one prompt, whatever the channel. The web
 * handler returns it as JSON; the SMS worker renders it as a text
 * body. Links are always built by the server. confirmation is set only
 * while a committed action waits, and undoToken only after a
 * reviewable change. refresh tells the web panel that the record on
 * screen changed, so it reloads in place instead of linking to it.
 */
final class AIResponse
{
    public function __construct(
        public string $message,
        public array $links = [],
        public ?array $confirmation = null,
        public ?string $undoToken = null,
        public bool $refresh = false,
    ) {
    }

    public function toArray(): array
    {
        return [
            'message'      => $this->message,
            'links'        => $this->links,
            'confirmation' => $this->confirmation,
            'undo_token'   => $this->undoToken,
            'refresh'      => $this->refresh,
        ];
    }

    /**
     * Whether a tool's updated marker names the record on screen.
     * Names are compared directly, then through their table, because
     * one table can sit behind two entity names.
     *
     * @param ?array $updated {entity, id} from AiToolResult
     */
    public static function matchesContext(?array $updated, string $module, int $recordId): bool
    {
        if (!is_array($updated) || $module === '' || $recordId <= 0) {
            return false;
        }

        if ((int) ($updated['id'] ?? 0) !== $recordId) {
            return false;
        }

        $entity = (string) ($updated['entity'] ?? '');

        if ($entity === '') {
            return false;
        }

        if ($entity === $module) {
            return true;
        }

        $updatedTable = self::physicalTable($entity);

        return $updatedTable !== '' && $updatedTable === self::physicalTable($module);
    }

    private static function physicalTable(string $entity): string
    {
        $spec = AISpecRegistry::get($entity);

        return $spec !== null ? $spec::tableName() : '';
    }
}
