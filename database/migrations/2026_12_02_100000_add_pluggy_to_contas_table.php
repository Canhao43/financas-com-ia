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
            // A conta do Open Finance (Pluggy) que alimenta esta conta do app. Única: a mesma
            // conta do banco em duas contas do app contaria cada gasto duas vezes.
            $table->string('pluggy_conta_id', 64)->nullable()->unique();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contas', function (Blueprint $table) {
            $table->dropUnique(['pluggy_conta_id']);
            $table->dropColumn('pluggy_conta_id');
        });
    }
};
