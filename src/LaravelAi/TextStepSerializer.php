<?php

namespace Rushing\PrismCassette\LaravelAi;

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\ProviderToolCall;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Tools\ToolNameResolver;
use Prism\Prism\ValueObjects\Usage;
use Rushing\PrismCassette\Contracts\CassetteSerializer;
use Rushing\PrismCassette\Support\CassetteKey;

/**
 * Tapes one laravel/ai text step (StepTextGateway::generateTextStep).
 *
 * Two keys:
 *
 * - **Legacy.** A plain step has only user messages without attachments, no tools, no schema, and
 *   no tool choice or provider options. Its key is the exact payload Prism's
 *   {@see CassetteKey::forText()} hashed, so every cassette recorded
 *   through Prism replays here without re-recording. The stored request and response blocks keep
 *   the Prism shape too, so the Prism engine can still replay what this one records.
 * - **Full.** Any other step (a tool loop, structured output, attachments) hashes the whole step,
 *   including tool definitions and every prior tool result. A changed tool output is a new key.
 */
class TextStepSerializer implements CassetteSerializer
{
    public function key(object $request): string
    {
        /** @var TextStepRequest $request */
        $legacy = $this->legacyPayload($request);

        return $legacy !== null
            ? CanonicalJson::hash($legacy)
            : CanonicalJson::hash($this->fullPayload($request), JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * The Prism `forText` payload for a plain step, or null when the step needs the full key.
     *
     * @return array<string, mixed>|null
     */
    public function legacyPayload(TextStepRequest $request): ?array
    {
        if ($request->tools !== [] || $request->schema !== null || $request->messages === []) {
            return null;
        }

        $options = $request->options;

        if ($options?->toolChoice !== null || filled($options?->providerOptions($request->provider))) {
            return null;
        }

        $messages = [];

        foreach ($request->messages as $message) {
            if (! $message instanceof UserMessage || $message->attachments->isNotEmpty()) {
                return null;
            }

            $content = (string) $message->content;

            // Prism's UserMessage::toArray() for a text-only message.
            $messages[] = [
                'type' => 'user',
                'content' => $content,
                'additional_content' => [['text' => $content]],
                'additional_attributes' => [],
            ];
        }

        return [
            'type' => 'text',
            'provider' => $request->provider,
            'model' => $request->model,
            'system_prompts' => filled($request->instructions) ? [CanonicalJson::whitespace($request->instructions)] : [],
            'messages' => CanonicalJson::normalize($messages),
            'max_tokens' => $options?->maxTokens,
            'temperature' => $options?->temperature,
            'top_p' => $options?->topP,
            'tools' => [],
        ];
    }

    /** @return array<string, mixed> */
    public function fullPayload(TextStepRequest $request): array
    {
        $options = $request->options;

        return [
            'type' => 'ai.text',
            'provider' => $request->provider,
            'model' => $request->model,
            'instructions' => filled($request->instructions) ? CanonicalJson::whitespace($request->instructions) : null,
            'messages' => CanonicalJson::normalize(array_map($this->message(...), $request->messages)),
            'tools' => array_map($this->tool(...), $request->tools),
            'schema' => $request->schema !== null ? (new ObjectSchema($request->schema))->toSchema() : null,
            'options' => [
                'max_tokens' => $options?->maxTokens,
                'temperature' => $options?->temperature,
                'top_p' => $options?->topP,
                'tool_choice' => $options?->toolChoice !== null ? get_object_vars($options->toolChoice) : null,
                'provider_options' => $options?->providerOptions($request->provider),
            ],
        ];
    }

    public function provider(object $request): string
    {
        /** @var TextStepRequest $request */
        return $request->provider;
    }

    public function model(object $request): string
    {
        /** @var TextStepRequest $request */
        return $request->model;
    }

    public function preview(object $request): string
    {
        /** @var TextStepRequest $request */
        $last = $request->messages === [] ? null : $request->messages[array_key_last($request->messages)];

        return substr((string) ($last instanceof Message ? $last->content : ''), 0, 80);
    }

    public function serialize(object $request, object $response, string $recordedAt): array
    {
        /** @var TextStepRequest $request */
        /** @var StepResponse $response */
        $legacy = $this->legacyPayload($request);

        $requestBlock = $legacy !== null
            ? [
                'type' => 'text',
                'provider' => $request->provider,
                'model' => $request->model,
                'system_prompts' => filled($request->instructions) ? [$request->instructions] : [],
                'messages' => array_map(fn (UserMessage $message): array => [
                    'type' => 'user',
                    'content' => (string) $message->content,
                    'additional_content' => [['text' => (string) $message->content]],
                    'additional_attributes' => [],
                ], $request->messages),
                'max_tokens' => $request->options?->maxTokens,
                'temperature' => $request->options?->temperature,
            ]
            : $this->fullPayload($request);

        return [
            'recorded_at' => $recordedAt,
            'request' => $requestBlock,
            'response' => [
                // The Prism text shape, so the Prism engine can replay a plain step recorded here.
                'text' => $response->text,
                'finish_reason' => str_replace('_', '-', $response->finishReason->value),
                'usage' => [
                    'prompt_tokens' => $response->usage->inputTokens,
                    'completion_tokens' => $response->usage->outputTokens,
                    'cache_write_input_tokens' => $response->usage->cacheWriteInputTokens,
                    'cache_read_input_tokens' => $response->usage->cacheReadInputTokens,
                    'thought_tokens' => $response->usage->reasoningTokens,
                ],
                'meta' => ['id' => '', 'model' => $response->meta->model],
                // Full fidelity for laravel/ai replay.
                'step' => [...$response->toArray(), 'reasoning' => $response->reasoning],
            ],
        ];
    }

    public function hydrate(array $data): object
    {
        $response = $data['response'];
        $provider = $data['request']['provider'] ?? null;

        if (isset($response['step'])) {
            $step = $response['step'];

            return new StepResponse(
                text: $step['text'] ?? '',
                toolCalls: array_map(ToolCall::fromArray(...), $step['tool_calls'] ?? []),
                finishReason: FinishReason::tryFrom($step['finish_reason'] ?? '') ?? FinishReason::Unknown,
                usage: TextUsage::fromArray($step['usage'] ?? []),
                meta: new Meta($step['meta']['provider'] ?? $provider, $step['meta']['model'] ?? null),
                structured: $step['structured'] ?? null,
                continuationToken: $step['continuation_token'] ?? null,
                replayBlocks: $step['replay_blocks'] ?? [],
                reasoning: $step['reasoning'] ?? '',
                providerToolCalls: array_map(
                    fn (array $call): ProviderToolCall => new ProviderToolCall($call['id'], $call['type'], $call['data'] ?? []),
                    $step['provider_tool_calls'] ?? [],
                ),
            );
        }

        // A cassette recorded through Prism.
        $finishReason = str_replace('-', '_', (string) ($response['finish_reason'] ?? 'unknown'));

        return new StepResponse(
            text: $response['text'] ?? '',
            toolCalls: [],
            finishReason: FinishReason::tryFrom($finishReason) ?? FinishReason::Unknown,
            usage: new TextUsage(
                inputTokens: $response['usage']['prompt_tokens'] ?? 0,
                outputTokens: $response['usage']['completion_tokens'] ?? 0,
                cacheReadInputTokens: $response['usage']['cache_read_input_tokens'] ?? null,
                cacheWriteInputTokens: $response['usage']['cache_write_input_tokens'] ?? null,
                reasoningTokens: $response['usage']['thought_tokens'] ?? null,
            ),
            meta: new Meta($provider, $response['meta']['model'] ?? ($data['request']['model'] ?? null)),
        );
    }

    public function usage(object $response): Usage
    {
        /** @var StepResponse $response */
        return new Usage($response->usage->inputTokens, $response->usage->outputTokens);
    }

    /** @return array<string, mixed> */
    protected function message(Message $message): array
    {
        return match (true) {
            $message instanceof UserMessage => [
                'role' => 'user',
                'content' => $message->content,
                'attachments' => $message->attachments->map(CanonicalJson::attachment(...))->values()->all(),
            ],
            $message instanceof AssistantMessage => [
                'role' => 'assistant',
                'content' => $message->content,
                'tool_calls' => $message->toolCalls->map(fn (ToolCall $call): array => [
                    'id' => $call->id,
                    'name' => $call->name,
                    'arguments' => $call->arguments,
                ])->values()->all(),
            ],
            $message instanceof ToolResultMessage => [
                'role' => 'tool_result',
                'tool_results' => $message->toolResults->map(fn (ToolResult $result): array => $result->toArray())->values()->all(),
            ],
            default => ['role' => $message->role->value, 'content' => $message->content],
        };
    }

    /** @return array<string, mixed> */
    protected function tool(object $tool): array
    {
        if ($tool instanceof Tool) {
            $schema = $tool->schema(new JsonSchemaTypeFactory);

            return [
                'name' => ToolNameResolver::resolve($tool),
                'description' => (string) $tool->description(),
                'parameters' => filled($schema) ? (new ObjectSchema($schema))->toSchema() : [],
            ];
        }

        return ['provider_tool' => $tool::class, 'config' => get_object_vars($tool)];
    }
}
