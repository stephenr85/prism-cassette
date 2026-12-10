<?php

namespace Rushing\PrismCassette\LaravelAi;

use Laravel\Ai\Contracts\Gateway\ImageGateway;
use Laravel\Ai\Contracts\Providers\ImageProvider;
use Laravel\Ai\Responses\ImageResponse;
use Rushing\PrismCassette\CassetteManager;

/**
 * Decorates a provider's image gateway so image generation records and replays through cassette.
 */
class CassetteImageGateway implements ImageGateway
{
    public function __construct(
        protected ImageGateway $inner,
        protected CassetteManager $cassette,
        protected ImageSerializer $serializer,
    ) {}

    public function inner(): ImageGateway
    {
        return $this->inner;
    }

    public function generateImage(
        ImageProvider $provider,
        string $model,
        string $prompt,
        array $attachments = [],
        ?string $size = null,
        ?string $quality = null,
        ?int $timeout = null,
        array $providerOptions = [],
    ): ImageResponse {
        return $this->cassette->tape(
            'images',
            new ImageRequest($provider->name(), $model, $prompt, $attachments, $size, $quality, $providerOptions),
            fn (): ImageResponse => $this->inner->generateImage($provider, $model, $prompt, $attachments, $size, $quality, $timeout, $providerOptions),
            $this->serializer,
        );
    }
}
