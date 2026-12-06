<?php
// src/AI/Contracts/ConfirmableAiTool.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Contracts;

defined('ABSPATH') || exit;

/**
 * A tool whose real work runs only after a person confirms it. The
 * model's call stores a pending action and returns a confirmation
 * payload, and nothing is sent. The confirm handler later calls
 * confirmed() with the stored, already resolved params, never with
 * the live conversation.
 */
interface ConfirmableAiTool
{
    /**
     * Runs the action from its stored params. Called only by the
     * confirm handler once the token, user, channel and expiry checks
     * pass. It checks capability and record state again, since the
     * record may have changed while the action waited.
     */
    public function confirmed(array $params, int $userId): AiToolResult;
}
