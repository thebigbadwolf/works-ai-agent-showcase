<?php
// src/AI/Mcp/Server/McpToolRunner.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Mcp\Server;

defined('ABSPATH') || exit;

use InvalidArgumentException;
use Throwable;
use TSSG\Works\AI\AiAccessGuard;
use TSSG\Works\AI\AIService;
use TSSG\Works\AI\AIToolRegistry;
use TSSG\Works\AI\Contracts\AiToolResult;
use TSSG\Works\AI\Mcp\McpState;
use TSSG\Works\AI\Mcp\OAuth\ClientPolicy;
use TSSG\Works\AI\Mcp\Tools\ConnectionStatusTool;
use TSSG\Works\AI\Mcp\Tools\McpTool;
use TSSG\Works\Handlers\AjaxException;
use TSSG\Works\Model\AIConversation;
use TSSG\Works\Model\AIOAuthGrant;
use TSSG\Works\Model\AIUsageLogEntry;
use TSSG\Works\Repository\AIPendingActionRepository;
use TSSG\Works\Service\Acknowledgements;
use TSSG\Works\Utils\Log;

/**
 * One tool call from an app, start to finish: which tool the name
 * means for this person, whether the site and the person may act
 * right now, the call itself inside the MCP channel, the result
 * shaped for the app, and the usage row the rate limits count.
 *
 * A refusal is a result, not an error: the model reads the sentence
 * and relays it. Only a name that means nothing at all is a protocol
 * error.
 */
final class McpToolRunner
{
    private const BUDGET_SECONDS = 45;

    /**
     * Wall-clock budget for the tool calls of one request: the
     * chat pipeline's, lowered when the host allows less.
     */
    public static function budgetSeconds(): int
    {
        $max = (int) ini_get('max_execution_time');

        if ($max <= 0) {
            return self::BUDGET_SECONDS;
        }

        return max(15, min(self::BUDGET_SECONDS, $max - 5));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed> the tools/call result
     * @throws InvalidArgumentException for a name that is no tool at all
     */
    public static function call(string $name, array $arguments, McpAuthContext $ctx, bool $paused): array
    {
        if ($paused) {
            return self::paused($name, $ctx);
        }

        $resolved = McpToolCatalog::resolve($name, $ctx);

        if ($resolved['kind'] === 'unknown') {
            throw new InvalidArgumentException('Unknown tool: ' . $name);
        }

        if ($resolved['kind'] === 'hidden') {
            return McpResultMapper::error((string) $resolved['reason']);
        }

        if (McpState::updating()) {
            return McpResultMapper::error(McpState::updatingSentence());
        }

        if (!Acknowledgements::legalAccepted($ctx->userId)) {
            return McpResultMapper::error('Open the CRM once to accept the updated Terms: ' . admin_url('admin.php?page=tssg-works'));
        }

        $denial = AiAccessGuard::connectorRateDenial($ctx->userId);

        if ($denial !== null) {
            return McpResultMapper::error($denial);
        }

        $class    = $resolved['class'];
        $registry = $resolved['kind'] === 'registry';

        if ($registry && !AIToolRegistry::channelAllows(AIConversation::CHANNEL_MCP, $class::safetyClass())) {
            return McpResultMapper::error('Sends and payments are switched off for AI apps on this site. Do this in the CRM.');
        }

        ignore_user_abort(true);

        $start    = microtime(true);
        $previous = $registry && $class::safetyClass() === 'committed'
            ? (new AIPendingActionRepository())->forUserChannel($ctx->userId, AIConversation::CHANNEL_MCP)
            : null;
        $tool     = new $class();
        $usage    = $name;

        try {
            $result = AIService::withChannel(
                AIConversation::CHANNEL_MCP,
                static fn () => $registry ? $tool->execute($arguments, $ctx->userId) : $tool->call($arguments, $ctx),
                $ctx->grantId
            );
        } catch (InvalidArgumentException | AjaxException $e) {
            self::logUsage($ctx, $tool instanceof McpTool ? $tool->usageName() : $usage, $start, 'refused', $e->getMessage());

            return McpResultMapper::error($e->getMessage());
        } catch (Throwable $e) {
            Log::debug('[McpToolRunner] ' . $name . ' failed: ' . get_class($e) . ': ' . $e->getMessage());
            self::logUsage($ctx, $tool instanceof McpTool ? $tool->usageName() : $usage, $start, 'failed', 'The tool failed.');

            return McpResultMapper::error('The tool failed. Tell the user and suggest trying again.');
        }

        if (!$result instanceof AiToolResult) {
            return McpResultMapper::error('The tool failed. Tell the user and suggest trying again.');
        }

        $mapped = McpResultMapper::map($result, $name, $ctx, self::replacedNote($previous, $result, $ctx));

        self::logUsage($ctx, $tool instanceof McpTool ? $tool->usageName() : $usage, $start, '', '');

        return $mapped;
    }

    /**
     * A paused connection answers every call with the reason, as
     * a refusal from every tool but the status tool, which says
     * the same thing as its result.
     */
    private static function paused(string $name, McpAuthContext $ctx): array
    {
        $sentence = McpState::sentence(McpState::current());

        if ($name === ConnectionStatusTool::name()) {
            return McpResultMapper::plain($sentence);
        }

        if (McpToolCatalog::resolve($name, $ctx)['kind'] === 'unknown') {
            throw new InvalidArgumentException('Unknown tool: ' . $name);
        }

        return McpResultMapper::error($sentence);
    }

    /**
     * The line added when a new proposal pushed out one that was
     * waiting in another app, so the model can say so.
     */
    private static function replacedNote(?object $previous, AiToolResult $result, McpAuthContext $ctx): string
    {
        if ($previous === null || $result->confirmation === null || (int) $previous->grant_id === $ctx->grantId) {
            return '';
        }

        $grant = AIOAuthGrant::find((int) $previous->grant_id);
        $label = $grant instanceof AIOAuthGrant ? (string) $grant->label : 'another app';

        return 'This replaced a proposal that was waiting in ' . $label . '.';
    }

    /**
     * One usage row per call. No provider was called, so the token
     * columns stay null and the model column names the app.
     */
    private static function logUsage(McpAuthContext $ctx, string $toolName, float $start, string $errorCode, string $errorMessage): void
    {
        $label = $ctx->vendor !== '' ? ClientPolicy::label($ctx->vendor) : ($ctx->label !== '' ? $ctx->label : 'Other app');

        (new AIUsageLogEntry([
            'user_id'        => $ctx->userId,
            'channel'        => AIUsageLogEntry::CHANNEL_MCP,
            'prompt_chars'   => 0,
            'tool_calls'     => 1,
            'provider_calls' => 0,
            'status'         => $errorCode === '' ? AIUsageLogEntry::STATUS_OK : AIUsageLogEntry::STATUS_ERROR,
            'error_code'     => $errorCode !== '' ? $errorCode : null,
            'error_message'  => $errorMessage !== '' ? mb_substr($errorMessage, 0, 2000) : null,
            'model'          => mb_substr($label, 0, 96),
            'duration_ms'    => (int) round((microtime(true) - $start) * 1000),
            'tool_name'      => mb_substr($toolName, 0, 64),
            'grant_id'       => $ctx->grantId,
            'created_at'     => current_time('mysql'),
        ]))->save();
    }
}
