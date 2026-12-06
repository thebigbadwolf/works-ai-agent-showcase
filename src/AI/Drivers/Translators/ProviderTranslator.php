<?php
// src/AI/Drivers/Translators/ProviderTranslator.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Drivers\Translators;

defined('ABSPATH') || exit;

use TSSG\Works\AI\Attachment;
use TSSG\Works\AI\Contracts\AiProviderResult;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Tools\DTO\FunctionDeclaration;

/**
 * One dialect per provider. A translator turns the internal Message
 * and FunctionDeclaration objects into the provider's request body,
 * parses the response back into an AiProviderResult, and turns the
 * provider's error shape into a WP_Error with the HTTP status in its
 * data.
 *
 * Serialization is byte-stable for identical input: fixed key order,
 * no timestamps, no per-request noise. That is what lets the
 * providers' automatic prefix caching hit; Anthropic adds explicit
 * cache_control breakpoints on top.
 */
interface ProviderTranslator
{
    /** The endpoint path for a model, without a leading slash. */
    public function path(string $model): string;

    /**
     * The request body. The output cap is always set, because an
     * absent cap means the provider's default and an unbounded cost.
     * An attachment rides the last user message as the provider's own
     * image or document block; a body without one serializes exactly
     * as before, so the cache keeps hitting.
     *
     * @param Message[]             $messages
     * @param FunctionDeclaration[] $declarations
     * @param Attachment[]          $attachments
     */
    public function request(
        string $systemStable,
        string $systemVolatile,
        array $messages,
        array $declarations,
        int $maxTokens,
        string $model,
        array $attachments = []
    ): array;

    /**
     * A 2xx body as a result. Throws on a body outside the provider's
     * documented shape; the driver turns the throw into a WP_Error that
     * carries the raw payload.
     */
    public function result(array $body, string $model): AiProviderResult;

    /**
     * A non-2xx body as a WP_Error with the HTTP status under status
     * and the decoded payload.
     */
    public function error(int $status, ?array $body): \WP_Error;
}
