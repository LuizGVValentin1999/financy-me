<?php

use App\Models\BankAccount;
use App\Models\BankConnection;
use App\Models\BankTransaction;
use App\Models\FinancialEntry;
use App\Models\User;
use Illuminate\Support\Facades\Http;

const ITEM_ID = '3fa85f64-5717-4562-b3fc-2c963f66afa6';

beforeEach(function () {
    config([
        'services.pluggy.base_url' => 'https://api.pluggy.test',
        'services.pluggy.client_id' => 'client-id',
        'services.pluggy.client_secret' => 'client-secret',
    ]);
});

function fakePluggy(array $bankTransactions = [], array $cardTransactions = []): void
{
    Http::fake([
        'api.pluggy.test/auth' => Http::response(['apiKey' => 'api-key']),
        'api.pluggy.test/items/*' => Http::response([
            'id' => ITEM_ID,
            'status' => 'UPDATED',
            'connector' => ['name' => 'Nubank'],
        ]),
        'api.pluggy.test/accounts*' => Http::response([
            'results' => [
                ['id' => 'acc-bank', 'type' => 'BANK', 'subtype' => 'CHECKING_ACCOUNT', 'name' => 'Conta corrente', 'number' => '123', 'balance' => 1500.5],
                ['id' => 'acc-card', 'type' => 'CREDIT', 'subtype' => 'CREDIT_CARD', 'name' => 'Cartão', 'balance' => 300],
            ],
        ]),
        'api.pluggy.test/categories*' => Http::response([
            'results' => [
                ['id' => '08000000', 'description' => 'Shopping', 'descriptionTranslated' => 'Compras'],
            ],
        ]),
        'api.pluggy.test/v2/transactions*' => function ($request) use ($bankTransactions, $cardTransactions) {
            $data = $request->data();

            return Http::response([
                'results' => ($data['accountId'] ?? null) === 'acc-card' ? $cardTransactions : $bankTransactions,
                'next' => null,
            ]);
        },
    ]);
}

function pluggyTransaction(string $id, float $amount, string $date = '2026-12-20T00:00:00.000Z', array $extra = []): array
{
    return [
        'id' => $id,
        'description' => 'Transação '.$id,
        'amount' => $amount,
        'date' => $date,
        'status' => 'POSTED',
        'type' => $amount < 0 ? 'DEBIT' : 'CREDIT',
        'category' => 'Shopping',
        ...$extra,
    ];
}

function connectBank(User $user): BankConnection
{
    test()->actingAs($user)
        ->post(route('bank.connections.store'), ['item_id' => ITEM_ID, 'sync_from' => '2026-12-01'])
        ->assertRedirect()
        ->assertSessionHas('success');

    return BankConnection::query()->firstOrFail();
}

function linkedAccount(User $user, string $externalId): BankAccount
{
    $account = $user->accounts()->create([
        'code' => 'ACC-'.$externalId,
        'name' => 'Conta '.$externalId,
        'initial_balance' => 0,
        'initial_balance_date' => '2026-12-01',
    ]);

    $bankAccount = BankAccount::query()->where('external_id', $externalId)->firstOrFail();
    $bankAccount->update(['account_id' => $account->id]);

    return $bankAccount->fresh();
}

test('connecting a bank imports accounts and queues transactions with the right direction', function () {
    fakePluggy(
        bankTransactions: [
            pluggyTransaction('t-salary', 5000),
            pluggyTransaction('t-rent', -1800.4),
            pluggyTransaction('t-pending', -10, extra: ['status' => 'PENDING']),
        ],
        cardTransactions: [
            pluggyTransaction('c-purchase', 159.2, extra: [
                'type' => 'CREDIT',
                'creditCardMetadata' => ['installmentNumber' => 2, 'totalInstallments' => 3],
            ]),
            pluggyTransaction('c-payment', -150),
        ],
    );

    $user = User::factory()->create();
    $connection = connectBank($user);

    expect($connection->name)->toBe('Nubank');
    expect($connection->last_synced_at)->not->toBeNull();
    expect(BankAccount::query()->count())->toBe(2);

    $byId = BankTransaction::query()->get()->keyBy('external_id');

    // Pendentes ficam de fora até o banco lançar.
    expect($byId->keys()->sort()->values()->all())->toBe(['c-payment', 'c-purchase', 't-rent', 't-salary']);
    expect($byId['t-salary']->direction)->toBe('inflow');
    expect($byId['t-rent']->direction)->toBe('outflow');
    expect((float) $byId['t-rent']->amount)->toBe(1800.4);
    // No cartão vale o sinal: positivo é compra, mesmo com type CREDIT.
    expect($byId['c-purchase']->direction)->toBe('outflow');
    expect($byId['c-purchase']->total_installments)->toBe(3);
    expect($byId['c-payment']->direction)->toBe('inflow');
    expect($byId->every(fn ($t) => $t->status === 'pending'))->toBeTrue();

    // Nada vira lançamento sem o usuário confirmar.
    expect(FinancialEntry::query()->count())->toBe(0);
});

test('syncing again does not duplicate transactions', function () {
    fakePluggy(bankTransactions: [pluggyTransaction('t-1', -50)]);

    $user = User::factory()->create();
    $connection = connectBank($user);

    $this->actingAs($user)
        ->post(route('bank.connections.sync', $connection))
        ->assertSessionHas('success', 'Sincronização concluída. Nenhuma transação nova.');

    expect(BankTransaction::query()->count())->toBe(1);
});

test('timestamps are converted to the Brazilian day', function () {
    fakePluggy(bankTransactions: [pluggyTransaction('t-night', -20, '2026-12-21T02:30:00.000Z')]);

    $user = User::factory()->create();
    connectBank($user);

    expect(BankTransaction::query()->firstOrFail()->transacted_at->toDateString())->toBe('2026-12-20');
});

test('pluggy errors are shown and saved on the connection', function () {
    Http::fake([
        'api.pluggy.test/auth' => Http::response(['apiKey' => 'api-key']),
        'api.pluggy.test/items/*' => Http::response(['message' => 'not found'], 404),
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('bank.connections.store'), ['item_id' => ITEM_ID, 'sync_from' => '2026-12-01'])
        ->assertSessionHas('error', 'Conexão não encontrada no Pluggy. Confira o item ID.');

    expect(BankConnection::query()->firstOrFail()->last_error)->toContain('não encontrada');
});

test('importing creates a financial entry in the linked account with the chosen category', function () {
    fakePluggy(bankTransactions: [pluggyTransaction('t-rent', -1800)]);

    $user = User::factory()->create();
    connectBank($user);
    $bankAccount = linkedAccount($user, 'acc-bank');
    $category = $user->categories()->create(['code' => 'MOR', 'name' => 'Moradia', 'color' => '#000000']);
    $transaction = BankTransaction::query()->firstOrFail();

    $this->actingAs($user)
        ->post(route('bank.transactions.import'), [
            'items' => [['id' => $transaction->id, 'category_id' => $category->id]],
        ])
        ->assertSessionHas('success', '1 transação conciliada.');

    $entry = FinancialEntry::query()->firstOrFail();
    expect($entry->origin)->toBe('bank_import');
    expect($entry->account_id)->toBe($bankAccount->account_id);
    expect($entry->category_id)->toBe($category->id);
    expect($entry->direction)->toBe('outflow');
    expect((float) $entry->amount)->toBe(1800.0);
    expect($transaction->fresh()->status)->toBe('imported');
    expect($transaction->fresh()->financial_entry_id)->toBe($entry->id);
});

test('importing requires the bank account to be linked', function () {
    fakePluggy(bankTransactions: [pluggyTransaction('t-1', -10)]);

    $user = User::factory()->create();
    connectBank($user);
    $transaction = BankTransaction::query()->firstOrFail();

    $this->actingAs($user)
        ->post(route('bank.transactions.import'), ['items' => [['id' => $transaction->id]]])
        ->assertSessionHasErrors('items');

    expect(FinancialEntry::query()->count())->toBe(0);
});

test('an existing entry with the same amount is suggested and linked instead of duplicated', function () {
    fakePluggy(cardTransactions: [pluggyTransaction('c-market', 342.9, '2026-12-19T00:00:00.000Z')]);

    $user = User::factory()->create();
    connectBank($user);
    $bankAccount = linkedAccount($user, 'acc-card');

    // Ex.: compra importada da NFC-e dois dias antes do débito no cartão.
    $existing = $user->financialEntries()->create([
        'account_id' => $bankAccount->account_id,
        'direction' => 'outflow',
        'origin' => 'invoice_purchase',
        'amount' => 342.9,
        'moved_at' => '2026-12-17',
        'description' => 'Mercado',
    ]);

    $transaction = BankTransaction::query()->firstOrFail();

    $this->actingAs($user)
        ->get(route('bank.index'))
        ->assertInertia(fn ($page) => $page
            ->component('Bank/Index')
            ->where('pending.0.match.id', $existing->id));

    $this->actingAs($user)
        ->post(route('bank.transactions.import'), [
            'items' => [['id' => $transaction->id, 'match_entry_id' => $existing->id]],
        ])
        ->assertSessionHas('success');

    expect(FinancialEntry::query()->count())->toBe(1);
    expect($transaction->fresh()->financial_entry_id)->toBe($existing->id);

    // Desfazer um vínculo não apaga o lançamento que já existia.
    $this->actingAs($user)->post(route('bank.transactions.undo', $transaction))->assertSessionHas('success');

    expect($existing->fresh())->not->toBeNull();
    expect($transaction->fresh()->status)->toBe('pending');
});

test('undo removes the entry created by the import', function () {
    fakePluggy(bankTransactions: [pluggyTransaction('t-1', -10)]);

    $user = User::factory()->create();
    connectBank($user);
    linkedAccount($user, 'acc-bank');
    $transaction = BankTransaction::query()->firstOrFail();

    $this->actingAs($user)->post(route('bank.transactions.import'), ['items' => [['id' => $transaction->id]]]);
    expect(FinancialEntry::query()->count())->toBe(1);

    $this->actingAs($user)->post(route('bank.transactions.undo', $transaction));

    expect(FinancialEntry::query()->count())->toBe(0);
    expect($transaction->fresh()->status)->toBe('pending');
});

test('the category used before is suggested for the same description', function () {
    fakePluggy(bankTransactions: [
        pluggyTransaction('t-1', -25, extra: ['description' => 'UBER *TRIP 1234']),
        pluggyTransaction('t-2', -31, '2026-12-21T00:00:00.000Z', ['description' => 'UBER *TRIP 9876']),
    ]);

    $user = User::factory()->create();
    connectBank($user);
    linkedAccount($user, 'acc-bank');
    $category = $user->categories()->create(['code' => 'TRA', 'name' => 'Transporte', 'color' => '#000000']);
    $first = BankTransaction::query()->where('external_id', 't-1')->firstOrFail();

    $this->actingAs($user)->post(route('bank.transactions.import'), [
        'items' => [['id' => $first->id, 'category_id' => $category->id]],
    ]);

    $this->actingAs($user)
        ->get(route('bank.index'))
        ->assertInertia(fn ($page) => $page
            ->has('pending', 1)
            ->where('pending.0.suggested_category_id', $category->id));
});

test('ignored transactions leave the queue', function () {
    fakePluggy(bankTransactions: [pluggyTransaction('t-1', -10)]);

    $user = User::factory()->create();
    connectBank($user);
    $transaction = BankTransaction::query()->firstOrFail();

    $this->actingAs($user)
        ->post(route('bank.transactions.ignore'), ['ids' => [$transaction->id]])
        ->assertSessionHas('success', '1 transação ignorada.');

    expect($transaction->fresh()->status)->toBe('ignored');
});

test('a bank account can be linked by creating a new account', function () {
    fakePluggy();

    $user = User::factory()->create();
    connectBank($user);
    $bankAccount = BankAccount::query()->where('external_id', 'acc-card')->firstOrFail();

    $this->actingAs($user)
        ->patch(route('bank.accounts.link', $bankAccount), ['create_account' => true])
        ->assertSessionHas('success');

    $account = $bankAccount->fresh()->account;
    expect($account->name)->toBe('Cartão');
    expect($account->code)->toBe('OF-'.$bankAccount->id);
});

test('bank data is isolated between houses', function () {
    fakePluggy(bankTransactions: [pluggyTransaction('t-1', -10)]);

    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $connection = connectBank($owner);
    $transaction = BankTransaction::query()->firstOrFail();

    $this->actingAs($intruder)->post(route('bank.connections.sync', $connection))->assertNotFound();
    $this->actingAs($intruder)->post(route('bank.transactions.undo', $transaction))->assertNotFound();
    $this->actingAs($intruder)
        ->post(route('bank.transactions.import'), ['items' => [['id' => $transaction->id]]])
        ->assertSessionHasErrors('items.0.id');
    $this->actingAs($intruder)
        ->get(route('bank.index'))
        ->assertInertia(fn ($page) => $page->has('pending', 0)->has('connections', 0));
});

test('the sync command runs for every connection', function () {
    fakePluggy(bankTransactions: [pluggyTransaction('t-1', -10)]);

    $user = User::factory()->create();
    $user->getCurrentHouse()->bankConnections()->create(['item_id' => ITEM_ID, 'sync_from' => '2026-12-01']);

    $this->artisan('bank:sync')->assertSuccessful();

    expect(BankTransaction::query()->withoutGlobalScopes()->count())->toBe(1);
});

test('pluggy categories are shown in portuguese', function () {
    fakePluggy(bankTransactions: [pluggyTransaction('t-1', -10)]);

    $user = User::factory()->create();
    connectBank($user);

    expect(BankTransaction::query()->firstOrFail()->external_category)->toBe('Shopping');

    $this->actingAs($user)
        ->get(route('bank.index'))
        ->assertInertia(fn ($page) => $page->where('pending.0.external_category', 'Compras'));
});
