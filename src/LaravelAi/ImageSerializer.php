<?php

namespace Rushing\PrismCassette\LaravelAi;

use Laravel\Ai\Responses\Data\GeneratedImage;
use Laravel\Ai\Responses\Data\ImageUsage;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\ImageResponse;
use Prism\Prism\ValueObjects\Usage;
use RuntimeException;
use Rushing\PrismCassette\Contracts\CassetteSerializer;
use Rushing\PrismCassette\Serializers\ImagesSerializer;

/**
 * Tapes laravel/ai image generation (ImageGateway::generateImage).
 *
 * A call with no attachments, size or quality uses the Prism
 * {@see ImagesSerializer} key and stored shape, so every image
 * recorded through Prism replays here. Anything else hashes the whole call. Bytes are stored as
 * base64; a recorded URL is never replayed, because hosted image URLs expire.
 */
class ImageSerializer implements CassetteSerializer
{
    public function key(object $request): string
    {
        /** @var ImageRequest $request */
        $legacy = $this->legacyPayload($request);

        return CanonicalJson::hash($legacy ?? $this->fullPayload($request), JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** @return array<string, mixed>|null */
    public function legacyPayload(ImageRequest $request): ?array
    {
        if ($request->attachments !== [] || $request->size !== null || $request->quality !== null) {
            return null;
        }

        return [
            'type' => 'images',
            'provider' => $request->provider,
            'model' => $request->model,
            'prompt' => $request->prompt,
            'provider_options' => $request->providerOptions,
        ];
    }

    /** @return array<string, mixed> */
    public function fullPayload(ImageRequest $request): array
    {
        return [
            'type' => 'ai.images',
            'provider' => $request->provider,
            'model' => $request->model,
            'prompt' => $request->prompt,
            'attachments' => array_map(CanonicalJson::attachment(...), array_values($request->attachments)),
            'size' => $request->size,
            'quality' => $request->quality,
            'provider_options' => $request->providerOptions,
        ];
    }

    public function provider(object $request): string
    {
        /** @var ImageRequest $request */
        return $request->provider;
    }

    public function model(object $request): string
    {
        /** @var ImageRequest $request */
        return $request->model;
    }

    public function preview(object $request): string
    {
        /** @var ImageRequest $request */
        return substr($request->prompt, 0, 80);
    }

    public function serialize(object $request, object $response, string $recordedAt): array
    {
        /** @var ImageRequest $request */
        /** @var ImageResponse $response */
        return [
            'recorded_at' => $recordedAt,
            'request' => $this->legacyPayload($request) ?? $this->fullPayload($request),
            'response' => [
                'images' => $response->images->map(fn (GeneratedImage $image): array => [
                    'url' => null,
                    'base64' => $image->image,
                    'mime_type' => $image->mime(),
                    'revised_prompt' => null,
                ])->values()->all(),
                'usage' => [
                    'prompt_tokens' => $response->usage->inputTokens,
                    'completion_tokens' => $response->usage->outputTokens,
                ],
                'meta' => ['id' => '', 'model' => $response->meta->model],
                'additional_content' => [],
            ],
        ];
    }

    public function hydrate(array $data): object
    {
        $response = $data['response'];

        return new ImageResponse(
            images: collect($response['images'] ?? [])->map(function (array $image): GeneratedImage {
                if (! isset($image['base64'])) {
                    throw new RuntimeException('prism-cassette: image cassette has no stored bytes; its URL has expired. Re-record it.');
                }

                return new GeneratedImage($image['base64'], $image['mime_type'] ?? null);
            }),
            usage: new ImageUsage($response['usage']['prompt_tokens'] ?? 0, $response['usage']['completion_tokens'] ?? 0),
            meta: new Meta($data['request']['provider'] ?? null, $response['meta']['model'] ?? ($data['request']['model'] ?? null)),
        );
    }

    public function usage(object $response): Usage
    {
        /** @var ImageResponse $response */
        return new Usage($response->usage->inputTokens, $response->usage->outputTokens);
    }
}
