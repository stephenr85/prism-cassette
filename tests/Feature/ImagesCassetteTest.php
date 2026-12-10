<?php

use Illuminate\Support\Facades\Http;
use Prism\Prism\Images\Request as ImagesRequest;
use Prism\Prism\Images\Response as ImagesResponse;
use Prism\Prism\Providers\Provider as ProviderBase;
use Prism\Prism\ValueObjects\GeneratedImage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;
use Rushing\LaravelCassette\Drivers\FileCassetteStore;
use Rushing\LaravelCassette\Exceptions\CassetteMissException;
use Rushing\PrismCassette\CassetteProvider;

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

const FAKE_PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR fake image bytes";

function imagesJsonFiles(string $dir): array
{
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

    return array_values(array_filter(iterator_to_array($it, false), fn (SplFileInfo $f) => $f->getExtension() === 'json'));
}

it('records images with their bytes embedded, fetching URL-only results', function () {
    // DALL-E-style drivers return a short-lived URL: the cassette must hold the bytes, not the link.
    Http::fake(['example.test/*' => Http::response(FAKE_PNG, 200, ['Content-Type' => 'image/png'])]);
    $dir = imagesTempDir();
    $delegate = imagesDelegate();
    $provider = new CassetteProvider($delegate, new FileCassetteStore($dir), 'record', 'openai');

    $provider->images(imagesRequest());

    $files = imagesJsonFiles($dir);
    expect($files)->toHaveCount(1);
    $data = json_decode(file_get_contents($files[0]->getPathname()), true);
    expect($data['request']['prompt'])->toBe('a red apple')
        ->and($data['response']['images'][0]['base64'])->toBe(base64_encode(FAKE_PNG))
        ->and($data['response']['images'][0]['url'])->toBe('https://example.test/apple.png');
});

it('replays recorded image bytes without calling the provider or the URL', function () {
    Http::fake(['example.test/*' => Http::response(FAKE_PNG, 200, ['Content-Type' => 'image/png'])]);
    $store = new FileCassetteStore(imagesTempDir());
    (new CassetteProvider(imagesDelegate(), $store, 'record', 'openai'))->images(imagesRequest());
    Http::fake(fn () => throw new RuntimeException('replay must not touch the network'));

    $delegate = imagesDelegate();
    $response = (new CassetteProvider($delegate, $store, 'replay', 'openai'))->images(imagesRequest());

    expect($delegate->calls)->toBe(0)
        ->and($response->firstImage()->base64())->toBe(base64_encode(FAKE_PNG))
        ->and($response->firstImage()->rawContent())->toBe(FAKE_PNG)
        ->and($response->firstImage()->mimeType())->toBe('image/png')
        ->and($response->firstImage()->url())->toBeNull();
});

it('misses loud on images replay with nothing recorded', function () {
    $delegate = imagesDelegate();
    $provider = new CassetteProvider($delegate, new FileCassetteStore(imagesTempDir()), 'replay', 'openai');

    expect(fn () => $provider->images(imagesRequest('never recorded')))->toThrow(CassetteMissException::class);
    expect($delegate->calls)->toBe(0);
});
