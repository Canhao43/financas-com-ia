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
        Schema::create('pessoas', function (Blueprint $table) {
            $table->id();
            $table->string('nome', 100)->unique();
            // Como o nome aparece no extrato, um por linha ("AYUMI MIZUTA"): é por ele que o app
            // reconhece o PIX que a pessoa mandou.
            $table->text('apelidos')->nullable();
            $table->timestamps();
        });

        // O que cada pessoa deve de um gasto que ele pagou. Valor zero: o gasto foi para ela, sem
        // cobrança (o presente da mãe).
        Schema::create('partes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lancamento_id')->constrained('lancamentos')->cascadeOnDelete();
            $table->foreignId('pessoa_id')->constrained('pessoas')->cascadeOnDelete();
            $table->unsignedBigInteger('valor');
            $table->timestamps();
            $table->unique(['lancamento_id', 'pessoa_id']);
        });

        Schema::table('lancamentos', function (Blueprint $table) {
            // No reembolso: quem pagou. É o que dá baixa na parte da pessoa naquele gasto.
            $table->foreignId('pessoa_id')->nullable()->constrained('pessoas')->nullOnDelete();
        });

        // O contrário: outra pessoa pagou e ele deve a parte dele. Paga quando ligada ao PIX que
        // ele mandou.
        Schema::create('dividas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pessoa_id')->constrained('pessoas')->cascadeOnDelete();
            $table->string('descricao');
            $table->unsignedBigInteger('valor');
            $table->date('data');
            $table->foreignId('pagamento_id')->nullable()->constrained('lancamentos')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dividas');
        Schema::table('lancamentos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pessoa_id');
        });
        Schema::dropIfExists('partes');
        Schema::dropIfExists('pessoas');
    }
};
