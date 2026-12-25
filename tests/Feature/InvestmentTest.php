<?php

use App\Models\BankConnection;
use App\Models\Investment;
use App\Models\InvestmentTransaction;
use App\Models\User;
use App\Services\InvestmentInsights;
use App\Services\Pluggy\BankSyncService;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Investimentos do Open Finance: sincronização e informações calculadas.
 * "Hoje" é 15/12/2026.
 */

const INVESTMENT_ITEM_ID = '7c1e4b2a-1111-4a5b-9c0d-000000000001';

beforeEach(function () {
    $this->travelTo('2026-12-15 12:00:00');
    config([
        'services.pluggy.base_url' => 'https://api.pluggy.test',
        'services.pluggy.client_id' => 'client-id',
        'services.pluggy.client_secret' => 'client-secret',
    ]);
});

function investmentPayload(string $id, array $extra = []): array
{
    return [
        'id' => $id,
        'name' => 'Investimento '.$id,
        'type' => 'FIXED_INCOME',
        'subtype' => 'CDB',
        'balance' => 1000,
        'amount' => 1000,
        'status' => 'ACTIVE',
        ...$extra,
    ];
}

/** @param array<int, array<string, mixed>>|null $investments null = endpoint de investimentos falha */
function fakeInvestmentsPluggy(?array $investments, array $transactions = []): void
{
    Http::fake([
        'api.pluggy.test/auth' => Http::response(['apiKey' => 'api-key']),
        'api.pluggy.test/items/*' => Http::response(['id' => INVESTMENT_ITEM_ID, 'status' => 'UPDATED', 'connector' => ['name' => 'XP']]),
        'api.pluggy.test/accounts*' => Http::response(['results' => []]),
        'api.pluggy.test/categories*' => Http::response(['results' => []]),
        'api.pluggy.test/investments/*/transactions*' => function ($request) use ($transactions) {
            preg_match('#/investments/([^/]+)/transactions#', $request->url(), $match);

            return Http::response(['results' => $transactions[$match[1]] ?? [], 'page' => 1, 'totalPages' => 1, 'total' => 0]);
        },
        'api.pluggy.test/investments*' => $investments === null
            ? Http::response(['message' => 'boom'], 500)
            : Http::response(['results' => $investments, 'page' => 1, 'totalPages' => 1, 'total' => count($investments)]),
    ]);
}

function investmentConnection(User $user): BankConnection
{
    return BankConnection::query()->create([
        'house_id' => $user->getCurrentHouse()->id,
        'item_id' => INVESTMENT_ITEM_ID,
        'name' => 'XP',
        'sync_from' => '2026-12-01',
    ]);
}

test('sync stores investments and their transactions, and drops what the bank no longer reports', function () {
    $user = User::factory()->create();
    $connection = investmentConnection($user);

    fakeInvestmentsPluggy([
        investmentPayload('cdb-1', [
            'issuer' => 'Banco X', 'rate' => 110, 'rateType' => 'CDI',
            'issueDate' => '2026-01-10T00:00:00.000Z', 'dueDate' => '2028-01-10T00:00:00.000Z',
            'amountOriginal' => 900, 'amountWithdrawal' => 980,
        ]),
        investmentPayload('fii-1', ['type' => 'EQUITY', 'subtype' => 'REAL_ESTATE_FUND', 'balance' => 500, 'amount' => 500]),
        investmentPayload('sold-1', ['status' => 'TOTAL_WITHDRAWAL', 'balance' => 0, 'amount' => 0]),
    ], [
        'fii-1' => [
            ['id' => 'tx-1', 'type' => 'INTEREST', 'movementType' => 'CREDIT', 'date' => '2026-11-14T00:00:00.000Z', 'amount' => 4.5],
        ],
    ]);

    app(BankSyncService::class)->sync($connection);

    expect(Investment::query()->count())->toBe(3)
        ->and(InvestmentTransaction::query()->count())->toBe(1);

    $cdb = Investment::query()->where('external_id', 'cdb-1')->sole();
    expect($cdb->rate_type)->toBe('CDI')
        ->and($cdb->issue_date->toDateString())->toBe('2026-01-10')
        ->and((float) $cdb->amount_original)->toBe(900.0);

    // Na próxima sincronização o FII sumiu: foi vendido. Http::fake acumula
    // respostas, então troca a fábrica antes de simular de novo.
    Http::swap(new HttpFactory);
    fakeInvestmentsPluggy([investmentPayload('cdb-1')]);
    app(BankSyncService::class)->sync($connection->fresh());

    expect(Investment::query()->pluck('external_id')->all())->toBe(['cdb-1'])
        ->and(InvestmentTransaction::query()->count())->toBe(0);
});

test('a failure in the investments endpoint does not break the bank sync', function () {
    $user = User::factory()->create();
    $connection = investmentConnection($user);
    fakeInvestmentsPluggy(null);

    app(BankSyncService::class)->sync($connection);

    expect($connection->fresh()->last_error)->toBeNull()
        ->and($connection->fresh()->status)->toBe('UPDATED');
});

test('insights explain rates, income tax brackets, FGC limits, maturities and income', function () {
    $user = User::factory()->create();
    $house = $user->getCurrentHouse();
    $connection = investmentConnection($user);

    $make = fn (string $id, array $attributes) => Investment::query()->create([
        'house_id' => $house->id,
        'bank_connection_id' => $connection->id,
        'external_id' => $id,
        'name' => $id,
        'type' => 'FIXED_INCOME',
        'balance' => 1000,
        'amount' => 1000,
        ...$attributes,
    ]);

    // Aplicado há 350 dias: faixa de 20%, cai para 17,5% em 11 dias.
    $make('CDB Banco X', [
        'subtype' => 'CDB', 'issuer' => 'Banco X', 'rate' => 110, 'rate_type' => 'CDI',
        'issue_date' => '2025-12-30', 'amount_original' => 900, 'amount_withdrawal' => 1000,
        'balance' => 200000, 'amount' => 200000,
    ]);
    $make('LCI Banco X', [
        'subtype' => 'LCI', 'issuer' => 'banco x ', 'rate_type' => 'IPCA', 'fixed_annual_rate' => 6.5,
        'due_date' => '2027-01-05', 'balance' => 60000, 'amount' => 60000,
    ]);
    $make('Tesouro Prefixado', ['subtype' => 'TREASURY', 'fixed_annual_rate' => 12.5, 'issue_date' => '2024-01-01']);
    $fii = $make('FII', ['type' => 'EQUITY', 'subtype' => 'REAL_ESTATE_FUND', 'balance' => 500, 'amount' => 500]);
    $make('Vendido', ['status' => 'TOTAL_WITHDRAWAL', 'balance' => 999999, 'amount' => 999999]);

    InvestmentTransaction::query()->create([
        'house_id' => $house->id, 'investment_id' => $fii->id, 'external_id' => 't1',
        'type' => 'INTEREST', 'date' => '2026-11-14', 'amount' => 4.5,
    ]);
    InvestmentTransaction::query()->create([
        'house_id' => $house->id, 'investment_id' => $fii->id, 'external_id' => 't-old',
        'type' => 'INTEREST', 'date' => '2025-10-01', 'amount' => 99,
    ]);

    $data = app(InvestmentInsights::class)->for($house);
    $rows = collect($data['investments'])->keyBy('name');

    expect($data['summary']['count'])->toBe(4)
        ->and($data['summary']['net'])->toBe(261500.0)
        ->and($data['summary']['income_12m'])->toBe(4.5)
        // Resultado só onde há valor aplicado (o CDB): 200.000 − 900.
        ->and($data['summary']['result'])->toBe(199100.0)
        ->and($rows['CDB Banco X']['rate_label'])->toBe('110% do CDI')
        ->and($rows['LCI Banco X']['rate_label'])->toBe('IPCA + 6,5% a.a.')
        ->and($rows['Tesouro Prefixado']['rate_label'])->toBe('Prefixado 12,5% a.a.')
        ->and($rows['LCI Banco X']['tax'])->toMatchArray(['exempt' => true])
        ->and($rows['CDB Banco X']['tax'])->toMatchArray([
            'rate' => 20.0, 'next_rate' => 17.5, 'next_rate_date' => '2026-12-26', 'days_to_next_rate' => 11,
        ])
        ->and($rows['Tesouro Prefixado']['tax'])->toMatchArray(['rate' => 15.0, 'next_rate' => null])
        ->and($data['maturities'])->toHaveCount(1)
        ->and($data['maturities'][0]['days'])->toBe(21);

    $titles = collect($data['alerts'])->pluck('title');
    expect($titles)->toContain('Acima da garantia do FGC em Banco X')
        ->and($titles)->toContain('LCI Banco X vence em 21 dia(s)')
        ->and($titles)->toContain('IR de CDB Banco X cai em 11 dia(s)')
        ->and($titles)->toContain('Carteira concentrada');
});

test('investments page shows only the current house data', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $mine = investmentConnection($user);
    $theirs = investmentConnection($other);

    foreach ([[$user, $mine, 'Meu CDB'], [$other, $theirs, 'CDB alheio']] as [$owner, $connection, $name]) {
        Investment::query()->create([
            'house_id' => $owner->getCurrentHouse()->id,
            'bank_connection_id' => $connection->id,
            'external_id' => $name,
            'name' => $name,
            'type' => 'FIXED_INCOME',
            'balance' => 100,
            'amount' => 100,
        ]);
    }

    $this->actingAs($user)
        ->get(route('investments.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Investments/Index')
            ->has('investments', 1)
            ->where('investments.0.name', 'Meu CDB')
            ->where('net_worth.investments', 100)
            ->has('connections', 1));
});
