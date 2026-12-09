<?php

use Prism\Prism\Images\Request as ImagesRequest;
use Prism\Prism\Images\Response as ImagesResponse;
use Prism\Prism\Providers\Provider as ProviderBase;
use Prism\Prism\ValueObjects\GeneratedImage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;
use Rushing\PrismCassette\CassetteProvider;
use Rushing\PrismCassette\Drivers\FileCassetteStore;

// ── images(): the override that keeps Prism::image() from throwing "unsupported" ──

function imagesRequest(string $prompt = 'a red apple'): ImagesRequest
{
    return new ImagesRequest(
        model: 'dall-e-3',
        providerKey: 'openai',
        systemPrompts: [],
        prompt: $prompt,
        clientOptions: [],
        clientRetry: [],
        additionalContent: [],
    );
}

function imagesDelegate(): ProviderBase
{
    return new class extends ProviderBase
    {
        public int $calls = 0;

        public function images(ImagesRequest $request): ImagesResponse
        {
            $this->calls++;

            return new ImagesResponse(
                images: [new GeneratedImage(url: 'https://example.test/apple.png')],
                usage: new Usage(0, 0),
                meta: new Meta('img-1', 'dall-e-3'),
            );
        }
    };
}

function imagesTempDir(): string
{
    $dir = sys_get_temp_dir().'/cassette-images-'.uniqid();
    mkdir($dir, 0777, true);

    return $dir;
}

it('proxies images to the delegate in passthrough mode', function () {
    $delegate = imagesDelegate();
    $provider = new CassetteProvider($delegate, null, 'passthrough', 'openai');

    $response = $provider->images(imagesRequest());

    expect($response->firstImage()?->url)->toBe('https://example.test/apple.png')
        ->and($delegate->calls)->toBe(1);
});

it('runs images live in record mode without writing a cassette (no serializer)', function () {
    $dir = imagesTempDir();
    $delegate = imagesDelegate();
    $provider = new CassetteProvider($delegate, new FileCassetteStore($dir), 'record', 'openai');

    $response = $provider->images(imagesRequest());

    expect($response->firstImage()?->url)->toBe('https://example.test/apple.png')
        ->and($delegate->calls)->toBe(1)
        ->and(glob($dir.'/**/**/*.json') ?: [])->toBeEmpty();
});

it('fails loud on images replay instead of calling live', function () {
    $delegate = imagesDelegate();
    $provider = new CassetteProvider($delegate, new FileCassetteStore(imagesTempDir()), 'replay', 'openai');

    expect(fn () => $provider->images(imagesRequest()))->toThrow(RuntimeException::class, 'images');
    expect($delegate->calls)->toBe(0);
});
