<?php

namespace Rushing\PrismCassette\LaravelAi;

use Generator;
use Laravel\Ai\Contracts\Gateway\StepTextGateway;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use RuntimeException;
use Rushing\PrismCassette\CassetteContext;
use Rushing\PrismCassette\CassetteManager;

/**
 * Decorates a provider's text gateway so each agent step records and replays through cassette.
 *
 * Taping is per step, not per agent call: a tool loop replays step by step, and the tools still
 * run between steps. Streaming passes through untaped when recording and throws in replay mode, as
 * the Prism driver does.
 */
class CassetteTextGateway implements StepTextGateway
{
    public function __construct(
        protected StepTextGateway $inner,
        protected CassetteManager $cassette,
        protected TextStepSerializer $serializer,
    ) {}

    public function inner(): StepTextGateway
    {
        return $this->inner;
    }

    public function generateTextStep(
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): StepResponse {
        return $this->cassette->tape(
            'text',
            new TextStepRequest($provider->name(), $model, $instructions, $messages, $tools, $schema, $options),
            fn (): StepResponse => $this->inner->generateTextStep($provider, $model, $instructions, $messages, $tools, $schema, $options, $timeout, $stepContext),
            $this->serializer,
        );
    }

    public function generateStreamStep(
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): Generator {
        if ((CassetteContext::current()?->mode ?? $this->cassette->resolveMode()) === 'replay') {
            throw new RuntimeException(
                "prism-cassette: streaming replay is not yet supported (provider={$provider->name()}, model={$model}). "
                .'Use CASSETTE_MODE=passthrough for streamed agents, or record/replay the non-streaming prompt() path.'
            );
        }

        return yield from $this->inner->generateStreamStep($invocationId, $provider, $model, $instructions, $messages, $tools, $schema, $options, $timeout, $stepContext);
    }
}
