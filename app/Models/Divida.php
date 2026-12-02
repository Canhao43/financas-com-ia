<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * O que ele deve a alguém que pagou por ele (o presente que o amigo comprou para o grupo). Fica
 * paga quando ligada ao PIX que ele mandou.
 */
#[Fillable(['descricao', 'valor', 'data', 'pagamento_id'])]
class Divida extends Model
{
    protected $table = 'dividas';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['valor' => 'integer', 'data' => 'immutable_date'];
    }

    /**
     * @return BelongsTo<Pessoa, $this>
     */
    public function pessoa(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class);
    }

    /**
     * A saída com que ele pagou.
     *
     * @return BelongsTo<Lancamento, $this>
     */
    public function pagamento(): BelongsTo
    {
        return $this->belongsTo(Lancamento::class, 'pagamento_id');
    }
}
