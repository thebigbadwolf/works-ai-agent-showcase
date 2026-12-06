<?php
// src/AI/AIService.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI;

defined('ABSPATH') || exit;

use InvalidArgumentException;
use Throwable;
use TSSG\Works\AI\Contracts\AiProviderDriver;
use TSSG\Works\AI\Contracts\AiProviderResult;
use TSSG\Works\AI\Contracts\AiToolResult;
use TSSG\Works\AI\Drivers\ConnectorsDriver;
use TSSG\Works\AI\Drivers\DirectHttpDriver;
use TSSG\Works\Bootstrap\Access;
use TSSG\Works\Model\AIConversation;
use TSSG\Works\Model\AIUsageLogEntry;
use TSSG\Works\Repository\AIConversationRepository;
use TSSG\Works\Utils\Log;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Tools\DTO\FunctionCall;
use WordPress\AiClient\Tools\DTO\FunctionResponse;

/**
 * The request pipeline, the same for web and SMS. It gates the
 * request, builds the system prompt and the permission-filtered tool
 * catalog, drives the provider's function-calling loop, saves the
 * conversation compacted to the prompt, the final text and a tool
 * trace, and logs usage.
 *
 * Transport lives behind the AiProviderDriver seam; the loop,
 * compaction, trace and usage logging sit unchanged on top of
 * whichever driver the site's mode selects. Access and rate limits
 * are asked of AiAccessGuard, so a confirmed action is held to the
 * same conditions as a prompt. The model proposes; this class and the
 * tools enforce.
 *
 * Every turn writes a usage row, success or failure. A transient
 * provider error is retried once, then recorded with the provider's
 * full payload, and the interrupted turn is saved so the conversation
 * keeps its memory of it.
 *
 * The final text is stripped of URLs and link syntax: tools never hand
 * the model a URL, so any it writes is invented. Real links travel
 * separately and each surface renders them. A turn that stages a
 * committed action returns no text at all; the confirmation carries
 * the server-built summary, so the person decides once, on words taken
 * from the record rather than from the model.
 */
final class AIService
{
    private const MAX_TOOL_CALLS   = 8;
    private const BUDGET_SECONDS   = 45;
    private const RESET_MINUTES    = 30;
    private const WINDOW_TURNS_WEB = 10;
    private const WINDOW_TURNS_SMS = 6;

    /** Hydrated history is pruned oldest-first past this size. */
    private const HISTORY_CHAR_BUDGET = 24000;

    /** How many past turns' traces stay in the system prompt. */
    private const RECENT_ACTION_LINES = 6;

    /** Caps for one trace entry and the joined turn trace. */
    private const TRACE_ENTRY_MAX = 160;
    private const TRACE_MAX       = 600;

    /**
     * Pause before the single retry. A capacity refusal (429, 503) does
     * not clear in two seconds, so it waits longer.
     */
    private const RETRY_PAUSE_SECONDS = 2;
    private const RETRY_PAUSE_BUSY    = 6;

    /** Statuses that mean the provider is out of capacity. */
    private const BUSY_STATUSES = [429, 503];

    /**
     * Wall clock the turn must finish inside, as a unix timestamp. The
     * transport reads it, so a single slow call cannot outlive the
     * request and leave no usage row behind.
     */
    private static float $deadline = 0.0;

    /** Truncation caps for stored provider error detail. */
    private const ERROR_MESSAGE_MAX = 2000;
    private const ERROR_DATA_MAX    = 10000;

    /** HTTP statuses worth one retry. Unknown status also retries. */
    private const TRANSIENT_STATUSES = [408, 429, 500, 502, 503, 504, 529];

    /**
     * Tools whose arguments carry long-form text the model writes. When
     * one is cut off at the output cap, the turn is retried once at the
     * extended cap.
     */
    public const CONTENT_TOOLS = [
        'create_campaign_draft',
        'create_survey_draft',
        'create_notifier',
    ];

    /**
     * The channel of the turn being handled, so a committed tool,
     * whose execute() carries no channel, stages its pending action
     * against the right one. One handle() runs per request.
     */
    private static string $activeChannel = AIConversation::CHANNEL_WEB;

    /**
     * The MCP connection behind the call being handled, so a
     * committed tool stages its pending action, and an undo token is
     * minted, against that connection and no other. Zero on the web
     * and SMS channels.
     */
    private static int $activeGrantId = 0;

    /**
     * Per-turn accounting, reset at the top of handle(). Usage
     * accumulates inside prompt(), so every billed round trip counts,
     * including a retry whose first result is discarded. cachedTokens
     * is the share of inputTokens served from the providers' prompt
     * caches.
     */
    private int $providerCalls = 0;
    private int $inputTokens   = 0;
    private int $outputTokens  = 0;
    private int $cachedTokens  = 0;

    /** The model that actually ran, per the last successful call. */
    private string $lastModel = '';

    private ?AiProviderDriver $driver = null;

    public function handle(int $userId, string $channel, string $prompt, array $pageContext = []): AIResponse
    {
        self::$activeChannel = $channel;
        self::$activeGrantId = 0;

        $this->providerCalls = 0;
        $this->inputTokens   = 0;
        $this->outputTokens  = 0;
        $this->cachedTokens  = 0;
        $this->lastModel     = '';
        $this->driver        = null;

        if ($gate = $this->gate($userId)) {
            return $gate;
        }

        $conversation = $this->loadConversation($userId, $channel);
        $history      = $this->hydrate($conversation->messages());
        $recentActions = $this->recentActions($conversation->messages());

        $turnMessages = [
            new Message(MessageRoleEnum::user(), [new MessagePart($prompt)]),
        ];

        $segments       = AISystemPromptBuilder::buildSegments($userId, $channel, $pageContext, $recentActions);
        $systemStable   = $segments['stable'];
        $systemVolatile = $segments['volatile'];
        $declarations   = AIToolRegistry::declarationsFor($userId);

        $contextModule = (string) ($pageContext['module'] ?? '');
        $contextId     = (int) ($pageContext['record_id'] ?? 0);

        $links        = [];
        $confirmation = null;
        $undoToken    = null;
        $refresh      = false;
        $trace        = [];
        $outcomes     = [];
        $toolCalls    = 0;
        $finalText    = '';
        $nudged       = false;
        $retried      = false;
        $start        = microtime(true);
        $budget       = $this->budgetSeconds();

        self::$deadline = $start + $budget;

        while (true) {
            $result = $this->promptTurn($systemStable, $systemVolatile, $declarations, array_merge($history, $turnMessages));

            if (is_wp_error($result)
                && !$retried
                && $this->isTransient($result)
                && (microtime(true) - $start) < ($budget - 8)
            ) {
                $retried = true;
                $this->driver()->beforeRetry($result);
                sleep($this->retryPause($result));
                $result = $this->promptTurn($systemStable, $systemVolatile, $declarations, array_merge($history, $turnMessages));
            }

            if (is_wp_error($result)) {
                return $this->providerFailure(
                    $result,
                    $conversation,
                    $channel,
                    $userId,
                    $prompt,
                    $trace,
                    $toolCalls,
                    $start
                );
            }

            $modelMessage   = $result->message;
            $turnMessages[] = $modelMessage;

            $calls = $this->extractCalls($modelMessage);

            if (empty($calls) || $nudged) {
                $finalText = trim($result->text());
                break;
            }

            $responses = [];
            foreach ($calls as $call) {
                $toolCalls++;
                $outcome = $this->executeCall($call, $userId);
                $trace[] = $outcome['trace'];

                // A context tool is a lookup on the way to the
                // answer, not an answer, so its phrase is not relayed
                // to the user. The model still receives it and writes
                // its own prose.
                if ($outcome['confirmation'] === null
                    && empty($outcome['silent'])
                    && trim((string) ($outcome['message'] ?? '')) !== ''
                ) {
                    $outcomes[] = trim((string) $outcome['message']);
                }

                // A tool that updated the record the user is
                // looking at reads as a page refresh, not a link:
                // its own record link would point at the page they
                // are already on.
                $selfUpdate = AIResponse::matchesContext(
                    $outcome['updated'],
                    $contextModule,
                    $contextId
                );

                if ($selfUpdate) {
                    $refresh = true;
                } elseif (!empty($outcome['links'])) {
                    $links = array_merge($links, $outcome['links']);
                }

                if (!empty($outcome['confirmation'])) {
                    $confirmation = $outcome['confirmation'];
                }
                if (!empty($outcome['undoToken']) && $undoToken === null) {
                    $undoToken = $outcome['undoToken'];
                }

                $responses[] = new MessagePart(new FunctionResponse(
                    $call->getId(),
                    $call->getName(),
                    $outcome['payload']
                ));
            }

            $turnMessages[] = new Message(MessageRoleEnum::user(), $responses);

            // A staged committed action ends the turn. The
            // confirmation is built from the record, so another round
            // trip buys nothing, and stopping here keeps the model
            // from proposing more on the far side of a decision the
            // user has not made. The break sits after the loop over
            // calls, so a message holding several calls still runs
            // them all.
            if ($confirmation !== null) {
                break;
            }

            // Out of time means stop, not ask again: the nudge is
            // itself a provider call. The tool outcomes already say
            // what happened.
            if ((microtime(true) - $start) > $budget) {
                break;
            }

            if ($toolCalls >= self::MAX_TOOL_CALLS) {
                $turnMessages[] = new Message(MessageRoleEnum::user(), [new MessagePart(
                    'Stop here. In one short reply, summarize this request only: what completed and what remains. Do not recap earlier requests.'
                )]);
                $nudged = true;
            }
        }

        $finalText = $this->sanitizeModelText($finalText);

        // A staged committed action owns the confirmation surface.
        // Its summary is built from the record, and the model's prose
        // could only restate it, which reads as a second ask. History
        // keeps the summary, so a later turn remembers what was put
        // to the user.
        $staged = $confirmation !== null;

        // A staging turn keeps what already happened and drops only
        // the model's prose: the same turn can create a record and
        // propose the send that follows it.
        if ($staged) {
            $finalText = implode(' ', $outcomes);
        } elseif ($finalText === '') {
            $finalText = 'Done. Let me know if you need anything else.';
        }

        $this->persistTurn(
            $conversation,
            $channel,
            $prompt,
            $staged
                ? trim($finalText . ' ' . (string) ($confirmation['summary'] ?? ''))
                : $finalText,
            $trace
        );
        $this->logUsage($userId, $channel, $prompt, $toolCalls, $this->elapsedMs($start));

        // A refresh reloads the page, so an Undo chip would not
        // survive to be used; the token is dropped instead.
        return new AIResponse(
            $finalText,
            $this->dedupeLinks($links),
            $confirmation,
            $refresh ? null : $undoToken,
            $refresh
        );
    }

    /** Clear the user's conversation for a channel (New Chat). */
    public function reset(int $userId, string $channel): void
    {
        $conversation = (new AIConversationRepository())->forUserChannel($userId, $channel);

        if ($conversation !== null) {
            $conversation->setMessages([]);
            $conversation->last_active = current_time('mysql');
            $conversation->save();
        }
    }

    /** For tools whose execute() carries no channel. Defaults to web. */
    public static function activeChannel(): string
    {
        return self::$activeChannel;
    }

    /** The connection behind the call being handled; zero outside AI apps. */
    public static function activeGrantId(): int
    {
        return self::$activeGrantId;
    }

    /**
     * Runs $run with the active channel, and for an AI app its grant,
     * set, then restores the previous values. Used where tools run
     * without a turn: an app's tool call, its confirmation, its undo.
     */
    public static function withChannel(string $channel, callable $run, int $grantId = 0): mixed
    {
        if (!in_array($channel, AIConversation::CHANNELS, true)) {
            throw new InvalidArgumentException('Unknown channel: ' . $channel);
        }

        [$prevChannel, $prevGrant] = [self::$activeChannel, self::$activeGrantId];
        [self::$activeChannel, self::$activeGrantId] = [$channel, $grantId];

        try {
            return $run();
        } finally {
            [self::$activeChannel, self::$activeGrantId] = [$prevChannel, $prevGrant];
        }
    }

    // -- Drivers

    /**
     * Whether the configured provider can take a call, decided
     * locally: keys mode checks that the stored key decrypts,
     * connectors mode runs the AI Client's capability probe.
     */
    public static function providerReady(): bool
    {
        return self::driverForMode(AISettings::providerMode())->ready();
    }

    private function driver(): AiProviderDriver
    {
        return $this->driver ??= self::driverForMode(AISettings::providerMode());
    }

    /**
     * A fresh driver for a call outside the pipeline, under the same
     * transport and readiness rules a turn has.
     */
    public static function driverFor(): AiProviderDriver
    {
        return self::driverForMode(AISettings::providerMode());
    }

    private static function driverForMode(string $mode): AiProviderDriver
    {
        return match ($mode) {
            AISettings::MODE_KEYS => new DirectHttpDriver(DirectHttpDriver::MODE_KEYS),
            default               => new ConnectorsDriver(),
        };
    }

    /**
     * Setup guidance for the mode that failed readiness. A Works
     * Admin is sent to the settings tab that holds the key, anyone
     * else to a Works Admin. No provider is named, because none may
     * have been chosen.
     */
    public static function notConfiguredMessage(string $mode): string
    {
        $admin = Access::can(Access::CAP_ADMIN);

        if ($mode === AISettings::MODE_KEYS) {
            return $admin
                ? "AI is not configured. Add an AI provider's API key under Settings, then AI."
                : 'AI is not set up on this site yet. A Works Admin can set it up under Settings, then AI.';
        }

        return 'AI is not configured. This feature needs WordPress 7.0 or newer with an AI provider connected under Settings, then Connectors.';
    }

    // -- Gates

    /**
     * Null when clear to proceed. The checks live in AiAccessGuard,
     * because the confirm handler needs the same answers without a
     * turn.
     */
    private function gate(int $userId): ?AIResponse
    {
        $denial = AiAccessGuard::promptDenial($userId);

        return $denial !== null ? new AIResponse($denial) : null;
    }

    /**
     * Wall clock budget for the tool loop: 45 seconds, lowered
     * when the host allows less execution time.
     */
    private function budgetSeconds(): int
    {
        $max = (int) ini_get('max_execution_time');

        if ($max <= 0) {
            return self::BUDGET_SECONDS;
        }

        return max(15, min(self::BUDGET_SECONDS, $max - 5));
    }

    // -- Provider

    /**
     * One provider turn with a truncation retry. When the output is
     * cut at the standard cap while the model is writing a long-form
     * tool call, its arguments may be incomplete, so the turn is
     * re-issued once at the extended cap. Both round trips count
     * toward usage.
     *
     * @param Message[] $messages
     * @return AiProviderResult|\WP_Error
     */
    private function promptTurn(string $systemStable, string $systemVolatile, array $declarations, array $messages)
    {
        $result = $this->prompt($systemStable, $systemVolatile, $declarations, $messages, AISettings::MAX_OUTPUT_TOKENS);

        if (is_wp_error($result)) {
            return $result;
        }

        if ($result->outputTokens >= AISettings::MAX_OUTPUT_TOKENS
            && $this->hasContentGeneratingCall($result->message)
        ) {
            $retry = $this->prompt($systemStable, $systemVolatile, $declarations, $messages, AISettings::EXTENDED_OUTPUT_TOKENS);

            if (!is_wp_error($retry)) {
                return $retry;
            }
        }

        return $result;
    }

    /**
     * One driver call. Messages carry the full history plus this
     * turn; the system prompt and declarations are never stored.
     * Usage is accumulated here, so a result later replaced by a
     * retry still counts what it billed.
     *
     * @param Message[] $messages
     * @return AiProviderResult|\WP_Error
     */
    private function prompt(string $systemStable, string $systemVolatile, array $declarations, array $messages, int $maxTokens)
    {
        $result = $this->driver()->prompt(
            $systemStable,
            $systemVolatile,
            $messages,
            $declarations,
            $maxTokens,
            AISettings::preferredModel()
        );

        if (is_wp_error($result)) {
            $this->providerCalls++;

            return $result;
        }

        $this->providerCalls += $result->calls;
        $this->inputTokens   += $result->inputTokens;
        $this->outputTokens  += $result->outputTokens;
        $this->cachedTokens  += $result->cachedTokens;

        if ($result->model !== '') {
            $this->lastModel = $result->model;
        }

        return $result;
    }

    /**
     * Seconds a provider call may take, from what is left of the
     * turn's budget. Floored so a nearly spent budget still makes
     * an attempt worth making rather than a guaranteed timeout.
     */
    public static function remainingSeconds(int $floor = 10, int $ceiling = 60): int
    {
        if (self::$deadline <= 0.0) {
            return $ceiling;
        }

        return (int) max($floor, min($ceiling, ceil(self::$deadline - microtime(true))));
    }

    private function retryPause(\WP_Error $error): int
    {
        $status = $this->httpStatusFrom($error->get_error_data());

        return in_array($status, self::BUSY_STATUSES, true)
            ? self::RETRY_PAUSE_BUSY
            : self::RETRY_PAUSE_SECONDS;
    }

    /** @return FunctionCall[] */
    private function extractCalls(Message $message): array
    {
        $calls = [];

        foreach ($message->getParts() as $part) {
            $call = $part->getFunctionCall();
            if ($call !== null) {
                $calls[] = $call;
            }
        }

        return $calls;
    }

    /** Whether a message proposes a long-form content tool call. */
    private function hasContentGeneratingCall(Message $message): bool
    {
        foreach ($this->extractCalls($message) as $call) {
            if (in_array((string) $call->getName(), self::CONTENT_TOOLS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validates and runs one proposed call through the registry. An
     * expected refusal goes back to the model as its message; an
     * unexpected failure is logged and the model gets a generic
     * error, so nothing silently vanishes.
     *
     * @return array{payload: array, trace: string, links: array, confirmation: ?array, undoToken: ?string, updated: ?array}
     */
    private function executeCall(FunctionCall $call, int $userId): array
    {
        $name      = (string) $call->getName();
        $toolClass = AIToolRegistry::get($name);

        if ($toolClass !== null
            && !AIToolRegistry::channelAllows(self::$activeChannel, $toolClass::safetyClass())
        ) {
            return $this->failedCall(
                $name,
                'Sends and payments are switched off for this channel. Tell the user to do it from the CRM.'
            );
        }

        if ($toolClass === null) {
            return $this->failedCall($name, 'Unknown tool: ' . $name);
        }

        $args = $call->getArgs();

        try {
            $result = (new $toolClass())->execute(is_array($args) ? $args : [], $userId);

            return [
                'payload'      => $result->toModelPayload(),
                'message'      => $result->message,
                'silent'       => $toolClass::safetyClass() === 'context',
                'trace'        => $this->traceEntry($name, $result),
                'links'        => $result->links,
                'confirmation' => $result->confirmation,
                'undoToken'    => $result->undoToken,
                'updated'      => $result->updated,
            ];
        } catch (InvalidArgumentException $e) {
            return $this->failedCall($name, $e->getMessage());
        } catch (Throwable $e) {
            Log::debug('[AIService] tool ' . $name . ' failed: ' . get_class($e) . ': ' . $e->getMessage());

            return $this->failedCall($name, 'The tool failed. Tell the user and suggest trying again.');
        }
    }

    /** A tool outcome that carries only an error for the model. */
    private function failedCall(string $name, string $message): array
    {
        return [
            'payload'      => ['error' => $message],
            'message'      => '',
            'silent'       => true,
            'trace'        => $this->clip($name . ' -> error: ' . $message, self::TRACE_ENTRY_MAX),
            'links'        => [],
            'confirmation' => null,
            'undoToken'    => null,
            'updated'      => null,
        ];
    }

    // -- Response shaping

    /**
     * Tools never hand the model a URL, so any URL or link syntax in
     * its prose is invented. Markdown links collapse to their label;
     * empty bracket pairs and bare URLs are removed. Stripping here
     * covers every channel and keeps saved history clean.
     */
    private function sanitizeModelText(string $text): string
    {
        // A trace line is never the model's to write. A provider that
        // learned the shape elsewhere would leak internals into a
        // reply, which on SMS is the whole message.
        $text = (string) preg_replace('/\[tools:[^\]]*\]/i', '', $text);

        $text = (string) preg_replace('/\[([^\]\n]*)\]\(([^)\n]*)\)/', '$1', $text);
        $text = (string) preg_replace('/\(\s*\)\s*\[\s*\]|\[\s*\]\s*\(\s*\)/', '', $text);

        // A bracketed label with no URL after it is a button the
        // model drew because it wanted one. Anchored on a capital,
        // because WordPress shortcode tags are lowercase and a
        // shortcode can be a real answer.
        $text = (string) preg_replace('/\[[A-Z][^\]\n]{0,58}\]/', '', $text);
        $text = (string) preg_replace('~https?://[^\s)\]]+~i', '', $text);

        $text = (string) preg_replace('/[ \t]{2,}/', ' ', $text);
        $text = (string) preg_replace('/ +(\n)/', '$1', $text);
        $text = (string) preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }

    /**
     * Links deduped by URL, first label wins: a create followed by a
     * detail read of the same record yields the same destination twice.
     */
    private function dedupeLinks(array $links): array
    {
        $seen    = [];
        $out     = [];
        $byLabel = [];

        foreach ($links as $link) {
            $url = trim((string) ($link['url'] ?? ''));

            $label = trim((string) ($link['label'] ?? ''));

            if ($url === '' || isset($seen[$url])) {
                continue;
            }

            // Two queries in one turn give two result pages under one
            // label, and two identical lines say nothing about which
            // is which. The later one answers the later question.
            if ($label !== '' && isset($byLabel[$label])) {
                $out[$byLabel[$label]] = $link;
                $seen[$url] = true;
                continue;
            }

            $seen[$url] = true;
            $out[]      = $link;

            if ($label !== '') {
                $byLabel[$label] = array_key_last($out);
            }
        }

        return $out;
    }

    // -- Turn trace

    /**
     * A staged committed action is marked as staged, so the trace never
     * reads as an executed send.
     */
    private function traceEntry(string $name, AiToolResult $result): string
    {
        $entry = $name
            . ($result->confirmation !== null ? ' (staged)' : '')
            . ' -> ' . $result->message;

        if ($result->ids !== []) {
            $entry .= ' ids ' . implode(',', array_map('intval', array_slice($result->ids, 0, 10)));
        }

        return $this->clip($entry, self::TRACE_ENTRY_MAX);
    }

    /**
     * The turn's tool activity as one bounded line: each tool's name,
     * its server-written phrase and the ids it disclosed. It stands
     * in for the raw arguments and payloads in saved history, so a
     * later turn can chain on a record id without re-sending payloads
     * on every call.
     */
    private function traceLine(array $trace): string
    {
        $entries = array_values(array_filter(
            array_map('trim', array_map('strval', $trace)),
            static fn (string $entry) => $entry !== ''
        ));

        if ($entries === []) {
            return '';
        }

        return '[tools: ' . $this->clip(implode(' | ', $entries), self::TRACE_MAX) . ']';
    }

    /** Bounded string; WP supplies mb_* fallbacks when absent. */
    private function clip(string $text, int $max): string
    {
        return mb_strlen($text) <= $max
            ? $text
            : mb_substr($text, 0, $max - 3) . '...';
    }

    // -- Provider failure

    /**
     * A provider error ends the turn, never the conversation. The
     * failure is written to the usage log first, before anything else
     * that could still fail, because that row is the evidence a site
     * owner needs against their own provider. The turn so far is then
     * saved with a short note, so the next prompt remembers what was
     * asked and which tools completed.
     *
     * @param string[] $trace
     */
    private function providerFailure(
        \WP_Error $error,
        AIConversation $conversation,
        string $channel,
        int $userId,
        string $prompt,
        array $trace,
        int $toolCalls,
        float $start
    ): AIResponse {
        $code    = (string) $error->get_error_code();
        $message = (string) $error->get_error_message();
        $data    = $this->encodeErrorData($error->get_error_data());
        $status  = $this->httpStatusFrom($error->get_error_data());

        Log::debug('[AIService] provider error: ' . $code . ' ' . $message);

        $this->logUsage($userId, $channel, $prompt, $toolCalls, $this->elapsedMs($start), [
            'code'    => $code,
            'message' => substr($message, 0, self::ERROR_MESSAGE_MAX),
            'data'    => $data,
        ]);

        try {
            $this->persistTurn(
                $conversation,
                $channel,
                $prompt,
                'A provider error ended this turn before a reply. Tool calls in the trace, if any, still completed.',
                $trace
            );
        } catch (Throwable $e) {
            Log::debug('[AIService] failed to persist interrupted turn: ' . $e->getMessage());
        }

        $isAdmin = user_can($userId, Access::CAP_ADMIN) || user_can($userId, 'manage_options');

        return new AIResponse(
            $this->humanError($status)
            . ($isAdmin ? ' The full response is on the Logs AI tab.' : '')
        );
    }

    /**
     * What went wrong, said the way a person would say it. The person
     * wants to know whether to wait or to go and fix something; the
     * code, message and payload are all on the log row.
     */
    private function humanError(?int $status): string
    {
        if ($status === 429 || $status === 503) {
            return 'The AI service is busy right now. This usually clears in a minute or two, so try again shortly.';
        }

        if ($status !== null && $status >= 500) {
            return 'The AI service had a problem on its end. Nothing was changed. Try again in a moment.';
        }

        if ($status === 401 || $status === 403) {
            return 'The AI service refused the request as unauthorized. Check the provider settings under Settings, then AI.';
        }

        if ($status === null) {
            return 'The AI service could not be reached. That is usually a network hiccup, so try again in a moment.';
        }

        return 'The AI service could not complete that request. Nothing was changed, so it is safe to try again.';
    }

    /**
     * Whether a provider error is worth the single retry: a
     * transient HTTP status, or no status at all (network faults
     * and client-side transport errors carry none).
     */
    private function isTransient(\WP_Error $error): bool
    {
        $status = $this->httpStatusFrom($error->get_error_data());

        return $status === null || in_array($status, self::TRANSIENT_STATUSES, true);
    }

    /** Best-effort HTTP status from a WP_Error data payload. */
    private function httpStatusFrom(mixed $data): ?int
    {
        if (!is_array($data)) {
            return null;
        }

        foreach (['status', 'code', 'response_code'] as $key) {
            if (isset($data[$key]) && is_numeric($data[$key])) {
                $status = (int) $data[$key];

                if ($status >= 100 && $status <= 599) {
                    return $status;
                }
            }
        }

        if (isset($data['response']['code']) && is_numeric($data['response']['code'])) {
            $status = (int) $data['response']['code'];

            if ($status >= 100 && $status <= 599) {
                return $status;
            }
        }

        return null;
    }

    /** Error payload as truncated JSON, or null when empty. */
    private function encodeErrorData(mixed $data): ?string
    {
        if ($data === null || $data === '' || $data === []) {
            return null;
        }

        $encoded = wp_json_encode($data);

        if ($encoded === false) {
            $encoded = print_r($data, true);
        }

        return substr($encoded, 0, self::ERROR_DATA_MAX);
    }

    private function elapsedMs(float $start): int
    {
        return (int) round((microtime(true) - $start) * 1000);
    }

    // -- Conversation

    /**
     * The user's conversation for the channel, created when absent,
     * with the inactivity reset applied: every channel resets after
     * 30 minutes idle, and SMS also starts fresh each local day.
     */
    private function loadConversation(int $userId, string $channel): AIConversation
    {
        $conversation = (new AIConversationRepository())->forUserChannel($userId, $channel);

        if ($conversation === null) {
            $conversation = new AIConversation([
                'user_id'    => $userId,
                'channel'    => $channel,
                'created_at' => current_time('mysql'),
            ]);
        }

        // last_active is site-local (current_time), so both cutoffs
        // are built in the same frame and compared lexically.
        $lastActive = (string) ($conversation->last_active ?? '');

        if ($lastActive !== '' && $this->conversationStale($lastActive, $channel)) {
            $conversation->setMessages([]);
        }

        return $conversation;
    }

    /** Whether last_active predates the channel's reset boundary. */
    private function conversationStale(string $lastActive, string $channel): bool
    {
        if ($lastActive < wp_date('Y-m-d H:i:s', time() - (self::RESET_MINUTES * 60))) {
            return true;
        }

        return $channel === AIConversation::CHANNEL_SMS
            && $lastActive < wp_date('Y-m-d 00:00:00');
    }

    /**
     * Stored turns to Message objects within a character budget: the
     * newest turns are kept and the oldest dropped past the cap, and
     * the most recent turn always rides. A row that fails to hydrate
     * resets the history rather than poisoning every later prompt.
     *
     * @return Message[]
     */
    /**
     * The stored turns this build can read: two messages and a trace.
     * A turn of any other shape is an older format whose trace sits
     * inside the model's text, and replaying it would feed back the
     * narration the split exists to stop, so it is dropped.
     *
     * @return array<int, array{0: array, 1: array, 2: string}>
     */
    private function readableTurns(array $turns): array
    {
        return array_values(array_filter(
            $turns,
            static fn ($turn) => count((array) $turn) === 3
        ));
    }

    /**
     * Trace lines from the stored turns, oldest first, bounded to the
     * most recent few. They carry the ids and phrases a follow-up
     * chains on, such as "send it" or "add a line to that one".
     *
     * @return string[]
     */
    private function recentActions(array $turns): array
    {
        $lines = [];

        foreach ($this->readableTurns($turns) as $turn) {
            if (trim($turn[2]) !== '') {
                $lines[] = trim($turn[2]);
            }
        }

        return array_slice($lines, -self::RECENT_ACTION_LINES);
    }

    private function hydrate(array $turns): array
    {
        try {
            $kept  = [];
            $total = 0;

            foreach (array_reverse($this->readableTurns($turns)) as $turn) {
                $length = strlen((string) wp_json_encode($turn));

                if ($kept !== [] && ($total + $length) > self::HISTORY_CHAR_BUDGET) {
                    break;
                }

                $total  += $length;
                $kept[] = $turn;
            }

            $messages = [];

            // Elements 0 and 1 are the turn's two messages. The
            // third is its trace, which the system prompt carries
            // and the transcript must not.
            foreach (array_reverse($kept) as $turn) {
                foreach ([$turn[0], $turn[1]] as $messageArray) {
                    $messages[] = Message::fromArray($messageArray);
                }
            }

            return $messages;
        } catch (Throwable $e) {
            Log::debug('[AIService] conversation hydrate failed, resetting: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Saves the finished turn at its durable minimum: the user's
     * prompt, the final model text and the tool trace. Call
     * arguments, payloads and thought blocks never re-enter the
     * context window; anything needed verbatim later is one context
     * tool call away.
     *
     * @param string[] $trace
     */
    private function persistTurn(
        AIConversation $conversation,
        string $channel,
        string $prompt,
        string $finalText,
        array $trace
    ): void {
        $turns   = $this->readableTurns($conversation->messages());
        $turn    = [
            (new Message(MessageRoleEnum::user(), [new MessagePart($prompt)]))->toArray(),
            (new Message(MessageRoleEnum::model(), [new MessagePart($finalText)]))->toArray(),
        ];

        // The trace is a third element, outside both messages. Text
        // stored on the model's turn is replayed as something the
        // assistant said, and a trace there taught it to narrate tool
        // calls instead of making them. Kept beside the turn, it
        // reaches the model as a recorded fact in the system prompt.
        // It is written even when empty, so every stored turn has the
        // same shape.
        $turn[]  = $this->traceLine($trace);
        $turns[] = $turn;

        $window = $channel === AIConversation::CHANNEL_SMS
            ? self::WINDOW_TURNS_SMS
            : self::WINDOW_TURNS_WEB;

        $conversation->setMessages(array_slice($turns, -$window));
        $conversation->last_active = current_time('mysql');
        $conversation->updated_at  = current_time('mysql');
        $conversation->save();
    }

    /**
     * One row per turn. Success rows carry status ok; failure rows
     * carry the provider's code, message and raw payload. Token
     * totals and the call count come from the per-turn accumulators,
     * including cached_tokens, which separates what a turn read from
     * what it billed.
     *
     * @param array{code?: string, message?: string, data?: ?string} $error
     */
    private function logUsage(
        int $userId,
        string $channel,
        string $prompt,
        int $toolCalls,
        int $durationMs,
        array $error = []
    ): void {
        $model = $this->lastModel !== '' ? $this->lastModel : AISettings::preferredModel();

        $entry = new AIUsageLogEntry([
            'user_id'        => $userId,
            'channel'        => $channel,
            'prompt_chars'   => strlen($prompt),
            'tool_calls'     => $toolCalls,
            'provider_calls' => $this->providerCalls,
            'input_tokens'   => $this->inputTokens,
            'cached_tokens'  => $this->cachedTokens,
            'output_tokens'  => $this->outputTokens,
            'status'         => $error === [] ? AIUsageLogEntry::STATUS_OK : AIUsageLogEntry::STATUS_ERROR,
            'error_code'     => $error['code'] ?? null,
            'error_message'  => $error['message'] ?? null,
            'error_data'     => $error['data'] ?? null,
            'model'          => $model !== '' ? $model : null,
            'duration_ms'    => $durationMs,
            'created_at'     => current_time('mysql'),
        ]);

        $entry->save();
    }
}
