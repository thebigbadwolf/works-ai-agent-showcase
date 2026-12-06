<?php
// src/AI/Contracts/AiTool.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Contracts;

defined('ABSPATH') || exit;

/**
 * Contract every assistant tool implements. The registry, the chat
 * loop, the confirm and undo handlers and the MCP server depend only
 * on this surface, so adding a tool changes none of them.
 */
interface AiTool
{
    /** Stable snake_case id the model calls, such as query_records. */
    public static function name(): string;

    /** What the tool does, written for the model. */
    public static function description(): string;

    /** JSON Schema for the tool's parameters. */
    public static function schema(): array;

    /** One of 'reviewable', 'committed', 'context', 'query'. */
    public static function safetyClass(): string;

    public static function title(): string;

    /**
     * Hints for callers outside the chat loop, such as MCP clients,
     * which cannot see the safety class but still need to know whether
     * calling a tool twice is safe.
     *
     * @return array{readonly: bool, destructive: bool, idempotent: bool}
     */
    public static function annotations(): array;

    /** Capability a user needs to see and call the tool. */
    public static function capability(): string;

    /** Validate and run. Throws InvalidArgumentException on refusal. */
    public function execute(array $params, int $userId): AiToolResult;
}
