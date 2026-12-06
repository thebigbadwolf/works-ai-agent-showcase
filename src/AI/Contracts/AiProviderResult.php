<?php
// src/AI/Contracts/AiProviderResult.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Contracts;

defined('ABSPATH') || exit;

use WordPress\AiClient\Messages\DTO\Message;

/**
 * The result of one driver call. The message stays in the AI Client's
 * Message format end to end, so stored conversations never change
 * shape.
 *
 * model is the id that actually ran, which the usage log records.
 * calls is the number of billed round trips behind the result.
 * cachedTokens is the part of inputTokens served from the provider's
 * prompt cache, not an addition to it. Each provider reports it under
 * its own key, so each translator reads it and callers only sum.
 */
final class AiProviderResult
{
    public function __construct(
        public Message $message,
        public int $inputTokens,
        public int $outputTokens,
        public string $model,
        public int $calls = 1,
        public int $cachedTokens = 0,
    ) {
    }

    /** Text parts joined; thoughts and function calls skipped. */
    public function text(): string
    {
        $texts = [];

        foreach ($this->message->getParts() as $part) {
            if ($part->getChannel()->isThought()) {
                continue;
            }
            if ($part->getFunctionCall() !== null || $part->getFunctionResponse() !== null) {
                continue;
            }

            $text = $part->getText();
            if (is_string($text) && $text !== '') {
                $texts[] = $text;
            }
        }

        return implode("\n", $texts);
    }
}
