<?php

namespace Rushing\PrismCassette\Support;

use Prism\Prism\ValueObjects\EmbeddingsUsage;
use Prism\Prism\ValueObjects\Usage;
use Rushing\LaravelCassette\Support\Usage as CassetteUsage;

/**
 * Maps Prism's usage value objects onto the cassette core's engine-neutral {@see CassetteUsage}.
 */
final class PrismUsage
{
    public static function toCassette(Usage|EmbeddingsUsage|null $usage): CassetteUsage
    {
        return match (true) {
            $usage === null => CassetteUsage::none(),
            $usage instanceof EmbeddingsUsage => CassetteUsage::embeddings($usage->tokens),
            default => new CassetteUsage(
                promptTokens: $usage->promptTokens,
                completionTokens: $usage->completionTokens,
                cacheWriteInputTokens: $usage->cacheWriteInputTokens,
                cacheReadInputTokens: $usage->cacheReadInputTokens,
                thoughtTokens: $usage->thoughtTokens,
            ),
        };
    }
}
