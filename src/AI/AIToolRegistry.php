<?php
// src/AI/AIToolRegistry.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI;

defined('ABSPATH') || exit;

use TSSG\Works\AI\Contracts\AiTool;
use TSSG\Works\AI\Contracts\AiToolResult;
use TSSG\Works\Apps\Apps;
use TSSG\Works\Bootstrap\Access;
use TSSG\Works\Model\AIConversation;
use TSSG\Works\AI\Tools\QueryRecordsTool;
use TSSG\Works\AI\Tools\UpdateRecordTool;
use TSSG\Works\AI\Tools\Context\FindUserByNameTool;
use TSSG\Works\AI\Tools\Context\ListMyScheduleTool;
use TSSG\Works\AI\Tools\Context\GetGuideTool;
use TSSG\Works\AI\Tools\Context\GetMergeTagsTool;
use TSSG\Works\AI\Tools\Context\GetRecordDetailTool;
use TSSG\Works\AI\Tools\Context\ListReportsTool;
use TSSG\Works\AI\Tools\Context\RunReportTool;
use TSSG\Works\AI\Tools\Reviewable\CreateNotifierAction;
use TSSG\Works\AI\Tools\Reviewable\CancelQueuedMessageAction;
use TSSG\Works\AI\Tools\Committed\SendNotifierAction;
use TSSG\Works\AI\Tools\ExportRecordsTool;
use WordPress\AiClient\Tools\DTO\FunctionDeclaration;

/**
 * Registry of assistant tools. Core's tools are a literal list and
 * each installed app's tools follow them. The registry builds the
 * permission-filtered function declarations for a provider call and
 * resolves a called name back to its class.
 *
 * Filtering fails closed: a tool the user may not call is left out of
 * the catalog, and permits() is asked again when a tool runs. The
 * registry also maps each tool to the record it changes, so a change
 * to the record on screen refreshes the page instead of linking to it.
 */
final class AIToolRegistry
{
    /** @var array<string, class-string<AiTool>> */
    private static array $tools = [];
    private static bool $booted = false;

    private const DEFAULTS = [
        // Query, update and context
        QueryRecordsTool::class,
        UpdateRecordTool::class,
        FindUserByNameTool::class,
        ListMyScheduleTool::class,
        GetRecordDetailTool::class,
        GetGuideTool::class,
        GetMergeTagsTool::class,

        // Reports
        ListReportsTool::class,
        RunReportTool::class,

        // Reviewable: notifiers and the queue
        CreateNotifierAction::class,
        CancelQueuedMessageAction::class,

        // Committed: sends
        SendNotifierAction::class,

        // Exports: read-only, so they run at once
        ExportRecordsTool::class,
    ];

    /**
     * Tool name to the entity whose record it changes, for tools that
     * act on one existing record. Core's tools create, query or
     * export, so core adds none; apps add theirs through aiMutates().
     * Creates are left out, since a new record is somewhere the user
     * is not and a link to it is the useful answer.
     */
    private const MUTATES = [];

    public static function register(string $toolClass): void
    {
        self::$tools[$toolClass::name()] = $toolClass;
    }

    /** Registers the default set. Idempotent. */
    public static function registerDefaults(): void
    {
        if (self::$booted) {
            return;
        }

        self::$booted = true;

        foreach (Apps::merged('aiTools', self::DEFAULTS) as $toolClass) {
            if (class_exists($toolClass)) {
                self::register($toolClass);
            }
        }
    }

    public static function get(string $name): ?string
    {
        self::registerDefaults();

        return self::$tools[$name] ?? null;
    }

    public static function all(): array
    {
        self::registerDefaults();

        return self::$tools;
    }

    /**
     * Whether a person may call a tool at all: the tool's capability,
     * then access to the app that registered it. Asked where a tool is
     * offered and again where it runs, so a call by name is refused
     * exactly as the catalog left it out.
     *
     * @param class-string<AiTool> $toolClass
     */
    public static function permits(string $toolClass, int $userId): bool
    {
        return user_can($userId, $toolClass::capability())
            && self::holdsAppOf($toolClass, $userId);
    }

    /**
     * Core's own tools have no owning app and pass; each one that
     * reaches a record asks that record's app instead.
     *
     * @param class-string<AiTool> $toolClass
     */
    public static function holdsAppOf(string $toolClass, int $userId): bool
    {
        $app = Apps::ownerOfAiTool($toolClass);

        return $app === null || Access::hasApp($app, $userId);
    }

    /**
     * The tools this user may call over a channel, name => class. A
     * committed tool the channel does not allow is left out rather
     * than refused, so the model never proposes an action it cannot
     * carry out.
     *
     * @return array<string, class-string<AiTool>>
     */
    public static function availableFor(int $userId, string $channel): array
    {
        $available = [];

        foreach (self::all() as $name => $toolClass) {
            if (!self::permits($toolClass, $userId)) {
                continue;
            }

            if (!self::channelAllows($channel, $toolClass::safetyClass())) {
                continue;
            }

            $available[$name] = $toolClass;
        }

        return $available;
    }

    /** @return FunctionDeclaration[] */
    public static function declarationsFor(int $userId): array
    {
        $declarations = [];

        foreach (self::availableFor($userId, AIService::activeChannel()) as $toolClass) {
            $schema = $toolClass::schema();

            // A tool with no parameters declares null: an empty
            // properties array would serialize as [] and providers
            // reject it.
            $parameters = empty($schema['properties']) ? null : $schema;

            $declarations[] = new FunctionDeclaration(
                $toolClass::name(),
                $toolClass::description(),
                $parameters
            );
        }

        return $declarations;
    }

    /**
     * Whether a channel may reach a safety class. SMS knows its
     * sender only by a phone number the carrier reports, and an AI
     * app acts on a yes typed into a chat this site never sees, so an
     * operator can turn committed tools off per channel and keep
     * reads, drafts and lookups.
     */
    public static function channelAllows(string $channel, string $safetyClass): bool
    {
        if ($safetyClass !== 'committed') {
            return true;
        }

        return match ($channel) {
            AIConversation::CHANNEL_SMS => AISettings::smsCommittedEnabled(),
            AIConversation::CHANNEL_MCP => AISettings::connectorCommittedEnabled(),
            default                     => true,
        };
    }

    /**
     * Marks a result with the record its tool changed, unless the
     * tool set the marker itself. A staged committed call discloses
     * no id and stays unmarked: nothing has changed until it is
     * confirmed.
     */
    public static function markUpdated(string $toolName, AiToolResult $result): void
    {
        if ($result->updated !== null || $result->ids === []) {
            return;
        }

        $entity = Apps::merged('aiMutates', self::MUTATES)[$toolName] ?? null;

        if ($entity === null) {
            return;
        }

        $result->updated = ['entity' => $entity, 'id' => (int) $result->ids[0]];
    }
}
