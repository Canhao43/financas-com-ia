<?php

namespace App\Models;

use App\Enums\OrigemLancamento;
use Carbon\CarbonImmutable;
use Database\Factories\LancamentoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

// Só o que o formulário edita. Origem e vínculo com a importação quem grava é o importador.
#[Fillable(['conta_id', 'categoria_id', 'data', 'descricao', 'valor', 'reembolso_de_id', 'pessoa_id'])]
class Lancamento extends Model
{
    /**
     * Para relatório, junto com comReembolsoNoGasto(): o que é receita e o que é despesa. O
     * reembolso de um gasto é entrada no banco, mas no relatório abate a despesa: não é receita.
     */
    public const string ENTRADA = '(lancamentos.valor > 0 and lancamentos.reembolso_de_id is null)';

    public const string SAIDA = '(lancamentos.valor < 0 or lancamentos.reembolso_de_id is not null)';

    /** @use HasFactory<LancamentoFactory> */
    use HasFactory;

    protected $table = 'lancamentos';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'origem' => 'manual',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data' => 'immutable_date',
            'valor' => 'integer',
            'origem' => OrigemLancamento::class,
        ];
    }

    /**
     * @return BelongsTo<Conta, $this>
     */
    public function conta(): BelongsTo
    {
        return $this->belongsTo(Conta::class);
    }

    /**
     * @return BelongsTo<Categoria, $this>
     */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Categoria::class);
    }

    /**
     * O gasto que esta entrada devolve em parte (o amigo pagando a parte dele).
     *
     * @return BelongsTo<Lancamento, $this>
     */
    public function reembolsoDe(): BelongsTo
    {
        return $this->belongsTo(Lancamento::class, 'reembolso_de_id');
    }

    /**
     * As entradas que devolveram parte deste gasto.
     *
     * @return HasMany<Lancamento, $this>
     */
    public function reembolsos(): HasMany
    {
        return $this->hasMany(Lancamento::class, 'reembolso_de_id');
    }

    /**
     * No reembolso: quem pagou.
     *
     * @return BelongsTo<Pessoa, $this>
     */
    public function pessoa(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class);
    }

    /**
     * No gasto: quanto cada pessoa deve dele.
     *
     * @return HasMany<Parte, $this>
     */
    public function partes(): HasMany
    {
        return $this->hasMany(Parte::class);
    }

    /**
     * @return BelongsTo<Importacao, $this>
     */
    public function importacao(): BelongsTo
    {
        return $this->belongsTo(Importacao::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeDoMes(Builder $query, CarbonImmutable $mes): Builder
    {
        return $query->noPeriodo($mes->startOfMonth(), $mes->endOfMonth());
    }

    /**
     * Do dia "de" ao dia "até", os dois inclusive.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeNoPeriodo(Builder $query, CarbonImmutable $de, CarbonImmutable $ate): Builder
    {
        // Intervalo semiaberto: com "between", o SQLite (que guarda "2026-10-31 00:00:00" como texto)
        // deixaria o último dia de fora. Coluna com o nome da tabela: o relatório junta as categorias
        // na mesma consulta.
        return $query
            ->where($query->qualifyColumn('data'), '>=', $de->toDateString())
            ->where($query->qualifyColumn('data'), '<', $ate->startOfDay()->addDay()->toDateString());
    }

    /**
     * A base de toda conta de relatório. O reembolso vale com a data e a categoria do gasto: abate
     * a despesa no mês em que ela aconteceu, não no mês em que o dinheiro voltou. O período filtra
     * por essa data, e a categoria que vale vem junto como "categorias".
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeComReembolsoNoGasto(Builder $query, CarbonImmutable $de, CarbonImmutable $ate): Builder
    {
        $data = 'coalesce(gasto.data, lancamentos.data)';

        return $query
            ->leftJoin('lancamentos as gasto', 'gasto.id', '=', 'lancamentos.reembolso_de_id')
            ->leftJoin('categorias', fn (JoinClause $join) => $join
                ->on('categorias.id', '=', DB::raw('coalesce(gasto.categoria_id, lancamentos.categoria_id)')))
            ->whereRaw("{$data} >= ?", [$de->toDateString()])
            ->whereRaw("{$data} < ?", [$ate->startOfDay()->addDay()->toDateString()]);
    }

    public function ehEntrada(): bool
    {
        return $this->valor > 0;
    }
}
