<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCategoryRequest;
use App\Http\Requests\UpdateCategoryRequest;
use App\Models\Category;
use App\Models\FinancialEntry;
use App\Models\Product;
use App\Models\RecurringEntry;
use App\Services\HouseDataVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CategoryController extends Controller
{
    public function index(Request $request): Response
    {
        $categories = Category::latest()
            ->get()
            ->map(fn (Category $category) => [
                'id' => $category->id,
                'code' => $category->code,
                'name' => $category->name,
                'color' => $category->color,
                'monthly_budget' => $category->monthly_budget !== null ? (float) $category->monthly_budget : null,
                'description' => $category->description,
                'created_at' => $category->created_at?->format('Y-m-d H:i'),
            ]);

        return Inertia::render('Categories/Index', [
            'categories' => $categories,
        ]);
    }

    public function store(StoreCategoryRequest $request): RedirectResponse|JsonResponse
    {
        $house = $request->user()->getCurrentHouse();
        $category = $house->categories()->create($request->validated());
        app(HouseDataVersion::class)->bump((int) $house->id);

        if ($request->expectsJson()) {
            return response()->json([
                'category' => [
                    'id' => $category->id,
                    'name' => $category->name,
                    'color' => $category->color,
                ],
            ], 201);
        }

        return back()->with('success', 'Categoria criada com sucesso.');
    }

    public function update(UpdateCategoryRequest $request, Category $category): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();
        $category->update($request->validated());
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', 'Categoria atualizada com sucesso.');
    }

    public function destroy(Request $request, Category $category): RedirectResponse
    {
        $house = $request->user()->getCurrentHouse();

        // Excluir a categoria tiraria a classificacao dos lancamentos/produtos
        // (FK nullOnDelete) sem aviso: so remove categoria sem uso.
        if ($this->categoriesInUse(collect([$category->id]))->isNotEmpty()) {
            return back()->with('error', 'Essa categoria possui lancamentos, produtos ou contas fixas vinculados e nao pode ser excluida.');
        }

        $category->delete();
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', 'Categoria removida.');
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
        $blocked = $this->categoriesInUse($ids)->count();

        if ($blocked > 0) {
            return back()->with(
                'error',
                $blocked === 1
                    ? '1 categoria selecionada possui lancamentos, produtos ou contas fixas e nao pode ser excluida.'
                    : "{$blocked} categorias selecionadas possuem lancamentos, produtos ou contas fixas e nao podem ser excluidas.",
            );
        }

        Category::whereIn('id', $ids)->delete();
        app(HouseDataVersion::class)->bump((int) $house->id);

        return back()->with('success', 'Categorias removidas com sucesso.');
    }

    /**
     * @param  \Illuminate\Support\Collection<int, int>  $ids
     * @return \Illuminate\Support\Collection<int, int>
     */
    private function categoriesInUse($ids)
    {
        return collect([
            ...FinancialEntry::whereIn('category_id', $ids)->distinct()->pluck('category_id'),
            ...Product::whereIn('category_id', $ids)->distinct()->pluck('category_id'),
            ...RecurringEntry::whereIn('category_id', $ids)->distinct()->pluck('category_id'),
        ])->unique()->values();
    }
}
