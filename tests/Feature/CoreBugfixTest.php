<?php

use App\Models\FinancialEntry;
use App\Models\House;
use App\Models\PurchaseInvoice;
use App\Models\User;
use App\Services\ParanaNfceImporter;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

function bugfixAccount(User $user, string $code = 'ACC-BUG')
{
    return $user->accounts()->create([
        'code' => $code,
        'name' => 'Conta '.$code,
        'initial_balance' => 0,
        'initial_balance_date' => now()->toDateString(),
    ]);
}

function bugfixProduct(User $user, string $name, float $stock = 0)
{
    return $user->products()->create([
        'name' => $name,
        'category_id' => null,
        'brand' => null,
        'sku' => null,
        'unit' => 'un',
        'type' => 'stockable',
        'minimum_stock' => 0,
        'current_stock' => $stock,
        'is_active' => true,
        'notes' => null,
    ]);
}

/**
 * @param  array<int, array{product_id: int, quantity: float, unit_price: float}>  $items
 * @param  array<string, mixed>  $payment
 */
function bugfixWizardPayload(array $items, array $payment): array
{
    return [
        'invoice' => [
            'has_invoice' => false,
            'issued_at' => now()->toDateString(),
            'store_name' => '',
            'cnpj' => '',
            'invoice_number' => '',
            'series' => '',
            'access_key' => '',
        ],
        'items' => array_map(fn (array $item) => [
            'product_id' => $item['product_id'],
            'product_name' => '',
            'quantity' => $item['quantity'],
            'unit_price' => $item['unit_price'],
            'unit' => 'un',
            'type' => 'stockable',
        ], $items),
        'payments' => [$payment],
    ];
}

// Bug 1
test('editing a purchase with the same product keeps the stock correct', function () {
    $user = User::factory()->create();
    $product = bugfixProduct($user, 'Arroz');

    $this->actingAs($user)->post(route('purchases.store'), [
        'product_id' => $product->id,
        'quantity' => 5,
        'unit_price' => 2,
        'purchased_at' => now()->toDateString(),
        'source' => 'manual',
    ])->assertRedirect();

    expect((float) $product->fresh()->current_stock)->toBe(5.0);

    $entry = $user->purchaseEntries()->firstOrFail();

    $this->actingAs($user)->patch(route('purchases.update', $entry), [
        'product_id' => $product->id,
        'quantity' => 5,
        'unit_price' => 2,
        'purchased_at' => now()->toDateString(),
        'source' => 'manual',
        'notes' => 'So mudei a observacao',
    ])->assertRedirect();

    expect((float) $product->fresh()->current_stock)->toBe(5.0);
});

// Bug 2
test('deleting or editing an item of a multi-item purchase adjusts the invoice outflows without duplicates', function () {
    $user = User::factory()->create();
    $account = bugfixAccount($user);
    $productA = bugfixProduct($user, 'Produto A');
    $productB = bugfixProduct($user, 'Produto B');

    $this->actingAs($user)->post(route('purchases.store'), bugfixWizardPayload([
        ['product_id' => $productA->id, 'quantity' => 1, 'unit_price' => 60],
        ['product_id' => $productB->id, 'quantity' => 1, 'unit_price' => 40],
    ], [
        'account_id' => $account->id,
        'type' => 'cash',
        'principal_amount' => 100,
        'first_due_date' => now()->toDateString(),
    ]))->assertRedirect()->assertSessionHasNoErrors();

    $invoice = $user->purchaseInvoices()->firstOrFail();
    expect((float) FinancialEntry::where('purchase_invoice_id', $invoice->id)->sum('amount'))->toBe(100.0);

    $entryA = $user->purchaseEntries()->where('product_id', $productA->id)->firstOrFail();
    $entryB = $user->purchaseEntries()->where('product_id', $productB->id)->firstOrFail();

    $this->actingAs($user)->delete(route('purchases.destroy', $entryA))->assertRedirect();

    $invoice->refresh();
    expect(FinancialEntry::count())->toBe(1);
    expect((float) FinancialEntry::sum('amount'))->toBe(40.0);
    expect($invoice->items_count)->toBe(1);
    expect((float) $invoice->gross_amount)->toBe(40.0);
    expect((float) $invoice->paid_amount)->toBe(40.0);
    expect((float) $productA->fresh()->current_stock)->toBe(0.0);

    // Editar o item restante (mesmo informando conta) nao cria saida por item.
    $this->actingAs($user)->patch(route('purchases.update', $entryB), [
        'product_id' => $productB->id,
        'account_id' => $account->id,
        'quantity' => 1,
        'unit_price' => 40,
        'purchased_at' => now()->toDateString(),
        'source' => 'manual',
        'notes' => 'Editado',
    ])->assertRedirect();

    expect(FinancialEntry::count())->toBe(1);
    expect((float) FinancialEntry::sum('amount'))->toBe(40.0);
    expect(FinancialEntry::whereNotNull('purchase_entry_id')->exists())->toBeFalse();
    expect((float) $productB->fresh()->current_stock)->toBe(1.0);

    // Removendo o ultimo item, a nota e as saidas somem.
    $this->actingAs($user)->delete(route('purchases.destroy', $entryB))->assertRedirect();

    expect(PurchaseInvoice::whereKey($invoice->id)->exists())->toBeFalse();
    expect(FinancialEntry::count())->toBe(0);
});

test('editing an installment purchase item rescales the installments keeping the structure', function () {
    $user = User::factory()->create();
    $account = bugfixAccount($user);
    $productA = bugfixProduct($user, 'Produto A');
    $productB = bugfixProduct($user, 'Produto B');

    $this->actingAs($user)->post(route('purchases.store'), bugfixWizardPayload([
        ['product_id' => $productA->id, 'quantity' => 1, 'unit_price' => 60],
        ['product_id' => $productB->id, 'quantity' => 1, 'unit_price' => 40],
    ], [
        'account_id' => $account->id,
        'type' => 'installment',
        'principal_amount' => 100,
        'first_due_date' => now()->toDateString(),
        'installments' => 3,
        'interest_type' => 'rate',
        'interest_rate' => 0,
    ]))->assertRedirect()->assertSessionHasNoErrors();

    $entryA = $user->purchaseEntries()->where('product_id', $productA->id)->firstOrFail();

    $this->actingAs($user)->patch(route('purchases.update', $entryA), [
        'product_id' => $productA->id,
        'quantity' => 1,
        'unit_price' => 20,
        'purchased_at' => now()->toDateString(),
        'source' => 'manual',
    ])->assertRedirect();

    expect(FinancialEntry::count())->toBe(3);
    expect(round((float) FinancialEntry::sum('amount'), 2))->toBe(60.0);
});

// Bug 3 (e bug 7: pagamento sem first_due_date)
test('installments absorb the rounding remainder in the last installment', function () {
    $user = User::factory()->create();
    $account = bugfixAccount($user);
    $product = bugfixProduct($user, 'Geladeira');

    $this->actingAs($user)->post(route('purchases.store'), bugfixWizardPayload([
        ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 100],
    ], [
        'account_id' => $account->id,
        'type' => 'installment',
        'principal_amount' => 100,
        'installments' => 3,
        'interest_type' => 'rate',
        'interest_rate' => 0,
    ]))->assertRedirect()->assertSessionHasNoErrors();

    $amounts = FinancialEntry::orderBy('moved_at')->pluck('amount')->map(fn ($amount) => (float) $amount)->all();

    expect($amounts)->toBe([33.33, 33.33, 33.34]);
    expect(round(array_sum($amounts), 2))->toBe(100.0);
    expect(FinancialEntry::first()->moved_at->toDateString())->toBe(now()->toDateString());
});

test('installments with interest add up to the computed total', function () {
    $user = User::factory()->create();
    $account = bugfixAccount($user);
    $product = bugfixProduct($user, 'TV');

    $this->actingAs($user)->post(route('purchases.store'), bugfixWizardPayload([
        ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 1000],
    ], [
        'account_id' => $account->id,
        'type' => 'installment',
        'principal_amount' => 1000,
        'first_due_date' => now()->toDateString(),
        'installments' => 7,
        'interest_type' => 'rate',
        'interest_rate' => 2,
    ]))->assertRedirect()->assertSessionHasNoErrors();

    $rate = 0.02;
    $factor = pow(1 + $rate, 7);
    $expectedTotal = round(1000 * (($rate * $factor) / ($factor - 1)) * 7, 2);

    expect(FinancialEntry::count())->toBe(7);
    expect(round((float) FinancialEntry::sum('amount'), 2))->toBe($expectedTotal);
});

// Bug 4
test('joining a house is throttled and does not reveal which codes exist', function () {
    $user = User::factory()->create();

    House::create([
        'name' => 'Casa Alvo',
        'code' => 'casa_alvo',
        'password' => Hash::make('senha-certa'),
    ]);

    $this->actingAs($user)
        ->from(route('house.choose'))
        ->post(route('house.join'), ['code' => 'nao_existe', 'password' => 'qualquer'])
        ->assertSessionHasErrors('password');
    $unknownCodeError = session('errors')->first('password');

    $this->actingAs($user)
        ->from(route('house.choose'))
        ->post(route('house.join'), ['code' => 'casa_alvo', 'password' => 'senha-errada'])
        ->assertSessionHasErrors('password');
    $wrongPasswordError = session('errors')->first('password');

    expect($unknownCodeError)->toBe($wrongPasswordError);

    for ($attempt = 3; $attempt <= 5; $attempt++) {
        $this->actingAs($user)
            ->post(route('house.join'), ['code' => 'casa_alvo', 'password' => 'senha-errada'])
            ->assertRedirect();
    }

    $this->actingAs($user)
        ->post(route('house.join'), ['code' => 'casa_alvo', 'password' => 'senha-errada'])
        ->assertStatus(429);
});

test('registering into an existing house is throttled', function () {
    House::create([
        'name' => 'Casa Alvo',
        'code' => 'casa_alvo',
        'password' => Hash::make('senha-certa'),
    ]);

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->post('/register', [
            'name' => 'Visitante',
            'email' => "visitante{$attempt}@example.com",
            'password' => 'password',
            'password_confirmation' => 'password',
            'house_action' => 'join',
            'house_code' => 'casa_alvo',
            'house_password' => 'senha-errada',
        ])->assertSessionHasErrors('house_password');
    }

    $this->post('/register', [
        'name' => 'Visitante',
        'email' => 'visitante6@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'house_action' => 'join',
        'house_code' => 'casa_alvo',
        'house_password' => 'senha-errada',
    ])->assertStatus(429);
});

// Bug 5
test('the same nfce cannot be confirmed twice in the house', function () {
    $user = User::factory()->create();
    $account = bugfixAccount($user);
    $receiptUrl = 'https://www.fazenda.pr.gov.br/nfce/qrcode?p=41260376189406004628651260003094931004085409|2|1|1|32D7052D8E169C149194A35193D5187134762527';

    Http::fake([
        'https://www.fazenda.pr.gov.br/*' => Http::response(
            file_get_contents(base_path('tests/Fixtures/parana_nfce_sample.html')),
            200,
        ),
    ]);

    $this->actingAs($user)->post(route('purchases.import-link'), [
        'receipt_url' => $receiptUrl,
    ]);

    $preview = session('purchase_import_preview');
    expect($preview['access_key'])->not->toBeEmpty();

    $payload = [
        'token' => $preview['token'],
        'items' => collect($preview['items'])->map(fn (array $item) => [
            'include' => true,
            'product_id' => '',
            'product_name' => $item['name'],
            'type' => ($item['is_discount'] ?? false) ? 'non_stockable' : 'stockable',
            'quantity' => (string) $item['quantity'],
            'unit' => 'un',
            'category_id' => '',
        ])->all(),
        'payments' => [[
            'account_id' => (string) $account->id,
            'type' => 'cash',
            'principal_amount' => (string) $preview['amount_paid'],
            'first_due_date' => $preview['issued_at'] ?? now()->toDateString(),
        ]],
    ];

    $this->actingAs($user)
        ->post(route('purchases.import-confirm'), $payload)
        ->assertRedirect(route('purchases.index'))
        ->assertSessionHasNoErrors();

    $entriesAfterFirst = $user->purchaseEntries()->count();
    $outflowsAfterFirst = FinancialEntry::count();

    // Segundo envio (duplo clique / reimportacao) com a mesma revisao.
    $this->actingAs($user)
        ->withSession(['purchase_import_preview' => $preview])
        ->post(route('purchases.import-confirm'), $payload)
        ->assertSessionHasErrors('token');

    expect($user->purchaseInvoices()->count())->toBe(1);
    expect($user->purchaseEntries()->count())->toBe($entriesAfterFirst);
    expect(FinancialEntry::count())->toBe($outflowsAfterFirst);
});

// Bug 6
test('category code is unique per house only', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $payload = [
        'code' => 'MERCADO',
        'name' => 'Mercado',
        'color' => '#1F7A8C',
    ];

    $this->actingAs($userA)->post(route('categories.store'), $payload)->assertSessionHasNoErrors();
    $this->actingAs($userB)->post(route('categories.store'), $payload)->assertSessionHasNoErrors();

    $categoryB = $userB->categories()->where('code', 'MERCADO')->firstOrFail();

    $this->actingAs($userA)
        ->post(route('categories.store'), [...$payload, 'name' => 'Outro nome'])
        ->assertSessionHasErrors('code');

    $this->actingAs($userB)
        ->patch(route('categories.update', $categoryB), [...$payload, 'name' => 'Mercado B'])
        ->assertSessionHasNoErrors();
});

// Bug 8
test('stock withdrawal decrements stock and refuses more than available', function () {
    $user = User::factory()->create();
    $product = bugfixProduct($user, 'Detergente', 3);

    $this->actingAs($user)
        ->post(route('stock.withdraw'), ['product_id' => $product->id, 'quantity' => 2])
        ->assertSessionHas('success');

    expect((float) $product->fresh()->current_stock)->toBe(1.0);

    $this->actingAs($user)
        ->post(route('stock.withdraw'), ['product_id' => $product->id, 'quantity' => 2])
        ->assertSessionHas('error');

    expect((float) $product->fresh()->current_stock)->toBe(1.0);
    expect($user->stockMovements()->count())->toBe(1);
});

// Bug 9
test('accounts and categories in use cannot be deleted and bulk ids are validated', function () {
    $user = User::factory()->create();
    $account = bugfixAccount($user, 'ACC-USADA');
    $unusedAccount = bugfixAccount($user, 'ACC-LIVRE');
    $category = $user->categories()->create([
        'code' => 'CAT-USADA',
        'name' => 'Usada',
        'color' => '#1F7A8C',
    ]);

    $user->financialEntries()->create([
        'account_id' => $account->id,
        'category_id' => $category->id,
        'direction' => 'outflow',
        'origin' => 'manual',
        'amount' => 10,
        'moved_at' => now()->toDateString(),
        'description' => 'Lancamento',
    ]);

    $this->actingAs($user)
        ->delete(route('accounts.destroy', $account))
        ->assertSessionHas('error');
    expect($account->fresh())->not->toBeNull();

    $this->actingAs($user)
        ->delete(route('accounts.destroy-many'), ['ids' => [$account->id, $unusedAccount->id]])
        ->assertSessionHas('error');
    expect($unusedAccount->fresh())->not->toBeNull();

    $this->actingAs($user)
        ->delete(route('accounts.destroy-many'), ['ids' => 'abc'])
        ->assertSessionHasErrors('ids');

    $this->actingAs($user)
        ->delete(route('accounts.destroy-many'), ['ids' => ['abc']])
        ->assertSessionHasErrors('ids.0');

    $this->actingAs($user)
        ->delete(route('categories.destroy', $category))
        ->assertSessionHas('error');
    expect($category->fresh())->not->toBeNull();

    $this->actingAs($user)
        ->delete(route('categories.destroy-many'), ['ids' => 'abc'])
        ->assertSessionHasErrors('ids');

    $this->actingAs($user)
        ->delete(route('accounts.destroy', $unusedAccount))
        ->assertSessionHas('success');
    expect($unusedAccount->fresh())->toBeNull();
});

// Bug 10
test('sole admin of a house with other members cannot delete the account', function () {
    $owner = User::factory()->create();
    $house = $owner->getCurrentHouse();

    $member = User::factory()->create();
    $member->houses()->attach($house->id, ['role' => 'member']);

    $this->actingAs($owner)
        ->from('/profile')
        ->delete('/profile', ['password' => 'password'])
        ->assertRedirect('/profile')
        ->assertSessionHasErrors('password');

    $this->assertNotNull($owner->fresh());
    $this->assertAuthenticated();
});

test('deleting the account removes houses where the user was the only member', function () {
    $user = User::factory()->create();
    $ownHouseId = $user->active_house_id;

    $owner = User::factory()->create();
    $sharedHouse = $owner->getCurrentHouse();
    $user->houses()->attach($sharedHouse->id, ['role' => 'member']);

    $this->actingAs($user)
        ->delete('/profile', ['password' => 'password'])
        ->assertRedirect('/');

    $this->assertGuest();
    $this->assertNull($user->fresh());
    $this->assertNull(House::find($ownHouseId));
    $this->assertNotNull($sharedHouse->fresh());
});

// Bug 11
test('nfce importer only accepts the official https host', function () {
    $importer = app(ParanaNfceImporter::class);

    expect($importer->supports('https://www.fazenda.pr.gov.br/nfce/qrcode?p=1'))->toBeTrue();
    expect($importer->supports('http://www.fazenda.pr.gov.br/nfce/qrcode?p=1'))->toBeTrue();
    expect($importer->supports('https://evilfazenda.pr.gov.br/nfce/qrcode?p=1'))->toBeFalse();
    expect($importer->supports('https://fazenda.pr.gov.br.evil.com/nfce/qrcode?p=1'))->toBeFalse();
    expect($importer->supports('https://www.fazenda.pr.gov.br:8443/nfce/qrcode?p=1'))->toBeFalse();
    expect($importer->supports('https://user@www.fazenda.pr.gov.br/nfce/qrcode?p=1'))->toBeFalse();
    expect($importer->supports('ftp://www.fazenda.pr.gov.br/nfce/qrcode?p=1'))->toBeFalse();
});

test('unexpected nfce import failures show a generic message', function () {
    $user = User::factory()->create();

    $this->mock(ParanaNfceImporter::class)
        ->shouldReceive('import')
        ->andThrow(new RuntimeException('SQLSTATE secret internal detail'));

    $this->actingAs($user)
        ->post(route('purchases.import-link'), [
            'receipt_url' => 'https://www.fazenda.pr.gov.br/nfce/qrcode?p=1',
        ])
        ->assertSessionHas('error', 'Nao foi possivel importar essa NFC-e agora. Tente novamente em alguns minutos.');
});
