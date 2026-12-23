<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Normaliza descrições de extrato para comparar "UBER *TRIP 1234" com "uber *trip 9876":
 * minúsculas, sem acento, sem números e sem espaços repetidos.
 */
final class DescriptionNormalizer
{
    public static function normalize(?string $description): string
    {
        return Str::of((string) $description)
            ->lower()
            ->ascii()
            ->replaceMatches('/[0-9]+/', ' ')
            ->replaceMatches('/[\/\-]+/', ' ')
            ->squish()
            ->toString();
    }

    /** A descrição contém o padrão (os dois normalizados)? */
    public static function contains(?string $description, string $pattern): bool
    {
        $needle = self::normalize($pattern);

        return $needle !== '' && str_contains(self::normalize($description), $needle);
    }
}
