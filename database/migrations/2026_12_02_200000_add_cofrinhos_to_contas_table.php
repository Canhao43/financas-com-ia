<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('contas', function (Blueprint $table) {
            // O que está guardado nos cofrinhos (CDB, RDB, caixinhas) do banco desta conta, em
            // centavos, como o Open Finance informou na última sincronização. Fica fora do saldo:
            // o dinheiro que entra e sai deles já aparece como transferência.
            $table->bigInteger('cofrinhos')->nullable();
            $table->timestamp('cofrinhos_em')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contas', function (Blueprint $table) {
            $table->dropColumn(['cofrinhos', 'cofrinhos_em']);
        });
    }
};
