<?php

use Rushing\LaravelCassette\CassetteManager;
use Rushing\PrismCassette\CassetteProvider;
use Rushing\PrismCassette\Tests\PassthroughTestCase;

uses(PassthroughTestCase::class);

// The production shape: every Prism provider is armed in 'scope' mode at boot. Before images()
// was overridden, any Prism::image() through an armed provider threw "Images is not supported by
// CassetteProvider" — even under global passthrough, where nothing should be taped at all.

it('lets images through an armed (scope-mode) provider under global passthrough', function () {
    // runningUnitTests() forces the global to replay, so pin passthrough on the store itself.
    config()->set('cassette.stores.file.mode', 'passthrough');

    $delegate = imagesDelegate();
    $provider = new CassetteProvider($delegate, null, 'scope', 'openai', manager: app(CassetteManager::class));

    $response = $provider->images(imagesRequest());

    expect($response->firstImage()?->url)->toBe('https://example.test/apple.png')
        ->and($delegate->calls)->toBe(1);
});
