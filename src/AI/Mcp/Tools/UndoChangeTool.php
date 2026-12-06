<?php
// src/AI/Mcp/Tools/UndoChangeTool.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Mcp\Tools;

defined('ABSPATH') || exit;

use TSSG\Works\AI\Contracts\AiToolResult;
use TSSG\Works\AI\Mcp\Server\McpAuthContext;
use TSSG\Works\Handlers\AIUndoHandler;
use TSSG\Works\Model\AIConversation;

/**
 * Reverses the last reviewable change a tool made, within the ten
 * minutes an app's undo token lives, through the same path as the web
 * panel's Undo chip. The token is bound to the person, the channel
 * and this connection, and the handler refuses a record that has
 * since changed or been locked.
 */
final class UndoChangeTool extends AbstractMcpTool
{
    public static function name(): string
    {
        return 'undo_change';
    }

    public static function title(): string
    {
        return 'Undo Last Change';
    }

    public static function description(McpAuthContext $ctx): string
    {
        return 'Revert the change a tool just made, within 10 minutes, using the undo_token its result returned. Refused if the record changed since or is now locked; then tell the user to undo it in the CRM.';
    }

    public static function inputSchema(): array
    {
        return [
            'type'                 => 'object',
            'required'             => ['undo_token'],
            'additionalProperties' => false,
            'properties'           => [
                'undo_token' => ['type' => 'string', 'pattern' => '^u_[A-Za-z0-9]{24}$'],
            ],
        ];
    }

    public static function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false];
    }

    public function call(array $arguments, McpAuthContext $ctx): AiToolResult
    {
        $input = $this->validated($arguments);

        $outcome = AIUndoHandler::reverse($ctx->userId, AIConversation::CHANNEL_MCP, (string) $input['undo_token'], $ctx->grantId);

        $entity = (string) ($outcome['entity'] ?? '');
        $id     = (int) ($outcome['id'] ?? 0);

        $this->usageName = 'undo:' . ($entity !== '' ? $entity : 'record');

        return new AiToolResult(
            message: (string) ($outcome['message'] ?? 'Change undone.'),
            modelData: ['status' => 'undone', 'entity' => $entity, 'id' => $id],
            ids: $id > 0 ? [$id] : [],
            updated: $entity !== '' && $id > 0 ? ['entity' => $entity, 'id' => $id] : null,
        );
    }
}
