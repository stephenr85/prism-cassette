<?php

namespace Rushing\PrismCassette\LaravelAi;

use Illuminate\Contracts\Support\Arrayable;
use Rushing\PrismCassette\Support\CassetteKey;

/**
 * Shared normalisation for laravel/ai cassette keys. Whitespace folding matches
 * {@see CassetteKey} so legacy Prism keys re-derive exactly.
 */
final class CanonicalJson
{
    public static function whitespace(string $text): string
    {
        return (string) preg_replace('/\s+/', ' ', trim($text));
    }

    public static function normalize(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::whitespace($value);
        }

        if (is_array($value)) {
            return array_map(self::normalize(...), $value);
        }

        return $value;
    }

    /** @param  array<string, mixed>  $payload */
    public static function hash(array $payload, int $flags = 0): string
    {
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | $flags));
    }

    /**
     * A stable fingerprint for an attachment (file, image, document): its class plus its array form.
     */
    public static function attachment(object $attachment): array
    {
        $data = $attachment instanceof Arrayable ? $attachment->toArray() : get_object_vars($attachment);

        return [
            'class' => $attachment::class,
            'sha256' => hash('sha256', json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)),
        ];
    }
}
