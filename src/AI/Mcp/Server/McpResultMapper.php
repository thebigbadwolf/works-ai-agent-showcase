<?php
// src/AI/Mcp/Server/McpResultMapper.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Mcp\Server;

defined('ABSPATH') || exit;

use TSSG\Works\AI\AIUndoTokenService;
use TSSG\Works\AI\Contracts\AiToolResult;
use TSSG\Works\AI\Mcp\McpText;
use TSSG\Works\Model\AIConversation;
use TSSG\Works\Repository\AIPendingActionRepository;

/**
 * A tool's result as an app's model reads it: one text block that
 * says what happened, the same facts as structured content, and the
 * links that may leave the site.
 *
 * A staged proposal is shaped differently on purpose. The server's
 * instruction comes first, the summary appears only as a quoted
 * field, and the three values the model must hand back (action,
 * summary, token) are named as such, so the model shows the summary
 * and waits instead of reading it as a thing already done.
 *
 * Control, bidi and zero-width characters are removed from summaries
 * and messages, so nothing typed into a record can hide inside what
 * the person sees. One size budget covers the encoded result; over
 * it, the structured copy goes first and the text is cut last.
 */
final class McpResultMapper
{
    public const SIZE_BUDGET = 120000;

    private const LINKS_HEADING = 'Links (open in the CRM; sign-in required):';

    private const PENDING_TEXT = 'PENDING CONFIRMATION. Nothing has been sent or changed yet.' . "\n"
        . 'Show the user the summary below exactly as written, ask whether to go ahead, and wait for their reply. '
        . 'Only after they say yes in a new message, call confirm_action with action, summary and confirmation_token exactly as given here. '
        . 'If they say no, call cancel_action.';

    /**
     * @return array<string, mixed> the tools/call result
     */
    public static function map(AiToolResult $result, string $tool, McpAuthContext $ctx, string $note = ''): array
    {
        $links = McpLinkPolicy::filter($result->links);

        if (is_array($result->confirmation) && isset($result->confirmation['token'])) {
            return self::fit(self::pending($result, $tool, $links, $note));
        }

        $message = McpText::clean($result->message);
        $data    = $result->modelData;
        $text    = $message;

        if ($data !== []) {
            $json = wp_json_encode(self::cleanDeep($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $text .= "\n\nData: " . ($json !== false ? $json : '{}');
        }

        $text .= self::linksBlock($links);

        $structured = [
            'message' => $message,
            'data'    => $data === [] ? McpProtocol::emptyObject() : self::cleanDeep($data),
            'links'   => $links,
        ];

        $undo = $result->undoToken !== null ? self::undo($result->undoToken) : null;

        if ($undo !== null) {
            $structured['undo'] = $undo;
            $text .= "\n\nUndo: call undo_change with undo_token \"" . $undo['undo_token'] . '" within '
                . (int) ($undo['expires_in_seconds'] / 60) . ' minutes to revert ' . $undo['reverts'] . '.';
        }

        $structured['site_now'] = self::siteNow();

        return self::fit([
            'content'           => [['type' => 'text', 'text' => $text]],
            'structuredContent' => $structured,
            'isError'           => false,
        ]);
    }

    /** A refusal or a failure, as a result the model relays. */
    public static function error(string $message): array
    {
        return [
            'content' => [['type' => 'text', 'text' => McpText::clean($message)]],
            'isError' => true,
        ];
    }

    /**
     * A sentence with nothing behind it, such as a paused
     * connection's status.
     */
    public static function plain(string $message): array
    {
        $message = McpText::clean($message);

        return [
            'content'           => [['type' => 'text', 'text' => $message]],
            'structuredContent' => ['message' => $message, 'site_now' => self::siteNow()],
            'isError'           => false,
        ];
    }

    public static function siteNow(): string
    {
        return wp_date('Y-m-d H:i') . ' ' . wp_timezone_string();
    }

    // -- Shapes

    /** @param array<int, array{label: string, url: string}> $links */
    private static function pending(AiToolResult $result, string $tool, array $links, string $note): array
    {
        $token   = (string) $result->confirmation['token'];
        $summary = McpText::clean((string) ($result->confirmation['summary'] ?? $result->message));
        $pending = (new AIPendingActionRepository())->byToken($token);

        $expiresAt = $pending !== null ? (string) $pending->expires_at : '';
        $expiresTs = $expiresAt !== '' ? (int) get_gmt_from_date($expiresAt, 'U') : time() + 10 * MINUTE_IN_SECONDS;
        $remaining = max(0, $expiresTs - time());

        if ($pending !== null) {
            $record = McpLinkPolicy::stagedRecordLink($tool, $pending->params());

            if ($record !== null && !in_array($record['url'], array_column($links, 'url'), true)) {
                $links[] = $record;
            }
        }

        $text = self::PENDING_TEXT
            . ' Expires in ' . max(1, (int) round($remaining / 60)) . ' minutes (' . wp_date((string) get_option('time_format'), $expiresTs) . ').'
            . "\naction: " . self::quoted($tool)
            . "\nsummary: " . self::quoted($summary)
            . "\nconfirmation_token: " . self::quoted($token);

        if ($note !== '') {
            $text .= "\n" . $note;
        }

        $text .= self::linksBlock($links);

        return [
            'content'           => [['type' => 'text', 'text' => $text]],
            'structuredContent' => [
                'status'             => 'pending_confirmation',
                'action'             => $tool,
                'summary'            => $summary,
                'confirmation_token' => $token,
                'expires_at'         => gmdate('Y-m-d\TH:i:s\Z', $expiresTs),
                'expires_in_seconds' => $remaining,
                'links'              => $links,
                'site_now'           => self::siteNow(),
            ],
            'isError'           => false,
        ];
    }

    /**
     * What an undo token would revert, for the result that
     * carries it.
     *
     * @return array{undo_token: string, expires_in_seconds: int, reverts: string}|null
     */
    private static function undo(string $token): ?array
    {
        $payload = AIUndoTokenService::read($token);

        if ($payload === null) {
            return null;
        }

        $entity = (string) ($payload['entity'] ?? 'record');
        $id     = (int) ($payload['id'] ?? 0);
        $label  = rtrim($entity, 's') . ' #' . $id;

        $reverts = ($payload['action'] ?? '') === AIUndoTokenService::ACTION_RESTORE
            ? 'the removal of ' . $label
            : $label . ': ' . implode(', ', array_map('strval', array_keys(is_array($payload['before'] ?? null) ? $payload['before'] : [])));

        return [
            'undo_token'         => $token,
            'expires_in_seconds' => AIUndoTokenService::ttlFor(AIConversation::CHANNEL_MCP),
            'reverts'            => McpText::clean($reverts),
        ];
    }

    /** @param array<int, array{label: string, url: string}> $links */
    private static function linksBlock(array $links): string
    {
        if ($links === []) {
            return '';
        }

        $lines = [];

        foreach ($links as $link) {
            $lines[] = '- ' . $link['label'] . ': ' . $link['url'];
        }

        return "\n\n" . self::LINKS_HEADING . "\n" . implode("\n", $lines);
    }

    private static function quoted(string $value): string
    {
        return (string) wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Strings anywhere in a payload, cleaned; keys are left as they are. */
    private static function cleanDeep(mixed $value): mixed
    {
        if (is_string($value)) {
            return McpText::clean($value);
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::cleanDeep($item);
            }
        }

        return $value;
    }

    /**
     * Keeps the encoded result inside the budget: the structured copy
     * goes first, then the text is cut.
     *
     * @param array<string, mixed> $out
     * @return array<string, mixed>
     */
    private static function fit(array $out): array
    {
        $encoded = wp_json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $size    = $encoded === false ? PHP_INT_MAX : strlen($encoded);

        if ($size <= self::SIZE_BUDGET) {
            return $out;
        }

        if (isset($out['structuredContent'])) {
            $out['structuredContent'] = [
                'message'   => (string) ($out['structuredContent']['message'] ?? ''),
                'truncated' => true,
            ];
        }

        $encoded = wp_json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $size    = $encoded === false ? PHP_INT_MAX : strlen($encoded);

        if ($size <= self::SIZE_BUDGET) {
            return $out;
        }

        $text  = (string) ($out['content'][0]['text'] ?? '');
        $over  = $size - self::SIZE_BUDGET;
        $keep  = max(0, mb_strlen($text) - $over - 64);

        $out['content'][0]['text'] = mb_substr($text, 0, $keep) . "\n(truncated)";

        return $out;
    }
}
