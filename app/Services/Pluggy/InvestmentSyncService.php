<?php

namespace App\Services\Pluggy;

use App\Models\BankConnection;
use App\Models\Investment;
use App\Models\InvestmentTransaction;
use App\Support\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Espelha os investimentos de um banco do Meu Pluggy: posição atual de cada
 * aplicação e as movimentações dos últimos 12 meses (para somar proventos).
 */
class InvestmentSyncService
{
    // Janela de movimentações: o bastante para "proventos nos últimos 12 meses".
    private const TRANSACTION_MONTHS = 13;

    public function __construct(private readonly PluggyClient $client)
    {
    }

    /** @return int quantidade de investimentos ativos sincronizados */
    public function sync(BankConnection $connection): int
    {
        $payloads = $this->client->listInvestments($connection->item_id);
        $from = LocalDate::today()->subMonths(self::TRANSACTION_MONTHS)->startOfMonth()->toDateString();
        $seen = [];
        $active = 0;

        foreach ($payloads as $payload) {
            if (! isset($payload['id'])) {
                continue;
            }

            $investment = $this->upsertInvestment($connection, $payload);
            $seen[] = $investment->id;

            if ($investment->status === Investment::STATUS_TOTAL_WITHDRAWAL) {
                continue;
            }

            $active++;
            $this->syncTransactions($investment, $this->client->listInvestmentTransactions($investment->external_id, $from));
        }

        // O que o banco não informa mais foi resgatado ou transferido.
        $connection->investments()->whereNotIn('id', $seen)->delete();

        return $active;
    }

    /** @param array<string, mixed> $payload */
    private function upsertInvestment(BankConnection $connection, array $payload): Investment
    {
        $investment = Investment::query()->firstOrNew([
            'house_id' => $connection->house_id,
            'bank_connection_id' => $connection->id,
            'external_id' => (string) $payload['id'],
        ]);

        $investment->fill([
            'type' => (string) ($payload['type'] ?? 'OTHER'),
            'subtype' => $payload['subtype'] ?? null,
            'name' => mb_substr((string) ($payload['name'] ?? 'Investimento'), 0, 255),
            'code' => $payload['code'] ?? null,
            'issuer' => $payload['issuer'] ?? null,
            'currency_code' => $payload['currencyCode'] ?? null,
            'status' => $payload['status'] ?? null,
            'balance' => $this->number($payload['balance'] ?? null) ?? 0,
            'amount' => $this->number($payload['amount'] ?? null) ?? $this->number($payload['balance'] ?? null) ?? 0,
            'amount_original' => $this->number($payload['amountOriginal'] ?? null),
            'amount_profit' => $this->number($payload['amountProfit'] ?? null),
            'amount_withdrawal' => $this->number($payload['amountWithdrawal'] ?? null),
            'taxes' => $this->number($payload['taxes'] ?? null),
            'taxes2' => $this->number($payload['taxes2'] ?? null),
            'quantity' => $this->number($payload['quantity'] ?? null),
            'value' => $this->number($payload['value'] ?? null),
            'rate' => $this->number($payload['rate'] ?? null),
            'rate_type' => $payload['rateType'] ?? null,
            'fixed_annual_rate' => $this->number($payload['fixedAnnualRate'] ?? null),
            'annual_rate' => $this->number($payload['annualRate'] ?? null),
            'last_month_rate' => $this->number($payload['lastMonthRate'] ?? null),
            'last_twelve_months_rate' => $this->number($payload['lastTwelveMonthsRate'] ?? null),
            'reference_date' => $this->date($payload['date'] ?? null),
            'issue_date' => $this->date($payload['issueDate'] ?? null),
            'due_date' => $this->date($payload['dueDate'] ?? null),
            'grace_period_date' => $this->date($payload['gracePeriodDate'] ?? null),
        ])->save();

        return $investment;
    }

    /** @param array<int, array<string, mixed>> $payloads */
    private function syncTransactions(Investment $investment, array $payloads): void
    {
        DB::transaction(function () use ($investment, $payloads) {
            foreach ($payloads as $payload) {
                $date = $this->date($payload['date'] ?? null);
                if (! isset($payload['id'], $payload['type']) || $date === null) {
                    continue;
                }

                InvestmentTransaction::query()->updateOrCreate(
                    ['investment_id' => $investment->id, 'external_id' => (string) $payload['id']],
                    [
                        'house_id' => $investment->house_id,
                        'type' => (string) $payload['type'],
                        'movement_type' => $payload['movementType'] ?? null,
                        'date' => $date,
                        'amount' => $this->number($payload['amount'] ?? null),
                        'net_amount' => $this->number($payload['netAmount'] ?? null),
                        'quantity' => $this->number($payload['quantity'] ?? null),
                        'value' => $this->number($payload['value'] ?? null),
                        'description' => isset($payload['description'])
                            ? mb_substr((string) $payload['description'], 0, 255)
                            : null,
                    ],
                );
            }
        });
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value, 8) : null;
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        // Mesma regra das transações: data sem horário (00:00Z) já é o dia
        // certo; com horário, vale o dia em Brasília.
        $date = CarbonImmutable::parse($value);

        return $date->format('H:i:s') === '00:00:00'
            ? $date->toDateString()
            : $date->setTimezone('America/Sao_Paulo')->toDateString();
    }
}
