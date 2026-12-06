<?php
// src/AI/Mcp/Server/McpToolCatalog.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Mcp\Server;

defined('ABSPATH') || exit;

use TSSG\Works\AI\AISettings;
use TSSG\Works\AI\AISpecRegistry;
use TSSG\Works\AI\AIToolRegistry;
use TSSG\Works\AI\Mcp\Tools\CancelActionTool;
use TSSG\Works\AI\Mcp\Tools\ConfirmActionTool;
use TSSG\Works\AI\Mcp\Tools\ConnectionStatusTool;
use TSSG\Works\AI\Mcp\Tools\GetQuerySchemaTool;
use TSSG\Works\AI\Mcp\Tools\McpTool;
use TSSG\Works\AI\Mcp\Tools\UndoChangeTool;
use TSSG\Works\Model\AIConversation;

/**
 * What an app's model may call: the registry's tools this person may
 * use over the MCP channel, less the one whose only output is a
 * download link, plus the connector tools. The order is fixed, so two
 * listings for the same person read the same.
 *
 * A committed tool is listed as a proposal, which is all its call
 * does, and its description says so first. Its hints mark it
 * non-destructive, since staging writes nothing but a pending row.
 */
final class McpToolCatalog
{
    /** Registry tools never listed for an app. */
    public const EXCLUDED = ['export_records'];

    /** The connector tools, in listing order. */
    private const CONNECTOR_TOOLS = [
        GetQuerySchemaTool::class,
        ConfirmActionTool::class,
        CancelActionTool::class,
        UndoChangeTool::class,
    ];

    private const COMMITTED_PREFIX = 'Proposes this action; nothing is sent or changed by this call. ';
    private const COMMITTED_SUFFIX = ' Returns action, summary and confirmation_token: show the summary, wait for the user\'s yes in a new message, then call confirm_action with all three.';

    /** The schema keys whose empty value must encode as a JSON object. */
    private const MAP_KEYS = ['properties', 'patternProperties', '$defs', 'definitions'];

    public static function listFor(McpAuthContext $ctx, bool $paused): array
    {
        if ($paused) {
            return [self::connectorEntry(ConnectionStatusTool::class, $ctx)];
        }

        $tools = [];

        foreach (AIToolRegistry::availableFor($ctx->userId, AIConversation::CHANNEL_MCP) as $name => $class) {
            if (in_array($name, self::EXCLUDED, true)) {
                continue;
            }

            $tools[] = self::registryEntry($name, $class);
        }

        foreach (self::CONNECTOR_TOOLS as $class) {
            if ($class::availableFor($ctx)) {
                $tools[] = self::connectorEntry($class, $ctx);
            }
        }

        return $tools;
    }

    /**
     * Where a name leads for this person: a registry tool, a connector
     * tool, a tool that exists but is not theirs to call (with the
     * sentence that says why), or nothing.
     *
     * @return array{kind: string, class?: class-string, reason?: string}
     */
    public static function resolve(string $name, McpAuthContext $ctx): array
    {
        foreach (array_merge(self::CONNECTOR_TOOLS, [ConnectionStatusTool::class]) as $class) {
            if ($class::name() !== $name) {
                continue;
            }

            if (!$class::availableFor($ctx)) {
                return ['kind' => 'hidden', 'reason' => $class::unavailableReason()];
            }

            return ['kind' => 'connector', 'class' => $class];
        }

        $class = AIToolRegistry::get($name);

        if ($class === null) {
            return ['kind' => 'unknown'];
        }

        if (in_array($name, self::EXCLUDED, true)) {
            return ['kind' => 'hidden', 'reason' => 'Exports produce a download link that needs no sign-in, so they are only available in the CRM: open any list, then Export.'];
        }

        if (!user_can($ctx->userId, $class::capability())) {
            return ['kind' => 'hidden', 'reason' => 'Your role can\'t use that tool.'];
        }

        // The listing leaves out a tool of an app the person may not
        // enter, and a call by name is answered the same way.
        if (!AIToolRegistry::holdsAppOf($class, $ctx->userId)) {
            return ['kind' => 'hidden', 'reason' => 'That tool belongs to an app your account does not have.'];
        }

        if (!AIToolRegistry::channelAllows(AIConversation::CHANNEL_MCP, $class::safetyClass())) {
            return ['kind' => 'hidden', 'reason' => 'Sends and payments are switched off for AI apps on this site. Do this in the CRM.'];
        }

        return ['kind' => 'registry', 'class' => $class];
    }

    // -- Entries

    /** @param class-string<\TSSG\Works\AI\Contracts\AiTool> $class */
    private static function registryEntry(string $name, string $class): array
    {
        $committed   = $class::safetyClass() === 'committed';
        $title       = (string) $class::title();
        $description = (string) $class::description();

        if ($committed) {
            $title       = 'Propose: ' . $title;
            $description = self::COMMITTED_PREFIX . $description . self::COMMITTED_SUFFIX;
        }

        $note = self::note($name);

        if ($note !== '') {
            $description .= ' ' . $note;
        }

        return [
            'name'        => $name,
            'title'       => $title,
            'description' => $description,
            'inputSchema' => self::normalizeSchema($class::schema()),
            'annotations' => array_merge(['title' => $title], self::annotationsFor($class, $name)),
        ];
    }

    /** @param class-string<McpTool> $class */
    private static function connectorEntry(string $class, McpAuthContext $ctx): array
    {
        $title = $class::title();

        return [
            'name'        => $class::name(),
            'title'       => $title,
            'description' => $class::description($ctx),
            'inputSchema' => self::normalizeSchema($class::inputSchema()),
            'annotations' => array_merge(['title' => $title], $class::annotations()),
        ];
    }

    /**
     * A read is read-only and idempotent. A create destroys nothing and
     * says so itself. A staging call writes a pending row and no more.
     * Everything else overwrites state, and only a campaign test send
     * reaches outside the site.
     *
     * @param class-string<\TSSG\Works\AI\Contracts\AiTool> $class
     * @return array{readOnlyHint: bool, destructiveHint: bool, idempotentHint: bool, openWorldHint: bool}
     */
    private static function annotationsFor(string $class, string $name): array
    {
        $hints     = $class::annotations();
        $committed = $class::safetyClass() === 'committed';

        return [
            'readOnlyHint'    => (bool) ($hints['readonly'] ?? false),
            'destructiveHint' => $committed ? false : (bool) ($hints['destructive'] ?? true),
            'idempotentHint'  => (bool) ($hints['idempotent'] ?? false),
            'openWorldHint'   => $name === 'test_send_campaign',
        ];
    }

    /** A sentence added to a tool's description for an app's model. */
    private static function note(string $name): string
    {
        if ($name === 'query_records') {
            return 'Call get_query_schema first: it lists the entities, fields, enums and joins this tool accepts.';
        }

        if ($name === 'update_record') {
            $groups = [];

            foreach (AISpecRegistry::all() as $entity => $spec) {
                $fields = $spec::committedUpdateFields();

                if ($fields !== []) {
                    $groups[] = $entity . ' ' . implode(', ', $fields);
                }
            }

            if ($groups === []) {
                return '';
            }

            return AISettings::connectorCommittedEnabled()
                ? 'Changing these fields returns a pending confirmation instead of writing: ' . implode('; ', $groups) . '.'
                : 'Changing these fields is refused for AI apps on this site; change them in the CRM: ' . implode('; ', $groups) . '.';
        }

        return '';
    }

    /**
     * A tool schema as the apps' validators read it: an object at the
     * top, no empty properties map (an empty one encodes as a JSON
     * list), and every other empty map as an object.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public static function normalizeSchema(array $schema): array
    {
        $schema['type'] = 'object';

        if (empty($schema['properties'])) {
            unset($schema['properties']);

            if (!array_key_exists('additionalProperties', $schema)) {
                $schema['additionalProperties'] = false;
            }

            if (isset($schema['required']) && $schema['required'] === []) {
                unset($schema['required']);
            }
        }

        return self::objectifyMaps($schema);
    }

    private static function objectifyMaps(array $node): array
    {
        foreach ($node as $key => $value) {
            if (!is_array($value)) {
                continue;
            }

            if (in_array((string) $key, self::MAP_KEYS, true) && $value === []) {
                $node[$key] = McpProtocol::emptyObject();
                continue;
            }

            $node[$key] = self::objectifyMaps($value);
        }

        return $node;
    }
}
