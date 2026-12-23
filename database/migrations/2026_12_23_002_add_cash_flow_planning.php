<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Planejamento do fluxo de caixa:
 * - lançamentos previstos × pagos e contas fixas (recorrentes);
 * - fatura do cartão vinda do Open Finance;
 * - regras automáticas da fila do banco;
 * - orçamento mensal por categoria;
 * - resumo semanal por e-mail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('house_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('direction', ['inflow', 'outflow']);
            $table->decimal('amount', 12, 2);
            $table->string('description', 255);
            $table->enum('frequency', ['monthly', 'yearly'])->default('monthly');
            $table->unsignedTinyInteger('day_of_month');
            // Mês de referência das anuais (1-12).
            $table->unsignedTinyInteger('month_of_year')->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->boolean('is_active')->default(true);
            // Até que data os previstos já foram gerados (um previsto apagado não volta).
            $table->date('generated_until')->nullable();
            $table->timestamps();
        });

        Schema::table('financial_entries', function (Blueprint $table) {
            // paid: já aconteceu | planned: previsto (conta a pagar/receber)
            $table->string('status', 20)->default('paid')->after('origin');
            $table->foreignId('recurring_entry_id')->nullable()->after('purchase_invoice_id')
                ->constrained()->nullOnDelete();
            // Data de referência da ocorrência, para não gerar a mesma conta fixa duas vezes.
            $table->date('recurrence_date')->nullable()->after('recurring_entry_id');

            $table->unique(['recurring_entry_id', 'recurrence_date']);
            $table->index(['house_id', 'status']);
        });

        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->decimal('credit_limit', 14, 2)->nullable()->after('balance');
            $table->decimal('available_credit_limit', 14, 2)->nullable()->after('credit_limit');
            $table->decimal('minimum_payment', 14, 2)->nullable()->after('available_credit_limit');
            $table->date('bill_close_date')->nullable()->after('minimum_payment');
            $table->date('bill_due_date')->nullable()->after('bill_close_date');
        });

        Schema::create('bank_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('house_id')->constrained()->cascadeOnDelete();
            // Texto que a descrição precisa conter (comparado sem acento, sem número, minúsculo).
            $table->string('pattern', 120);
            $table->enum('direction', ['inflow', 'outflow'])->nullable();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            // categorize: só sugere a categoria | import: importa sozinho | ignore: ignora sozinho
            $table->string('action', 20)->default('categorize');
            $table->timestamps();
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->decimal('monthly_budget', 12, 2)->nullable()->after('color');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('weekly_summary')->default(true)->after('active_house_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('weekly_summary'));
        Schema::table('categories', fn (Blueprint $table) => $table->dropColumn('monthly_budget'));
        Schema::dropIfExists('bank_rules');
        Schema::table('bank_accounts', fn (Blueprint $table) => $table->dropColumn([
            'credit_limit', 'available_credit_limit', 'minimum_payment', 'bill_close_date', 'bill_due_date',
        ]));
        Schema::table('financial_entries', function (Blueprint $table) {
            $table->dropUnique(['recurring_entry_id', 'recurrence_date']);
            $table->dropIndex(['house_id', 'status']);
            $table->dropConstrainedForeignId('recurring_entry_id');
            $table->dropColumn(['status', 'recurrence_date']);
        });
        Schema::dropIfExists('recurring_entries');
    }
};
