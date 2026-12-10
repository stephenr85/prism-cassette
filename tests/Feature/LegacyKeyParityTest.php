<?php

use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\UserMessage as AiUserMessage;
use Prism\Prism\Images\Request as PrismImagesRequest;
use Prism\Prism\Text\Request as PrismTextRequest;
use Prism\Prism\ValueObjects\Messages\SystemMessage as PrismSystemMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage as PrismUserMessage;
use Rushing\LaravelCassette\LaravelAi\ImageRequest;
use Rushing\LaravelCassette\LaravelAi\ImageSerializer;
use Rushing\LaravelCassette\LaravelAi\TextStepRequest;
use Rushing\LaravelCassette\LaravelAi\TextStepSerializer;
use Rushing\PrismCassette\Serializers\ImagesSerializer;
use Rushing\PrismCassette\Support\CassetteKey;

/*
 * Live cross-check: a cassette recorded through Prism here must replay under laravel/ai through the
 * cassette core. laravel-cassette freezes the same keys as golden hashes; this proves the adapter's
 * keys still match them.
 */
it('keys a plain Prism text request exactly as the core keys the laravel/ai step', function (?string $system, array $messages, ?int $maxTokens, ?float $temperature) {
    $prism = new PrismTextRequest(
        model: 'gpt-4o-mini',
        providerKey: 'openai',
        systemPrompts: $system === null ? [] : [new PrismSystemMessage($system)],
        prompt: null,
        messages: array_map(fn (string $m) => new PrismUserMessage($m), $messages),
        maxSteps: 1,
        maxTokens: $maxTokens,
        temperature: $temperature,
        topP: null,
        tools: [],
        clientOptions: [],
        clientRetry: [0],
        toolChoice: null,
    );

    $step = new TextStepRequest('openai', 'gpt-4o-mini', $system, array_map(fn (string $m) => new AiUserMessage($m), $messages), [], null, new TextGenerationOptions(maxTokens: $maxTokens, temperature: $temperature));

    expect((new TextStepSerializer)->key($step))->toBe((new CassetteKey)->forText($prism));
})->with([
    [null, ["Describe  the pairing\n of Shake and Pasta."], null, null],
    ['You are  a sommelier.', ['Pair a stout.', 'Café — crème brûlée ✓'], 256, 0.7],
]);

it('keys a plain Prism image request exactly as the core keys the laravel/ai image call', function () {
    $prismKey = (new ImagesSerializer)->key(new PrismImagesRequest(
        model: 'gpt-image-2', providerKey: 'openai', systemPrompts: [], prompt: 'a red apple',
        clientOptions: [], clientRetry: [], additionalContent: [], providerOptions: [],
    ));

    expect((new ImageSerializer)->key(new ImageRequest('openai', 'gpt-image-2', 'a red apple', [], null, null, [])))->toBe($prismKey);
});
