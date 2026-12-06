<?php
// src/AI/Contracts/AiProviderDriver.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Contracts;

defined('ABSPATH') || exit;

use TSSG\Works\AI\Attachment;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Tools\DTO\FunctionDeclaration;

/**
 * The provider seam behind AIService. One driver speaks each
 * provider's wire format over HTTP through the translators; another
 * wraps the WordPress AI Client. AIService keeps the loop, history
 * compaction and usage logging on top of either.
 *
 * Errors come back as WP_Error with the HTTP status in the error
 * data, so retry classification and usage logging work the same
 * whichever driver answered.
 */
interface AiProviderDriver
{
    /** Readiness decided locally. No implementation probes the network. */
    public function ready(): bool;

    /**
     * One provider round trip. The system prompt arrives as a stable
     * block and a volatile tail, so a transport with cache breakpoints
     * can mark the boundary; one without joins them.
     *
     * @param Message[]             $messages
     * @param FunctionDeclaration[] $declarations
     * @param string                $model       Blank means the driver's default.
     * @param Attachment[]          $attachments Images or PDFs sent with the last user message.
     */
    public function prompt(
        string $systemStable,
        string $systemVolatile,
        array $messages,
        array $declarations,
        int $maxTokens,
        string $model,
        array $attachments = []
    ): AiProviderResult|\WP_Error;

    /**
     * Called between a transient failure and its single retry, so a
     * driver can refresh any state the retry should see.
     */
    public function beforeRetry(\WP_Error $error): void;
}
