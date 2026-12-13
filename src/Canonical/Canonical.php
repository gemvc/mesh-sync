<?php

declare(strict_types=1);

namespace Gemvc\Mesh\Sync\Canonical;

use Gemvc\Mesh\Registry\Canonical\Json;

/** Deterministic JSON for fingerprints and event identifiers. */
final class Canonical
{
    /**
     * @param array<mixed> $payload
     */
    public static function encode(array $payload): string
    {
        return Json::encode(self::sort($payload));
    }

    /**
     * @param array<mixed> $value
     * @return array<mixed>
     */
    public static function sort(array $value): array
    {
        if ($value !== [] && !array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sort($item);
            }
        }

        return $value;
    }

    public static function digest(string $bytes): string
    {
        return hash('sha256', $bytes);
    }
}
