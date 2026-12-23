<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAccountRequest;
use App\Http\Requests\UpdateAccountRequest;
use App\Models\Account;
use App\Models\FinancialEntry;
use App\Models\PurchaseEntry;
use App\Models\RecurringEntry;
use App\Services\HouseDataVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AccountController extends Controller
{
    public function index(Request $request): Response
    {
        $accounts = Account::latest()
            ->get()
            ->map(fn (Account $account) => [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'initial_balance' => (float) $account->initial_balance,
                'initial_balance_date' => $account->initial_balance_date?->toDateString(),
                'created_at' => $account->created_at?->format('Y-m-d H:i'),
            ]);

        return Inertia::render('Accounts/Index', [
            'accounts' => $accounts,
        ]);
    }

    public function store(StoreAccountRequest $request): RedirectResponse|JsonResponse
    {
        $house = $request->user()->getCurrentHouse();
        $account = $house->accounts()->create($request->validated());
        app(HouseDataVersion::class)->bump((int) $house->id);

        if ($request->expectsJson()) {
            return response()->json([
                'account' => [
                    'id' => $account->id,
                    'code' => $account->code,
                    'name' => $account->name,
                ],
            ], 201);
        }

        return back()->with('success', 'Conta criada com sucesso.');
    }

    public function update(UpdateAccountRequest $request, Account $account): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();
        $account->update($request->validated());
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', 'Conta atualizada com sucesso.');
    }

    public function destroy(Request $request, Account $account): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();

        // Excluir a conta deixaria os lancamentos sem conta (FK nullOnDelete) e
        // bagunçaria os saldos: so remove conta sem movimentacao.
        if ($this->accountsInUse(collect([$account->id]))->isNotEmpty()) {
            return back()->with('error', 'Essa conta possui lançamentos, compras ou contas fixas vinculadas e não pode ser excluída.');
        }

        $account->delete();
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', 'Conta removida.');
    }

    public function destroyMany(Request $request): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['required', 'integer'],
        ]);

        // Ids de outra casa sao ignorados pelo escopo global da casa.
        $ids = collect($validated['ids'])->map(fn ($id) => (int) $id)->unique()->values();
        $blocked = $this->accountsInUse($ids)->count();

        if ($blocked > 0) {
            return back()->with(
                'error',
                $blocked === 1
                    ? '1 conta selecionada possui lançamentos, compras ou contas fixas e não pode ser excluída.'
                    : "{$blocked} contas selecionadas possuem lançamentos, compras ou contas fixas e não podem ser excluídas.",
            );
        }

        Account::whereIn('id', $ids)->delete();
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', 'Contas removidas com sucesso.');
    }

    /**
     * @param  \Illuminate\Support\Collection<int, int>  $ids
     * @return \Illuminate\Support\Collection<int, int>
     */
    private function accountsInUse($ids)
    {
        return collect([
            ...FinancialEntry::whereIn('account_id', $ids)->distinct()->pluck('account_id'),
            ...PurchaseEntry::whereIn('account_id', $ids)->distinct()->pluck('account_id'),
            ...RecurringEntry::whereIn('account_id', $ids)->distinct()->pluck('account_id'),
        ])->unique()->values();
    }
}
