<?php

namespace App\Services;

use App\Models\FinancialEntry;
use App\Models\House;
use App\Models\RecurringEntry;
use App\Support\DescriptionNormalizer;
use App\Support\LocalDate;
use Illuminate\Support\Collection;

/**
 * Procura cobranças que se repetem todo mês (assinaturas, mensalidades) nos
 * lançamentos pagos dos últimos 6 meses.
 *
 * Critério: mesma descrição (normalizada) em pelo menos 3 meses diferentes,
 * valores parecidos (até 30% da mediana) e a última cobrança há no máximo 45 dias.
 */
class SubscriptionDetector
{
    private const LOOKBACK_MONTHS = 6;
    private const MIN_MONTHS = 3;
    private const AMOUNT_TOLERANCE = 0.30;
    private const MAX_DAYS_SINCE_LAST = 45;

    // Compras e parcelas não são assinatura.
    private const EXCLUDED_ORIGINS = ['manual_purchase', 'invoice_purchase', 'invoice_discount'];

    /** @return array<int, array<string, mixed>> */
    public function detect(House $house): array
    {
        $today = LocalDate::today();

        $entries = FinancialEntry::query()
            ->where('house_id', $house->id)
            ->where('direction', 'outflow')
            ->where('is_transfer', false)
            ->where('status', FinancialEntry::STATUS_PAID)
            ->whereNull('recurring_entry_id')
            ->whereNotIn('origin', self::EXCLUDED_ORIGINS)
            ->whereBetween('moved_at', [
                $today->subMonthsNoOverflow(self::LOOKBACK_MONTHS)->startOfMonth()->toDateString(),
                $today->toDateString(),
            ])
            ->whereNotNull('description')
            ->with(['account:id,name', 'category:id,name,color'])
            ->orderBy('moved_at')
            ->get()
            // "(3/10)" no fim indica parcela, não assinatura.
            ->reject(fn (FinancialEntry $entry) => preg_match('/\(\d+\/\d+\)\s*$/', (string) $entry->description) === 1);

        $registered = RecurringEntry::query()
            ->where('house_id', $house->id)
            ->where('is_active', true)
            ->pluck('description')
            ->map(fn ($description) => DescriptionNormalizer::normalize($description))
            ->filter()
            ->all();

        return $entries
            ->groupBy(fn (FinancialEntry $entry) => DescriptionNormalizer::normalize($entry->description))
            ->reject(fn (Collection $group, string $key) => $key === '')
            ->map(fn (Collection $group, string $key) => $this->analyze($group, $key, $registered, $today))
            ->filter()
            ->sortByDesc('yearly_amount')
            ->values()
            ->all();
    }

    /**
     * @param Collection<int, FinancialEntry> $group
     * @param array<int, string> $registered
     * @return array<string, mixed>|null
     */
    private function analyze(Collection $group, string $key, array $registered, $today): ?array
    {
        $amounts = $group->map(fn (FinancialEntry $entry) => (float) $entry->amount)->sort()->values();
        $median = (float) $amounts->median();
        if ($median <= 0) {
            return null;
        }

        $similar = $group->filter(
            fn (FinancialEntry $entry) => abs((float) $entry->amount - $median) <= $median * self::AMOUNT_TOLERANCE,
        );
        $months = $similar->map(fn (FinancialEntry $entry) => $entry->moved_at->format('Y-m'))->unique();

        if ($months->count() < self::MIN_MONTHS) {
            return null;
        }

        /** @var FinancialEntry $last */
        $last = $similar->sortBy('moved_at')->last();
        if ($last->moved_at->diffInDays($today) > self::MAX_DAYS_SINCE_LAST) {
            return null;
        }

        $isRegistered = collect($registered)->contains(
            fn (string $description) => $description === $key || str_contains($key, $description) || str_contains($description, $key),
        );

        return [
            'key' => $key,
            'description' => $last->description,
            'amount' => round($median, 2),
            'last_amount' => (float) $last->amount,
            'yearly_amount' => round($median * 12, 2),
            'months' => $months->count(),
            'last_date' => $last->moved_at->toDateString(),
            'day_of_month' => (int) $last->moved_at->day,
            'account' => $last->account ? ['id' => $last->account->id, 'name' => $last->account->name] : null,
            'category' => $last->category ? [
                'id' => $last->category->id,
                'name' => $last->category->name,
                'color' => $last->category->color,
            ] : null,
            'is_registered' => $isRegistered,
        ];
    }
}
