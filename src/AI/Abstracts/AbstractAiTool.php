<?php
// src/AI/Abstracts/AbstractAiTool.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Abstracts;

defined('ABSPATH') || exit;

use InvalidArgumentException;
use TSSG\Works\AI\AIToolRegistry;
use TSSG\Works\AI\Contracts\AiTool;
use TSSG\Works\AI\Contracts\AiToolResult;
use TSSG\Works\Notifications\NotificationSuppression;

/**
 * Base for every assistant tool. Owns the two checks that are never
 * skipped: the model's parameters are validated against the tool's
 * schema like any hostile input, and the user's permission is asked
 * again at execution, since a tool can be called by a name the
 * catalog never offered.
 *
 * A refusal throws InvalidArgumentException with a message written
 * for the model, which the loop returns as the function response so
 * the model can correct itself or ask the user. Results are marked
 * with the record the tool changed, so a change to the record on
 * screen refreshes the page.
 */
abstract class AbstractAiTool implements AiTool
{
    final public function execute(array $params, int $userId): AiToolResult
    {
        if (!AIToolRegistry::permits(static::class, $userId)) {
            throw new InvalidArgumentException(
                'You do not have permission to use ' . static::name() . '.'
            );
        }

        $params = $this->validated($params);

        // A reviewable write must reach no client, which is what
        // makes it safe to run without a yes. Automation it could set
        // off, such as a welcome message when a draft record becomes
        // complete, is held back for the whole run.
        $quiet = static::safetyClass() === 'reviewable';

        if ($quiet) {
            NotificationSuppression::suppress(true);
        }

        try {
            $result = $this->run($params, $userId);
        } finally {
            if ($quiet) {
                NotificationSuppression::suppress(false);
            }
        }

        AIToolRegistry::markUpdated(static::name(), $result);

        return $result;
    }

    /** Receives sanitized, schema-valid parameters. */
    abstract protected function run(array $params, int $userId): AiToolResult;

    public static function title(): string
    {
        return ucwords(str_replace('_', ' ', static::name()));
    }

    /**
     * Not documentation: an MCP client reads these to decide what
     * needs confirming, so an optimistic answer has consequences.
     * Reads change nothing and repeat harmlessly. Everything else
     * counts as a destructive update; creates override this, since
     * adding a record destroys nothing.
     *
     * @return array{readonly: bool, destructive: bool, idempotent: bool}
     */
    public static function annotations(): array
    {
        $readonly = in_array(static::safetyClass(), ['context', 'query'], true);

        return [
            'readonly'    => $readonly,
            'destructive' => !$readonly,
            'idempotent'  => $readonly,
        ];
    }

    /**
     * Sanitizes, then validates, with the WordPress REST schema
     * functions.
     */
    private function validated(array $params): array
    {
        $schema = static::schema();

        $sanitized = rest_sanitize_value_from_schema($params, $schema, static::name());

        if (is_wp_error($sanitized)) {
            throw new InvalidArgumentException(
                'Invalid parameters: ' . $sanitized->get_error_message()
            );
        }

        $valid = rest_validate_value_from_schema($sanitized, $schema, static::name());

        if (is_wp_error($valid)) {
            throw new InvalidArgumentException(
                'Invalid parameters: ' . $valid->get_error_message()
            );
        }

        return is_array($sanitized) ? $sanitized : [];
    }
}
