<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * As chaves da Application que a pessoa criou no dashboard.pluggy.ai e os Item IDs das conexões
 * do Meu Pluggy dela. Ficam no banco da pessoa, cifradas: cada uma lê só as próprias contas
 * (docs/decisoes/0029). Uma linha só, gravada por php artisan openfinance:configurar.
 *
 * @property int $id
 * @property string $client_id
 * @property string $client_secret
 * @property list<string> $itens
 */
class ChavesDoPluggy extends Model
{
    protected $table = 'chaves_do_pluggy';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'client_id' => 'encrypted',
            'client_secret' => 'encrypted',
            'itens' => 'encrypted:array',
        ];
    }
}
