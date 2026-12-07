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
        // As chaves da Application do Pluggy da pessoa, no banco dela (docs/decisoes/0029). Uma
        // linha só. Cifradas com a APP_KEY: quem copiar o arquivo do banco não lê as chaves.
        Schema::create('chaves_do_pluggy', function (Blueprint $table) {
            $table->id();
            $table->text('client_id');
            $table->text('client_secret');
            $table->text('itens');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('chaves_do_pluggy');
    }
};
