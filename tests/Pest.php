<?php

use Illuminate\Support\Collection;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Images\Request as ImagesRequest;
use Prism\Prism\Images\Response as ImagesResponse;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Providers\Provider as ProviderBase;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response;
use Prism\Prism\ValueObjects\GeneratedImage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;
use Rushing\PrismCassette\Tests\TestCase;

// Feature/Passthrough and Feature/Disarmed bind their scenario TestCase per-file.
uses(TestCase::class)->in('Feature/*.php');

// ── Shared fakes bound at the Prism seam (never live providers) ────────────

function footgunTempDir(): string
{
    return sys_get_temp_dir().'/cassette-footgun-'.uniqid();
}

function footgunTextRequest(string $prompt): Request
{
    return new Request(
        model: 'gpt-4o',
        providerKey: 'openai',
        systemPrompts: [],
        prompt: null,
        messages: [new UserMessage($prompt)],
        maxSteps: 1,
        maxTokens: null,
        temperature: null,
        topP: null,
        tools: [],
        clientOptions: [],
        clientRetry: [0],
        toolChoice: null,
    );
}

function footgunCountingDelegate(int &$count, string $text): Provider
{
    return new class($count, $text) extends Provider
    {
        public function __construct(public int &$calls, private string $text) {}

        #[Override]
        public function text(Request $request): Response
        {
            $this->calls++;

            return new Response(
                steps: new Collection,
                text: $this->text,
                finishReason: FinishReason::Stop,
                toolCalls: [],
                toolResults: [],
                usage: new Usage(1, 1),
                meta: new Meta('id', 'gpt-4o'),
                messages: new Collection,
            );
        }
    };
}

/** @return string[] */
function footgunJsonFiles(string $dir): array
{
    if (! is_dir($dir)) {
        return [];
    }

    $result = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)
    );

    foreach ($it as $file) {
        if ($file->isFile() && $file->getExtension() === 'json') {
            $result[] = $file->getPathname();
        }
    }

    return $result;
}

function tempTextDir(): string
{
    return sys_get_temp_dir().'/cassette-text-'.uniqid();
}

function textRequest(
    string $prompt = 'Hello',
    ?float $temperature = null,
    ?string $systemPrompt = null,
): TextRequest {
    return new TextRequest(
        model: 'gpt-4o',
        providerKey: 'openai',
        systemPrompts: $systemPrompt ? [new SystemMessage($systemPrompt)] : [],
        prompt: null,
        messages: [new UserMessage($prompt)],
        maxSteps: 1,
        maxTokens: null,
        temperature: $temperature,
        topP: null,
        tools: [],
        clientOptions: [],
        clientRetry: [0],
        toolChoice: null,
    );
}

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
