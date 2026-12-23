<?php

use App\Mail\WeeklySummaryMail;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankConnection;
use App\Models\BankTransaction;
use App\Models\FinancialEntry;
use App\Models\RecurringEntry;
use App\Models\User;
use App\Services\CashFlowService;
use App\Services\Pluggy\BankSyncService;
use App\Services\Pluggy\PluggyException;
use App\Services\RecurringEntryService;
use App\Services\WeeklySummaryBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/*
 * Regressões da revisão de 23/12/2026 (planejamento e Open Finance).
 * "Hoje" é 15/12/2026.
 */

beforeEach(function () {
    $this->travelTo('2026-12-15 12:00:00');
    config([
        'services.pluggy.base_url' => 'https://api.pluggy.test',
        'services.pluggy.client_id' => 'client-id',
        'services.pluggy.client_secret' => 'client-secret',
    ]);
});

function fixAccount(User $user, string $code = 'NUB', float $initial = 1000): Account
{
    return $user->accounts()->create([
        'code' => $code,
        'name' => 'Conta '.$code,
        'initial_balance' => $initial,
        'initial_balance_date' => '2026-12-01',
    ]);
}

function fixEntry(User $user, array $attributes): FinancialEntry
{
    return $user->financialEntries()->create([
        'direction' => 'outflow',
        'origin' => 'manual',
        'status' => 'paid',
        'amount' => 100,
        'moved_at' => '2026-12-10',
        ...$attributes,
    ]);
}

function fixBank(User $user, ?Account $account, string $externalId = 'acc-1', string $type = 'BANK'): BankAccount
{
    $connection = BankConnection::query()->firstOrCreate(
        ['house_id' => $user->getCurrentHouse()->id, 'item_id' => 'item-1'],
        ['sync_from' => '2026-12-01'],
    );

    return BankAccount::query()->create([
        'house_id' => $user->getCurrentHouse()->id,
        'bank_connection_id' => $connection->id,
        'account_id' => $account?->id,
        'external_id' => $externalId,
        'type' => $type,
        'name' => 'Banco '.$externalId,
    ]);
}

function fixTransaction(BankAccount $bankAccount, array $attributes = []): BankTransaction
{
    return BankTransaction::query()->create([
        'house_id' => $bankAccount->house_id,
        'bank_account_id' => $bankAccount->id,
        'external_id' => (string) Str::uuid(),
        'direction' => 'outflow',
        'amount' => 100,
        'transacted_at' => '2026-12-14',
        'description' => 'Transação',
        'status' => 'pending',
        ...$attributes,
    ]);
}

/* ------------------------------------------------------------- meu mês */

test('a future month only lists bills that are really overdue', function () {
    $user = User::factory()->create();
    $account = fixAccount($user);
    fixEntry($user, ['account_id' => $account->id, 'status' => 'planned', 'moved_at' => '2026-11-20', 'description' => 'Atrasada']);
    fixEntry($user, ['account_id' => $account->id, 'status' => 'planned', 'moved_at' => '2026-12-28', 'description' => 'Ainda vai vencer']);
    fixEntry($user, ['account_id' => $account->id, 'status' => 'planned', 'moved_at' => '2027-01-10', 'description' => 'Janeiro']);

    $summary = app(CashFlowService::class)->monthSummary($user->getCurrentHouse(), CarbonImmutable::parse('2027-02-01'));

    expect(collect($summary['overdue'])->pluck('description')->all())->toBe(['Atrasada']);
    expect($summary['overdue'][0]['is_overdue'])->toBeTrue();
});

test('paying a bill requires an account so it does not vanish from the projection', function () {
    $user = User::factory()->create();
    $account = fixAccount($user);
    $bill = fixEntry($user, ['status' => 'planned', 'moved_at' => '2026-12-20', 'amount' => 800]);
    $house = $user->getCurrentHouse();

    expect(app(CashFlowService::class)->projectedBalance($house, CarbonImmutable::parse('2026-12-31')))->toBe(200.0);

    $this->actingAs($user)->patch(route('financial.pay', $bill))->assertSessionHasErrors('account_id');
    expect($bill->fresh()->status)->toBe('planned');

    $this->actingAs($user)->patch(route('financial.pay', $bill), ['account_id' => $account->id])->assertSessionHas('success');
    expect(app(CashFlowService::class)->projectedBalance($house, CarbonImmutable::parse('2026-12-31')))->toBe(200.0);
});

test('turning a planned entry into paid through the edit form also requires an account', function () {
    $user = User::factory()->create();
    $bill = fixEntry($user, ['status' => 'planned', 'moved_at' => '2026-12-20']);

    $this->actingAs($user)->patch(route('financial.update', $bill), [
        'direction' => 'outflow', 'amount' => 100, 'moved_at' => '2026-12-14', 'status' => 'paid',
    ])->assertSessionHasErrors('account_id');

    // Um pago que já era pago continua podendo ficar sem conta.
    $paid = fixEntry($user, []);
    $this->actingAs($user)->patch(route('financial.update', $paid), [
        'direction' => 'outflow', 'amount' => 150, 'moved_at' => '2026-12-10', 'status' => 'paid',
    ])->assertSessionHasNoErrors();
});

/* ------------------------------------------------------------ dashboard */

test('dashboard spending ignores unpaid bills, future installments and transfers', function () {
    $user = User::factory()->create();
    $account = fixAccount($user);
    fixEntry($user, ['account_id' => $account->id, 'amount' => 50, 'moved_at' => '2026-12-05']);
    fixEntry($user, ['account_id' => $account->id, 'amount' => 999, 'moved_at' => '2026-12-05', 'status' => 'planned']);
    fixEntry($user, ['account_id' => $account->id, 'amount' => 300, 'moved_at' => '2026-12-28']);
    fixEntry($user, ['account_id' => $account->id, 'amount' => 700, 'moved_at' => '2026-12-06', 'is_transfer' => true]);

    $this->actingAs($user)
        ->get(route('dashboard', ['start_date' => '2026-12-01', 'end_date' => '2026-12-31']))
        ->assertInertia(fn ($page) => $page->where('stats.period_spent', 50));
});

/* -------------------------------------------------------- contas fixas */

test('generating twice for the same period never duplicates', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->post(route('recurring.store'), [
        'description' => 'Aluguel', 'direction' => 'outflow', 'amount' => 1500, 'frequency' => 'monthly',
        'day_of_month' => 20, 'starts_on' => '2026-12-01',
    ]);
    $rule = RecurringEntry::query()->firstOrFail();

    // Simula duas abas: a segunda chega com a regra "velha" em memória.
    $stale = RecurringEntry::query()->findOrFail($rule->id);
    $service = app(RecurringEntryService::class);
    $service->generate($rule, CarbonImmutable::parse('2027-03-31'));
    $service->generate($stale, CarbonImmutable::parse('2027-03-31'));

    expect(FinancialEntry::query()->count())->toBe(4); // dez, jan, fev, mar
});

/* ------------------------------------------------------ resumo semanal */

test('weekly summary includes bills overdue in the current month', function () {
    $user = User::factory()->create();
    $account = fixAccount($user);
    fixEntry($user, ['account_id' => $account->id, 'status' => 'planned', 'moved_at' => '2026-12-05', 'amount' => 90, 'description' => 'Internet']);

    $summary = app(WeeklySummaryBuilder::class)->build($user->getCurrentHouse());

    expect(collect($summary['overdue'])->pluck('description')->all())->toBe(['Internet']);
    expect(app(WeeklySummaryBuilder::class)->hasContent($summary))->toBeTrue();
});

test('one failed e-mail does not stop the weekly summary for the others', function () {
    $first = User::factory()->create();
    $second = User::factory()->create();
    fixEntry($first, ['amount' => 10, 'moved_at' => '2026-12-12']);
    fixEntry($second, ['amount' => 10, 'moved_at' => '2026-12-12']);

    Mail::fake();
    Mail::shouldReceive('to')->andReturnUsing(function ($user) use ($first) {
        $pending = Mockery::mock();
        $pending->shouldReceive('send')->andReturnUsing(function () use ($user, $first) {
            if ($user->id === $first->id) {
                throw new RuntimeException('SMTP fora do ar');
            }
        });

        return $pending;
    });

    $this->artisan('summary:weekly')
        ->expectsOutputToContain('1 resumo(s) enviado(s).')
        ->assertFailed();
});

/* -------------------------------------------------------- open finance */

test('a network failure during sync is saved on the connection and does not stop the others', function () {
    $user = User::factory()->create();
    BankConnection::query()->create(['house_id' => $user->getCurrentHouse()->id, 'item_id' => 'item-a', 'sync_from' => '2026-12-01']);
    BankConnection::query()->create(['house_id' => $user->getCurrentHouse()->id, 'item_id' => 'item-b', 'sync_from' => '2026-12-01']);

    Http::fake([
        'api.pluggy.test/auth' => Http::response(['apiKey' => 'k']),
        'api.pluggy.test/items/item-a' => fn () => throw new ConnectionException('cURL error 28: timeout'),
        'api.pluggy.test/items/item-b' => Http::response(['id' => 'item-b', 'status' => 'UPDATED', 'connector' => ['name' => 'Inter']]),
        'api.pluggy.test/accounts*' => Http::response(['results' => []]),
    ]);

    $this->artisan('bank:sync')->assertSuccessful();

    $connections = BankConnection::query()->orderBy('item_id')->get();
    expect($connections[0]->last_error)->toContain('Não foi possível falar com o Pluggy');
    expect($connections[1]->last_error)->toBeNull();
    expect($connections[1]->last_synced_at)->not->toBeNull();
});

test('sync does not move the sync window forward while the bank is not up to date', function () {
    $user = User::factory()->create();
    $connection = BankConnection::query()->create([
        'house_id' => $user->getCurrentHouse()->id, 'item_id' => 'item-a', 'sync_from' => '2026-10-01',
        'last_synced_at' => '2026-11-01 10:00:00',
    ]);

    Http::fake([
        'api.pluggy.test/auth' => Http::response(['apiKey' => 'k']),
        'api.pluggy.test/items/*' => Http::response(['id' => 'item-a', 'status' => 'LOGIN_ERROR']),
        'api.pluggy.test/accounts*' => Http::response(['results' => []]),
    ]);

    app(BankSyncService::class)->sync($connection);

    expect($connection->fresh()->status)->toBe('LOGIN_ERROR');
    expect($connection->fresh()->last_synced_at->toDateString())->toBe('2026-11-01');
});

test('a transaction list that never ends fails instead of being cut silently', function () {
    $user = User::factory()->create();
    $connection = BankConnection::query()->create(['house_id' => $user->getCurrentHouse()->id, 'item_id' => 'item-a', 'sync_from' => '2026-12-01']);

    Http::fake([
        'api.pluggy.test/auth' => Http::response(['apiKey' => 'k']),
        'api.pluggy.test/items/*' => Http::response(['id' => 'item-a', 'status' => 'UPDATED']),
        'api.pluggy.test/accounts*' => Http::response(['results' => [['id' => 'acc-1', 'type' => 'BANK', 'name' => 'Conta']]]),
        'api.pluggy.test/v2/transactions*' => Http::response(['results' => [], 'next' => '?accountId=acc-1&after=x']),
    ]);

    expect(fn () => app(BankSyncService::class)->sync($connection))->toThrow(PluggyException::class);
    expect($connection->fresh()->last_synced_at)->toBeNull();
    expect($connection->fresh()->last_error)->not->toBeNull();
});

test('undo of a link to a manual planned bill restores it exactly', function () {
    $user = User::factory()->create();
    $account = fixAccount($user);
    $bank = fixBank($user, $account);
    $category = $user->categories()->create(['code' => 'CASA', 'name' => 'Casa']);
    $other = $user->categories()->create(['code' => 'LUZ', 'name' => 'Luz']);
    $bill = fixEntry($user, [
        'account_id' => $account->id, 'category_id' => $category->id, 'status' => 'planned',
        'moved_at' => '2026-12-18', 'amount' => 200, 'description' => 'Luz',
    ]);
    $transaction = fixTransaction($bank, ['amount' => 215.4]);

    $this->actingAs($user)->post(route('bank.transactions.import'), [
        'items' => [['id' => $transaction->id, 'match_entry_id' => $bill->id, 'category_id' => $other->id]],
    ])->assertSessionHas('success');
    expect($bill->fresh()->status)->toBe('paid');

    $this->actingAs($user)->post(route('bank.transactions.undo', $transaction))->assertSessionHas('success');

    $bill->refresh();
    expect($bill->status)->toBe('planned');
    expect($bill->moved_at->toDateString())->toBe('2026-12-18');
    expect((float) $bill->amount)->toBe(200.0);
    expect($bill->category_id)->toBe($category->id);
});

test('a bank transaction can only be linked to the same movement', function () {
    $user = User::factory()->create();
    $account = fixAccount($user);
    $otherAccount = fixAccount($user, 'INTER');
    $bank = fixBank($user, $account);
    $transaction = fixTransaction($bank, ['amount' => 100, 'direction' => 'outflow']);

    $salary = fixEntry($user, ['account_id' => $otherAccount->id, 'direction' => 'inflow', 'status' => 'planned', 'moved_at' => '2026-12-14']);
    $differentAmount = fixEntry($user, ['account_id' => $account->id, 'amount' => 55, 'moved_at' => '2026-12-14']);

    foreach ([$salary, $differentAmount] as $entry) {
        $this->actingAs($user)->post(route('bank.transactions.import'), [
            'items' => [['id' => $transaction->id, 'match_entry_id' => $entry->id]],
        ])->assertSessionHasErrors('items');
    }

    expect($transaction->fresh()->status)->toBe('pending');

    // Previsto sem conta pode: ganha a conta do banco.
    $bill = fixEntry($user, ['status' => 'planned', 'moved_at' => '2026-12-16', 'amount' => 100]);
    $this->actingAs($user)->post(route('bank.transactions.import'), [
        'items' => [['id' => $transaction->id, 'match_entry_id' => $bill->id]],
    ])->assertSessionHas('success');
    expect($bill->fresh()->account_id)->toBe($account->id);
});

test('the same entry cannot be linked to two bank transactions', function () {
    $user = User::factory()->create();
    $account = fixAccount($user);
    $bank = fixBank($user, $account);
    $entry = fixEntry($user, ['account_id' => $account->id, 'moved_at' => '2026-12-14']);
    $first = fixTransaction($bank);
    $second = fixTransaction($bank);

    $first->update(['status' => 'imported', 'financial_entry_id' => $entry->id]);

    expect(fn () => $second->update(['status' => 'imported', 'financial_entry_id' => $entry->id]))
        ->toThrow(\Illuminate\Database\UniqueConstraintViolationException::class);
});

test('reconnecting a bank relinks what was already imported instead of queueing it again', function () {
    $user = User::factory()->create();
    $account = fixAccount($user);
    $oldBank = fixBank($user, $account, 'old');
    $transaction = fixTransaction($oldBank, ['amount' => 42.5, 'description' => 'PADARIA']);
    $this->actingAs($user)->post(route('bank.transactions.import'), ['items' => [['id' => $transaction->id]]]);
    $entry = FinancialEntry::query()->firstOrFail();

    // Remove a conexão e conecta de novo: a transação volta com outro id.
    $this->actingAs($user)->delete(route('bank.connections.destroy', $oldBank->bank_connection_id));
    $connection = BankConnection::query()->create(['house_id' => $user->getCurrentHouse()->id, 'item_id' => 'item-2', 'sync_from' => '2026-12-01']);
    $newBank = BankAccount::query()->create([
        'house_id' => $user->getCurrentHouse()->id, 'bank_connection_id' => $connection->id,
        'external_id' => 'new', 'type' => 'BANK', 'name' => 'Banco novo',
    ]);
    $again = fixTransaction($newBank, ['amount' => 42.5, 'description' => 'PADARIA']);

    $this->actingAs($user)
        ->patch(route('bank.accounts.link', $newBank), ['account_id' => $account->id])
        ->assertSessionHas('success');

    expect($again->fresh()->status)->toBe('imported');
    expect($again->fresh()->financial_entry_id)->toBe($entry->id);
    expect(FinancialEntry::query()->count())->toBe(1);
});

test('credit card bill payments are imported as transfers and left out of spending', function () {
    $user = User::factory()->create();
    $account = fixAccount($user);
    $bank = fixBank($user, $account);
    $payment = fixTransaction($bank, ['amount' => 700, 'description' => 'PAGTO FATURA', 'external_category' => 'Credit card payment']);
    $market = fixTransaction($bank, ['amount' => 80, 'description' => 'MERCADO', 'external_category' => 'Groceries']);

    $this->actingAs($user)->post(route('bank.transactions.import'), ['items' => [['id' => $payment->id], ['id' => $market->id]]]);

    $entries = FinancialEntry::query()->orderBy('amount')->get();
    expect($entries->pluck('is_transfer')->all())->toBe([false, true]);

    $summary = app(CashFlowService::class)->monthSummary($user->getCurrentHouse(), CarbonImmutable::parse('2026-12-01'));
    expect($summary['outflow']['realized'])->toBe(80.0);
    expect($summary['balance_today'])->toBe(220.0); // o saldo conta os dois
});
