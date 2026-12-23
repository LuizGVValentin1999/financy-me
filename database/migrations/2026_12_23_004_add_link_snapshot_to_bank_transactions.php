<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_transactions', function (Blueprint $table) {
            // Como o lançamento vinculado estava antes do vínculo, para o "desfazer" devolver igual.
            $table->json('link_snapshot')->nullable()->after('financial_entry_id');
            // Um lançamento só pode estar ligado a uma transação do banco.
            $table->unique('financial_entry_id');
        });
    }

    public function down(): void
    {
        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->dropUnique(['financial_entry_id']);
            $table->dropColumn('link_snapshot');
        });
    }
};
