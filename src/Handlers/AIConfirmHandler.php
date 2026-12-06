<?php
// src/Handlers/AIConfirmHandler.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\Handlers;

defined('ABSPATH') || exit;

use InvalidArgumentException;
use Throwable;
use TSSG\Works\AI\AIResponse;
use TSSG\Works\AI\AiAccessGuard;
use TSSG\Works\AI\AIToolRegistry;
use TSSG\Works\AI\Contracts\ConfirmableAiTool;
use TSSG\Works\Model\AIPendingAction;
use TSSG\Works\Model\AIUsageLogEntry;
use TSSG\Works\Repository\AIPendingActionRepository;
use TSSG\Works\Utils\Log;

/**
 * Confirms or cancels a pending committed action. The web panel's
 * Confirm and Cancel chips post here; the SMS channel and the web
 * prompt handler call resolve() when a typed reply answers a pending
 * action, so every channel recognises the same words.
 *
 * Execution reads only the stored, resolved params, never the live
 * conversation, so a confirmation survives history pruning, resets
 * and channel latency. The token is bound to the user's own channel,
 * and from an AI app to the one connection that staged it. The row is
 * claimed in one statement before the tool runs, so of two
 * confirmations racing for one proposal exactly one executes.
 *
 * An AI app also sends back the action and summary it is confirming,
 * and both are matched against the row: a mismatch means the model is
 * confirming something other than what the person read.
 */
final class AIConfirmHandler extends AbstractAjaxHandler
{
    /** Mismatched readings after which a proposal is cancelled. */
    private const MISMATCHES_TO_CANCEL = 3;

    protected static function nonceAction(): string
    {
        return 'tssg_ai_confirm';
    }

    protected static function actions(): array
    {
        return ['tssg_ai_confirm' => 'handle'];
    }

    /** First words that confirm a pending action. */
    public const CONFIRM_WORDS = ['YES', 'CONFIRM'];

    /**
     * First words that cancel a pending action, per channel. Over
     * SMS, CANCEL is a carrier opt-out keyword that can block
     * messages to the sender's number, so only NO is safe there.
     */
    public static function cancelWords(string $channel): array
    {
        return $channel === AIPendingAction::CHANNEL_SMS
            ? ['NO']
            : ['NO', 'CANCEL'];
    }

    /** First alphabetic token of a body, uppercased. */
    public static function firstWord(string $body): string
    {
        return preg_match('/[A-Za-z]+/', $body, $m) ? strtoupper($m[0]) : '';
    }

    /** Web chip endpoint. decision is 'confirm' (default) or 'cancel'. */
    public static function handle(): array
    {
        $token    = self::requireString('token');
        $decision = self::optionalKey('decision', 'confirm');

        $envelope = self::resolve(
            get_current_user_id(),
            AIPendingAction::CHANNEL_WEB,
            $token,
            $decision
        );

        return self::contextualize(
            $envelope,
            self::optionalString('module'),
            self::optionalInt('record_id')
        );
    }

    /**
     * When the confirmed action changed the record on the user's
     * page, its link is dropped and the refresh flag raised so the
     * page reloads in place. The internal updated marker never leaves
     * the server.
     */
    public static function contextualize(array $envelope, string $module, int $recordId): array
    {
        $updated = $envelope['updated'] ?? null;
        unset($envelope['updated']);

        $envelope['refresh'] = AIResponse::matchesContext($updated, $module, $recordId);

        if ($envelope['refresh']) {
            $envelope['links'] = [];
        }

        return $envelope;
    }

    /**
     * The confirm and cancel core for every channel. Checks that the
     * row belongs to this user, channel and connection and has not
     * expired, then cancels it or runs it through the tool's
     * confirmed(). The row is gone on every final outcome. Returns
     * {message, links, confirmation, updated}.
     *
     * grantId binds an MCP proposal to the connection that staged it;
     * expect is the action and summary the caller says it is
     * confirming; logUsage false leaves the usage row to the caller.
     *
     * @param array{grantId?: int, expect?: array{action: string, summary: string}, logUsage?: bool} $opts
     * @throws AjaxException when the action is missing, foreign, expired or no longer runnable
     */
    public static function resolve(int $userId, string $channel, string $token, string $decision, array $opts = []): array
    {
        $unavailable = 'That confirmation is no longer available.';

        if (!preg_match('/^[A-Za-z0-9]{48}$/', $token)) {
            throw new AjaxException($unavailable);
        }

        $repo    = new AIPendingActionRepository();
        $pending = $repo->byToken($token);

        if (!$pending
            || !hash_equals((string) $pending->confirm_token, $token)
            || (int) $pending->user_id !== $userId
            || (string) $pending->channel !== $channel
            || ($channel === AIPendingAction::CHANNEL_MCP
                && (int) $pending->grant_id !== (int) ($opts['grantId'] ?? 0))
        ) {
            throw new AjaxException($unavailable);
        }

        if ($pending->isExpired()) {
            $repo->deleteRow($pending);
            throw new AjaxException('That confirmation has expired. Ask again to retry.');
        }

        if ($decision === 'cancel') {
            // Claimed in one statement like a confirmation, so a
            // cancel that loses the race to a confirmation is told
            // the action already ran.
            if (!$repo->claim($pending)) {
                throw new AjaxException($unavailable);
            }

            return [
                'message'      => 'Cancelled. Nothing was sent.',
                'links'        => [],
                'confirmation' => null,
                'updated'      => null,
            ];
        }

        // Fail closed: execution requires the channel's gate to be
        // open now, not only when the action was staged. The row is
        // left in place so the user can still cancel it or let it
        // expire.
        $denial = AiAccessGuard::channelDenial($userId, $channel);

        if ($denial !== null) {
            throw new AjaxException($denial);
        }

        if (!AIToolRegistry::channelAllows($channel, 'committed')) {
            $repo->claim($pending);
            throw new AjaxException('Sends and payments are switched off for this channel. Do this in the CRM.');
        }

        if (isset($opts['expect'])) {
            self::assertExpected($pending, $opts['expect'], $repo);
        }

        $toolClass = AIToolRegistry::get((string) $pending->tool_name);

        if ($toolClass === null || !is_subclass_of($toolClass, ConfirmableAiTool::class)) {
            $repo->claim($pending);
            throw new AjaxException('That action can no longer be completed.');
        }

        // Claimed before it runs; the loser of a race finds nothing
        // to claim.
        if (!$repo->claim($pending)) {
            throw new AjaxException($unavailable);
        }

        try {
            $result = (new $toolClass())->confirmed($pending->params(), $userId);
            AIToolRegistry::markUpdated((string) $pending->tool_name, $result);
        } catch (InvalidArgumentException $e) {
            // Re-validation refused: the record changed during the
            // wait. The row is already gone.
            throw new AjaxException($e->getMessage());
        } catch (Throwable $e) {
            Log::debug('[AIConfirmHandler] execute ' . $pending->tool_name . ' failed: ' . $e->getMessage());
            throw new AjaxException('That action could not be completed. Please try again.');
        }

        if ($opts['logUsage'] ?? true) {
            self::logUsage($userId, $channel);
        }

        return [
            'message'      => $result->message,
            'links'        => $result->links,
            'confirmation' => null,
            'updated'      => $result->updated,
        ];
    }

    /**
     * Refuses a confirmation that names a different action or summary
     * than the row holds. Both are compared in one normalised form,
     * since the app may have retyped the summary rather than passed
     * it through. Three mismatches cancel the proposal: a model that
     * cannot repeat what the person saw is not confirming it.
     *
     * @param array{action?: string, summary?: string} $expect
     */
    private static function assertExpected(AIPendingAction $pending, array $expect, AIPendingActionRepository $repo): void
    {
        $action  = self::comparable((string) ($expect['action'] ?? ''));
        $summary = self::comparable((string) ($expect['summary'] ?? ''));

        if (hash_equals(self::comparable((string) $pending->tool_name), $action)
            && hash_equals(self::comparable((string) $pending->summary), $summary)
        ) {
            return;
        }

        $key    = 'tssg_ai_confirm_miss_' . hash('sha256', (string) $pending->confirm_token);
        $misses = (int) get_transient($key) + 1;

        if ($misses >= self::MISMATCHES_TO_CANCEL) {
            delete_transient($key);
            $repo->claim($pending);

            throw new AjaxException(
                'The action or summary did not match the pending proposal three times, so it was cancelled. Nothing was sent. Ask again to retry.'
            );
        }

        set_transient($key, $misses, 10 * MINUTE_IN_SECONDS);

        throw new AjaxException(
            'The action or summary does not match the pending proposal. Pass action, summary and confirmation_token exactly as the proposal returned them.'
        );
    }

    /**
     * Quotes straightened, invisible characters removed, whitespace
     * collapsed.
     */
    private static function comparable(string $text): string
    {
        $text = str_replace(["\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}"], ["'", "'", '"', '"'], $text);
        $text = (string) preg_replace('/[\x00-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * No provider call was made, so the usage row carries no token
     * counts.
     */
    private static function logUsage(int $userId, string $channel): void
    {
        (new AIUsageLogEntry([
            'user_id'      => $userId,
            'channel'      => $channel,
            'prompt_chars' => 0,
            'tool_calls'   => 1,
            'created_at'   => current_time('mysql'),
        ]))->save();
    }
}
