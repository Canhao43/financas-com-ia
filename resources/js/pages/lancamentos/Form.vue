<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { Plus, X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import LancamentoController from '@/actions/App/Http/Controllers/LancamentoController';
import ConfirmDelete from '@/components/ConfirmDelete.vue';
import EscolhaSegmentada from '@/components/EscolhaSegmentada.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import NativeSelect from '@/components/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatarData } from '@/lib/datas';
import { formatarReais } from '@/lib/dinheiro';
import { create as novaConta } from '@/routes/contas';
import { index } from '@/routes/lancamentos';
import { index as pessoasIndex } from '@/routes/pessoas';
import type { Direcao, Opcao } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Lançamentos',
                href: index(),
            },
        ],
    },
});

const props = defineProps<{
    contas: Opcao[];
    categorias: (Opcao & { direcoes: Direcao[] })[];
    /** Saídas que uma entrada pode estar devolvendo, da mais próxima para a mais antiga. */
    gastos: {
        id: number;
        data: string;
        descricao: string;
        valor: number;
        categoria: string | null;
    }[];
    /** Quem divide gastos com você (Quem me deve). */
    pessoas: Opcao[];
    lancamento: {
        id: number;
        direcao: Direcao;
        valor: string;
        data: string;
        descricao: string;
        conta_id: number;
        categoria_id: number | null;
        reembolso_de_id: number | null;
        pessoa_id: number | null;
        partes: { pessoa_id: number; valor: string }[];
    } | null;
    padrao: { data: string } | null;
}>();

const titulo = props.lancamento ? 'Editar lançamento' : 'Novo lançamento';

const acao = props.lancamento
    ? LancamentoController.update.form(props.lancamento.id)
    : LancamentoController.store.form();

// Cancelar volta para o mês do lançamento, não para o mês atual.
const voltar = props.lancamento
    ? index({ query: { mes: props.lancamento.data.slice(0, 7) } })
    : index();

const direcoes = [
    { valor: 'saida', rotulo: 'Saída' },
    { valor: 'entrada', rotulo: 'Entrada' },
];

const direcao = ref<string>(props.lancamento?.direcao ?? 'saida');
const contaId = ref(
    String(props.lancamento?.conta_id ?? props.contas[0]?.id ?? ''),
);
const categoriaId = ref(String(props.lancamento?.categoria_id ?? ''));
const reembolsoDeId = ref(String(props.lancamento?.reembolso_de_id ?? ''));
const pessoaId = ref(String(props.lancamento?.pessoa_id ?? ''));
const valor = ref(props.lancamento?.valor ?? '');

// Quanto cada pessoa deve do gasto. Zero: foi para ela, sem cobrança.
const partes = ref(
    (props.lancamento?.partes ?? []).map((parte) => ({
        pessoa_id: String(parte.pessoa_id),
        valor: parte.valor,
    })),
);

function adicionarParte() {
    partes.value.push({ pessoa_id: '', valor: '' });
}

function removerParte(indice: number) {
    partes.value.splice(indice, 1);
}

const centavos = new Intl.NumberFormat('pt-BR', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

/**
 * Preenche as partes com o valor dividido por igual entre as pessoas e você. Só ajuda a digitar:
 * quem confere a soma é o servidor.
 */
function dividirPorIgual() {
    const texto = valor.value.trim();
    const numero = /^\d+\.\d{1,2}$/.test(texto)
        ? Number(texto)
        : Number(texto.replaceAll('.', '').replace(',', '.'));

    if (!Number.isFinite(numero) || numero <= 0 || !partes.value.length) {
        return;
    }

    const cada = Math.floor(
        Math.round(numero * 100) / (partes.value.length + 1),
    );

    partes.value.forEach((parte) => {
        parte.valor = centavos.format(cada / 100);
    });
}

// Transferência serve para as duas direções: sai de uma conta e entra na outra.
const categoriasDaDirecao = computed(() =>
    props.categorias.filter((categoria) =>
        categoria.direcoes.includes(direcao.value as Direcao),
    ),
);

// Ao trocar entre saída e entrada, a categoria escolhida pode não servir mais.
watch(direcao, () => {
    const continuaValida = categoriasDaDirecao.value.some(
        (categoria) => String(categoria.id) === categoriaId.value,
    );

    if (!continuaValida) {
        categoriaId.value = '';
    }
});
</script>

<template>
    <Head :title="titulo" />

    <div class="mx-auto flex w-full max-w-xl flex-col gap-6 p-4">
        <Heading :title="titulo" />

        <div
            v-if="!contas.length"
            class="rounded-xl border border-dashed p-6 text-center text-sm"
        >
            <p class="text-muted-foreground">
                Antes do primeiro lançamento, cadastre a conta de onde o
                dinheiro sai ou para onde ele entra.
            </p>
            <Button class="mt-4" as-child>
                <Link :href="novaConta()">Cadastrar conta</Link>
            </Button>
        </div>

        <Form
            v-else
            v-bind="acao"
            class="space-y-6"
            v-slot="{ errors, processing }"
        >
            <div class="grid gap-2">
                <EscolhaSegmentada
                    v-model="direcao"
                    name="direcao"
                    :opcoes="direcoes"
                />
                <InputError :message="errors.direcao" />
            </div>

            <div class="grid gap-6 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="valor">Valor (R$)</Label>
                    <Input
                        id="valor"
                        name="valor"
                        inputmode="decimal"
                        placeholder="0,00"
                        autocomplete="off"
                        required
                        v-model="valor"
                    />
                    <InputError :message="errors.valor" />
                </div>

                <div class="grid gap-2">
                    <Label for="data">Data</Label>
                    <Input
                        id="data"
                        name="data"
                        type="date"
                        required
                        :default-value="lancamento?.data ?? padrao?.data"
                    />
                    <InputError :message="errors.data" />
                </div>
            </div>

            <div class="grid gap-2">
                <Label for="descricao">Descrição</Label>
                <Input
                    id="descricao"
                    name="descricao"
                    maxlength="255"
                    placeholder="Ex.: mercado da semana"
                    required
                    :default-value="lancamento?.descricao"
                />
                <InputError :message="errors.descricao" />
            </div>

            <div class="grid gap-6 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="conta_id">Conta</Label>
                    <NativeSelect
                        id="conta_id"
                        v-model="contaId"
                        name="conta_id"
                    >
                        <option
                            v-for="conta in contas"
                            :key="conta.id"
                            :value="String(conta.id)"
                        >
                            {{ conta.nome }}
                        </option>
                    </NativeSelect>
                    <InputError :message="errors.conta_id" />
                </div>

                <div class="grid gap-2">
                    <Label for="categoria_id">Categoria</Label>
                    <NativeSelect
                        id="categoria_id"
                        v-model="categoriaId"
                        name="categoria_id"
                    >
                        <option value="">Sem categoria</option>
                        <option
                            v-for="categoria in categoriasDaDirecao"
                            :key="categoria.id"
                            :value="String(categoria.id)"
                        >
                            {{ categoria.nome }}
                        </option>
                    </NativeSelect>
                    <InputError :message="errors.categoria_id" />
                </div>
            </div>

            <div v-if="direcao === 'entrada'" class="grid gap-2">
                <Label for="reembolso_de_id">É reembolso de um gasto?</Label>
                <NativeSelect
                    id="reembolso_de_id"
                    v-model="reembolsoDeId"
                    name="reembolso_de_id"
                >
                    <option value="">Não</option>
                    <option
                        v-for="gasto in gastos"
                        :key="gasto.id"
                        :value="String(gasto.id)"
                    >
                        {{ formatarData(gasto.data) }} · {{ gasto.descricao }} ·
                        {{ formatarReais(gasto.valor) }}
                    </option>
                </NativeSelect>
                <p class="text-sm text-muted-foreground">
                    Quando um amigo paga a parte dele: o valor abate o gasto, no
                    mês do gasto, e não conta como receita.
                </p>
                <InputError :message="errors.reembolso_de_id" />
            </div>

            <div
                v-if="direcao === 'entrada' && reembolsoDeId && pessoas.length"
                class="grid gap-2"
            >
                <Label for="pessoa_id">Quem pagou?</Label>
                <NativeSelect
                    id="pessoa_id"
                    v-model="pessoaId"
                    name="pessoa_id"
                >
                    <option value="">Não sei / ninguém do Quem me deve</option>
                    <option
                        v-for="pessoa in pessoas"
                        :key="pessoa.id"
                        :value="String(pessoa.id)"
                    >
                        {{ pessoa.nome }}
                    </option>
                </NativeSelect>
                <p class="text-sm text-muted-foreground">
                    Dá baixa na parte dessa pessoa no gasto.
                </p>
                <InputError :message="errors.pessoa_id" />
            </div>

            <div v-if="direcao === 'saida'" class="grid gap-3">
                <Label>Pago por você para outras pessoas?</Label>
                <div
                    v-for="(parte, indice) in partes"
                    :key="indice"
                    class="grid gap-1"
                >
                    <div class="flex items-center gap-2">
                        <NativeSelect
                            v-model="parte.pessoa_id"
                            :name="`partes[${indice}][pessoa_id]`"
                            class="flex-1"
                            aria-label="Pessoa"
                        >
                            <option value="" disabled>Pessoa</option>
                            <option
                                v-for="pessoa in pessoas"
                                :key="pessoa.id"
                                :value="String(pessoa.id)"
                            >
                                {{ pessoa.nome }}
                            </option>
                        </NativeSelect>
                        <Input
                            v-model="parte.valor"
                            :name="`partes[${indice}][valor]`"
                            inputmode="decimal"
                            placeholder="0,00"
                            class="w-28"
                            aria-label="Quanto deve"
                        />
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            aria-label="Tirar"
                            @click="removerParte(indice)"
                        >
                            <X />
                        </Button>
                    </div>
                    <InputError
                        :message="
                            errors[`partes.${indice}.pessoa_id`] ??
                            errors[`partes.${indice}.valor`]
                        "
                    />
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Button
                        v-if="pessoas.length"
                        type="button"
                        variant="secondary"
                        size="sm"
                        @click="adicionarParte"
                    >
                        <Plus />Pessoa
                    </Button>
                    <Button
                        v-if="partes.length"
                        type="button"
                        variant="ghost"
                        size="sm"
                        @click="dividirPorIgual"
                    >
                        Dividir por igual comigo
                    </Button>
                    <Link
                        v-if="!pessoas.length"
                        :href="pessoasIndex()"
                        class="text-sm underline underline-offset-4"
                    >
                        Cadastrar pessoas em Quem me deve
                    </Link>
                </div>
                <p class="text-sm text-muted-foreground">
                    Quanto cada pessoa deve deste gasto. Zero quando foi para
                    ela, sem cobrança. Quando o PIX dela chegar, ligue-o a este
                    gasto.
                </p>
                <InputError :message="errors.partes" />
            </div>

            <div class="flex items-center gap-2">
                <Button :disabled="processing">Salvar</Button>
                <Button variant="ghost" as-child>
                    <Link :href="voltar">Cancelar</Link>
                </Button>
            </div>
        </Form>

        <div v-if="lancamento" class="border-t pt-6">
            <ConfirmDelete
                :acao="LancamentoController.destroy.form(lancamento.id)"
                titulo="Excluir lançamento"
                :descricao="`“${lancamento.descricao}” será excluído e os totais do mês, recalculados.`"
            />
        </div>
    </div>
</template>
