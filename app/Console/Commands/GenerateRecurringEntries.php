<?php

namespace App\Console\Commands;

use App\Models\House;
use App\Services\HouseDataVersion;
use App\Services\RecurringEntryService;
use Illuminate\Console\Command;

/** Mantém os previstos das contas fixas gerados até o fim do mês seguinte. */
class GenerateRecurringEntries extends Command
{
    protected $signature = 'recurring:generate';

    protected $description = 'Gera os lançamentos previstos das contas fixas de todas as casas';

    public function handle(RecurringEntryService $recurring, HouseDataVersion $versions): int
    {
        $total = 0;

        House::query()->whereHas('recurringEntries')->each(function (House $house) use ($recurring, $versions, &$total) {
            $created = $recurring->generateForHouse($house);
            $total += $created;

            if ($created > 0) {
                $versions->bump((int) $house->id);
            }
        });

        $this->info("{$total} previsto(s) gerado(s).");

        return self::SUCCESS;
    }
}
