<?php

use App\Mail\WeeklySummaryMail;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankConnection;
use App\Models\BankRule;
use App\Models\BankTransaction;
use App\Models\FinancialEntry;
use App\Models\RecurringEntry;
use App\Models\User;
use App\Services\CashFlowService;
use App\Services\SubscriptionDetector;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    // Meio-dia UTC = manhã em Brasília: "hoje" é 15/12/2026 nos dois fusos.
    $this->travelTo('2026-12-15 12:00:00');
});

function planningAccount(User $user, string $code = 'NUB', float $initial = 1000): Account
{
    return $user->accounts()->create([
        'code' => $code,
        'name' => 'Conta '.$code,
        'initial_balance' => $initial,
        'initial_balance_date' => '2026-12-01',
    ]);
}

function planningEntry(User $user, array $attributes): FinancialEntry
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

function recurringPayload(array $overrides = []): array
{
    return [
        'description' => 'Aluguel',
        'direction' => 'outflow',
        'amount' => 1500,
        'account_id' => null,
        'category_id' => null,
        'frequency' => 'monthly',
        'day_of_month' => 20,
        'month_of_year' => null,
        'starts_on' => '2026-12-01',
        'ends_on' => null,
        ...$overrides,
    ];
}

/* ------------------------------------------------------------------ saldo */

test('current balance only counts paid entries up to today', function () {
    $user = User::factory()->create();
    $account = planningAccount($user);

    planningEntry($user, ['account_id' => $account->id, 'amount' => 200]);
    // Parcela futura de compra e conta prevista não mexem no saldo de hoje.
    planningEntry($user, ['account_id' => $account->id, 'amount' => 300, 'moved_at' => '2027-01-10', 'origin' => 'invoice_purchase']);
    planningEntry($user, ['account_id' => $account->id, 'amount' => 400, 'status' => 'planned', 'moved_at' => '2026-12-20']);

    $house = $user->getCurrentHouse();
    $service = app(CashFlowService::class);

    expect($service->accountBalances($house))->toBe([$account->id => 800.0]);
    expect($service->projectedBalance($house, \Carbon\CarbonImmutable::parse('2026-12-31')))->toBe(400.0);
    expect($service->projectedBalance($house, \Carbon\CarbonImmutable::parse('2027-01-31')))->toBe(100.0);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertInertia(fn ($page) => $page->where('stats.accounts_balance', 800));
});

/* ---------------------------------------------------------- contas fixas */

test('creating a recurring entry generates planned entries until the end of next month', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('recurring.store'), recurringPayload())->assertSessionHas('success');

    $rule = RecurringEntry::query()->firstOrFail();
    $entries = FinancialEntry::query()->orderBy('moved_at')->get();

    expect($entries->pluck('moved_at')->map->toDateString()->all())->toBe(['2026-12-20', '2027-01-20']);
    expect($entries->every(fn ($entry) => $entry->status === 'planned' && $entry->recurring_entry_id === $rule->id))->toBeTrue();
    expect($rule->fresh()->generated_until->toDateString())->toBe('2027-01-31');
});

test('day 31 falls on the last day of shorter months and yearly entries respect the month', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('recurring.store'), recurringPayload(['description' => 'Cartão', 'day_of_month' => 31]));
    $this->actingAs($user)->post(route('recurring.store'), recurringPayload([
        'description' => 'IPVA',
        'frequency' => 'yearly',
        'month_of_year' => 2,
        'day_of_month' => 10,
    ]));

    // Ver fevereiro gera os previstos até lá.
    $this->actingAs($user)->get(route('month', ['month' => '2027-02']))->assertOk();

    $card = FinancialEntry::query()->where('description', 'Cartão')->orderBy('moved_at')->pluck('moved_at')->map->toDateString();
    expect($card->all())->toBe(['2026-12-31', '2027-01-31', '2027-02-28']);

    $ipva = FinancialEntry::query()->where('description', 'IPVA')->pluck('moved_at')->map->toDateString();
    expect($ipva->all())->toBe(['2027-02-10']);
});

test('a deleted planned occurrence is not generated again', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->post(route('recurring.store'), recurringPayload());

    $december = FinancialEntry::query()->whereDate('moved_at', '2026-12-20')->firstOrFail();
    $this->actingAs($user)->delete(route('financial.destroy', $december))->assertSessionHas('success');

    $this->artisan('recurring:generate')->assertSuccessful();

    expect(FinancialEntry::query()->whereDate('moved_at', '2026-12-20')->exists())->toBeFalse();
});

test('editing a recurring entry updates future planned entries, keeps paid ones and does not duplicate the month', function () {
    $user = User::factory()->create();
    $account = planningAccount($user);
    $this->actingAs($user)->post(route('recurring.store'), recurringPayload(['account_id' => $account->id]));
    $rule = RecurringEntry::query()->firstOrFail();

    $december = FinancialEntry::query()->whereDate('moved_at', '2026-12-20')->firstOrFail();
    $this->actingAs($user)->patch(route('financial.pay', $december), ['moved_at' => '2026-12-14']);

    $this->actingAs($user)
        ->patch(route('recurring.update', $rule), recurringPayload(['account_id' => $account->id, 'amount' => 1600, 'day_of_month' => 25]))
        ->assertSessionHas('success');

    expect((float) $december->fresh()->amount)->toBe(1500.0);
    expect($december->fresh()->status)->toBe('paid');

    // Dezembro já tem o seu (pago): não ganha outro no dia 25.
    $planned = FinancialEntry::query()->where('status', 'planned')->orderBy('moved_at')->get();
    expect($planned->map(fn ($e) => [$e->moved_at->toDateString(), (float) $e->amount])->all())
        ->toBe([['2027-01-25', 1600.0]]);
});

test('changing the day moves an unpaid occurrence instead of duplicating it', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->post(route('recurring.store'), recurringPayload(['day_of_month' => 16]));
    $rule = RecurringEntry::query()->firstOrFail();

    $this->actingAs($user)->patch(route('recurring.update', $rule), recurringPayload(['day_of_month' => 25]));

    $dates = FinancialEntry::query()->orderBy('moved_at')->get()->map(fn ($e) => $e->moved_at->toDateString())->all();
    expect($dates)->toBe(['2026-12-25', '2027-01-25']);
});

test('editing a recurring entry keeps skipped months and manual tweaks of other fields', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->post(route('recurring.store'), recurringPayload(['description' => 'Netflix', 'amount' => 40]));
    $rule = RecurringEntry::query()->firstOrFail();

    // Pula janeiro e ajusta a descrição de dezembro à mão.
    $january = FinancialEntry::query()->whereDate('moved_at', '2027-01-20')->firstOrFail();
    $this->actingAs($user)->delete(route('financial.destroy', $january));
    $december = FinancialEntry::query()->whereDate('moved_at', '2026-12-20')->firstOrFail();
    $december->update(['description' => 'Netflix (plano família)']);

    $this->actingAs($user)->patch(route('recurring.update', $rule), recurringPayload(['description' => 'Netflix', 'amount' => 45]));

    expect(FinancialEntry::query()->whereDate('moved_at', '2027-01-20')->exists())->toBeFalse();
    expect($december->fresh()->description)->toBe('Netflix (plano família)');
    expect((float) $december->fresh()->amount)->toBe(45.0);
});

test('pausing and resuming a recurring entry does not duplicate months', function () {
    $user = User::factory()->create();
    $account = planningAccount($user);
    $this->actingAs($user)->post(route('recurring.store'), recurringPayload(['account_id' => $account->id]));
    $rule = RecurringEntry::query()->firstOrFail();
    $december = FinancialEntry::query()->whereDate('moved_at', '2026-12-20')->firstOrFail();
    $this->actingAs($user)->patch(route('financial.pay', $december), ['moved_at' => '2026-12-14']);

    $this->actingAs($user)->patch(route('recurring.update', $rule), recurringPayload(['account_id' => $account->id, 'is_active' => false]));
    expect(FinancialEntry::query()->where('status', 'planned')->count())->toBe(0);

    $this->actingAs($user)->patch(route('recurring.update', $rule), recurringPayload(['account_id' => $account->id, 'is_active' => true]));
    $dates = FinancialEntry::query()->orderBy('moved_at')->get()->map(fn ($e) => [$e->moved_at->toDateString(), $e->status])->all();
    expect($dates)->toBe([['2026-12-14', 'paid'], ['2027-01-20', 'planned']]);
});

test('removing a recurring entry drops future planned entries only', function () {
    $user = User::factory()->create();
    $account = planningAccount($user);
    $this->actingAs($user)->post(route('recurring.store'), recurringPayload(['account_id' => $account->id]));
    $rule = RecurringEntry::query()->firstOrFail();
    $december = FinancialEntry::query()->whereDate('moved_at', '2026-12-20')->firstOrFail();
    $this->actingAs($user)->patch(route('financial.pay', $december));

    $this->actingAs($user)->delete(route('recurring.destroy', $rule))->assertSessionHas('success');

    expect(FinancialEntry::query()->pluck('id')->all())->toBe([$december->id]);
});

test('paying a planned entry uses the real date and amount; other entries cannot be paid', function () {
    $user = User::factory()->create();
    $account = planningAccount($user);
    $planned = planningEntry($user, ['status' => 'planned', 'moved_at' => '2026-12-20', 'amount' => 230]);

    $this->actingAs($user)
        ->patch(route('financial.pay', $planned), ['moved_at' => '2026-12-15', 'amount' => 245.9, 'account_id' => $account->id])
        ->assertSessionHas('success', 'Marcado como pago.');

    $planned->refresh();
    expect($planned->status)->toBe('paid');
    expect($planned->moved_at->toDateString())->toBe('2026-12-15');
    expect((float) $planned->amount)->toBe(245.9);
    expect($planned->account_id)->toBe($account->id);

    $paid = planningEntry($user, []);
    $this->actingAs($user)->patch(route('financial.pay', $paid))->assertSessionHas('error');
});

test('manual entries can be created as planned', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('financial.store'), [
        'direction' => 'outflow',
        'amount' => 80,
        'moved_at' => '2026-12-28',
        'description' => 'Conta de luz',
        'status' => 'planned',
    ])->assertSessionHas('success');

    expect(FinancialEntry::query()->firstOrFail()->status)->toBe('planned');
});

/* ---------------------------------------------------------------- meu mês */

test('month page shows what is left, overdue bills and budgets', function () {
    $user = User::factory()->create();
    $account = planningAccount($user, initial: 0);
    $market = $user->categories()->create(['code' => 'MER', 'name' => 'Mercado', 'color' => '#00aa00', 'monthly_budget' => 1000]);

    planningEntry($user, ['account_id' => $account->id, 'direction' => 'inflow', 'amount' => 5000, 'moved_at' => '2026-12-05']);
    planningEntry($user, ['account_id' => $account->id, 'category_id' => $market->id, 'amount' => 850, 'moved_at' => '2026-12-08']);
    planningEntry($user, ['account_id' => $account->id, 'category_id' => $market->id, 'amount' => 100, 'status' => 'planned', 'moved_at' => '2026-12-22']);
    planningEntry($user, ['account_id' => $account->id, 'amount' => 1500, 'status' => 'planned', 'moved_at' => '2026-12-20', 'description' => 'Aluguel']);
    planningEntry($user, ['account_id' => $account->id, 'amount' => 90, 'status' => 'planned', 'moved_at' => '2026-11-25', 'description' => 'Internet']);

    $this->actingAs($user)
        ->get(route('month'))
        ->assertInertia(fn ($page) => $page
            ->component('Month/Index')
            ->where('summary.month', '2026-12')
            ->where('summary.balance_today', 4150)
            ->where('summary.inflow.realized', 5000)
            ->where('summary.outflow.realized', 850)
            ->where('summary.outflow.pending', 1600)
            // 4150 − 1500 − 100 − 90 (atrasada também vai sair)
            ->where('summary.projected_end_balance', 2460)
            ->has('summary.overdue', 1)
            ->where('summary.overdue.0.description', 'Internet')
            ->where('summary.overdue.0.is_overdue', true)
            ->has('summary.upcoming', 2)
            ->where('summary.budgets.0.percent', 85)
            ->where('summary.budgets.0.planned', 100));
});

test('the home page is the month view', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/')->assertRedirect(route('month'));
});

test('categories accept a monthly budget', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('categories.store'), [
        'code' => 'LAZ',
        'name' => 'Lazer',
        'color' => '#123456',
        'monthly_budget' => 300,
    ])->assertSessionHasNoErrors();

    expect((float) $user->categories()->firstOrFail()->monthly_budget)->toBe(300.0);
});

/* ------------------------------------------------- open finance: previstos */

function planningBank(User $user, Account $account, string $type = 'BANK'): BankAccount
{
    $connection = BankConnection::query()->create([
        'house_id' => $user->getCurrentHouse()->id,
        'item_id' => (string) \Illuminate\Support\Str::uuid(),
        'sync_from' => '2026-12-01',
    ]);

    return BankAccount::query()->create([
        'house_id' => $user->getCurrentHouse()->id,
        'bank_connection_id' => $connection->id,
        'account_id' => $account->id,
        'external_id' => 'acc-'.$type,
        'type' => $type,
        'name' => 'Banco',
    ]);
}

function planningTransaction(BankAccount $bankAccount, array $attributes): BankTransaction
{
    return BankTransaction::query()->create([
        'house_id' => $bankAccount->house_id,
        'bank_account_id' => $bankAccount->id,
        'external_id' => (string) \Illuminate\Support\Str::uuid(),
        'direction' => 'outflow',
        'amount' => 100,
        'transacted_at' => '2026-12-14',
        'description' => 'Transação',
        'status' => 'pending',
        ...$attributes,
    ]);
}

test('a bank debit settles a planned bill with a different amount and undo restores it', function () {
    $user = User::factory()->create();
    $account = planningAccount($user);
    $bank = planningBank($user, $account);

    $this->actingAs($user)->post(route('recurring.store'), recurringPayload([
        'description' => 'Conta de luz',
        'amount' => 200,
        'day_of_month' => 18,
        'account_id' => $account->id,
    ]));
    $bill = FinancialEntry::query()->whereDate('moved_at', '2026-12-18')->firstOrFail();

    // A luz veio R$ 215,40 (dentro de 20%) e foi debitada 4 dias antes.
    $transaction = planningTransaction($bank, ['amount' => 215.4, 'description' => 'DEB AUT ENERGIA']);

    $this->actingAs($user)
        ->get(route('bank.index'))
        ->assertInertia(fn ($page) => $page
            ->where('pending.0.match.id', $bill->id)
            ->where('pending.0.match.status', 'planned'));

    $this->actingAs($user)->post(route('bank.transactions.import'), [
        'items' => [['id' => $transaction->id, 'match_entry_id' => $bill->id]],
    ])->assertSessionHas('success');

    $bill->refresh();
    expect($bill->status)->toBe('paid');
    expect((float) $bill->amount)->toBe(215.4);
    expect($bill->moved_at->toDateString())->toBe('2026-12-14');
    expect(FinancialEntry::query()->count())->toBe(2); // dez paga + jan prevista, nada duplicado

    $this->actingAs($user)->post(route('bank.transactions.undo', $transaction));

    $bill->refresh();
    expect($bill->status)->toBe('planned');
    expect($bill->moved_at->toDateString())->toBe('2026-12-18');
    expect((float) $bill->amount)->toBe(200.0);
});

/* ------------------------------------------------------- regras do banco */

test('rules import, ignore and suggest categories automatically', function () {
    $user = User::factory()->create();
    $account = planningAccount($user);
    $bank = planningBank($user, $account);
    $transport = $user->categories()->create(['code' => 'TRA', 'name' => 'Transporte', 'color' => '#000000']);
    $food = $user->categories()->create(['code' => 'ALI', 'name' => 'Alimentação', 'color' => '#111111']);

    $uber = planningTransaction($bank, ['description' => 'UBER *TRIP 8812', 'amount' => 23.5]);
    $uberEats = planningTransaction($bank, ['description' => 'UBER EATS 9921', 'amount' => 54]);
    $pix = planningTransaction($bank, ['description' => 'Pix enviado para mim mesmo', 'amount' => 300]);
    $market = planningTransaction($bank, ['description' => 'SUPERMERCADO BOM PRECO', 'amount' => 120]);

    // Mais específica ganha da "uber", mesmo criada antes.
    $this->actingAs($user)->post(route('bank.rules.store'), ['pattern' => 'uber eats', 'category_id' => $food->id, 'action' => 'categorize']);
    $this->actingAs($user)->post(route('bank.rules.store'), ['pattern' => 'Uber', 'category_id' => $transport->id, 'action' => 'import']);
    $this->actingAs($user)->post(route('bank.rules.store'), ['pattern' => 'mim mesmo', 'action' => 'ignore']);
    $this->actingAs($user)->post(route('bank.rules.store'), ['pattern' => 'supermercado', 'category_id' => $food->id, 'action' => 'categorize']);

    expect($uber->fresh()->status)->toBe('imported');
    expect($uber->fresh()->financialEntry->category_id)->toBe($transport->id);
    expect($pix->fresh()->status)->toBe('ignored');
    expect($uberEats->fresh()->status)->toBe('pending');
    expect($market->fresh()->status)->toBe('pending');

    $this->actingAs($user)
        ->get(route('bank.index'))
        ->assertInertia(fn ($page) => $page
            ->has('rules', 4)
            ->where('pending', fn ($pending) => collect($pending)->pluck('suggested_category_id', 'description')->all() == [
                'UBER EATS 9921' => $food->id,
                'SUPERMERCADO BOM PRECO' => $food->id,
            ]));
});

test('rules need a few letters and a category unless they ignore', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('bank.rules.store'), ['pattern' => '12 34', 'action' => 'import'])
        ->assertSessionHasErrors(['pattern', 'category_id']);

    expect(BankRule::query()->count())->toBe(0);
});

test('sync stores the credit card bill and runs the rules', function () {
    config([
        'services.pluggy.base_url' => 'https://api.pluggy.test',
        'services.pluggy.client_id' => 'id',
        'services.pluggy.client_secret' => 'secret',
    ]);
    Http::fake([
        'api.pluggy.test/auth' => Http::response(['apiKey' => 'key']),
        'api.pluggy.test/items/*' => Http::response(['status' => 'UPDATED', 'connector' => ['name' => 'Nubank']]),
        'api.pluggy.test/accounts*' => Http::response(['results' => [[
            'id' => 'card-1',
            'type' => 'CREDIT',
            'name' => 'Nubank Ultravioleta',
            'balance' => 1840.35,
            'creditData' => [
                'creditLimit' => 5000,
                'availableCreditLimit' => 3159.65,
                'minimumPayment' => 276.05,
                'balanceCloseDate' => '2026-12-03T00:00:00.000Z',
                'balanceDueDate' => '2026-12-10T00:00:00.000Z',
            ],
        ]]]),
        'api.pluggy.test/v2/transactions*' => Http::response(['results' => [[
            'id' => 'tx-1', 'description' => 'NETFLIX.COM', 'amount' => 55.9, 'date' => '2026-12-12T00:00:00.000Z', 'status' => 'POSTED', 'type' => 'DEBIT',
        ]], 'next' => null]),
    ]);

    $user = User::factory()->create();
    $account = planningAccount($user);
    $category = $user->categories()->create(['code' => 'ASS', 'name' => 'Assinaturas', 'color' => '#222222']);
    $house = $user->getCurrentHouse();
    $house->bankRules()->create(['pattern' => 'netflix', 'category_id' => $category->id, 'action' => 'import']);

    // Já vinculado antes da primeira transação chegar.
    $connection = $house->bankConnections()->create(['item_id' => (string) \Illuminate\Support\Str::uuid(), 'sync_from' => '2026-12-01']);
    BankAccount::query()->create([
        'house_id' => $house->id, 'bank_connection_id' => $connection->id, 'account_id' => $account->id,
        'external_id' => 'card-1', 'type' => 'CREDIT', 'name' => 'Cartão',
    ]);

    $this->actingAs($user)->post(route('bank.connections.sync', $connection))->assertSessionHas('success');

    $card = BankAccount::query()->firstOrFail();
    expect((float) $card->credit_limit)->toBe(5000.0);
    expect((float) $card->available_credit_limit)->toBe(3159.65);
    expect($card->bill_due_date->toDateString())->toBe('2026-12-10');

    $entry = FinancialEntry::query()->firstOrFail();
    expect($entry->origin)->toBe('bank_import');
    expect($entry->category_id)->toBe($category->id);

    $this->actingAs($user)
        ->get(route('month'))
        ->assertInertia(fn ($page) => $page
            ->where('summary.cards.0.bill_amount', 1840.35)
            ->where('summary.cards.0.minimum_payment', 276.05));
});

/* -------------------------------------------------------------- assinaturas */

test('subscriptions are detected from repeated monthly charges', function () {
    $user = User::factory()->create();

    foreach (['2026-09-05', '2026-10-05', '2026-11-05', '2026-12-05'] as $i => $date) {
        planningEntry($user, ['description' => 'NETFLIX.COM '.($i + 100), 'amount' => $i === 3 ? 59.9 : 55.9, 'moved_at' => $date]);
        // Parcelas e compras não são assinatura.
        planningEntry($user, ['description' => 'Geladeira ('.($i + 1).'/10)', 'amount' => 400, 'moved_at' => $date]);
        planningEntry($user, ['description' => 'Mercado', 'amount' => 300, 'moved_at' => $date, 'origin' => 'invoice_purchase']);
    }
    // Só dois meses: ainda não é padrão.
    planningEntry($user, ['description' => 'Academia', 'amount' => 99, 'moved_at' => '2026-11-10']);
    planningEntry($user, ['description' => 'Academia', 'amount' => 99, 'moved_at' => '2026-12-10']);

    $found = app(SubscriptionDetector::class)->detect($user->getCurrentHouse());

    expect($found)->toHaveCount(1);
    expect($found[0]['months'])->toBe(4);
    expect($found[0]['amount'])->toBe(55.9);
    expect($found[0]['is_registered'])->toBeFalse();

    $this->actingAs($user)->post(route('recurring.store'), recurringPayload(['description' => 'Netflix.com', 'amount' => 59.9, 'day_of_month' => 5]));

    $this->actingAs($user)
        ->get(route('recurring.index'))
        ->assertInertia(fn ($page) => $page
            ->component('Recurring/Index')
            ->where('subscriptions.0.is_registered', true));
});

/* ---------------------------------------------------------- resumo semanal */

test('weekly summary is mailed to members who did not opt out', function () {
    Mail::fake();

    $user = User::factory()->create(['name' => 'Luiz']);
    $optedOut = User::factory()->create();
    $house = $user->getCurrentHouse();
    $house->users()->attach($optedOut->id, ['role' => 'member']);
    $this->actingAs($optedOut)
        ->patch(route('profile.notifications'), ['weekly_summary' => false])
        ->assertSessionHas('success', 'Resumo semanal desligado.');

    $account = planningAccount($user);
    planningEntry($user, ['account_id' => $account->id, 'amount' => 120, 'moved_at' => '2026-12-12']);
    planningEntry($user, ['account_id' => $account->id, 'amount' => 1500, 'status' => 'planned', 'moved_at' => '2026-12-20', 'description' => 'Aluguel']);

    $this->artisan('summary:weekly')->assertSuccessful();

    Mail::assertSent(WeeklySummaryMail::class, function (WeeklySummaryMail $mail) use ($user) {
        return $mail->hasTo($user->email)
            && $mail->summary['spent_last_week'] === 120.0
            && $mail->summary['upcoming'][0]['description'] === 'Aluguel';
    });
    Mail::assertNotSent(WeeklySummaryMail::class, fn (WeeklySummaryMail $mail) => $mail->hasTo($optedOut->email));

    // O e-mail renderiza sem erro.
    $rendered = (new WeeklySummaryMail(app(\App\Services\WeeklySummaryBuilder::class)->build($house), 'Luiz'))->render();
    expect($rendered)->toContain('Aluguel')->toContain('Previsão para o fim do mês');
});

test('weekly summary is skipped for houses without any movement', function () {
    Mail::fake();
    User::factory()->create();

    $this->artisan('summary:weekly')->assertSuccessful();

    Mail::assertNothingSent();
});

test('planning data is isolated between houses', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $this->actingAs($owner)->post(route('recurring.store'), recurringPayload());
    $rule = RecurringEntry::query()->firstOrFail();
    $entry = FinancialEntry::query()->firstOrFail();

    $this->actingAs($intruder)->patch(route('recurring.update', $rule), recurringPayload())->assertNotFound();
    $this->actingAs($intruder)->patch(route('financial.pay', $entry))->assertNotFound();
    $this->actingAs($intruder)
        ->get(route('month'))
        ->assertInertia(fn ($page) => $page->has('summary.upcoming', 0));
});
