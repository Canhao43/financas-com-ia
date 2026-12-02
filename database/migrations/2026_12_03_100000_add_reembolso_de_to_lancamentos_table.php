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
        Schema::table('lancamentos', function (Blueprint $table) {
            // A entrada que devolve parte de um gasto (o amigo que pagou a parte dele): aponta para
            // a saída. Excluído o gasto, a entrada volta a ser uma entrada comum.
            $table->foreignId('reembolso_de_id')->nullable()->constrained('lancamentos')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('lancamentos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reembolso_de_id');
        });
    }
};
