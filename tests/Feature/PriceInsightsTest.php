<?php

use App\Models\Product;
use App\Models\PurchaseEntry;
use App\Models\PurchaseInvoice;
use App\Models\User;
use App\Services\PriceInsights;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Comparação de preços entre mercados a partir das compras da casa.
 * "Hoje" é 15/12/2026.
 */

beforeEach(function () {
    $this->travelTo('2026-12-15 12:00:00');
});

function priceStore(User $user, string $name, ?string $cnpj): PurchaseInvoice
{
    return PurchaseInvoice::create([
        'house_id' => $user->getCurrentHouse()->id,
        'store_name' => $name,
        'cnpj' => $cnpj,
    ]);
}

function pricePurchase(User $user, Product $product, ?PurchaseInvoice $invoice, string $date, float $price, float $quantity = 1): void
{
    PurchaseEntry::create([
        'house_id' => $user->getCurrentHouse()->id,
        'product_id' => $product->id,
        'purchase_invoice_id' => $invoice?->id,
        'quantity' => $quantity,
        'unit_price' => $price,
        'total_amount' => round($price * $quantity, 2),
        'purchased_at' => $date,
        'source' => $invoice ? 'invoice' : 'manual',
    ]);
}

function priceProduct(User $user, string $name, ?string $sku = null): Product
{
    return Product::create([
        'house_id' => $user->getCurrentHouse()->id,
        'name' => $name,
        'sku' => $sku,
        'unit' => 'un',
    ]);
}

test('compares stores, price changes and possible savings from the house purchases', function () {
    $user = User::factory()->create();
    $condor = priceStore($user, 'CONDOR SUPER CENTER', '76.189.406/0001-26');
    $condorAgain = priceStore($user, 'Condor', '76189406000126');
    $muffato = priceStore($user, 'SUPER MUFFATO', '76.430.438/0001-00');

    // Arroz: subiu de 25 para 30 no Muffato; Condor vende a 26.
    $rice = priceProduct($user, 'ARROZ TIPO 1 5KG', '7896006716112');
    pricePurchase($user, $rice, $muffato, '2026-08-10', 25.00);
    pricePurchase($user, $rice, $condor, '2026-11-20', 26.00);
    pricePurchase($user, $rice, $muffato, '2026-12-10', 30.00, 2);

    // Café: Condor mais barato nas duas lojas (mesmo CNPJ com nomes diferentes).
    $coffee = priceProduct($user, 'CAFE TORRADO 500G', '123');
    pricePurchase($user, $coffee, $condorAgain, '2026-12-01', 18.00);
    pricePurchase($user, $coffee, $muffato, '2026-12-05', 20.00);

    // Comprado só num lugar e sem nota: não entra na comparação.
    $bread = priceProduct($user, 'Pão francês');
    pricePurchase($user, $bread, null, '2026-12-12', 1.00, 10);

    // Fora do período de 6 meses.
    pricePurchase($user, $coffee, $muffato, '2026-05-01', 5.00);

    $data = app(PriceInsights::class)->for($user->getCurrentHouse(), 6);

    expect($data['summary'])->toMatchArray([
        'products' => 3,
        'compared' => 2,
        'stores' => 2,
        'rising' => 1,
    ]);

    // Arroz: 2 × (30 − 26) = 8; café: 20 − 18 = 2.
    expect($data['summary']['possible_saving'])->toBe(10.0);

    $riceRow = collect($data['products'])->firstWhere('id', $rice->id);
    expect($riceRow['change_percent'])->toBe(20.0)
        ->and($riceRow['last_store'])->toBe('Super Muffato')
        ->and($riceRow['best_store'])->toBe('Condor Super Center')
        ->and($riceRow['best_price'])->toBe(26.0)
        ->and($riceRow['above_best_percent'])->toBe(15.4)
        ->and($riceRow['search_term'])->toBe('7896006716112')
        ->and($riceRow)->not->toHaveKey('_points');

    $coffeeRow = collect($data['products'])->firstWhere('id', $coffee->id);
    expect($coffeeRow['stores_count'])->toBe(2)
        ->and($coffeeRow['search_term'])->toBe('CAFE TORRADO 500G')
        ->and($coffeeRow['min_price'])->toBe(18.0);

    $breadRow = collect($data['products'])->firstWhere('id', $bread->id);
    expect($breadRow['store_prices'])->toBe([])
        ->and($breadRow['last_store'])->toBe('Sem mercado informado');

    // Condor foi o mais barato nos dois produtos comparados.
    expect($data['stores'][0])->toMatchArray([
        'compared_products' => 2,
        'cheapest_count' => 2,
        'price_index' => 100.0,
    ]);
    expect($data['stores'][1]['price_index'])->toBeGreaterThan(100);
});

test('prices page shows only the current house purchases and accepts the period', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $mine = priceProduct($user, 'Leite');
    pricePurchase($user, $mine, priceStore($user, 'Mercado A', null), '2026-12-01', 5.00);

    $theirs = priceProduct($other, 'Leite do vizinho');
    pricePurchase($other, $theirs, priceStore($other, 'Mercado B', null), '2026-12-01', 6.00);

    $this->actingAs($user)
        ->get(route('prices.index', ['months' => 12]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Prices/Index')
            ->where('months', 12)
            ->has('products', 1)
            ->where('products.0.name', 'Leite')
            ->where('menor_preco_local', '6gkz0v'));

    $this->actingAs($user)
        ->get(route('prices.index', ['months' => 99]))
        ->assertInertia(fn (Assert $page) => $page->where('months', 6));
});
