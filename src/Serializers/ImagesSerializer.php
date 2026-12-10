<?php

namespace Rushing\PrismCassette\Serializers;

use Prism\Prism\Images\Request as ImagesRequest;
use Prism\Prism\Images\Response as ImagesResponse;
use Prism\Prism\ValueObjects\GeneratedImage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;
use Rushing\LaravelCassette\Contracts\CassetteSerializer;
use Rushing\LaravelCassette\Support\Usage as CassetteUsage;
use Rushing\PrismCassette\Support\PrismUsage;

/**
 * Tapes Prism-native image generation (provider->images(): Images\Response). Ships in cassette
 * because the request/response types are Prism's.
 *
 * The image BYTES are embedded (base64) at record time, never just the URL: hosted providers hand
 * back short-lived URLs (DALL-E's expire in about an hour), so a URL-only cassette would replay a
 * dead link. Media::base64() fetches the URL when the driver returned one. On replay each image
 * carries only its bytes (base64 + mime type); the original URL stays in the cassette as provenance.
 */
class ImagesSerializer implements CassetteSerializer
{
    public function key(object $request): string
    {
        /** @var ImagesRequest $request */
        $payload = [
            'type' => 'images',
            'provider' => $request->provider(),
            'model' => $request->model(),
            'prompt' => $request->prompt(),
            'provider_options' => $request->providerOptions(),
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    public function provider(object $request): string
    {
        /** @var ImagesRequest $request */
        return $request->provider();
    }

    public function model(object $request): string
    {
        /** @var ImagesRequest $request */
        return $request->model();
    }

    public function preview(object $request): string
    {
        /** @var ImagesRequest $request */
        return substr((string) $request->prompt(), 0, 80);
    }

    public function serialize(object $request, object $response, string $recordedAt): array
    {
        /** @var ImagesRequest $request */
        /** @var ImagesResponse $response */
        return [
            'recorded_at' => $recordedAt,
            'request' => [
                'type' => 'images',
                'provider' => $request->provider(),
                'model' => $request->model(),
                'prompt' => $request->prompt(),
                'provider_options' => $request->providerOptions(),
            ],
            'response' => [
                'images' => array_map(fn (GeneratedImage $image): array => [
                    'url' => $image->url(),
                    'base64' => $image->base64(),
                    'mime_type' => $image->mimeType(),
                    'revised_prompt' => $image->revisedPrompt,
                ], $response->images),
                'usage' => [
                    'prompt_tokens' => $response->usage->promptTokens,
                    'completion_tokens' => $response->usage->completionTokens,
                ],
                'meta' => [
                    'id' => $response->meta->id,
                    'model' => $response->meta->model,
                ],
                'additional_content' => $response->additionalContent,
            ],
        ];
    }

    public function hydrate(array $data): object
    {
        $r = $data['response'];

        return new ImagesResponse(
            images: array_map(fn (array $image): GeneratedImage => new GeneratedImage(
                // Bytes only: Media::rawContent() prefers a URL over base64, and the recorded URL
                // is expired by replay time. It stays in the cassette as provenance.
                url: isset($image['base64']) ? null : ($image['url'] ?? null),
                base64: $image['base64'] ?? null,
                revisedPrompt: $image['revised_prompt'] ?? null,
                mimeType: $image['mime_type'] ?? null,
            ), $r['images'] ?? []),
            usage: new Usage($r['usage']['prompt_tokens'] ?? 0, $r['usage']['completion_tokens'] ?? 0),
            meta: new Meta($r['meta']['id'] ?? '', $r['meta']['model'] ?? ($data['request']['model'] ?? '')),
            additionalContent: $r['additional_content'] ?? [],
        );
    }

    public function usage(object $response): CassetteUsage
    {
        /** @var ImagesResponse $response */
        return PrismUsage::toCassette($response->usage);
    }
}
