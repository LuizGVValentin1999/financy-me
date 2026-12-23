<?php

namespace App\Services\Pluggy;

use App\Models\BankRule;
use App\Models\BankTransaction;
use App\Models\FinancialEntry;
use App\Models\House;
use App\Support\DescriptionNormalizer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Concilia a fila de transações do banco com os lançamentos do Financy Me.
 *
 * - Sugere vincular a um lançamento que já existe (mesma conta, sentido e valor,
 *   até 3 dias de diferença). Ex.: a compra da NFC-e e o débito no cartão.
 * - Também casa com contas previstas (até 7 dias e 20% de diferença no valor,
 *   para contas como luz e água). Vincular marca a prevista como paga.
 * - Categoria sugerida: a do lançamento vinculado, senão a de uma regra,
 *   senão a usada da última vez para a mesma descrição.
 */
class BankReconciliationService
{
    public const MATCH_WINDOW_DAYS = 3;
    public const PLANNED_WINDOW_DAYS = 7;
    public const PLANNED_AMOUNT_TOLERANCE = 0.20;

    /**
     * @param Collection<int, BankTransaction> $pending com bankAccount carregado
     * @return array<int, array{match_entry_id: int|null, category_id: int|null, rule_id: int|null}>
     */
    public function suggestions(House $house, Collection $pending): array
    {
        if ($pending->isEmpty()) {
            return [];
        }

        $candidates = $this->matchCandidates($house, $pending);
        $categoriesByDescription = $this->learnedCategories($house);
        $rules = BankRule::forHouse($house->id);
        $usedEntryIds = [];
        $suggestions = [];

        foreach ($pending as $transaction) {
            $match = $this->findMatch($transaction, $candidates, $usedEntryIds);

            if ($match) {
                $usedEntryIds[$match->id] = true;
            }

            $rule = BankRule::firstMatch($rules, $transaction->description, $transaction->direction);

            $suggestions[$transaction->id] = [
                'match_entry_id' => $match?->id,
                'category_id' => $match?->category_id
                    ?? $rule?->category_id
                    ?? $categoriesByDescription[DescriptionNormalizer::normalize($transaction->description)]
                    ?? null,
                'rule_id' => $rule?->id,
            ];
        }

        return $suggestions;
    }

    /**
     * @param array<int, array{id: int, category_id?: int|null, match_entry_id?: int|null}> $items
     * @return int quantidade importada
     */
    public function import(House $house, array $items): int
    {
        return DB::transaction(function () use ($house, $items) {
            $transactions = BankTransaction::query()
                ->where('house_id', $house->id)
                ->where('status', BankTransaction::STATUS_PENDING)
                ->whereIn('id', array_column($items, 'id'))
                ->with('bankAccount')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $linkedEntryIds = $this->linkedEntryIds($house);
            $imported = 0;

            foreach ($items as $item) {
                $transaction = $transactions->get($item['id']);
                if (! $transaction) {
                    continue;
                }

                $accountId = $transaction->bankAccount?->account_id;
                if ($accountId === null) {
                    throw ValidationException::withMessages([
                        'items' => 'Vincule a conta "'.$transaction->bankAccount?->name.'" a uma conta do Financy Me antes de importar.',
                    ]);
                }

                $matchId = $item['match_entry_id'] ?? null;
                if ($matchId !== null) {
                    $entry = FinancialEntry::query()
                        ->where('house_id', $house->id)
                        ->whereKey($matchId)
                        ->first();

                    if (! $entry || isset($linkedEntryIds[$entry->id])) {
                        throw ValidationException::withMessages([
                            'items' => 'O lançamento escolhido para vincular não está mais disponível.',
                        ]);
                    }

                    $this->assertLinkable($transaction, $entry, (int) $accountId);

                    $changes = [];
                    if (! empty($item['category_id']) && $entry->origin === 'manual') {
                        $changes['category_id'] = $item['category_id'];
                    }
                    // Conta prevista que o banco confirmou: vira paga, com a data e o valor reais.
                    if ($entry->isPlanned()) {
                        $changes += [
                            'status' => FinancialEntry::STATUS_PAID,
                            'moved_at' => $transaction->transacted_at,
                            'amount' => $transaction->amount,
                            'account_id' => $accountId,
                        ];
                    }
                    // Guarda como era, para o "desfazer" devolver igual.
                    $snapshot = $changes === [] ? null : [
                        'status' => $entry->status,
                        'moved_at' => $entry->moved_at?->toDateString(),
                        'amount' => (string) $entry->amount,
                        'category_id' => $entry->category_id,
                        'account_id' => $entry->account_id,
                    ];
                    if ($changes !== []) {
                        $entry->update($changes);
                    }
                } else {
                    $snapshot = null;
                    $entry = FinancialEntry::query()->create([
                        'house_id' => $house->id,
                        'account_id' => $accountId,
                        'category_id' => $item['category_id'] ?? null,
                        'direction' => $transaction->direction,
                        'origin' => 'bank_import',
                        'amount' => $transaction->amount,
                        'moved_at' => $transaction->transacted_at,
                        'description' => $this->entryDescription($transaction),
                        'is_transfer' => $this->isTransfer($transaction),
                    ]);
                }

                $linkedEntryIds[$entry->id] = true;
                try {
                    $transaction->update([
                        'status' => BankTransaction::STATUS_IMPORTED,
                        'financial_entry_id' => $entry->id,
                        'link_snapshot' => $snapshot,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    // Outra aba vinculou o mesmo lançamento ao mesmo tempo.
                    throw ValidationException::withMessages([
                        'items' => 'O lançamento escolhido para vincular não está mais disponível.',
                    ]);
                }
                $imported++;
            }

            return $imported;
        });
    }

    /**
     * Pode vincular só ao que é, de fato, o mesmo movimento: mesma conta e mesmo
     * sentido; e, se o lançamento já está pago, mesmo valor e data próxima.
     */
    private function assertLinkable(BankTransaction $transaction, FinancialEntry $entry, int $accountId): void
    {
        // Previsto sem conta pode ser vinculado: ganha a conta do banco.
        $sameAccount = (int) $entry->account_id === $accountId
            || ($entry->account_id === null && $entry->isPlanned());
        $sameMovement = $sameAccount && $entry->direction === $transaction->direction;

        if ($sameMovement && ! $entry->isPlanned()) {
            $sameMovement = abs((float) $entry->amount - (float) $transaction->amount) < 0.005
                && abs($entry->moved_at->diffInDays($transaction->transacted_at)) <= self::MATCH_WINDOW_DAYS;
        }

        if (! $sameMovement) {
            throw ValidationException::withMessages([
                'items' => 'Só dá para vincular a um lançamento da mesma conta, no mesmo sentido'
                    .($entry->isPlanned() ? '.' : ', com o mesmo valor e data próxima.'),
            ]);
        }
    }

    /**
     * Depois de remover e reconectar um banco, as transações voltam com ids
     * novos, mas os lançamentos importados antes continuam no financeiro, agora
     * soltos. Religa automaticamente quando é o mesmo movimento: mesma conta,
     * sentido, valor e data, e lançamento vindo do banco sem transação ligada.
     *
     * @return int quantidade religada
     */
    public function relinkOrphans(House $house): int
    {
        $pending = BankTransaction::query()
            ->where('house_id', $house->id)
            ->where('status', BankTransaction::STATUS_PENDING)
            ->whereHas('bankAccount', fn ($query) => $query->whereNotNull('account_id'))
            ->with('bankAccount')
            ->get();
        if ($pending->isEmpty()) {
            return 0;
        }

        $linked = $this->linkedEntryIds($house);
        $orphans = FinancialEntry::query()
            ->where('house_id', $house->id)
            ->where('origin', 'bank_import')
            ->whereNotIn('id', array_keys($linked))
            ->whereDate('moved_at', '>=', $pending->min('transacted_at')->toDateString())
            ->whereDate('moved_at', '<=', $pending->max('transacted_at')->toDateString())
            ->get();

        $items = [];
        foreach ($pending as $transaction) {
            $orphan = $orphans->first(fn (FinancialEntry $entry) => ! isset($linked[$entry->id])
                && (int) $entry->account_id === (int) $transaction->bankAccount->account_id
                && $entry->direction === $transaction->direction
                && abs((float) $entry->amount - (float) $transaction->amount) < 0.005
                && $entry->moved_at->isSameDay($transaction->transacted_at));

            if ($orphan) {
                $linked[$orphan->id] = true;
                $items[] = ['id' => $transaction->id, 'match_entry_id' => $orphan->id];
            }
        }

        return $items === [] ? 0 : $this->import($house, $items);
    }

    /** @param array<int, int> $ids */
    public function ignore(House $house, array $ids): int
    {
        return BankTransaction::query()
            ->where('house_id', $house->id)
            ->where('status', BankTransaction::STATUS_PENDING)
            ->whereIn('id', $ids)
            ->update(['status' => BankTransaction::STATUS_IGNORED]);
    }

    /**
     * Volta a transação para a fila. Se ela criou o lançamento, ele é apagado;
     * se só foi vinculada a um lançamento existente, ele fica, do jeito que era
     * antes do vínculo.
     */
    public function undo(House $house, BankTransaction $transaction): void
    {
        DB::transaction(function () use ($house, $transaction) {
            $entry = $transaction->financialEntry()
                ->where('house_id', $house->id)
                ->first();

            $snapshot = $transaction->link_snapshot;

            $transaction->update([
                'status' => BankTransaction::STATUS_PENDING,
                'financial_entry_id' => null,
                'link_snapshot' => null,
            ]);

            if ($entry?->origin === 'bank_import') {
                $entry->delete();
            } elseif ($entry && $snapshot) {
                // O vínculo mudou o lançamento (ex.: previsto virou pago com o
                // valor do banco): volta exatamente como estava.
                $entry->update([
                    'status' => $snapshot['status'],
                    'moved_at' => $snapshot['moved_at'],
                    'amount' => $snapshot['amount'],
                    'category_id' => $snapshot['category_id'],
                    'account_id' => $snapshot['account_id'] ?? $entry->account_id,
                ]);
            }
        });
    }

    /** @return Collection<int, FinancialEntry> */
    private function matchCandidates(House $house, Collection $pending): Collection
    {
        $accountIds = $pending->map(fn (BankTransaction $t) => $t->bankAccount?->account_id)->filter()->unique();
        if ($accountIds->isEmpty()) {
            return collect();
        }

        $from = $pending->min('transacted_at')->copy()->subDays(self::PLANNED_WINDOW_DAYS);
        $to = $pending->max('transacted_at')->copy()->addDays(self::PLANNED_WINDOW_DAYS);

        return FinancialEntry::query()
            ->where('house_id', $house->id)
            ->whereIn('account_id', $accountIds)
            ->whereBetween('moved_at', [$from->toDateString(), $to->toDateString()])
            ->whereNotIn('id', array_keys($this->linkedEntryIds($house)))
            ->orderBy('moved_at')
            ->get();
    }

    /**
     * Valor exato perto da data ganha; se não houver, tenta uma conta prevista
     * com valor parecido (a de menor diferença).
     *
     * @param Collection<int, FinancialEntry> $candidates
     * @param array<int, true> $usedEntryIds
     */
    private function findMatch(BankTransaction $transaction, Collection $candidates, array $usedEntryIds): ?FinancialEntry
    {
        $accountId = $transaction->bankAccount?->account_id;
        if ($accountId === null) {
            return null;
        }

        $amount = (float) $transaction->amount;
        $available = $candidates->filter(
            fn (FinancialEntry $entry) => ! isset($usedEntryIds[$entry->id])
                && $entry->account_id === $accountId
                && $entry->direction === $transaction->direction,
        );
        $days = fn (FinancialEntry $entry) => abs($entry->moved_at->diffInDays($transaction->transacted_at));

        $exact = $available->first(
            fn (FinancialEntry $entry) => abs((float) $entry->amount - $amount) < 0.005
                && $days($entry) <= ($entry->isPlanned() ? self::PLANNED_WINDOW_DAYS : self::MATCH_WINDOW_DAYS),
        );
        if ($exact) {
            return $exact;
        }

        return $available
            ->filter(fn (FinancialEntry $entry) => $entry->isPlanned()
                && $days($entry) <= self::PLANNED_WINDOW_DAYS
                && abs((float) $entry->amount - $amount) <= (float) $entry->amount * self::PLANNED_AMOUNT_TOLERANCE)
            ->sortBy(fn (FinancialEntry $entry) => abs((float) $entry->amount - $amount))
            ->first();
    }

    /** @return array<int, true> ids de lançamentos que já estão ligados a uma transação do banco */
    private function linkedEntryIds(House $house): array
    {
        return BankTransaction::query()
            ->where('house_id', $house->id)
            ->whereNotNull('financial_entry_id')
            ->pluck('financial_entry_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }

    /** @return array<string, int> descrição normalizada => categoria usada por último */
    private function learnedCategories(House $house): array
    {
        // Sem o escopo global: com o join, o "house_id" dele ficaria ambíguo.
        return BankTransaction::query()
            ->withoutGlobalScope('house')
            ->where('bank_transactions.house_id', $house->id)
            ->where('bank_transactions.status', BankTransaction::STATUS_IMPORTED)
            ->join('financial_entries', 'financial_entries.id', '=', 'bank_transactions.financial_entry_id')
            ->whereNotNull('financial_entries.category_id')
            ->orderBy('bank_transactions.updated_at')
            ->get(['bank_transactions.description', 'financial_entries.category_id'])
            ->mapWithKeys(fn ($row) => [DescriptionNormalizer::normalize($row->description) => (int) $row->category_id])
            ->all();
    }

    /**
     * Pagamento de fatura e transferência entre contas da mesma pessoa só mudam
     * o dinheiro de lugar: as compras do cartão já contam como gasto.
     */
    public function isTransfer(BankTransaction $transaction): bool
    {
        $category = DescriptionNormalizer::normalize($transaction->external_category);

        return $category !== '' && collect(['credit card payment', 'same person transfer'])
            ->contains(fn (string $kind) => str_contains($category, $kind));
    }

    private function entryDescription(BankTransaction $transaction): ?string
    {
        $description = $transaction->description;

        if ($transaction->total_installments > 1 && $transaction->installment_number) {
            $description = trim(($description ?? '').' ('.$transaction->installment_number.'/'.$transaction->total_installments.')');
        }

        return $description ? Str::limit($description, 255, '') : null;
    }
}
