<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * O app roda em UTC, mas "hoje" para o usuário é o dia de Brasília.
 * Depois das 21h, now()->toDateString() já seria o dia seguinte.
 */
final class LocalDate
{
    public const TIMEZONE = 'America/Sao_Paulo';

    /**
     * O dia de Brasília à meia-noite no fuso do app, para comparar direto com
     * colunas "date" (que o Eloquent lê nesse fuso).
     */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(
            CarbonImmutable::now(self::TIMEZONE)->toDateString(),
            config('app.timezone'),
        )->startOfDay();
    }

    public static function todayString(): string
    {
        return self::today()->toDateString();
    }
}
