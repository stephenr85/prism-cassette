<?php

namespace Rushing\PrismCassette\LaravelAi;

/**
 * One laravel/ai image generation call, as the gateway sees it.
 */
final class ImageRequest
{
    /**
     * @param  array<int, object>  $attachments
     * @param  array<string, mixed>  $providerOptions
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $model,
        public readonly string $prompt,
        public readonly array $attachments,
        public readonly ?string $size,
        public readonly ?string $quality,
        public readonly array $providerOptions,
    ) {}
}
