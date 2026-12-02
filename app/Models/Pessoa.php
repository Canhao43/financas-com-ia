<?php

namespace App\Models;

use App\Support\Texto;
use Database\Factories\PessoaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Alguém com quem ele divide gastos: quem deve a ele, ou a quem ele deve.
 */
#[Fillable(['nome', 'apelidos'])]
class Pessoa extends Model
{
    /** @use HasFactory<PessoaFactory> */
    use HasFactory;

    protected $table = 'pessoas';

    /**
     * @return HasMany<Parte, $this>
     */
    public function partes(): HasMany
    {
        return $this->hasMany(Parte::class);
    }

    /**
     * Os reembolsos que ela mandou.
     *
     * @return HasMany<Lancamento, $this>
     */
    public function pagamentos(): HasMany
    {
        return $this->hasMany(Lancamento::class);
    }

    /**
     * @return HasMany<Divida, $this>
     */
    public function dividas(): HasMany
    {
        return $this->hasMany(Divida::class);
    }

    /**
     * Como ela aparece no extrato: o nome e cada apelido, normalizados.
     *
     * @return list<string>
     */
    public function textosNoExtrato(): array
    {
        $textos = array_map(
            fn (string $texto) => Texto::normalizar($texto),
            [$this->nome, ...preg_split('/\R/', (string) $this->apelidos) ?: []],
        );

        // Texto curto demais ("ANA") casaria com descrição de qualquer coisa.
        return array_values(array_unique(array_filter($textos, fn (string $texto) => mb_strlen($texto) >= 5)));
    }

    public function apareceEm(string $descricao): bool
    {
        $descricao = Texto::normalizar($descricao);

        foreach ($this->textosNoExtrato() as $texto) {
            if (str_contains($descricao, $texto)) {
                return true;
            }
        }

        return false;
    }
}
