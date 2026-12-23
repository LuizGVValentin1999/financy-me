<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Open Finance pessoal (Meu Pluggy): conexões, contas do banco e a fila de
     * transações importadas que esperam conciliação.
     */
    public function up(): void
    {
        // Um "item" do Pluggy = um banco autorizado no Meu Pluggy.
        Schema::create('bank_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('house_id')->constrained()->cascadeOnDelete();
            $table->string('item_id', 64);
            $table->string('name')->nullable();
            $table->string('status', 40)->nullable();
            // Só transações a partir desta data entram na fila.
            $table->date('sync_from');
            $table->timestamp('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['house_id', 'item_id']);
        });

        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('house_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_connection_id')->constrained()->cascadeOnDelete();
            // Conta do Financy Me onde os lançamentos importados caem.
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('external_id', 64);
            $table->string('type', 20);
            $table->string('subtype', 40)->nullable();
            $table->string('name');
            $table->string('number', 60)->nullable();
            $table->decimal('balance', 14, 2)->nullable();
            $table->timestamps();

            $table->unique(['bank_connection_id', 'external_id']);
        });

        Schema::create('bank_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('house_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('financial_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->string('external_id', 64);
            $table->enum('direction', ['inflow', 'outflow']);
            $table->decimal('amount', 12, 2);
            $table->date('transacted_at');
            $table->string('description', 255)->nullable();
            $table->string('external_category', 120)->nullable();
            $table->unsignedSmallInteger('installment_number')->nullable();
            $table->unsignedSmallInteger('total_installments')->nullable();
            // pending: na fila | imported: virou (ou foi vinculada a) um lançamento | ignored
            $table->string('status', 20)->default('pending');
            $table->timestamps();

            $table->unique(['bank_account_id', 'external_id']);
            $table->index(['house_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_transactions');
        Schema::dropIfExists('bank_accounts');
        Schema::dropIfExists('bank_connections');
    }
};
