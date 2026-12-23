<?php

namespace App\Services\Pluggy;

use App\Models\BankRule;
use App\Models\BankTransaction;
use App\Models\House;
use Illuminate\Support\Collection;

/**
 * Aplica as regras automáticas na fila do banco.
 *
 * Padrões mais longos ganham ("uber eats" antes de "uber"). A regra de
 * importar só age em contas já vinculadas; se houver lançamento equivalente,
 * vincula em vez de duplicar.
 */
class BankRuleEngine
{
    public function __construct(private readonly BankReconciliationService $reconciliation)
    {
    }

    /** @return array{imported: int, ignored: int} */
    public function apply(House $house): array
    {
        // Banco reconectado: o que já tinha sido importado volta a ser ligado sozinho.
        $relinked = $this->reconciliation->relinkOrphans($house);

        // A regra mais específica decide, mesmo que seja só de categoria:
        // "uber eats → só sugerir" impede "uber → importar" de pegar o Uber Eats.
        $rules = BankRule::forHouse($house->id);
        if ($rules->every(fn (BankRule $rule) => $rule->action === BankRule::ACTION_CATEGORIZE)) {
            return ['imported' => $relinked, 'ignored' => 0];
        }

        $pending = BankTransaction::query()
            ->where('house_id', $house->id)
            ->where('status', BankTransaction::STATUS_PENDING)
            ->with('bankAccount')
            ->orderBy('transacted_at')
            ->get();

        $toIgnore = [];
        $toImport = collect();

        foreach ($pending as $transaction) {
            $rule = BankRule::firstMatch($rules, $transaction->description, $transaction->direction);

            if ($rule?->action === BankRule::ACTION_IGNORE) {
                $toIgnore[] = $transaction->id;
            } elseif ($rule?->action === BankRule::ACTION_IMPORT && $transaction->bankAccount?->account_id) {
                $toImport->push([$transaction, $rule]);
            }
        }

        $imported = 0;
        if ($toImport->isNotEmpty()) {
            $suggestions = $this->reconciliation->suggestions($house, $toImport->map(fn ($pair) => $pair[0]));

            $imported = $this->reconciliation->import($house, $toImport->map(fn ($pair) => [
                'id' => $pair[0]->id,
                'category_id' => $pair[1]->category_id,
                'match_entry_id' => $suggestions[$pair[0]->id]['match_entry_id'] ?? null,
            ])->values()->all());
        }

        return [
            'imported' => $relinked + $imported,
            'ignored' => $toIgnore === [] ? 0 : $this->reconciliation->ignore($house, $toIgnore),
        ];
    }
}
