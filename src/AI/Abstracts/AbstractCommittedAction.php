<?php
// src/AI/Abstracts/AbstractCommittedAction.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Abstracts;

defined('ABSPATH') || exit;

use InvalidArgumentException;
use TSSG\Works\AI\AIService;
use TSSG\Works\AI\AIToolRegistry;
use TSSG\Works\AI\Contracts\AiToolResult;
use TSSG\Works\AI\Contracts\ConfirmableAiTool;
use TSSG\Works\AI\Traits\ResolvesAiParams;
use TSSG\Works\Repository\AIPendingActionRepository;
use TSSG\Works\Utils\Crypt;

/**
 * Base for every committed tool: anything that reaches a client or
 * moves money. The model can never execute one. Its call only
 * proposes: every reference is resolved to an id, a summary is built
 * from stored values rather than model text, one pending action is
 * written and a confirmation payload goes back. The action runs only
 * through confirmed(), called by the confirm handler with the stored
 * params.
 *
 * resolve() holds the no-invention rule: every value comes from the
 * prompt or from a stored record. A missing or ambiguous value
 * throws, and the model asks the user.
 */
abstract class AbstractCommittedAction extends AbstractAiTool implements ConfirmableAiTool
{
    use ResolvesAiParams;

    private const CONFIRM_TOKEN_LENGTH = 48;

    public static function safetyClass(): string
    {
        return 'committed';
    }

    /**
     * The params to store for the confirmed run: ids, clean money and
     * ISO dates, nothing invented. Throws InvalidArgumentException on
     * anything missing, ambiguous or not currently possible.
     */
    abstract protected function resolve(array $params, int $userId): array;

    /**
     * Built from resolved, stored values. Names exactly who is
     * contacted or what moves, so the person confirms against the
     * truth.
     */
    abstract protected function summarize(array $resolved, int $userId): string;

    /**
     * Checks the record's state again, since it can change while the
     * action waits, then runs the same service path the UI uses.
     */
    abstract protected function executeConfirmed(array $resolved, int $userId): AiToolResult;

    /**
     * Effects that must happen before the main action can, each a
     * plain sentence for the summary, such as "Activates promo code
     * SPRING20". Without them a blocked action either refuses and
     * leaves the fix to the person, or stages a confirmation that
     * fails when answered. Naming every effect in one summary keeps
     * one decision to one intent.
     *
     * @return string[]
     */
    protected function prerequisites(array $resolved, int $userId): array
    {
        return [];
    }

    /**
     * Carries out what prerequisites() named, inside the confirmed run
     * and before the main action. Throws to abort the whole action.
     */
    protected function applyPrerequisites(array $resolved, int $userId): void
    {
    }

    final protected function run(array $params, int $userId): AiToolResult
    {
        $resolved = $this->resolve($params, $userId);
        $summary  = $this->prefixPrerequisites(
            $this->summarize($resolved, $userId),
            $this->prerequisites($resolved, $userId)
        );

        $token = Crypt::urlToken(self::CONFIRM_TOKEN_LENGTH);

        (new AIPendingActionRepository())->replaceFor(
            $userId,
            AIService::activeChannel(),
            static::name(),
            $resolved,
            $summary,
            $token,
            AIService::activeGrantId()
        );

        // The model sees only that a confirmation is pending. The
        // token goes to the user surface and never into the model's
        // context.
        return new AiToolResult(
            message: $summary,
            modelData: ['status' => 'pending_confirmation', 'summary' => $summary],
            confirmation: ['token' => $token, 'summary' => $summary],
        );
    }

    final public function confirmed(array $params, int $userId): AiToolResult
    {
        // Asked again at the yes: access can be revoked while the
        // action waits, and this path never passes through execute().
        if (!AIToolRegistry::permits(static::class, $userId)) {
            throw new InvalidArgumentException(
                'You do not have permission to use ' . static::name() . '.'
            );
        }

        $this->applyPrerequisites($params, $userId);

        return $this->executeConfirmed($params, $userId);
    }

    /**
     * Prerequisites lead the summary, so the extra effects are read
     * first.
     */
    private function prefixPrerequisites(string $summary, array $prerequisites): string
    {
        $prerequisites = array_values(array_filter(array_map('trim', $prerequisites)));

        if ($prerequisites === []) {
            return $summary;
        }

        return implode(' ', array_map(
            static fn (string $line) => rtrim($line, '.') . '.',
            $prerequisites
        )) . ' ' . $summary;
    }
}
