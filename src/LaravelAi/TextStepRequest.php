<?php

namespace Rushing\PrismCassette\LaravelAi;

use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\Message;

/**
 * One laravel/ai text step, as the gateway sees it: everything that decides the model's output.
 */
final class TextStepRequest
{
    /**
     * @param  array<int, Message>  $messages
     * @param  array<int, object>  $tools
     * @param  array<string, mixed>|null  $schema
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $model,
        public readonly ?string $instructions,
        public readonly array $messages,
        public readonly array $tools,
        public readonly ?array $schema,
        public readonly ?TextGenerationOptions $options,
    ) {}
}
