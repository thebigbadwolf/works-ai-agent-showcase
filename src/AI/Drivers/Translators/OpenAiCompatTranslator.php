<?php
// src/AI/Drivers/Translators/OpenAiCompatTranslator.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Drivers\Translators;

defined('ABSPATH') || exit;

use RuntimeException;
use TSSG\Works\AI\Attachment;
use TSSG\Works\AI\Contracts\AiProviderResult;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Tools\DTO\FunctionCall;

/**
 * The OpenAI chat-completions dialect, spoken as-is by OpenAI, Groq
 * and xAI. One class, built per provider with its endpoint path, slug,
 * label and an optional reasoning effort.
 *
 * Function call arguments serialize as a JSON string, not an object.
 * One internal message holding several function responses fans out
 * to that many role "tool" messages, each with its tool_call_id. The
 * output cap rides max_completion_tokens. Prefix caching is automatic
 * on these providers, so byte-stable serialization is all it needs.
 *
 * Output is metered as total_tokens minus prompt_tokens. Reasoning
 * models disagree on where thinking tokens are reported, and the
 * difference counts them the same way everywhere. The reasoning
 * effort is pinned only for models whose default would spend the
 * output cap on thinking.
 */
final class OpenAiCompatTranslator implements ProviderTranslator
{
    public function __construct(
        private string $endpointPath,
        private string $providerSlug,
        private string $providerLabel,
        private ?string $reasoningEffort = null,
    ) {
    }

    public function path(string $model): string
    {
        return $this->endpointPath;
    }

    public function request(
        string $systemStable,
        string $systemVolatile,
        array $messages,
        array $declarations,
        int $maxTokens,
        string $model,
        array $attachments = []
    ): array {
        $system = $systemVolatile === ''
            ? $systemStable
            : $systemStable . "\n\n" . $systemVolatile;

        $body = [
            'model'                 => $model,
            'max_completion_tokens' => $maxTokens,
            'messages'              => array_merge(
                [['role' => 'system', 'content' => $system]],
                $this->attach($this->messages($messages), $attachments)
            ),
            'tools'                 => $this->tools($declarations),
        ];

        if ($this->reasoningEffort !== null) {
            $body['reasoning_effort'] = $this->reasoningEffort;
        }

        return $body;
    }

    public function result(array $body, string $model): AiProviderResult
    {
        $choice = $body['choices'][0]['message'] ?? null;

        if (!is_array($choice)) {
            throw new RuntimeException($this->providerLabel . ' response carried no message choice.');
        }

        $parts = [];

        $text = $choice['content'] ?? null;
        if (is_string($text) && $text !== '') {
            $parts[] = new MessagePart($text);
        }

        foreach ((array) ($choice['tool_calls'] ?? []) as $call) {
            $arguments = json_decode((string) ($call['function']['arguments'] ?? ''), true);

            $parts[] = new MessagePart(new FunctionCall(
                (string) ($call['id'] ?? ''),
                (string) ($call['function']['name'] ?? ''),
                is_array($arguments) ? $arguments : []
            ));
        }

        $usage  = (array) ($body['usage'] ?? []);
        $prompt = (int) ($usage['prompt_tokens'] ?? 0);

        $output = isset($usage['total_tokens'])
            ? max(0, (int) $usage['total_tokens'] - $prompt)
            : (int) ($usage['completion_tokens'] ?? 0);

        // prompt_tokens is the whole prompt on this dialect, so the
        // cached count is a share of it.
        $details = (array) ($usage['prompt_tokens_details'] ?? []);

        return new AiProviderResult(
            new Message(MessageRoleEnum::model(), $parts),
            $prompt,
            $output,
            (string) ($body['model'] ?? $model),
            cachedTokens: (int) ($details['cached_tokens'] ?? 0)
        );
    }

    public function error(int $status, ?array $body): \WP_Error
    {
        $error = (array) ($body['error'] ?? []);
        $code  = $error['code'] ?? $error['type'] ?? ($this->providerSlug . '_error');

        return new \WP_Error(
            (string) $code,
            (string) ($error['message'] ?? $this->providerLabel . ' returned HTTP ' . $status . '.'),
            ['status' => $status, 'error' => $body]
        );
    }

    private function tools(array $declarations): array
    {
        $tools = [];

        foreach ($declarations as $declaration) {
            $tools[] = [
                'type'     => 'function',
                'function' => [
                    'name'        => $declaration->getName(),
                    'description' => $declaration->getDescription(),
                    'parameters'  => $declaration->getParameters()
                        ?? ['type' => 'object', 'properties' => new \stdClass()],
                ],
            ];
        }

        return $tools;
    }

    /**
     * @param Message[] $messages
     */
    private function messages(array $messages): array
    {
        $out = [];

        foreach ($messages as $message) {
            if ($message->getRole()->value === 'model') {
                $mapped = $this->assistantMessage($message);
                if ($mapped !== null) {
                    $out[] = $mapped;
                }
                continue;
            }

            // Function responses fan out to role tool; plain text
            // stays role user.
            $texts = [];

            foreach ($message->getParts() as $part) {
                $response = $part->getFunctionResponse();

                if ($response !== null) {
                    $out[] = [
                        'role'         => 'tool',
                        'tool_call_id' => (string) $response->getId(),
                        'content'      => (string) wp_json_encode($response->getResponse()),
                    ];
                    continue;
                }

                $text = $part->getText();
                if (is_string($text) && trim($text) !== '') {
                    $texts[] = $text;
                }
            }

            if ($texts !== []) {
                $out[] = ['role' => 'user', 'content' => implode("\n", $texts)];
            }
        }

        return $out;
    }

    /**
     * Images ride the last user message as data-URI image parts and a
     * PDF as a file part, after its text, which turns the message's
     * content from a string into a parts array. A conversation that
     * ends on the assistant gains a user message to carry them.
     *
     * @param Attachment[] $attachments
     */
    private function attach(array $messages, array $attachments): array
    {
        if ($attachments === []) {
            return $messages;
        }

        $parts = [];

        foreach ($attachments as $index => $attachment) {
            $parts[] = $attachment->isPdf()
                ? ['type' => 'file', 'file' => [
                    'filename'  => 'attachment-' . ($index + 1) . '.pdf',
                    'file_data' => $attachment->dataUri(),
                ]]
                : ['type' => 'image_url', 'image_url' => ['url' => $attachment->dataUri()]];
        }

        $last = count($messages) - 1;

        if ($last < 0 || $messages[$last]['role'] !== 'user') {
            $messages[] = ['role' => 'user', 'content' => $parts];

            return $messages;
        }

        $text = (string) $messages[$last]['content'];

        $messages[$last]['content'] = array_merge(
            $text !== '' ? [['type' => 'text', 'text' => $text]] : [],
            $parts
        );

        return $messages;
    }

    private function assistantMessage(Message $message): ?array
    {
        $texts = [];
        $calls = [];

        foreach ($message->getParts() as $part) {
            if ($part->getChannel()->isThought()) {
                continue;
            }

            $call = $part->getFunctionCall();
            if ($call !== null) {
                $args    = (array) $call->getArgs();
                $calls[] = [
                    'id'       => (string) $call->getId(),
                    'type'     => 'function',
                    'function' => [
                        'name'      => (string) $call->getName(),
                        'arguments' => (string) wp_json_encode($args === [] ? new \stdClass() : $args),
                    ],
                ];
                continue;
            }

            $text = $part->getText();
            if (is_string($text) && trim($text) !== '') {
                $texts[] = $text;
            }
        }

        if ($texts === [] && $calls === []) {
            return null;
        }

        $mapped = [
            'role'    => 'assistant',
            'content' => $texts === [] ? null : implode("\n", $texts),
        ];

        if ($calls !== []) {
            $mapped['tool_calls'] = $calls;
        }

        return $mapped;
    }
}
