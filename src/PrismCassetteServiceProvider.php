<?php

namespace Rushing\PrismCassette;

use Illuminate\Support\ServiceProvider;
use Prism\Prism\PrismManager;
use Rushing\LaravelCassette\CassetteManager;
use Rushing\PrismCassette\Contracts\CassetteKeyResolver;
use Rushing\PrismCassette\Serializers\ImagesSerializer;
use Rushing\PrismCassette\Serializers\SpeechToTextSerializer;
use Rushing\PrismCassette\Serializers\TextToSpeechSerializer;
use Rushing\PrismCassette\Support\CassetteKey;

/**
 * The Prism adapter for rushing/laravel-cassette: decorates every configured Prism provider with a
 * {@see CassetteProvider} so its calls record and replay through the cassette core.
 */
class PrismCassetteServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/prism-cassette.php', 'cassette');

        $this->app->afterResolving(CassetteManager::class, function (CassetteManager $manager): void {
            // Prism-native audio and image capabilities: their request/response types are Prism's.
            $manager->registerSerializer('tts', new TextToSpeechSerializer);
            $manager->registerSerializer('stt', new SpeechToTextSerializer);
            $manager->registerSerializer('images', new ImagesSerializer);
        });

        $this->app->bind(
            CassetteKeyResolver::class,
            fn ($app) => $app->make(config('cassette.key_resolver', CassetteKey::class))
        );
    }

    public function boot(): void
    {
        $this->armProviders();
    }

    protected function armProviders(): void
    {
        // Always arm — passthrough is a per-call decision inside CassetteProvider
        // (an unarmed decorator made explicit ->record()/->replay() scopes and
        // per-store modes silently inert, running live and recording nothing).
        $configured = config('cassette.providers', '*');
        $providerKeys = $configured === '*'
            ? $this->discoverProviderKeys()
            : array_map('trim', explode(',', (string) $configured));

        // Resolve the real provider BEFORE calling extend() to avoid circular dependency.
        $prismManager = $this->app->make(PrismManager::class);
        $keyResolver = $this->app->make(CassetteKeyResolver::class);
        $manager = $this->app->make(CassetteManager::class);

        foreach ($providerKeys as $providerKey) {
            try {
                $delegate = $prismManager->resolve($providerKey);
            } catch (\Throwable) {
                // Provider not configured (missing API key, etc.); skip.
                continue;
            }

            // Arm in 'scope' mode: the global CASSETTE_MODE drives all Prism calls by
            // default. A CassetteContextFrame (pushed by Cassette::group()->play()) overrides
            // the mode, store, and group label for a specific block.
            $prismManager->extend($providerKey, fn ($app, array $config) => new CassetteProvider(
                delegate: $delegate,
                store: null,
                mode: 'scope',
                providerName: $providerKey,
                keyResolver: $keyResolver,
                manager: $manager,
            ));

            $manager->markArmed($providerKey);
        }
    }

    /** @return string[] */
    protected function discoverProviderKeys(): array
    {
        return array_keys(config('prism.providers', []));
    }
}
