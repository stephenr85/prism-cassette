<?php

namespace Rushing\PrismCassette\LaravelAi;

use Laravel\Ai\AiManager;
use Laravel\Ai\Contracts\Providers\ImageProvider;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Rushing\PrismCassette\CassetteManager;

/**
 * laravel/ai's manager with every resolved provider's text and image gateways taped.
 *
 * Wrapping happens once, when a provider is first resolved. laravel/ai's own fakes still win:
 * they clone the provider and swap in a fake gateway, replacing the cassette one.
 */
class CassetteAiManager extends AiManager
{
    /**
     * @param  string  $name
     */
    protected function resolve($name)
    {
        return $this->tape(parent::resolve($name));
    }

    public function tape(object $provider): object
    {
        $cassette = $this->app->make(CassetteManager::class);

        if ($provider instanceof TextProvider && method_exists($provider, 'textGateway') && ! $provider->textGateway() instanceof CassetteTextGateway) {
            $provider->useTextGateway(new CassetteTextGateway($provider->textGateway(), $cassette, new TextStepSerializer));
        }

        if ($provider instanceof ImageProvider && ! $provider->imageGateway() instanceof CassetteImageGateway) {
            $provider->useImageGateway(new CassetteImageGateway($provider->imageGateway(), $cassette, new ImageSerializer));
        }

        return $provider;
    }
}
