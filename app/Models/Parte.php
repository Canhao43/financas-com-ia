<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Quanto uma pessoa deve de um gasto que ele pagou. Zero: o gasto foi para ela, sem cobrança.
 */
#[Fillable(['lancamento_id', 'pessoa_id', 'valor'])]
class Parte extends Model
{
    protected $table = 'partes';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['valor' => 'integer'];
    }

    /**
     * O gasto.
     *
     * @return BelongsTo<Lancamento, $this>
     */
    public function lancamento(): BelongsTo
    {
        return $this->belongsTo(Lancamento::class);
    }

    /**
     * @return BelongsTo<Pessoa, $this>
     */
    public function pessoa(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class);
    }
}
