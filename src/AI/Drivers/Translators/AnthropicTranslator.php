<?php
// src/AI/Drivers/Translators/AnthropicTranslator.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Drivers\Translators;

defined('ABSPATH') || exit;

use RuntimeException;
use TSSG\Works\AI\Attachment;
use TSSG\Works\AI\Contracts\AiProviderResult;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Tools\DTO\FunctionCall;

/**
 * Anthropic Messages API dialect. Roles map user and model to user and
 * assistant. A function call becomes a tool_use block with its id kept
 * verbatim, and one internal message holding several function
 * responses becomes that many tool_result blocks in one user message.
 *
 * Three cache_control breakpoints follow Anthropic's prefix order of
 * tools, system, messages: the last tool caches the whole catalog, the
 * stable system block caches everything static per site, and a moving
 * breakpoint on the last block lets each round trip in the tool loop
 * read the previous one's whole prefix from cache.
 */
final class AnthropicTranslator implements ProviderTranslator
{
    private const CACHE = ['type' => 'ephemeral'];

    public function path(string $model): string
    {
        return 'v1/messages';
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
        $body = [
            'model'      => $model,
            'max_tokens' => $maxTokens,
            'system'     => $this->system($systemStable, $systemVolatile),
            'tools'      => $this->tools($declarations),
            'messages'   => $this->attach($this->messages($messages), $attachments),
        ];

        // Moving breakpoint: the next round trip in the loop reads this
        // request's whole prefix from cache.
        $lastMessage = count($body['messages']) - 1;
        if ($lastMessage >= 0) {
            $lastBlock = count($body['messages'][$lastMessage]['content']) - 1;
            $body['messages'][$lastMessage]['content'][$lastBlock]['cache_control'] = self::CACHE;
        }

        return $body;
    }

    public function result(array $body, string $model): AiProviderResult
    {
        if (!isset($body['content']) || !is_array($body['content'])) {
            throw new RuntimeException('Anthropic response carried no content.');
        }

        $parts = [];

        foreach ($body['content'] as $block) {
            $type = $block['type'] ?? '';

            if ($type === 'text' && ($block['text'] ?? '') !== '') {
                $parts[] = new MessagePart((string) $block['text']);
            } elseif ($type === 'tool_use') {
                $parts[] = new MessagePart(new FunctionCall(
                    (string) ($block['id'] ?? ''),
                    (string) ($block['name'] ?? ''),
                    (array) ($block['input'] ?? [])
                ));
            }
        }

        $usage = (array) ($body['usage'] ?? []);

        // Anthropic reports fresh input, cache writes and cache reads
        // as three counters, and the prompt is their sum. Only a read
        // is a discount; a write bills above list price, so it counts
        // as input and never as cached.
        $cached = (int) ($usage['cache_read_input_tokens'] ?? 0);

        $input = (int) ($usage['input_tokens'] ?? 0)
            + (int) ($usage['cache_creation_input_tokens'] ?? 0)
            + $cached;

        return new AiProviderResult(
            new Message(MessageRoleEnum::model(), $parts),
            $input,
            (int) ($usage['output_tokens'] ?? 0),
            (string) ($body['model'] ?? $model),
            cachedTokens: $cached
        );
    }

    public function error(int $status, ?array $body): \WP_Error
    {
        $error = (array) ($body['error'] ?? []);

        return new \WP_Error(
            (string) ($error['type'] ?? 'anthropic_error'),
            (string) ($error['message'] ?? 'Anthropic returned HTTP ' . $status . '.'),
            ['status' => $status, 'error' => $body]
        );
    }

    /**
     * Stable block first with its breakpoint, then the volatile tail,
     * so page context and the timestamp never invalidate the cached
     * prefix.
     */
    private function system(string $stable, string $volatile): array
    {
        $system = [[
            'type'          => 'text',
            'text'          => $stable,
            'cache_control' => self::CACHE,
        ]];

        if ($volatile !== '') {
            $system[] = ['type' => 'text', 'text' => $volatile];
        }

        return $system;
    }

    private function tools(array $declarations): array
    {
        $tools = [];

        foreach ($declarations as $declaration) {
            $tools[] = [
                'name'         => $declaration->getName(),
                'description'  => $declaration->getDescription(),
                'input_schema' => $declaration->getParameters() ?? ['type' => 'object'],
            ];
        }

        $last = count($tools) - 1;
        if ($last >= 0) {
            $tools[$last]['cache_control'] = self::CACHE;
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
            $content = [];

            foreach ($message->getParts() as $part) {
                $content = array_merge($content, $this->blocks($part));
            }

            if ($content === []) {
                continue;
            }

            $out[] = [
                'role'    => $message->getRole()->value === 'model' ? 'assistant' : 'user',
                'content' => $content,
            ];
        }

        return $out;
    }

    /**
     * Images and documents ride the last user message ahead of its
     * text, where Anthropic reads them best. A conversation that ends
     * on the assistant gains a user message to carry them.
     *
     * @param Attachment[] $attachments
     */
    private function attach(array $messages, array $attachments): array
    {
        if ($attachments === []) {
            return $messages;
        }

        $blocks = [];

        foreach ($attachments as $attachment) {
            $blocks[] = [
                'type'   => $attachment->isPdf() ? 'document' : 'image',
                'source' => [
                    'type'       => 'base64',
                    'media_type' => $attachment->mediaType,
                    'data'       => $attachment->base64(),
                ],
            ];
        }

        $last = count($messages) - 1;

        if ($last < 0 || $messages[$last]['role'] !== 'user') {
            $messages[] = ['role' => 'user', 'content' => $blocks];

            return $messages;
        }

        $messages[$last]['content'] = array_merge($blocks, $messages[$last]['content']);

        return $messages;
    }

    private function blocks(MessagePart $part): array
    {
        if ($part->getChannel()->isThought()) {
            return [];
        }

        $call = $part->getFunctionCall();
        if ($call !== null) {
            $args = (array) $call->getArgs();

            return [[
                'type'  => 'tool_use',
                'id'    => (string) $call->getId(),
                'name'  => (string) $call->getName(),
                'input' => $args === [] ? new \stdClass() : $args,
            ]];
        }

        $response = $part->getFunctionResponse();
        if ($response !== null) {
            return [[
                'type'        => 'tool_result',
                'tool_use_id' => (string) $response->getId(),
                'content'     => (string) wp_json_encode($response->getResponse()),
            ]];
        }

        $text = $part->getText();
        if (is_string($text) && trim($text) !== '') {
            return [['type' => 'text', 'text' => $text]];
        }

        return [];
    }
}
