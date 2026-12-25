<?php

namespace App\Services;

use App\Models\House;
use App\Models\PurchaseEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Comparação de preços a partir das compras da casa (notas fiscais e
 * lançamentos manuais): onde cada produto saiu mais barato, como o preço
 * mudou e quanto daria para economizar comprando no mercado mais barato que
 * a casa já usa. Só olha o que a própria casa comprou.
 */
class PriceInsights
{
    /** Diferença mínima para dizer que um preço subiu, caiu ou foi pago acima do melhor. */
    private const CHANGE_THRESHOLD = 5.0;

    /** Janela usada para "economia possível": compras recentes. */
    private const SAVING_WINDOW_DAYS = 90;

    /** Um preço por mercado só vale para comparar se não for velho demais. */
    private const STORE_PRICE_MAX_AGE_DAYS = 120;

    /** Compras lançadas sem nota nem mercado: entram no histórico, não na comparação. */
    private const NO_STORE = 'none';

    public function for(House $house, int $months = 6): array
    {
        $today = CarbonImmutable::today();
        $from = $today->subMonths($months)->toDateString();

        $entries = PurchaseEntry::query()
            ->where('purchase_entries.house_id', $house->id)
            ->where('purchase_entries.purchased_at', '>=', $from)
            ->where('purchase_entries.unit_price', '>', 0)
            ->with([
                'product:id,name,brand,sku,unit,category_id',
                'product.category:id,name',
                'purchaseInvoice:id,store_name,cnpj',
            ])
            ->orderBy('purchased_at')
            ->orderBy('id')
            ->get();

        $points = $entries
            ->filter(fn (PurchaseEntry $entry) => $entry->product !== null)
            ->map(fn (PurchaseEntry $entry) => [
                'product_id' => $entry->product_id,
                'date' => $entry->purchased_at->toDateString(),
                'price' => (float) $entry->unit_price,
                'quantity' => (float) $entry->quantity,
                'store_key' => $this->storeKey($entry),
                'store' => $this->storeLabel($entry),
            ]);

        $products = $points
            ->groupBy('product_id')
            ->map(fn (Collection $productPoints) => $this->productRow(
                $entries->firstWhere('product_id', $productPoints->first()['product_id'])->product,
                $productPoints->values(),
                $today,
            ))
            ->sortByDesc(fn (array $row) => [$row['stores_count'] > 1 ? 1 : 0, $row['last_date']])
            ->values();

        $stores = $this->storeRanking($points, $products);
        $savingFrom = $today->subDays(self::SAVING_WINDOW_DAYS)->toDateString();
        $possibleSaving = round($products->sum(fn (array $row) => $this->possibleSaving($row, $savingFrom)), 2);

        return [
            'months' => $months,
            'summary' => [
                'products' => $products->count(),
                'compared' => $products->where('stores_count', '>', 1)->count(),
                'stores' => $stores->count(),
                'possible_saving' => $possibleSaving,
                'rising' => $products->filter(fn (array $row) => ($row['change_percent'] ?? 0) >= self::CHANGE_THRESHOLD)->count(),
                'falling' => $products->filter(fn (array $row) => ($row['change_percent'] ?? 0) <= -self::CHANGE_THRESHOLD)->count(),
                'saving_window_days' => self::SAVING_WINDOW_DAYS,
            ],
            'stores' => $stores->values(),
            'products' => $products->map(fn (array $row) => collect($row)->except('_points')->all())->values(),
            'menor_preco_local' => (string) config('services.menor_preco.local'),
        ];
    }

    /**
     * @param  Collection<int, array{date: string, price: float, quantity: float, store_key: string, store: string}>  $points  ordenados por data
     */
    private function productRow($product, Collection $points, CarbonImmutable $today): array
    {
        $last = $points->last();
        $cheapest = $points->sortBy([['price', 'asc'], ['date', 'desc']])->first();
        $priciest = $points->sortByDesc('price')->first();

        // Preço atual de cada mercado = última compra lá, se não for velha demais.
        $staleBefore = $today->subDays(self::STORE_PRICE_MAX_AGE_DAYS)->toDateString();
        $storePrices = $points
            ->reject(fn (array $point) => $point['store_key'] === self::NO_STORE)
            ->groupBy('store_key')
            ->map(function (Collection $storePoints) use ($staleBefore) {
                $latest = $storePoints->last();

                return [
                    'key' => $latest['store_key'],
                    'store' => $latest['store'],
                    'price' => $latest['price'],
                    'date' => $latest['date'],
                    'min_price' => $storePoints->min('price'),
                    'purchases' => $storePoints->count(),
                    'stale' => $latest['date'] < $staleBefore,
                ];
            })
            ->sortBy('price')
            ->values();

        $current = $storePrices->where('stale', false);
        $best = $current->first();

        // Variação: no mesmo mercado da última compra, primeira contra última do
        // período. Misturar mercados diria "subiu" só por ter trocado de loja.
        $sameStore = $points->where('store_key', $last['store_key'])->values();
        $first = $sameStore->first();
        $changePercent = null;
        if ($sameStore->count() >= 2 && $first['date'] !== $last['date'] && $first['price'] > 0) {
            $changePercent = round(($last['price'] - $first['price']) / $first['price'] * 100, 1);
        }

        $aboveBest = null;
        if ($best && $best['key'] !== $last['store_key'] && $best['price'] > 0) {
            $diff = round(($last['price'] - $best['price']) / $best['price'] * 100, 1);
            $aboveBest = $diff >= self::CHANGE_THRESHOLD ? $diff : null;
        }

        return [
            'id' => $product->id,
            'name' => $product->name,
            'brand' => $product->brand,
            'unit' => $product->unit,
            'category' => $product->category?->name,
            'search_term' => $this->searchTerm($product),
            'purchases' => $points->count(),
            'stores_count' => $storePrices->count(),
            'last_price' => $last['price'],
            'last_store' => $last['store'],
            'last_date' => $last['date'],
            'min_price' => $cheapest['price'],
            'min_store' => $cheapest['store'],
            'min_date' => $cheapest['date'],
            'max_price' => $priciest['price'],
            'avg_price' => round($points->avg('price'), 2),
            'first_price' => $first['price'],
            'first_date' => $first['date'],
            'change_percent' => $changePercent,
            'best_store' => $best['store'] ?? null,
            'best_price' => $best['price'] ?? null,
            'above_best_percent' => $aboveBest,
            'store_prices' => $storePrices->all(),
            'history' => $points->take(-12)->map(fn (array $point) => [
                'date' => $point['date'],
                'price' => $point['price'],
                'store' => $point['store'],
            ])->values()->all(),
            '_points' => $points->all(),
        ];
    }

    /**
     * Quanto se teria pago a menos nas compras recentes se cada item viesse do
     * mercado mais barato (preço atual de cada mercado que a casa usa).
     */
    private function possibleSaving(array $row, string $from): float
    {
        $currentPrices = collect($row['store_prices'])->where('stale', false);
        if ($currentPrices->count() < 2) {
            return 0.0;
        }

        $best = $currentPrices->min('price');

        return collect($row['_points'])
            ->filter(fn (array $point) => $point['date'] >= $from)
            ->sum(fn (array $point) => max(0, $point['price'] - $best) * $point['quantity']);
    }

    /**
     * Ranking dos mercados: para cada produto comprado em mais de um mercado,
     * compara o preço atual do mercado com o mais barato. 100 = sempre o mais
     * barato; 108 = em média 8% mais caro.
     */
    private function storeRanking(Collection $points, Collection $products): Collection
    {
        $comparisons = [];

        foreach ($products as $row) {
            $current = collect($row['store_prices'])->where('stale', false);
            if ($current->count() < 2) {
                continue;
            }

            $best = $current->min('price');
            foreach ($current as $storePrice) {
                $comparisons[$storePrice['key']][] = [
                    'index' => $storePrice['price'] / $best * 100,
                    'cheapest' => $storePrice['price'] <= $best,
                ];
            }
        }

        return $points
            ->reject(fn (array $point) => $point['store_key'] === self::NO_STORE)
            ->groupBy('store_key')
            ->map(function (Collection $storePoints, string $key) use ($comparisons) {
                $storeComparisons = collect($comparisons[$key] ?? []);

                return [
                    'key' => $key,
                    'store' => $storePoints->last()['store'],
                    'spent' => round($storePoints->sum(fn (array $point) => $point['price'] * $point['quantity']), 2),
                    'visits' => $storePoints->pluck('date')->unique()->count(),
                    'last_date' => $storePoints->max('date'),
                    'compared_products' => $storeComparisons->count(),
                    'cheapest_count' => $storeComparisons->where('cheapest', true)->count(),
                    'price_index' => $storeComparisons->isEmpty() ? null : round($storeComparisons->avg('index'), 1),
                ];
            })
            ->sortBy([
                fn (array $a, array $b) => ($a['price_index'] === null) <=> ($b['price_index'] === null),
                fn (array $a, array $b) => ($a['price_index'] ?? 0) <=> ($b['price_index'] ?? 0),
                fn (array $a, array $b) => $b['spent'] <=> $a['spent'],
            ]);
    }

    private function storeKey(PurchaseEntry $entry): string
    {
        $invoice = $entry->purchaseInvoice;
        $cnpj = preg_replace('/\D/', '', (string) $invoice?->cnpj);

        if ($cnpj !== '') {
            return 'cnpj:'.$cnpj;
        }

        $name = trim((string) $invoice?->store_name);

        return $name !== '' ? 'name:'.Str::lower(Str::ascii($name)) : self::NO_STORE;
    }

    private function storeLabel(PurchaseEntry $entry): string
    {
        $name = trim((string) $entry->purchaseInvoice?->store_name);

        return $name !== '' ? Str::title(Str::lower($name)) : 'Sem mercado informado';
    }

    /**
     * Termo para buscar no Menor Preço: o código de barras quando o código do
     * item é um EAN válido (a busca fica exata); senão, o nome do produto.
     */
    private function searchTerm($product): string
    {
        $code = preg_replace('/\D/', '', (string) $product->sku);

        if (in_array(strlen($code), [8, 12, 13, 14], true) && $this->validGtin($code)) {
            return $code;
        }

        return trim($product->name);
    }

    private function validGtin(string $code): bool
    {
        $digits = array_map('intval', str_split($code));
        $check = array_pop($digits);
        $sum = 0;

        foreach (array_reverse($digits) as $index => $digit) {
            $sum += $digit * ($index % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === $check;
    }
}
