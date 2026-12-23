<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A mesma NFC-e (chave de acesso) nao pode ser importada duas vezes na casa.
     * access_key e nullable: notas sem chave continuam livres (NULL nao conflita).
     */
    public function up(): void
    {
        // Notas duplicadas antes desta trava: mantem a chave na mais antiga e
        // limpa nas demais (nada e apagado; a chave segue em invoice_reference).
        $duplicates = DB::table('purchase_invoices')
            ->select('house_id', 'access_key', DB::raw('MIN(id) as keep_id'))
            ->whereNotNull('access_key')
            ->groupBy('house_id', 'access_key')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $duplicate) {
            DB::table('purchase_invoices')
                ->where('house_id', $duplicate->house_id)
                ->where('access_key', $duplicate->access_key)
                ->where('id', '!=', $duplicate->keep_id)
                ->update(['access_key' => null]);
        }

        Schema::table('purchase_invoices', function (Blueprint $table) {
            $table->unique(['house_id', 'access_key']);
        });

        Schema::table('purchase_invoices', function (Blueprint $table) {
            $table->dropIndex(['house_id', 'access_key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('purchase_invoices', function (Blueprint $table) {
            $table->index(['house_id', 'access_key']);
        });

        Schema::table('purchase_invoices', function (Blueprint $table) {
            $table->dropUnique(['house_id', 'access_key']);
        });
    }
};
