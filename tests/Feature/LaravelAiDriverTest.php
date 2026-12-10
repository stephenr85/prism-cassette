<?php

use Generator as PhpGenerator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\AiManager;
use Laravel\Ai\Contracts\Gateway\ImageGateway;
use Laravel\Ai\Contracts\Gateway\StepTextGateway;
use Laravel\Ai\Contracts\Providers\ImageProvider;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Image;
use Laravel\Ai\Messages\UserMessage as AiUserMessage;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\GeneratedImage;
use Laravel\Ai\Responses\Data\ImageUsage;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\ImageResponse;
use Laravel\Ai\Tools\Request as ToolRequest;
use Prism\Prism\Images\Request;
use Prism\Prism\Text\Request as PrismTextRequest;
use Prism\Prism\ValueObjects\Messages\UserMessage as PrismUserMessage;
use Rushing\PrismCassette\CassetteManager;
use Rushing\PrismCassette\Exceptions\CassetteMissException;
use Rushing\PrismCassette\LaravelAi\CassetteImageGateway;
use Rushing\PrismCassette\LaravelAi\CassetteTextGateway;
use Rushing\PrismCassette\LaravelAi\ImageRequest;
use Rushing\PrismCassette\LaravelAi\ImageSerializer;
use Rushing\PrismCassette\LaravelAi\TextStepRequest;
use Rushing\PrismCassette\LaravelAi\TextStepSerializer;
use Rushing\PrismCassette\Serializers\ImagesSerializer;
use Rushing\PrismCassette\Support\CassetteKey;

use function Laravel\Ai\agent;

/**
 * A text gateway that replies from a script and counts its calls: the "live" provider.
 */
class ScriptedTextGateway implements StepTextGateway
{
    public int $calls = 0;

    /** @param  array<int, StepResponse>  $script */
    public function __construct(public array $script = []) {}

    public function generateTextStep(TextProvider $provider, string $model, ?string $instructions, array $messages, array $tools, ?array $schema, ?TextGenerationOptions $options, ?int $timeout, StepContext $stepContext): StepResponse
    {
        $this->calls++;

        return array_shift($this->script) ?? throw new RuntimeException('Scripted gateway ran out of responses.');
    }

    public function generateStreamStep(string $invocationId, TextProvider $provider, string $model, ?string $instructions, array $messages, array $tools, ?array $schema, ?TextGenerationOptions $options, ?int $timeout, StepContext $stepContext): PhpGenerator
    {
        yield from [];
    }
}

class ScriptedImageGateway implements ImageGateway
{
    public int $calls = 0;

    public function generateImage(ImageProvider $provider, string $model, string $prompt, array $attachments = [], ?string $size = null, ?string $quality = null, ?int $timeout = null, array $providerOptions = []): ImageResponse
    {
        $this->calls++;

        return new ImageResponse(
            collect([new GeneratedImage(base64_encode("\x89PNG-bytes-for:{$prompt}"), 'image/png')]),
            new ImageUsage(5, 7),
            new Meta('openai', $model),
        );
    }
}

class LookupWeather implements Tool
{
    public static string $forecast = 'sunny';

    public static int $runs = 0;

    public function description(): string
    {
        return 'Look up the weather for a city.';
    }

    public function handle(ToolRequest $request): string
    {
        self::$runs++;

        return self::$forecast;
    }

    public function schema(JsonSchema $schema): array
    {
        return ['city' => $schema->string()->required()];
    }
}

function aiStep(string $text, array $toolCalls = []): StepResponse
{
    return new StepResponse(
        text: $text,
        toolCalls: $toolCalls,
        finishReason: $toolCalls === [] ? FinishReason::Stop : FinishReason::ToolCalls,
        usage: new TextUsage(10, 3),
        meta: new Meta('openai', 'gpt-test'),
    );
}

/**
 * Swap the resolved openai provider's live gateways for scripted ones behind cassette decorators.
 * Returns the store dir.
 */
function armScripted(StepTextGateway $text, ?ImageGateway $image = null): string
{
    $dir = config('cassette.stores.file.path');

    $provider = app(AiManager::class)->textProvider('openai');
    $cassette = app(CassetteManager::class);
    $provider->useTextGateway(new CassetteTextGateway($text, $cassette, new TextStepSerializer));

    if ($image !== null) {
        $provider->useImageGateway(new CassetteImageGateway($image, $cassette, new ImageSerializer));
    }

    return $dir;
}

function weatherLoopScript(): array
{
    return [
        aiStep('', [new ToolCall('call_1', 'LookupWeather', ['city' => 'Paris'])]),
        aiStep('Paris is sunny today.'),
    ];
}

beforeEach(function () {
    config()->set('ai.providers.openai', ['driver' => 'openai', 'key' => 'test-key']);
    LookupWeather::$forecast = 'sunny';
    LookupWeather::$runs = 0;
    config()->set('cassette.stores.file.path', sys_get_temp_dir().'/cassette-ai-'.uniqid());
});

/** Unit-test runs force replay unless the store names its own mode. */
function cassetteMode(string $mode): void
{
    config()->set('cassette.stores.file.mode', $mode);
}

it('decorates resolved laravel/ai providers with cassette gateways', function () {
    $provider = app(AiManager::class)->textProvider('openai');

    expect($provider->textGateway())->toBeInstanceOf(CassetteTextGateway::class)
        ->and($provider->imageGateway())->toBeInstanceOf(CassetteImageGateway::class);
});

it('records a two-step tool loop and replays it offline, running the tool each time', function () {
    cassetteMode('record');
    $live = new ScriptedTextGateway(weatherLoopScript());
    armScripted($live);

    $recorded = agent('You are a weather bot.', [], [new LookupWeather])
        ->prompt('Weather in Paris?', provider: 'openai', model: 'gpt-test');

    expect($recorded->text)->toBe('Paris is sunny today.')
        ->and($live->calls)->toBe(2)
        ->and(LookupWeather::$runs)->toBe(1);

    cassetteMode('replay');
    Http::preventStrayRequests();
    $dead = new ScriptedTextGateway;
    armScripted($dead);

    $replayed = agent('You are a weather bot.', [], [new LookupWeather])
        ->prompt('Weather in Paris?', provider: 'openai', model: 'gpt-test');

    expect($replayed->text)->toBe('Paris is sunny today.')
        ->and($dead->calls)->toBe(0)
        ->and(LookupWeather::$runs)->toBe(2);
});

it('misses on replay when a tool returns different output', function () {
    cassetteMode('record');
    armScripted(new ScriptedTextGateway(weatherLoopScript()));
    agent('You are a weather bot.', [], [new LookupWeather])->prompt('Weather in Paris?', provider: 'openai', model: 'gpt-test');

    cassetteMode('replay');
    armScripted(new ScriptedTextGateway);
    LookupWeather::$forecast = 'raining';

    agent('You are a weather bot.', [], [new LookupWeather])->prompt('Weather in Paris?', provider: 'openai', model: 'gpt-test');
})->throws(CassetteMissException::class);

it('keys a plain step exactly as Prism keyed the same text request', function () {
    $prism = new PrismTextRequest(
        model: 'gpt-4o-mini',
        providerKey: 'openai',
        systemPrompts: [],
        prompt: null,
        messages: [new PrismUserMessage("Describe  the pairing\n of Shake and Pasta.")],
        maxSteps: 1,
        maxTokens: null,
        temperature: null,
        topP: null,
        tools: [],
        clientOptions: [],
        clientRetry: [0],
        toolChoice: null,
    );

    $step = new TextStepRequest('openai', 'gpt-4o-mini', null, [new AiUserMessage("Describe  the pairing\n of Shake and Pasta.")], [], null, null);

    expect((new TextStepSerializer)->key($step))->toBe((new CassetteKey)->forText($prism));
});

it('replays a cassette the Prism engine recorded through a plain agent prompt', function () {
    $dir = armScripted(new ScriptedTextGateway);
    $key = (new TextStepSerializer)->key(new TextStepRequest('openai', 'gpt-4o-mini', null, [new AiUserMessage('Pair a stout.')], [], null, null));
    $path = "{$dir}/default/text/".substr($key, 0, 2).'/'.substr($key, 2, 2)."/{$key}.json";
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, json_encode([
        'recorded_at' => '2026-01-01T00:00:00+00:00',
        'request' => ['type' => 'text', 'provider' => 'openai', 'model' => 'gpt-4o-mini'],
        'response' => [
            'text' => 'Oysters.',
            'finish_reason' => 'stop',
            'usage' => ['prompt_tokens' => 4, 'completion_tokens' => 2],
            'meta' => ['id' => 'resp_1', 'model' => 'gpt-4o-mini-2024-07-18'],
        ],
    ]));
    cassetteMode('replay');

    $response = agent()->prompt('Pair a stout.', provider: 'openai', model: 'gpt-4o-mini');

    expect($response->text)->toBe('Oysters.')
        ->and($response->usage->inputTokens)->toBe(4);
});

it('replays a generated image byte-identically and keys it like Prism', function () {
    cassetteMode('record');
    $live = new ScriptedImageGateway;
    armScripted(new ScriptedTextGateway, $live);
    config()->set('ai.default_for_images', 'openai');

    $recorded = Image::of('a red apple')->generate('openai', 'gpt-image-2');

    cassetteMode('replay');
    $dead = new ScriptedImageGateway;
    armScripted(new ScriptedTextGateway, $dead);

    $replayed = Image::of('a red apple')->generate('openai', 'gpt-image-2');

    expect($replayed->firstImage()->content())->toBe($recorded->firstImage()->content())
        ->and($replayed->firstImage()->mime())->toBe('image/png')
        ->and($dead->calls)->toBe(0);

    $prismKey = (new ImagesSerializer)->key(new Request(
        model: 'gpt-image-2', providerKey: 'openai', systemPrompts: [], prompt: 'a red apple',
        clientOptions: [], clientRetry: [], additionalContent: [], providerOptions: [],
    ));

    expect((new ImageSerializer)->key(new ImageRequest('openai', 'gpt-image-2', 'a red apple', [], null, null, [])))->toBe($prismKey);
});

it('refuses to stream in replay mode instead of going live', function () {
    cassetteMode('replay');
    armScripted(new ScriptedTextGateway);

    iterator_to_array(agent()->stream('Pair a stout.', provider: 'openai', model: 'gpt-test'));
})->throws(RuntimeException::class, 'streaming replay is not yet supported');
