<?php

namespace App\Http\Controllers;

use App\Http\Requests\ImportBankTransactionsRequest;
use App\Http\Requests\StoreBankConnectionRequest;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankConnection;
use App\Models\BankRule;
use App\Models\BankTransaction;
use App\Models\FinancialEntry;
use App\Models\House;
use App\Services\CashFlowService;
use App\Services\HouseDataVersion;
use App\Services\Pluggy\BankReconciliationService;
use App\Services\Pluggy\BankSyncService;
use App\Services\Pluggy\PluggyClient;
use App\Services\Pluggy\PluggyException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Open Finance pessoal (Meu Pluggy): conexões, vínculo de contas e conciliação.
 */
class BankController extends Controller
{
    public function __construct(
        private readonly BankSyncService $sync,
        private readonly BankReconciliationService $reconciliation,
    ) {
    }

    /** @var array<string, string> categorias do Pluggy em português */
    private array $categoryNames = [];

    public function index(Request $request, PluggyClient $client): Response
    {
        $house = $request->user()->getCurrentHouse();
        $this->categoryNames = $client->cachedCategoryNames();

        $pending = $house->bankTransactions()
            ->where('status', BankTransaction::STATUS_PENDING)
            ->with('bankAccount:id,name,type,account_id')
            ->orderByDesc('transacted_at')
            ->orderByDesc('id')
            ->get();

        $suggestions = $this->reconciliation->suggestions($house, $pending);
        $matchEntries = FinancialEntry::query()
            ->where('house_id', $house->id)
            ->whereIn('id', collect($suggestions)->pluck('match_entry_id')->filter())
            ->get(['id', 'description', 'origin', 'status', 'moved_at', 'category_id'])
            ->keyBy('id');

        return Inertia::render('Bank/Index', [
            'configured' => $client->isConfigured(),
            'connections' => $this->connections($house),
            'accounts' => $house->accounts()->orderBy('name')->get(['id', 'code', 'name']),
            'categories' => $house->categories()->orderBy('name')->get(['id', 'name', 'color']),
            'pending' => $pending->map(function (BankTransaction $transaction) use ($suggestions, $matchEntries) {
                $suggestion = $suggestions[$transaction->id] ?? ['match_entry_id' => null, 'category_id' => null, 'rule_id' => null];
                $match = $matchEntries->get($suggestion['match_entry_id']);

                return [
                    ...$this->transactionPayload($transaction),
                    'suggested_category_id' => $suggestion['category_id'],
                    'rule_id' => $suggestion['rule_id'] ?? null,
                    'match' => $match ? [
                        'id' => $match->id,
                        'description' => $match->description,
                        'origin' => $match->origin,
                        'status' => $match->status,
                        'moved_at' => $match->moved_at?->toDateString(),
                    ] : null,
                ];
            })->values(),
            'rules' => BankRule::forHouse($house->id)
                ->load('category:id,name,color')
                ->map(fn (BankRule $rule) => [
                    'id' => $rule->id,
                    'pattern' => $rule->pattern,
                    'direction' => $rule->direction,
                    'action' => $rule->action,
                    'category' => $rule->category ? [
                        'id' => $rule->category->id,
                        'name' => $rule->category->name,
                        'color' => $rule->category->color,
                    ] : null,
                ])
                ->values(),
            'history' => $house->bankTransactions()
                ->whereIn('status', [BankTransaction::STATUS_IMPORTED, BankTransaction::STATUS_IGNORED])
                ->with('bankAccount:id,name,type,account_id')
                ->latest('updated_at')
                ->limit(50)
                ->get()
                ->map(fn (BankTransaction $transaction) => $this->transactionPayload($transaction)),
        ]);
    }

    public function storeConnection(StoreBankConnectionRequest $request): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();

        $connection = $house->bankConnections()->create([
            'item_id' => $request->validated('item_id'),
            'sync_from' => $request->validated('sync_from'),
        ]);

        return $this->runSync($house, $connection, 'Banco conectado.');
    }

    public function sync(Request $request, BankConnection $bankConnection): RedirectResponse
    {
        return $this->runSync($request->user()->getCurrentHouse(), $bankConnection, 'Sincronização concluída.');
    }

    public function destroyConnection(Request $request, BankConnection $bankConnection): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();

        // Os lançamentos já importados continuam no financeiro; só a fila some.
        $bankConnection->delete();
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', 'Conexão removida.');
    }

    public function linkAccount(Request $request, BankAccount $bankAccount): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();

        $validated = $request->validate([
            'account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('house_id', $house->id)],
            'create_account' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($house, $bankAccount, $validated) {
            $accountId = $validated['account_id'] ?? null;

            if ($validated['create_account'] ?? false) {
                $accountId = Account::query()->create([
                    'house_id' => $house->id,
                    'code' => $this->uniqueAccountCode($house, $bankAccount),
                    'name' => $bankAccount->name,
                    'initial_balance' => 0,
                    'initial_balance_date' => now()->toDateString(),
                ])->id;
            }

            $bankAccount->update(['account_id' => $accountId]);
        });

        // Banco reconectado: religa o que já tinha sido importado antes.
        $relinked = $bankAccount->account_id ? $this->reconciliation->relinkOrphans($house) : 0;
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', $relinked > 0
            ? "Conta vinculada. {$relinked} transação(ões) já importada(s) antes foram religadas."
            : 'Conta vinculada.');
    }

    public function import(ImportBankTransactionsRequest $request): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();

        $total = $this->reconciliation->import($house, $request->validated('items'));
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', $total === 1 ? '1 transação conciliada.' : "{$total} transações conciliadas.");
    }

    public function ignore(Request $request): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
        ]);

        $total = $this->reconciliation->ignore($house, $validated['ids']);
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', $total === 1 ? '1 transação ignorada.' : "{$total} transações ignoradas.");
    }

    public function undo(Request $request, BankTransaction $bankTransaction): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();

        $this->reconciliation->undo($house, $bankTransaction);
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', 'Transação voltou para a fila.');
    }

    private function runSync(House $house, BankConnection $connection, string $successMessage): RedirectResponse
    {
        try {
            $created = $this->sync->sync($connection);
        } catch (PluggyException $exception) {
            app(HouseDataVersion::class)->bump((int) $house->id);

            return back()->with('error', $exception->getMessage());
        }

        app(HouseDataVersion::class)->bump((int) $house->id);

        $detail = match ($created) {
            0 => 'Nenhuma transação nova.',
            1 => '1 transação nova na fila.',
            default => "{$created} transações novas na fila.",
        };

        return back()->with('success', $successMessage.' '.$detail);
    }

    /** @return array<int, array<string, mixed>> */
    private function connections(House $house): array
    {
        $connections = $house->bankConnections()
            ->with(['bankAccounts' => fn ($query) => $query->orderBy('name')])
            ->orderBy('created_at')
            ->get();

        $balances = $this->financyBalances(
            $house,
            $connections->flatMap->bankAccounts->pluck('account_id')->filter()->unique()->all(),
        );

        return $connections->map(fn (BankConnection $connection) => [
            'id' => $connection->id,
            'item_id' => $connection->item_id,
            'name' => $connection->name,
            'status' => $connection->status,
            'sync_from' => $connection->sync_from?->toDateString(),
            'last_synced_at' => $connection->last_synced_at?->toIso8601String(),
            'last_error' => $connection->last_error,
            'accounts' => $connection->bankAccounts->map(fn (BankAccount $bankAccount) => [
                'id' => $bankAccount->id,
                'name' => $bankAccount->name,
                'type' => $bankAccount->type,
                'subtype' => $bankAccount->subtype,
                'number' => $bankAccount->number,
                'balance' => $bankAccount->balance !== null ? (float) $bankAccount->balance : null,
                'credit_limit' => $bankAccount->credit_limit !== null ? (float) $bankAccount->credit_limit : null,
                'available_credit_limit' => $bankAccount->available_credit_limit !== null ? (float) $bankAccount->available_credit_limit : null,
                'minimum_payment' => $bankAccount->minimum_payment !== null ? (float) $bankAccount->minimum_payment : null,
                'bill_close_date' => $bankAccount->bill_close_date?->toDateString(),
                'bill_due_date' => $bankAccount->bill_due_date?->toDateString(),
                'account_id' => $bankAccount->account_id,
                'financy_balance' => $bankAccount->account_id !== null
                    ? ($balances[$bankAccount->account_id] ?? null)
                    : null,
            ])->values()->all(),
        ])->all();
    }

    /**
     * Saldo atual (realizado) de cada conta do Financy Me, para comparar com o banco.
     *
     * @param array<int, int> $accountIds
     * @return array<int, float>
     */
    private function financyBalances(House $house, array $accountIds): array
    {
        return $accountIds === [] ? [] : app(CashFlowService::class)->accountBalances($house, $accountIds);
    }

    /** @return array<string, mixed> */
    private function transactionPayload(BankTransaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'status' => $transaction->status,
            'direction' => $transaction->direction,
            'amount' => (float) $transaction->amount,
            'transacted_at' => $transaction->transacted_at?->toDateString(),
            'description' => $transaction->description,
            'external_category' => $transaction->external_category
                ? ($this->categoryNames[$transaction->external_category] ?? $transaction->external_category)
                : null,
            'is_transfer' => $this->reconciliation->isTransfer($transaction),
            'installment_number' => $transaction->installment_number,
            'total_installments' => $transaction->total_installments,
            'financial_entry_id' => $transaction->financial_entry_id,
            'bank_account' => $transaction->bankAccount ? [
                'id' => $transaction->bankAccount->id,
                'name' => $transaction->bankAccount->name,
                'type' => $transaction->bankAccount->type,
                'account_id' => $transaction->bankAccount->account_id,
            ] : null,
        ];
    }

    private function uniqueAccountCode(House $house, BankAccount $bankAccount): string
    {
        $base = 'OF-'.$bankAccount->id;
        $code = $base;
        $suffix = 2;

        while (Account::query()->where('house_id', $house->id)->where('code', $code)->exists()) {
            $code = $base.'-'.$suffix++;
        }

        return $code;
    }
}
