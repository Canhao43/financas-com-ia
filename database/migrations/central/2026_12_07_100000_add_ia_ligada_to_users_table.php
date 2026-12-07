<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Banco central: quem pode entrar, sessões, cache, fila e backups (docs/decisoes/0028).
    protected $connection = 'central';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Com a IA desligada, nada do dado da pessoa vai para o Claude ou o Gemini
        // (docs/decisoes/0029). Começa desligada: ligar é uma escolha, feita por quem cuida do
        // servidor (php artisan usuario:ia).
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('ia_ligada')->default(false);
        });

        // Antes desta migration o app tinha uma pessoa só, o dono, que já usava o assistente: ela
        // continua com ele. Com mais de uma, ninguém é ligado por suposição.
        if (DB::connection('central')->table('users')->count() === 1) {
            DB::connection('central')->table('users')->update(['ia_ligada' => true]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('ia_ligada');
        });
    }
};
