<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_entries', function (Blueprint $table) {
            // Dinheiro que só trocou de conta (ex.: pagamento da fatura do cartão):
            // conta no saldo, mas não é gasto nem receita.
            $table->boolean('is_transfer')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('financial_entries', function (Blueprint $table) {
            $table->dropColumn('is_transfer');
        });
    }
};
