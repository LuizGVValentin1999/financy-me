<?php

namespace App\Http\Controllers;

use App\Http\Requests\RecurringEntryRequest;
use App\Models\RecurringEntry;
use App\Services\HouseDataVersion;
use App\Services\RecurringEntryService;
use App\Services\SubscriptionDetector;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Contas fixas (salário, aluguel, assinaturas) e assinaturas detectadas no extrato. */
class RecurringEntryController extends Controller
{
    public function __construct(private readonly RecurringEntryService $recurring)
    {
    }

    public function index(Request $request, SubscriptionDetector $detector): Response
    {
        $house = $request->user()->getCurrentHouse();

        return Inertia::render('Recurring/Index', [
            'rules' => $house->recurringEntries()
                ->with(['account:id,name', 'category:id,name,color'])
                ->orderByDesc('is_active')
                ->orderBy('day_of_month')
                ->get()
                ->map(fn (RecurringEntry $rule) => [
                    'id' => $rule->id,
                    'description' => $rule->description,
                    'direction' => $rule->direction,
                    'amount' => (float) $rule->amount,
                    'account_id' => $rule->account_id,
                    'category_id' => $rule->category_id,
                    'account' => $rule->account ? ['id' => $rule->account->id, 'name' => $rule->account->name] : null,
                    'category' => $rule->category ? [
                        'id' => $rule->category->id,
                        'name' => $rule->category->name,
                        'color' => $rule->category->color,
                    ] : null,
                    'frequency' => $rule->frequency,
                    'day_of_month' => $rule->day_of_month,
                    'month_of_year' => $rule->month_of_year,
                    'starts_on' => $rule->starts_on?->toDateString(),
                    'ends_on' => $rule->ends_on?->toDateString(),
                    'is_active' => $rule->is_active,
                ]),
            'subscriptions' => $detector->detect($house),
            'accounts' => $house->accounts()->orderBy('name')->get(['id', 'code', 'name']),
            'categories' => $house->categories()->orderBy('name')->get(['id', 'code', 'name', 'color']),
        ]);
    }

    public function store(RecurringEntryRequest $request): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();

        $rule = $house->recurringEntries()->create($this->attributes($request));
        $created = $this->recurring->generate($rule);
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', $created > 0
            ? "Conta fixa criada. {$created} previsto(s) gerado(s)."
            : 'Conta fixa criada.');
    }

    public function update(RecurringEntryRequest $request, RecurringEntry $recurringEntry): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();

        $wasActive = (bool) $recurringEntry->is_active;
        $recurringEntry->update($this->attributes($request));

        $this->recurring->applyChanges($recurringEntry, $recurringEntry->getChanges(), $wasActive);
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', $recurringEntry->is_active
            ? 'Conta fixa atualizada. Os próximos previstos foram ajustados.'
            : 'Conta fixa pausada. Os próximos previstos foram removidos.');
    }

    public function destroy(Request $request, RecurringEntry $recurringEntry): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();

        // Lançamentos já pagos ficam; só os previstos futuros saem.
        DB::transaction(function () use ($recurringEntry) {
            $this->recurring->deleteFuturePlanned($recurringEntry);
            $recurringEntry->delete();
        });
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', 'Conta fixa removida. Os lançamentos já pagos continuam no financeiro.');
    }

    /** @return array<string, mixed> */
    private function attributes(RecurringEntryRequest $request): array
    {
        $data = $request->validated();

        if ($data['frequency'] === 'monthly') {
            $data['month_of_year'] = null;
        }

        return $data;
    }
}
