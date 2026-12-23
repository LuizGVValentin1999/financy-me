<?php

namespace App\Services;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Category;
use App\Models\FinancialEntry;
use App\Models\House;
use App\Support\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Regras de saldo e projeção.
 *
 * - Realizado: lançamento pago com data até hoje. É o que compõe o saldo atual.
 * - Pendente: previsto (conta a pagar/receber) ou com data futura, como as
 *   parcelas de uma compra. Entra só na projeção.
 */
class CashFlowService
{
    /**
     * Saldo atual de cada conta: inicial + entradas − saídas realizadas.
     *
     * @param array<int, int>|null $accountIds
     * @return array<int, float>
     */
    public function accountBalances(House $house, ?array $accountIds = null): array
    {
        $accounts = Account::query()
            ->where('house_id', $house->id)
            ->when($accountIds !== null, fn (Builder $query) => $query->whereIn('id', $accountIds))
            ->get(['id', 'initial_balance']);

        $movements = $this->realized(FinancialEntry::query()->where('house_id', $house->id))
            ->whereIn('account_id', $accounts->pluck('id'))
            ->groupBy('account_id')
            ->selectRaw("account_id, SUM(CASE WHEN direction = 'inflow' THEN amount ELSE -amount END) AS total")
            ->pluck('total', 'account_id');

        return $accounts
            ->mapWithKeys(fn (Account $account) => [
                $account->id => round((float) $account->initial_balance + (float) ($movements[$account->id] ?? 0), 2),
            ])
            ->all();
    }

    /** Saldo de hoje + tudo que ainda vai entrar ou sair até a data. */
    public function projectedBalance(House $house, CarbonImmutable $until): float
    {
        $pending = $this->pending(FinancialEntry::query()->where('house_id', $house->id))
            ->whereDate('moved_at', '<=', $until->toDateString())
            ->selectRaw("SUM(CASE WHEN direction = 'inflow' THEN amount ELSE -amount END) AS total")
            ->value('total');

        return round(array_sum($this->accountBalances($house)) + (float) $pending, 2);
    }

    /** @return array<string, mixed> tudo que a tela "Meu mês" e o resumo semanal precisam */
    public function monthSummary(House $house, CarbonImmutable $month): array
    {
        $today = LocalDate::today();
        $start = $month->startOfMonth();
        $end = $month->endOfMonth()->startOfDay();
        $isPast = $end->lt($today);

        $entries = FinancialEntry::query()
            ->where('house_id', $house->id)
            ->whereBetween('moved_at', [$start->toDateString(), $end->toDateString()])
            ->with(['account:id,name', 'category:id,name,color'])
            ->orderBy('moved_at')
            ->orderBy('id')
            ->get();

        $isPending = fn (FinancialEntry $entry) => $entry->isPlanned() || $entry->moved_at->gt($today);
        [$pending, $realized] = $entries->partition($isPending);

        // Atrasadas: previstas vencidas antes do mês visto que ninguém marcou como
        // pagas. Num mês futuro o corte é hoje: o que vence até lá ainda não atrasou.
        // As atrasadas do próprio mês já aparecem na lista do mês, marcadas.
        $overdue = $isPast ? collect() : FinancialEntry::query()
            ->where('house_id', $house->id)
            ->where('status', FinancialEntry::STATUS_PLANNED)
            ->whereDate('moved_at', '<', $start->min($today)->toDateString())
            ->with(['account:id,name', 'category:id,name,color'])
            ->orderBy('moved_at')
            ->get();

        // Transferências entre contas não são gasto nem receita.
        $sum = fn (Collection $items, string $direction) => round(
            (float) $items->where('direction', $direction)->where('is_transfer', false)->sum(fn (FinancialEntry $entry) => (float) $entry->amount),
            2,
        );

        $balances = $this->accountBalances($house);

        return [
            'month' => $start->format('Y-m'),
            'today' => $today->toDateString(),
            'is_past' => $isPast,
            'balance_today' => round(array_sum($balances), 2),
            'projected_end_balance' => $isPast ? null : $this->projectedBalance($house, $end),
            'inflow' => ['realized' => $sum($realized, 'inflow'), 'pending' => $sum($pending, 'inflow')],
            'outflow' => ['realized' => $sum($realized, 'outflow'), 'pending' => $sum($pending, 'outflow')],
            'overdue' => $overdue->map(fn (FinancialEntry $entry) => $this->entryPayload($entry, $today))->values()->all(),
            'upcoming' => $pending->map(fn (FinancialEntry $entry) => $this->entryPayload($entry, $today))->values()->all(),
            'budgets' => $this->budgets($house, $entries, $today),
            'cards' => $this->cards($house),
            'accounts' => Account::query()
                ->where('house_id', $house->id)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Account $account) => [
                    'id' => $account->id,
                    'name' => $account->name,
                    'balance' => $balances[$account->id] ?? 0.0,
                ])
                ->all(),
            'pending_bank_transactions' => BankTransaction::query()
                ->where('house_id', $house->id)
                ->where('status', BankTransaction::STATUS_PENDING)
                ->count(),
        ];
    }

    public function realized(Builder $query): Builder
    {
        return $query
            ->where('status', FinancialEntry::STATUS_PAID)
            ->whereDate('moved_at', '<=', LocalDate::todayString());
    }

    public function pending(Builder $query): Builder
    {
        return $query->where(fn (Builder $inner) => $inner
            ->where('status', FinancialEntry::STATUS_PLANNED)
            ->orWhereDate('moved_at', '>', LocalDate::todayString()));
    }

    /** @return array<int, array<string, mixed>> */
    private function budgets(House $house, Collection $monthEntries, CarbonImmutable $today): array
    {
        $outflows = $monthEntries->where('direction', 'outflow')->where('is_transfer', false);

        return Category::query()
            ->where('house_id', $house->id)
            ->whereNotNull('monthly_budget')
            ->where('monthly_budget', '>', 0)
            ->orderBy('name')
            ->get(['id', 'name', 'color', 'monthly_budget'])
            ->map(function (Category $category) use ($outflows, $today) {
                $ofCategory = $outflows->where('category_id', $category->id);
                $spent = (float) $ofCategory
                    ->reject(fn (FinancialEntry $entry) => $entry->isPlanned() || $entry->moved_at->gt($today))
                    ->sum(fn (FinancialEntry $entry) => (float) $entry->amount);
                $planned = (float) $ofCategory->sum(fn (FinancialEntry $entry) => (float) $entry->amount) - $spent;
                $budget = (float) $category->monthly_budget;

                return [
                    'category' => ['id' => $category->id, 'name' => $category->name, 'color' => $category->color],
                    'budget' => $budget,
                    'spent' => round($spent, 2),
                    'planned' => round($planned, 2),
                    'percent' => $budget > 0 ? (int) round(($spent / $budget) * 100) : 0,
                ];
            })
            ->sortByDesc('percent')
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> faturas dos cartões conectados pelo Open Finance */
    private function cards(House $house): array
    {
        return BankAccount::query()
            ->where('house_id', $house->id)
            ->where('type', 'CREDIT')
            ->orderBy('name')
            ->get()
            ->map(fn (BankAccount $card) => [
                'id' => $card->id,
                'name' => $card->name,
                'bill_amount' => $card->balance !== null ? (float) $card->balance : null,
                'bill_due_date' => $card->bill_due_date?->toDateString(),
                'bill_close_date' => $card->bill_close_date?->toDateString(),
                'minimum_payment' => $card->minimum_payment !== null ? (float) $card->minimum_payment : null,
                'credit_limit' => $card->credit_limit !== null ? (float) $card->credit_limit : null,
                'available_credit_limit' => $card->available_credit_limit !== null ? (float) $card->available_credit_limit : null,
            ])
            ->all();
    }

    /** @return array<string, mixed> */
    private function entryPayload(FinancialEntry $entry, CarbonImmutable $today): array
    {
        return [
            'id' => $entry->id,
            'description' => $entry->description,
            'direction' => $entry->direction,
            'amount' => (float) $entry->amount,
            'moved_at' => $entry->moved_at?->toDateString(),
            'status' => $entry->status,
            'origin' => $entry->origin,
            'is_overdue' => $entry->isPlanned() && $entry->moved_at->lt($today),
            'recurring_entry_id' => $entry->recurring_entry_id,
            'account' => $entry->account ? ['id' => $entry->account->id, 'name' => $entry->account->name] : null,
            'category' => $entry->category ? [
                'id' => $entry->category->id,
                'name' => $entry->category->name,
                'color' => $entry->category->color,
            ] : null,
        ];
    }
}
