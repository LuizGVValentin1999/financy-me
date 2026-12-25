<?php

namespace App\Services;

use App\Models\House;
use App\Models\Investment;
use App\Models\InvestmentTransaction;
use App\Support\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Transforma as posições do Open Finance em informações úteis.
 *
 * Pelo Open Finance o Pluggy não manda rentabilidade nem lucro (vêm nulos),
 * então tudo aqui sai do que chega: saldo, valor aplicado, taxa contratada,
 * datas, emissor e movimentações.
 */
class InvestmentInsights
{
    /** Garantia do FGC por CPF e por instituição (Resolução CMN 4.222). */
    public const FGC_LIMIT = 250000.0;

    /** Produtos cobertos pelo FGC entre os subtipos que o Pluggy usa. */
    private const FGC_SUBTYPES = ['CDB', 'LCI', 'LCA', 'LC', 'LIG'];

    /** Renda fixa isenta de IR para pessoa física. */
    private const TAX_EXEMPT_SUBTYPES = ['LCI', 'LCA', 'CRI', 'CRA', 'LIG'];

    /** Renda fixa com IR regressivo (debêntures incentivadas são exceção). */
    private const REGRESSIVE_TAX_SUBTYPES = ['CDB', 'LC', 'LF', 'TREASURY', 'DEBENTURES'];

    /** Tabela regressiva: até N dias => alíquota. */
    private const TAX_BRACKETS = [
        [180, 22.5],
        [360, 20.0],
        [720, 17.5],
    ];

    private const TYPE_LABELS = [
        'FIXED_INCOME' => 'Renda fixa',
        'MUTUAL_FUND' => 'Fundos',
        'EQUITY' => 'Ações e FIIs',
        'ETF' => 'ETFs',
        'SECURITY' => 'Previdência',
        'COE' => 'COE',
        'OTHER' => 'Outros',
    ];

    private const SUBTYPE_LABELS = [
        'CDB' => 'CDB',
        'LCI' => 'LCI',
        'LCA' => 'LCA',
        'LC' => 'Letra de câmbio',
        'LIG' => 'LIG',
        'LF' => 'Letra financeira',
        'CRI' => 'CRI',
        'CRA' => 'CRA',
        'TREASURY' => 'Tesouro Direto',
        'DEBENTURES' => 'Debênture',
        'RETIREMENT' => 'Previdência',
        'PGBL' => 'PGBL',
        'VGBL' => 'VGBL',
        'INVESTMENT_FUND' => 'Fundo de investimento',
        'STOCK_FUND' => 'Fundo de ações',
        'MULTIMARKET_FUND' => 'Fundo multimercado',
        'EXCHANGE_FUND' => 'Fundo cambial',
        'FIXED_INCOME_FUND' => 'Fundo de renda fixa',
        'FIP_FUND' => 'FIP',
        'OFFSHORE_FUND' => 'Fundo no exterior',
        'ETF_FUND' => 'Fundo de ETF',
        'STOCK' => 'Ação',
        'BDR' => 'BDR',
        'REAL_ESTATE_FUND' => 'Fundo imobiliário',
        'DERIVATIVES' => 'Derivativo',
        'OPTION' => 'Opção',
        'ETF' => 'ETF',
        'STRUCTURED_NOTE' => 'COE',
    ];

    private const INDEX_LABELS = [
        'CDI' => 'CDI',
        'SELIC' => 'Selic',
        'IPCA' => 'IPCA',
        'IGPM' => 'IGP-M',
        'DOLAR' => 'dólar',
        'EURO' => 'euro',
    ];

    /** @return array<string, mixed> */
    public function for(House $house): array
    {
        $today = LocalDate::today();

        $investments = Investment::query()
            ->where('house_id', $house->id)
            ->where(fn ($query) => $query
                ->whereNull('status')
                ->orWhere('status', '!=', Investment::STATUS_TOTAL_WITHDRAWAL))
            ->with('bankConnection:id,name')
            ->orderByDesc('balance')
            ->get();

        $income = InvestmentTransaction::query()
            ->where('house_id', $house->id)
            ->whereIn('type', [InvestmentTransaction::TYPE_INTEREST, InvestmentTransaction::TYPE_AMORTIZATION])
            ->whereDate('date', '>', $today->subYear()->toDateString())
            ->whereDate('date', '<=', $today->toDateString())
            ->get(['investment_id', 'type', 'date', 'amount', 'net_amount']);

        $total = round((float) $investments->sum('balance'), 2);
        $withOriginal = $investments->filter(fn (Investment $item) => $item->amount_original !== null);

        return [
            'summary' => [
                'net' => $total,
                'gross' => round((float) $investments->sum('amount'), 2),
                'taxes' => round((float) $investments->sum(fn (Investment $item) => (float) $item->taxes + (float) $item->taxes2), 2),
                // Só soma onde o banco informa o valor aplicado; senão a conta engana.
                'invested' => $withOriginal->isEmpty() ? null : round((float) $withOriginal->sum('amount_original'), 2),
                'result' => $withOriginal->isEmpty()
                    ? null
                    : round((float) $withOriginal->sum(fn (Investment $item) => (float) $item->balance - (float) $item->amount_original), 2),
                'result_coverage' => $investments->isEmpty() ? 0 : round($withOriginal->count() / $investments->count() * 100),
                'available' => round((float) $investments->sum(fn (Investment $item) => $this->availableNow($item, $today)), 2),
                'count' => $investments->count(),
                'income_12m' => round((float) $income->where('type', InvestmentTransaction::TYPE_INTEREST)->sum(fn ($t) => $this->transactionValue($t)), 2),
            ],
            'allocation' => $this->allocation($investments, $total),
            'maturities' => $this->maturities($investments, $today),
            'income_by_month' => $this->incomeByMonth($income, $today),
            'alerts' => $this->alerts($investments, $total, $today),
            'investments' => $investments->map(fn (Investment $item) => $this->row($item, $total, $today))->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function row(Investment $item, float $total, CarbonImmutable $today): array
    {
        $result = $item->amount_original !== null ? round((float) $item->balance - (float) $item->amount_original, 2) : null;

        return [
            'id' => $item->id,
            'name' => $item->name,
            'type' => $item->type,
            'type_label' => self::TYPE_LABELS[$item->type] ?? 'Outros',
            'subtype_label' => $item->subtype ? (self::SUBTYPE_LABELS[$item->subtype] ?? $item->subtype) : null,
            'issuer' => $item->issuer,
            'institution' => $item->bankConnection?->name,
            'balance' => (float) $item->balance,
            'gross' => (float) $item->amount,
            'taxes' => round((float) $item->taxes + (float) $item->taxes2, 2),
            'invested' => $item->amount_original !== null ? (float) $item->amount_original : null,
            'result' => $result,
            'result_percent' => $result !== null && (float) $item->amount_original > 0
                ? round($result / (float) $item->amount_original * 100, 2)
                : null,
            'share' => $total > 0 ? round((float) $item->balance / $total * 100, 1) : 0,
            'rate_label' => $this->rateLabel($item),
            'twelve_months_rate' => $item->last_twelve_months_rate,
            'issue_date' => $item->issue_date?->toDateString(),
            'due_date' => $item->due_date?->toDateString(),
            'days_to_due' => $item->due_date ? $this->daysBetween($today, $item->due_date) : null,
            'grace_period_date' => $item->grace_period_date && $item->grace_period_date->toDateString() > $today->toDateString()
                ? $item->grace_period_date->toDateString()
                : null,
            'available' => $item->amount_withdrawal !== null ? (float) $item->amount_withdrawal : null,
            'reference_date' => $item->reference_date?->toDateString(),
            'tax' => $this->taxInfo($item, $today),
            'fgc' => in_array($item->subtype, self::FGC_SUBTYPES, true),
        ];
    }

    /**
     * Remuneração contratada em texto. O Pluggy manda o percentual do índice em
     * "rate" (110 + CDI) e o spread em "fixedAnnualRate" (IPCA + 6,5).
     */
    private function rateLabel(Investment $item): ?string
    {
        $index = $item->rate_type ? (self::INDEX_LABELS[$item->rate_type] ?? $item->rate_type) : null;
        $fixed = $item->fixed_annual_rate;
        $rate = $item->rate;

        if ($index === null) {
            $prefixed = $fixed ?? $rate;

            return $prefixed !== null && $prefixed > 0 ? 'Prefixado '.$this->percent($prefixed).' a.a.' : null;
        }

        if (in_array($item->rate_type, ['CDI', 'SELIC'], true) && $rate !== null && $rate > 0 && ! $fixed) {
            return $this->percent($rate).' do '.$index;
        }

        $spread = $fixed ?? $rate;

        return $spread !== null && $spread > 0 ? $index.' + '.$this->percent($spread).' a.a.' : $index;
    }

    /**
     * IR da renda fixa: isento, ou a faixa da tabela regressiva hoje e quando
     * ela cai. Usa a data de aplicação (issueDate na renda fixa).
     *
     * @return array<string, mixed>|null
     */
    private function taxInfo(Investment $item, CarbonImmutable $today): ?array
    {
        if (in_array($item->subtype, self::TAX_EXEMPT_SUBTYPES, true)) {
            return ['exempt' => true, 'label' => 'Isento de IR'];
        }

        if ($item->type !== 'FIXED_INCOME'
            || ! in_array($item->subtype, self::REGRESSIVE_TAX_SUBTYPES, true)
            || $item->issue_date === null) {
            return null;
        }

        $days = $this->daysBetween($item->issue_date, $today);
        $rate = 15.0;
        $nextChange = null;

        foreach (self::TAX_BRACKETS as [$limit, $bracketRate]) {
            if ($days <= $limit) {
                $rate = $bracketRate;
                $nextChange = $limit + 1;
                break;
            }
        }

        $nextRate = match (true) {
            $nextChange === 181 => 20.0,
            $nextChange === 361 => 17.5,
            $nextChange === 721 => 15.0,
            default => null,
        };

        return [
            'exempt' => false,
            'label' => 'IR '.$this->percent($rate).' sobre o rendimento',
            'rate' => $rate,
            'next_rate' => $nextRate,
            'next_rate_date' => $nextChange !== null ? $item->issue_date->addDays($nextChange)->toDateString() : null,
            'days_to_next_rate' => $nextChange !== null ? $nextChange - $days : null,
            'note' => $item->subtype === 'DEBENTURES' ? 'Se for debênture incentivada, é isenta.' : null,
        ];
    }

    private function availableNow(Investment $item, CarbonImmutable $today): float
    {
        if ($item->grace_period_date && $item->grace_period_date->toDateString() > $today->toDateString()) {
            return 0.0;
        }

        return (float) ($item->amount_withdrawal ?? 0);
    }

    /** @return array<int, array<string, mixed>> */
    private function allocation(Collection $investments, float $total): array
    {
        return $investments
            ->groupBy('type')
            ->map(fn (Collection $group, string $type) => [
                'type' => $type,
                'label' => self::TYPE_LABELS[$type] ?? 'Outros',
                'amount' => round((float) $group->sum('balance'), 2),
                'percent' => $total > 0 ? round((float) $group->sum('balance') / $total * 100, 1) : 0,
                'count' => $group->count(),
            ])
            ->sortByDesc('amount')
            ->values()
            ->all();
    }

    /** Vencimentos nos próximos 12 meses. */
    private function maturities(Collection $investments, CarbonImmutable $today): array
    {
        return $investments
            ->filter(fn (Investment $item) => $item->due_date
                && $item->due_date->toDateString() >= $today->toDateString()
                && $item->due_date->toDateString() <= $today->addYear()->toDateString())
            ->sortBy('due_date')
            ->map(fn (Investment $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'due_date' => $item->due_date->toDateString(),
                'days' => $this->daysBetween($today, $item->due_date),
                'amount' => (float) $item->balance,
            ])
            ->values()
            ->all();
    }

    /** Proventos e amortizações por mês, últimos 12 meses (inclui o atual). */
    private function incomeByMonth(Collection $income, CarbonImmutable $today): array
    {
        $months = [];
        for ($offset = 11; $offset >= 0; $offset--) {
            $months[$today->startOfMonth()->subMonths($offset)->format('Y-m')] = ['interest' => 0.0, 'amortization' => 0.0];
        }

        foreach ($income as $transaction) {
            $key = $transaction->date->format('Y-m');
            if (! isset($months[$key])) {
                continue;
            }

            $bucket = $transaction->type === InvestmentTransaction::TYPE_INTEREST ? 'interest' : 'amortization';
            $months[$key][$bucket] += $this->transactionValue($transaction);
        }

        return collect($months)
            ->map(fn (array $values, string $month) => [
                'month' => $month,
                'interest' => round($values['interest'], 2),
                'amortization' => round($values['amortization'], 2),
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array{level: string, title: string, description: string}> */
    private function alerts(Collection $investments, float $total, CarbonImmutable $today): array
    {
        $alerts = [];

        // FGC: soma por emissor só dos produtos cobertos.
        $investments
            ->filter(fn (Investment $item) => in_array($item->subtype, self::FGC_SUBTYPES, true) && filled($item->issuer))
            ->groupBy(fn (Investment $item) => mb_strtolower(trim($item->issuer)))
            ->each(function (Collection $group) use (&$alerts) {
                $amount = (float) $group->sum('amount');
                if ($amount > self::FGC_LIMIT) {
                    $alerts[] = [
                        'level' => 'warning',
                        'title' => 'Acima da garantia do FGC em '.$group->first()->issuer,
                        'description' => 'Você tem '.$this->money($amount).' em CDB/LCI/LCA desse emissor. O FGC garante até R$ 250.000,00 por CPF em cada instituição; o que passar disso fica sem garantia.',
                    ];
                }
            });

        foreach ($investments as $item) {
            if ($item->due_date
                && $item->due_date->toDateString() >= $today->toDateString()
                && $item->due_date->toDateString() <= $today->addDays(30)->toDateString()) {
                $days = $this->daysBetween($today, $item->due_date);
                $alerts[] = [
                    'level' => 'info',
                    'title' => $item->name.' vence '.($days === 0 ? 'hoje' : "em {$days} dia(s)"),
                    'description' => $this->money((float) $item->balance).' voltam para a conta. Vale decidir antes onde reinvestir.',
                ];
            }

            $tax = $this->taxInfo($item, $today);
            if (($tax['days_to_next_rate'] ?? null) !== null && $tax['days_to_next_rate'] <= 30 && (float) $item->amount_withdrawal > 0) {
                $alerts[] = [
                    'level' => 'info',
                    'title' => 'IR de '.$item->name.' cai em '.$tax['days_to_next_rate'].' dia(s)',
                    'description' => 'A alíquota passa de '.$this->percent($tax['rate']).' para '.$this->percent($tax['next_rate']).'. Se for resgatar, esperar até '.CarbonImmutable::parse($tax['next_rate_date'])->format('d/m/Y').' paga menos imposto.',
                ];
            }
        }

        // Concentração: mais da metade em um único investimento.
        $largest = $investments->first();
        if ($largest && $total > 0 && $investments->count() > 1 && (float) $largest->balance / $total > 0.5) {
            $alerts[] = [
                'level' => 'info',
                'title' => 'Carteira concentrada',
                'description' => round((float) $largest->balance / $total * 100).'% do total está em '.$largest->name.'.',
            ];
        }

        return $alerts;
    }

    /** Dias de calendário entre duas datas, sem efeito de fuso/horário. */
    private function daysBetween(\DateTimeInterface $from, \DateTimeInterface $to): int
    {
        return (int) round(
            (strtotime($to->format('Y-m-d').' 00:00:00 UTC') - strtotime($from->format('Y-m-d').' 00:00:00 UTC')) / 86400,
        );
    }

    private function transactionValue(InvestmentTransaction $transaction): float
    {
        return abs((float) ($transaction->net_amount ?? $transaction->amount ?? 0));
    }

    private function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',').'%';
    }

    private function money(float $value): string
    {
        return 'R$ '.number_format($value, 2, ',', '.');
    }
}
