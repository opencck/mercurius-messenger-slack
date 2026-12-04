<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Slack;

/** Reading Slack's JSON without trusting its shape: a missing or odd field is empty, never an error. */
final class Json
{
    /** @return array<string, mixed> */
    public static function map(mixed $value): array
    {
        if (!\is_array($value) || $value === []) {
            return [];
        }
        return \array_combine(\array_map(\strval(...), \array_keys($value)), \array_values($value));
    }

    /** @return list<array<string, mixed>> */
    public static function maps(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }
        $out = [];
        /** @var mixed $item */
        foreach ($value as $item) {
            if (\is_array($item)) {
                $out[] = self::map($item);
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $map */
    public static function str(array $map, string $key): string
    {
        /** @var mixed $value */
        $value = $map[$key] ?? null;
        return \is_string($value) ? $value : '';
    }

    /** @param array<string, mixed> $map */
    public static function int(array $map, string $key): ?int
    {
        /** @var mixed $value */
        $value = $map[$key] ?? null;
        return \is_int($value) ? $value : null;
    }
}
