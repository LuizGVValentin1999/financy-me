<?php

namespace App\Services;

use App\Models\FinancialEntry;
use App\Models\House;
use App\Support\LocalDate;

/** Monta os números do resumo semanal por e-mail de uma casa. */
class WeeklySummaryBuilder
{
    public function __construct(private readonly CashFlowService $cashFlow)
    {
    }

    /** @return array<string, mixed> */
    public function build(House $house): array
    {
        $today = LocalDate::today();
        $weekStart = $today->subDays(7);
        $nextWeek = $today->addDays(7);

        $lastWeek = $this->cashFlow->realized(FinancialEntry::query()->where('house_id', $house->id))
            ->where('is_transfer', false)
            ->whereDate('moved_at', '>', $weekStart->toDateString())
            ->selectRaw("SUM(CASE WHEN direction = 'inflow' THEN amount ELSE 0 END) AS inflow")
            ->selectRaw("SUM(CASE WHEN direction = 'outflow' THEN amount ELSE 0 END) AS outflow")
            ->first();

        $upcoming = $this->cashFlow->pending(FinancialEntry::query()->where('house_id', $house->id))
            ->whereDate('moved_at', '<=', $nextWeek->toDateString())
            ->whereDate('moved_at', '>=', $today->toDateString())
            ->orderBy('moved_at')
            ->get(['description', 'direction', 'amount', 'moved_at']);

        // Todas as previstas vencidas, inclusive as deste mês.
        $overdue = FinancialEntry::query()
            ->where('house_id', $house->id)
            ->where('status', FinancialEntry::STATUS_PLANNED)
            ->whereDate('moved_at', '<', $today->toDateString())
            ->orderBy('moved_at')
            ->get(['description', 'direction', 'amount', 'moved_at']);

        $month = $this->cashFlow->monthSummary($house, $today->startOfMonth());

        return [
            'house' => $house->name,
            'spent_last_week' => round((float) ($lastWeek?->outflow ?? 0), 2),
            'received_last_week' => round((float) ($lastWeek?->inflow ?? 0), 2),
            'balance_today' => $month['balance_today'],
            'projected_end_balance' => $month['projected_end_balance'],
            'overdue' => $overdue->map(fn (FinancialEntry $entry) => [
                'description' => $entry->description,
                'direction' => $entry->direction,
                'amount' => (float) $entry->amount,
                'moved_at' => $entry->moved_at->toDateString(),
            ])->all(),
            'upcoming' => $upcoming->map(fn (FinancialEntry $entry) => [
                'description' => $entry->description ?: 'Sem descrição',
                'direction' => $entry->direction,
                'amount' => (float) $entry->amount,
                'date' => $entry->moved_at->format('d/m'),
            ])->all(),
            // Só os orçamentos que merecem atenção (80% ou mais).
            'budgets' => array_values(array_filter($month['budgets'], fn (array $budget) => $budget['percent'] >= 80)),
            'pending_bank_transactions' => $month['pending_bank_transactions'],
        ];
    }

    /** Vale a pena mandar? Sem movimento nem contas, não incomoda ninguém. */
    public function hasContent(array $summary): bool
    {
        return $summary['spent_last_week'] > 0
            || $summary['received_last_week'] > 0
            || $summary['upcoming'] !== []
            || $summary['overdue'] !== []
            || $summary['budgets'] !== [];
    }
}
