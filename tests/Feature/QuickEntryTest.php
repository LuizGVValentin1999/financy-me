<?php

use App\Models\FinancialEntry;
use App\Models\User;

/*
 * Lançamento rápido (botão "+" do layout) e tela inicial depois do login.
 */

test('quick entry options list only the current house accounts and categories', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $account = $user->accounts()->create([
        'code' => 'NUB',
        'name' => 'Nubank',
        'initial_balance' => 0,
        'initial_balance_date' => '2026-12-01',
    ]);
    $category = $user->categories()->create(['code' => 'MER', 'name' => 'Mercado', 'color' => '#000000']);
    $other->accounts()->create([
        'code' => 'OUT',
        'name' => 'De outra casa',
        'initial_balance' => 0,
        'initial_balance_date' => '2026-12-01',
    ]);

    $this->actingAs($user)
        ->getJson(route('financial.quick-options'))
        ->assertOk()
        ->assertJsonPath('accounts', [['value' => (string) $account->id, 'label' => 'NUB - Nubank']])
        ->assertJsonPath('categories', [['value' => (string) $category->id, 'label' => 'Mercado']])
        ->assertJsonStructure(['today']);
});

test('quick entry creates a paid outflow and flashes success', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from(route('month'))
        ->post(route('financial.store'), [
            'direction' => 'outflow',
            'amount' => '12.34',
            'description' => 'Padaria',
            'account_id' => '',
            'category_id' => '',
            'moved_at' => now()->toDateString(),
            'status' => 'paid',
        ])
        ->assertRedirect(route('month'))
        ->assertSessionHas('success');

    $entry = FinancialEntry::query()->sole();
    expect((float) $entry->amount)->toBe(12.34)
        ->and($entry->status)->toBe('paid')
        ->and($entry->description)->toBe('Padaria');
});

test('guests cannot read quick entry options', function () {
    $this->getJson(route('financial.quick-options'))->assertUnauthorized();
});
