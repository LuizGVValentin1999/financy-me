<?php

namespace App\Services\Pluggy;

use App\Models\BankAccount;
use App\Models\BankConnection;
use App\Models\BankTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Traz contas e transações de um banco do Meu Pluggy para a fila de conciliação.
 *
 * Nada vira lançamento aqui: as transações entram como "pending" e o usuário
 * confirma, vincula ou ignora na tela de Open Finance.
 */
class BankSyncService
{
    // Reprocessa alguns dias para pegar transações que o banco publica com atraso.
    private const OVERLAP_DAYS = 10;

    public function __construct(
        private readonly PluggyClient $client,
        private readonly BankRuleEngine $rules,
        private readonly InvestmentSyncService $investments,
    ) {
    }

    /** @return int quantidade de transações novas na fila */
    public function sync(BankConnection $connection): int
    {
        try {
            $item = $this->client->getItem($connection->item_id);
            $created = 0;

            foreach ($this->client->listAccounts($connection->item_id) as $payload) {
                $bankAccount = $this->upsertAccount($connection, $payload);
                $created += $this->importTransactions($connection, $bankAccount);
            }
        } catch (Throwable $exception) {
            // Timeout, DNS, resposta inesperada: tudo vira erro da conexão, para o
            // usuário ver na tela e o cron seguir para as próximas.
            if (! $exception instanceof PluggyException) {
                report($exception);
                $exception = new PluggyException(
                    'Não foi possível falar com o Pluggy agora. Tente de novo em alguns minutos.',
                    previous: $exception,
                );
            }

            $connection->forceFill(['last_error' => $exception->getMessage()])->save();

            throw $exception;
        }

        // Investimentos são um extra: se o banco não compartilha ou a chamada
        // falha, as contas e transações continuam sincronizadas.
        try {
            $this->investments->sync($connection);
        } catch (Throwable $exception) {
            report($exception);
        }

        // Tradução das categorias para a tela; se falhar, mostra o nome original.
        try {
            $this->client->refreshCategoryNames();
        } catch (Throwable $exception) {
            report($exception);
        }

        $status = data_get($item, 'status');

        $connection->forceFill([
            'name' => data_get($item, 'connector.name') ?? $connection->name,
            'status' => $status,
            // Só conta como sincronizado quando o banco está em dia. Com login
            // vencido ou atualização pela metade, a próxima sincronização precisa
            // voltar até a última completa, senão transações se perdem.
            'last_synced_at' => $status === 'UPDATED' ? now() : $connection->last_synced_at,
            'last_error' => null,
        ])->save();

        // Regras automáticas ("importar"/"ignorar") já agem no que acabou de chegar.
        // Se uma regra falhar, as transações continuam na fila para conciliar à mão.
        if ($created > 0 && $connection->house) {
            try {
                $this->rules->apply($connection->house);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $created;
    }

    /** @param array<string, mixed> $payload */
    private function upsertAccount(BankConnection $connection, array $payload): BankAccount
    {
        $bankAccount = BankAccount::query()->firstOrNew([
            'house_id' => $connection->house_id,
            'bank_connection_id' => $connection->id,
            'external_id' => (string) $payload['id'],
        ]);

        $bankAccount->fill([
            'type' => (string) ($payload['type'] ?? 'BANK'),
            'subtype' => $payload['subtype'] ?? null,
            'name' => (string) ($payload['marketingName'] ?? $payload['name'] ?? 'Conta'),
            'number' => $payload['number'] ?? null,
            'balance' => $this->number($payload['balance'] ?? null),
            // Fatura do cartão (creditData só vem em contas do tipo CREDIT).
            'credit_limit' => $this->number(data_get($payload, 'creditData.creditLimit')),
            'available_credit_limit' => $this->number(data_get($payload, 'creditData.availableCreditLimit')),
            'minimum_payment' => $this->number(data_get($payload, 'creditData.minimumPayment')),
            'bill_close_date' => $this->dateOrNull(data_get($payload, 'creditData.balanceCloseDate')),
            'bill_due_date' => $this->dateOrNull(data_get($payload, 'creditData.balanceDueDate')),
        ])->save();

        return $bankAccount;
    }

    private function importTransactions(BankConnection $connection, BankAccount $bankAccount): int
    {
        $dateFrom = CarbonImmutable::parse($connection->sync_from);
        if ($connection->last_synced_at) {
            $dateFrom = $dateFrom->max(
                CarbonImmutable::parse($connection->last_synced_at)->subDays(self::OVERLAP_DAYS)->startOfDay(),
            );
        }

        $now = now();
        $rows = [];

        foreach ($this->client->listTransactions($bankAccount->external_id, $dateFrom->toDateString()) as $payload) {
            $row = $this->transactionRow($bankAccount, $payload);
            if ($row === null) {
                continue;
            }

            $rows[] = [...$row, 'created_at' => $now, 'updated_at' => $now];
        }

        $created = 0;
        foreach (array_chunk($rows, 200) as $chunk) {
            // A chave única (conta + id externo) impede duplicar o que já está na fila.
            $created += BankTransaction::query()->insertOrIgnore($chunk);
        }

        return $created;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private function transactionRow(BankAccount $bankAccount, array $payload): ?array
    {
        // Pendentes podem mudar de valor ou de id até serem lançadas pelo banco.
        if (($payload['status'] ?? 'POSTED') !== 'POSTED') {
            return null;
        }

        $amount = (float) ($payload['amount'] ?? 0);
        if ($amount == 0.0 || empty($payload['id']) || empty($payload['date'])) {
            return null;
        }

        return [
            'house_id' => $bankAccount->house_id,
            'bank_account_id' => $bankAccount->id,
            'external_id' => (string) $payload['id'],
            'direction' => $this->direction($bankAccount, $amount),
            'amount' => round(abs($amount), 2),
            'transacted_at' => $this->localDate((string) $payload['date']),
            'description' => Str::limit(
                trim((string) ($payload['description'] ?? $payload['descriptionRaw'] ?? '')),
                250,
                '',
            ) ?: null,
            'external_category' => Str::limit((string) ($payload['category'] ?? ''), 120, '') ?: null,
            'installment_number' => data_get($payload, 'creditCardMetadata.installmentNumber'),
            'total_installments' => data_get($payload, 'creditCardMetadata.totalInstallments'),
            'status' => BankTransaction::STATUS_PENDING,
        ];
    }

    /**
     * Usa o sinal do valor, não o campo "type", que nos cartões não é confiável.
     * Conta: negativo = saída. Cartão: positivo = compra (saída), negativo = pagamento/estorno.
     */
    private function direction(BankAccount $bankAccount, float $amount): string
    {
        if ($bankAccount->isCreditCard()) {
            return $amount > 0 ? 'outflow' : 'inflow';
        }

        return $amount < 0 ? 'outflow' : 'inflow';
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    private function dateOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $this->localDate($value) : null;
    }

    /**
     * Datas sem horário (00:00Z) já são o dia certo; com horário, convertemos
     * para o fuso de Brasília, como a doc do Pluggy recomenda.
     */
    private function localDate(string $value): string
    {
        $date = CarbonImmutable::parse($value);

        if ($date->format('H:i:s') === '00:00:00') {
            return $date->toDateString();
        }

        return $date->setTimezone('America/Sao_Paulo')->toDateString();
    }
}
