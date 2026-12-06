<?php
// src/AI/Contracts/AiToolResult.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Contracts;

defined('ABSPATH') || exit;

/**
 * The result of one tool call, read by two audiences.
 *
 * modelData is the model's working surface, kept small so a read
 * tool cannot flood the context. message is a phrase the server
 * writes about what happened. The model always receives it, and for a
 * tool that changed something the user sees it verbatim, so an
 * outcome is never described as more than it was. links, undoToken
 * and confirmation ride the user surface. updated names the
 * {entity, id} a tool changed, so a page showing that record can
 * refresh in place.
 */
final class AiToolResult
{
    public function __construct(
        public string $message,
        public array $modelData = [],
        public array $links = [],
        public array $ids = [],
        public ?string $undoToken = null,
        public ?array $confirmation = null,
        public ?array $updated = null,
    ) {
    }

    /** Payload for the provider function response. */
    public function toModelPayload(): array
    {
        if ($this->message === '') {
            return $this->modelData;
        }

        return array_merge($this->modelData, ['message' => $this->message]);
    }
}
