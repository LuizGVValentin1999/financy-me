<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// O Meu Pluggy atualiza os bancos uma vez por dia; buscamos de manhã e à noite.
Schedule::command('bank:sync')
    ->twiceDaily(7, 19)
    ->timezone('America/Sao_Paulo')
    ->withoutOverlapping();

// Mantém os previstos das contas fixas até o fim do mês seguinte.
Schedule::command('recurring:generate')
    ->dailyAt('03:00')
    ->timezone('America/Sao_Paulo')
    ->withoutOverlapping();

// Resumo semanal por e-mail, segunda de manhã.
Schedule::command('summary:weekly')
    ->weeklyOn(1, '08:00')
    ->timezone('America/Sao_Paulo')
    ->withoutOverlapping();
