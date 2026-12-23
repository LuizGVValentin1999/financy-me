<?php

namespace App\Http\Controllers;

use App\Services\CashFlowService;
use App\Services\RecurringEntryService;
use App\Support\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** "Meu mês": o que entrou, o que falta pagar e quanto vai sobrar. */
class MonthController extends Controller
{
    public function __invoke(Request $request, CashFlowService $cashFlow, RecurringEntryService $recurring): Response
    {
        $house = $request->user()->getCurrentHouse();
        $month = $this->month($request->query('month'));

        // Garante as contas fixas previstas até o fim do mês visto (até 12 meses à frente).
        $recurring->generateForHouse($house, $month->endOfMonth()->startOfDay());

        return Inertia::render('Month/Index', [
            'summary' => $cashFlow->monthSummary($house, $month),
            'accounts' => $house->accounts()->orderBy('name')->get(['id', 'code', 'name']),
            'categories' => $house->categories()->orderBy('name')->get(['id', 'code', 'name', 'color']),
            'maxMonth' => $recurring->maxHorizon()->format('Y-m'),
        ]);
    }

    private function month(mixed $value): CarbonImmutable
    {
        $current = LocalDate::today()->startOfMonth();

        if (! is_string($value) || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value)) {
            return $current;
        }

        $month = CarbonImmutable::parse($value.'-01', config('app.timezone'));

        // Limites: 5 anos para trás, 12 meses para frente.
        return $month->max($current->subYears(5))->min($current->addMonthsNoOverflow(12));
    }
}
