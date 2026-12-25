<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Investimentos vindos do Open Finance (Meu Pluggy). Só leitura: espelham o
     * que a corretora/banco informa a cada sincronização.
     */
    public function up(): void
    {
        Schema::create('investments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('house_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_connection_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 64);
            // FIXED_INCOME, MUTUAL_FUND, EQUITY, ETF, SECURITY, COE, OTHER
            $table->string('type', 30);
            $table->string('subtype', 40)->nullable();
            $table->string('name');
            $table->string('code', 60)->nullable();
            $table->string('issuer')->nullable();
            $table->string('currency_code', 3)->nullable();
            $table->string('status', 30)->nullable();
            // balance = líquido (depois de IR e taxas); amount = bruto.
            $table->decimal('balance', 16, 2)->default(0);
            $table->decimal('amount', 16, 2)->default(0);
            $table->decimal('amount_original', 16, 2)->nullable();
            $table->decimal('amount_profit', 16, 2)->nullable();
            $table->decimal('amount_withdrawal', 16, 2)->nullable();
            $table->decimal('taxes', 16, 2)->nullable();
            $table->decimal('taxes2', 16, 2)->nullable();
            $table->decimal('quantity', 20, 8)->nullable();
            $table->decimal('value', 20, 8)->nullable();
            // Remuneração contratada (ex.: 110 + CDI, ou IPCA + 6,5).
            $table->decimal('rate', 10, 4)->nullable();
            $table->string('rate_type', 20)->nullable();
            $table->decimal('fixed_annual_rate', 10, 4)->nullable();
            // Rentabilidade medida: só fundos e só fora do Open Finance.
            $table->decimal('annual_rate', 10, 4)->nullable();
            $table->decimal('last_month_rate', 10, 4)->nullable();
            $table->decimal('last_twelve_months_rate', 10, 4)->nullable();
            $table->date('reference_date')->nullable();
            $table->date('issue_date')->nullable();
            $table->date('due_date')->nullable();
            $table->date('grace_period_date')->nullable();
            $table->timestamps();

            $table->unique(['bank_connection_id', 'external_id']);
            $table->index(['house_id', 'type']);
        });

        Schema::create('investment_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('house_id')->constrained()->cascadeOnDelete();
            $table->foreignId('investment_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 64);
            // BUY, SELL, TAX, TRANSFER, INTEREST (proventos), AMORTIZATION
            $table->string('type', 20);
            $table->string('movement_type', 10)->nullable();
            $table->date('date');
            $table->decimal('amount', 16, 2)->nullable();
            $table->decimal('net_amount', 16, 2)->nullable();
            $table->decimal('quantity', 20, 8)->nullable();
            $table->decimal('value', 20, 8)->nullable();
            $table->string('description')->nullable();
            $table->timestamps();

            $table->unique(['investment_id', 'external_id']);
            $table->index(['house_id', 'type', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('investment_transactions');
        Schema::dropIfExists('investments');
    }
};
