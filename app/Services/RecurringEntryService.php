<?php

namespace App\Services;

use App\Models\FinancialEntry;
use App\Models\House;
use App\Models\RecurringEntry;
use App\Support\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Gera os lançamentos previstos das contas fixas.
 *
 * Cada regra guarda até onde já gerou ("generated_until"): assim um previsto
 * apagado pelo usuário não volta, e rodar de novo não duplica nada. Cada mês
 * (ou ano, nas anuais) tem no máximo um lançamento da regra.
 */
class RecurringEntryService
{
    /** Por padrão mantemos previstos gerados até o fim do mês seguinte. */
    public function defaultHorizon(): CarbonImmutable
    {
        return LocalDate::today()->addMonthNoOverflow()->endOfMonth()->startOfDay();
    }

    /** Até 12 meses à frente, para a projeção de meses futuros. */
    public function maxHorizon(): CarbonImmutable
    {
        return LocalDate::today()->addMonthsNoOverflow(12)->endOfMonth()->startOfDay();
    }

    public function generateForHouse(House $house, ?CarbonImmutable $until = null): int
    {
        $created = 0;

        RecurringEntry::query()
            ->where('house_id', $house->id)
            ->where('is_active', true)
            ->get()
            ->each(function (RecurringEntry $rule) use ($until, &$created) {
                $created += $this->generate($rule, $until);
            });

        return $created;
    }

    public function generate(RecurringEntry $rule, ?CarbonImmutable $until = null): int
    {
        $until = ($until ?? $this->defaultHorizon())->min($this->maxHorizon());
        $created = 0;

        // A regra fica travada durante a geração: duas abas abrindo "Meu mês" ao
        // mesmo tempo não geram em dobro nem batem no índice único.
        DB::transaction(function () use ($rule, $until, &$created) {
            $locked = RecurringEntry::query()->withoutGlobalScopes()->lockForUpdate()->find($rule->id);
            if (! $locked || ! $locked->is_active) {
                return;
            }

            $limit = $locked->ends_on ? $until->min(CarbonImmutable::parse($locked->ends_on)) : $until;

            // Começa depois do que já foi gerado; na primeira vez, a partir de hoje
            // (ocorrências passadas provavelmente já foram pagas e lançadas).
            $from = $locked->generated_until
                ? CarbonImmutable::parse($locked->generated_until)->addDay()
                : LocalDate::today()->max(CarbonImmutable::parse($locked->starts_on));

            if ($from->gt($limit)) {
                return;
            }

            foreach ($this->occurrences($locked, $from, $limit) as $date) {
                // Uma por período (mês ou ano): se o dia da regra mudou, o mês que
                // já tem a sua (paga ou prevista) não ganha outra.
                if ($this->periodHasEntry($locked, $date)) {
                    continue;
                }

                FinancialEntry::query()->create([
                    'house_id' => $locked->house_id,
                    'account_id' => $locked->account_id,
                    'category_id' => $locked->category_id,
                    'direction' => $locked->direction,
                    'origin' => 'manual',
                    'status' => FinancialEntry::STATUS_PLANNED,
                    'amount' => $locked->amount,
                    'moved_at' => $date->toDateString(),
                    'description' => $locked->description,
                    'recurring_entry_id' => $locked->id,
                    'recurrence_date' => $date->toDateString(),
                ]);
                $created++;
            }

            if (! $locked->generated_until || CarbonImmutable::parse($locked->generated_until)->lt($limit)) {
                $locked->forceFill(['generated_until' => $limit->toDateString()])->save();
            }
        });

        $rule->refresh();

        return $created;
    }

    /**
     * Depois de editar a regra: aplica a mudança aos previstos futuros que já
     * existem, sem apagar nem recriar. Assim um previsto que o usuário apagou
     * (pular um mês) não volta, e o que ele ajustou à mão só muda no campo que
     * mudou na regra. Pagos e passados não mudam.
     *
     * @param array<string, mixed> $changed atributos alterados (getChanges)
     */
    public function applyChanges(RecurringEntry $rule, array $changed, bool $wasActive): void
    {
        if (! $rule->is_active) {
            $this->deleteFuturePlanned($rule);

            return;
        }

        DB::transaction(function () use ($rule, $changed, $wasActive) {
            $scheduleChanged = array_intersect_key($changed, array_flip(['frequency', 'month_of_year'])) !== [];

            if (! $wasActive || $scheduleChanged) {
                // Reativada ou com outra frequência: refaz a partir de hoje.
                // Períodos que já têm a sua (paga ou prevista) continuam como estão.
                if ($scheduleChanged) {
                    $this->deleteFuturePlanned($rule);
                }
                $rule->forceFill(['generated_until' => LocalDate::today()->subDay()->toDateString()])->save();

                return;
            }

            $future = FinancialEntry::query()
                ->where('recurring_entry_id', $rule->id)
                ->where('status', FinancialEntry::STATUS_PLANNED)
                ->whereDate('moved_at', '>=', LocalDate::todayString())
                ->get();

            $fields = array_intersect_key(
                $rule->only(['amount', 'description', 'account_id', 'category_id', 'direction']),
                $changed,
            );

            foreach ($future as $entry) {
                $date = CarbonImmutable::parse($entry->recurrence_date ?? $entry->moved_at);

                // Fora da nova vigência: sai.
                if ($date->lt(CarbonImmutable::parse($rule->starts_on))
                    || ($rule->ends_on && $date->gt(CarbonImmutable::parse($rule->ends_on)))) {
                    $entry->delete();

                    continue;
                }

                $updates = $fields;
                if (array_key_exists('day_of_month', $changed)) {
                    $newDate = $date->setDay(min((int) $rule->day_of_month, $date->daysInMonth));
                    $updates['moved_at'] = $newDate->toDateString();
                    $updates['recurrence_date'] = $newDate->toDateString();
                }

                if ($updates !== []) {
                    $entry->update($updates);
                }
            }
        });

        $this->generate($rule->fresh());
    }

    public function deleteFuturePlanned(RecurringEntry $rule): int
    {
        return FinancialEntry::query()
            ->where('recurring_entry_id', $rule->id)
            ->where('status', FinancialEntry::STATUS_PLANNED)
            ->whereDate('moved_at', '>=', LocalDate::todayString())
            ->delete();
    }

    private function periodHasEntry(RecurringEntry $rule, CarbonImmutable $date): bool
    {
        $start = $rule->frequency === 'yearly' ? $date->startOfYear() : $date->startOfMonth();
        $end = $rule->frequency === 'yearly' ? $date->endOfYear() : $date->endOfMonth();

        return FinancialEntry::query()
            ->withoutGlobalScopes()
            ->where('recurring_entry_id', $rule->id)
            ->whereDate('recurrence_date', '>=', $start->toDateString())
            ->whereDate('recurrence_date', '<=', $end->toDateString())
            ->exists();
    }

    /** @return array<int, CarbonImmutable> */
    public function occurrences(RecurringEntry $rule, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $dates = [];
        $cursor = $from->startOfMonth();

        while ($cursor->lte($until)) {
            $isDueMonth = $rule->frequency === 'monthly'
                || (int) $cursor->month === (int) $rule->month_of_year;

            if ($isDueMonth) {
                // Dia 31 em fevereiro vira o último dia do mês.
                $date = $cursor->setDay(min((int) $rule->day_of_month, $cursor->daysInMonth));

                if ($date->gte($from) && $date->lte($until) && $date->gte(CarbonImmutable::parse($rule->starts_on))) {
                    $dates[] = $date;
                }
            }

            $cursor = $cursor->addMonthNoOverflow();
        }

        return $dates;
    }
}
