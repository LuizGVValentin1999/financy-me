<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreFinancialEntryRequest;
use App\Http\Requests\UpdateFinancialEntryRequest;
use App\Models\FinancialEntry;
use App\Services\HouseDataVersion;
use App\Support\LocalDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class FinancialEntryController extends Controller
{
    public function index(Request $request): Response
    {
        $house = $request->user()->getCurrentHouse();

        return Inertia::render('Financial/Index', [
            'accounts' => $house->accounts()
                ->orderBy('name')
                ->get(['id', 'code', 'name']),
            'categories' => $house->categories()
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'color']),
            'entries' => $house->financialEntries()
                ->with('account:id,code,name', 'category:id,code,name,color')
                ->latest('moved_at')
                ->latest('id')
                ->get()
                ->map(fn (FinancialEntry $entry) => [
                    'id' => $entry->id,
                    'account_id' => $entry->account_id,
                    'account' => $entry->account ? [
                        'id' => $entry->account->id,
                        'code' => $entry->account->code,
                        'name' => $entry->account->name,
                    ] : null,
                    'category_id' => $entry->category_id,
                    'category' => $entry->category ? [
                        'id' => $entry->category->id,
                        'code' => $entry->category->code,
                        'name' => $entry->category->name,
                        'color' => $entry->category->color,
                    ] : null,
                    'direction' => $entry->direction,
                    'origin' => $entry->origin,
                    'status' => $entry->status,
                    'recurring_entry_id' => $entry->recurring_entry_id,
                    'amount' => (float) $entry->amount,
                    'moved_at' => $entry->moved_at?->toDateString(),
                    'description' => $entry->description,
                    'created_at' => $entry->created_at?->toDateString(),
                ]),
        ]);
    }

    /**
     * Contas e categorias da casa para o lançamento rápido, que abre em
     * qualquer página e por isso não recebe essas listas como props.
     */
    public function quickOptions(Request $request): JsonResponse
    {
        $house = $request->user()->getCurrentHouse();

        return response()->json([
            'accounts' => $house->accounts()
                ->orderBy('name')
                ->get(['id', 'code', 'name'])
                ->map(fn ($account) => [
                    'value' => (string) $account->id,
                    'label' => "{$account->code} - {$account->name}",
                ]),
            'categories' => $house->categories()
                ->orderBy('name')
                ->get(['id', 'code', 'name'])
                ->map(fn ($category) => [
                    'value' => (string) $category->id,
                    'label' => $category->name,
                ]),
            'today' => LocalDate::today()->toDateString(),
        ]);
    }

    public function store(StoreFinancialEntryRequest $request): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();
        
        $house->financialEntries()->create([
            'status' => FinancialEntry::STATUS_PAID,
            ...$request->validated(),
            'origin' => 'manual',
        ]);
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', 'Lançamento financeiro criado com sucesso.');
    }

    public function update(
        UpdateFinancialEntryRequest $request,
        FinancialEntry $financialEntry,
    ): RedirectResponse {
        $house = $request->user()->getCurrentHouse();
        if ($financialEntry->origin !== 'manual') {
            return back()->with('error', 'Somente lançamentos manuais podem ser editados.');
        }

        $financialEntry->update($request->validated());
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', 'Lançamento financeiro atualizado com sucesso.');
    }

    /**
     * Marca uma conta prevista como paga (ou recebida), com a data e o valor reais.
     * Parcelas de compra não passam por aqui: viram realizadas sozinhas na data delas.
     */
    public function pay(Request $request, FinancialEntry $financialEntry): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();
        if (! $financialEntry->isPlanned()) {
            return back()->with('error', 'Este lançamento não está previsto.');
        }

        $validated = $request->validate([
            'moved_at' => ['nullable', 'date'],
            'amount' => ['nullable', 'numeric', 'gt:0'],
            // Sem conta o pagamento não entra em saldo nenhum e some da projeção.
            'account_id' => [
                Rule::requiredIf($financialEntry->account_id === null),
                'nullable',
                'integer',
                Rule::exists('accounts', 'id')->where('house_id', $house->id),
            ],
        ], [
            'account_id.required' => 'Escolha de qual conta saiu (ou entrou) o dinheiro.',
        ]);

        $financialEntry->update(array_filter([
            'status' => FinancialEntry::STATUS_PAID,
            'moved_at' => $validated['moved_at'] ?? LocalDate::todayString(),
            'amount' => $validated['amount'] ?? null,
            'account_id' => $validated['account_id'] ?? null,
        ], fn ($value) => $value !== null));
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', $financialEntry->direction === 'inflow' ? 'Marcado como recebido.' : 'Marcado como pago.');
    }

    public function destroy(Request $request, FinancialEntry $financialEntry): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();
        if ($financialEntry->origin !== 'manual') {
            return back()->with('error', 'Somente lançamentos manuais podem ser removidos.');
        }

        $financialEntry->delete();
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', 'Lançamento financeiro removido.');
    }

    public function destroyMany(Request $request): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();
        $ids = $request->input('ids', []);

        FinancialEntry::where('origin', 'manual')
            ->whereIn('id', $ids)
            ->delete();
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', 'Lançamentos financeiros removidos com sucesso.');
    }
}
