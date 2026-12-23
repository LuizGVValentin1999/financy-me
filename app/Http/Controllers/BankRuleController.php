<?php

namespace App\Http\Controllers;

use App\Models\BankRule;
use App\Services\HouseDataVersion;
use App\Services\Pluggy\BankRuleEngine;
use App\Support\DescriptionNormalizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Regras automáticas da fila do Open Finance. */
class BankRuleController extends Controller
{
    public function __construct(private readonly BankRuleEngine $engine)
    {
    }

    public function store(Request $request): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();

        $validated = $request->validate([
            'pattern' => [
                'required',
                'string',
                'max:120',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (mb_strlen(DescriptionNormalizer::normalize((string) $value)) < 3) {
                        $fail('Use pelo menos 3 letras (números são ignorados).');
                    }
                },
            ],
            'direction' => ['nullable', Rule::in(['inflow', 'outflow'])],
            'category_id' => [
                'nullable',
                'required_unless:action,ignore',
                'integer',
                Rule::exists('categories', 'id')->where('house_id', $house->id),
            ],
            'action' => ['required', Rule::in(BankRule::ACTIONS)],
        ], [
            'category_id.required_unless' => 'Escolha a categoria.',
        ]);

        $house->bankRules()->create($validated);
        $result = $this->engine->apply($house);
        app(HouseDataVersion::class)->bump((int) $house->id);

        $applied = $result['imported'] + $result['ignored'];

        return back()->with('success', $applied > 0
            ? "Regra criada e aplicada em {$applied} transação(ões) da fila."
            : 'Regra criada.');
    }

    public function destroy(Request $request, BankRule $bankRule): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();

        $bankRule->delete();
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', 'Regra removida.');
    }

    public function apply(Request $request): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();

        $result = $this->engine->apply($house);
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with(
            'success',
            "Regras aplicadas: {$result['imported']} importada(s), {$result['ignored']} ignorada(s).",
        );
    }
}
