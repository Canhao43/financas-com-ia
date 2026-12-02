<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import DividaController from '@/actions/App/Http/Controllers/DividaController';
import PessoaController from '@/actions/App/Http/Controllers/PessoaController';
import CartaoValor from '@/components/CartaoValor.vue';
import ConfirmDelete from '@/components/ConfirmDelete.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import NativeSelect from '@/components/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatarData } from '@/lib/datas';
import { formatarReais } from '@/lib/dinheiro';
import { edit } from '@/routes/lancamentos';
import { index } from '@/routes/pessoas';
import type { LancamentoResumido } from '@/types';

type Resumo = Omit<LancamentoResumido, 'categoria'>;

const props = defineProps<{
    pessoa: { id: number; nome: string; apelidos: string | null };
    totais: { teDeve: number; voceDeve: number };
    partes: {
        id: number;
        gasto: Resumo;
        valor: number;
        pago: number;
        falta: number;
    }[];
    pagamentos: (Resumo & { gasto: string | null })[];
    dividas: {
        id: number;
        descricao: string;
        data: string;
        valor: number;
        pagamento: Resumo | null;
    }[];
    /** Saídas com o nome da pessoa: os PIX com que você pode ter pagado. */
    saidas: Resumo[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Quem me deve',
                href: index(),
            },
        ],
    },
});

const hoje = new Date().toISOString().slice(0, 10);
</script>

<template>
    <Head :title="props.pessoa.nome" />

    <div class="mx-auto flex w-full max-w-3xl flex-col gap-6 p-4">
        <Heading :title="pessoa.nome" />

        <div class="grid gap-4 sm:grid-cols-2">
            <CartaoValor titulo="Te deve" :centavos="totais.teDeve" />
            <CartaoValor titulo="Você deve" :centavos="-totais.voceDeve" />
        </div>

        <section class="flex flex-col gap-2">
            <h2 class="text-sm font-medium">Gastos que você pagou</h2>
            <div
                v-if="partes.length"
                class="divide-y overflow-hidden rounded-xl border"
            >
                <Link
                    v-for="parte in partes"
                    :key="parte.id"
                    :href="edit(parte.gasto.id)"
                    class="flex items-center justify-between gap-4 px-4 py-3 transition-colors hover:bg-muted/50"
                >
                    <div class="min-w-0">
                        <p class="truncate font-medium">
                            {{ parte.gasto.descricao }}
                        </p>
                        <p class="truncate text-sm text-muted-foreground">
                            {{ formatarData(parte.gasto.data) }} · gasto de
                            {{ formatarReais(-parte.gasto.valor) }}
                            <template v-if="parte.valor">
                                · parte {{ formatarReais(parte.valor) }} ·
                                voltou {{ formatarReais(parte.pago) }}
                            </template>
                            <template v-else> · sem cobrança</template>
                        </p>
                    </div>
                    <span
                        class="shrink-0 font-medium tabular-nums"
                        :class="
                            parte.falta
                                ? 'text-emerald-600 dark:text-emerald-400'
                                : 'text-muted-foreground'
                        "
                    >
                        {{ parte.falta ? formatarReais(parte.falta) : 'pago' }}
                    </span>
                </Link>
            </div>
            <p v-else class="text-sm text-muted-foreground">
                Nenhum. Para dividir um gasto, abra-o em Lançamentos.
            </p>
        </section>

        <section v-if="pagamentos.length" class="flex flex-col gap-2">
            <h2 class="text-sm font-medium">O que voltou</h2>
            <div class="divide-y overflow-hidden rounded-xl border">
                <Link
                    v-for="pagamento in pagamentos"
                    :key="pagamento.id"
                    :href="edit(pagamento.id)"
                    class="flex items-center justify-between gap-4 px-4 py-3 transition-colors hover:bg-muted/50"
                >
                    <div class="min-w-0">
                        <p class="truncate font-medium">
                            {{ pagamento.descricao }}
                        </p>
                        <p class="truncate text-sm text-muted-foreground">
                            {{ formatarData(pagamento.data) }}
                            <template v-if="pagamento.gasto">
                                · de {{ pagamento.gasto }}
                            </template>
                        </p>
                    </div>
                    <span class="shrink-0 font-medium tabular-nums">
                        {{ formatarReais(pagamento.valor) }}
                    </span>
                </Link>
            </div>
        </section>

        <section class="flex flex-col gap-2">
            <h2 class="text-sm font-medium">O que você deve</h2>
            <div
                v-if="dividas.length"
                class="divide-y overflow-hidden rounded-xl border"
            >
                <div
                    v-for="divida in dividas"
                    :key="divida.id"
                    class="flex flex-col gap-3 px-4 py-3"
                >
                    <div class="flex items-center justify-between gap-4">
                        <div class="min-w-0">
                            <p class="truncate font-medium">
                                {{ divida.descricao }}
                            </p>
                            <p class="truncate text-sm text-muted-foreground">
                                {{ formatarData(divida.data) }}
                                <template v-if="divida.pagamento">
                                    · paga em
                                    {{ formatarData(divida.pagamento.data) }}
                                    ({{ divida.pagamento.descricao }})
                                </template>
                            </p>
                        </div>
                        <span
                            class="shrink-0 font-medium tabular-nums"
                            :class="
                                divida.pagamento
                                    ? 'text-muted-foreground'
                                    : 'text-rose-600 dark:text-rose-400'
                            "
                        >
                            {{ formatarReais(divida.valor) }}
                        </span>
                    </div>
                    <div class="flex flex-wrap items-start gap-2">
                        <Form
                            v-if="divida.pagamento"
                            v-bind="DividaController.update.form(divida.id)"
                            #default="{ processing }"
                        >
                            <input type="hidden" name="pagamento_id" value="" />
                            <Button
                                type="submit"
                                variant="ghost"
                                size="sm"
                                :disabled="processing"
                            >
                                Reabrir
                            </Button>
                        </Form>
                        <Form
                            v-else-if="saidas.length"
                            v-bind="DividaController.update.form(divida.id)"
                            class="flex flex-wrap items-center gap-2"
                            #default="{ processing, errors }"
                        >
                            <NativeSelect name="pagamento_id" class="max-w-xs">
                                <option
                                    v-for="saida in saidas"
                                    :key="saida.id"
                                    :value="String(saida.id)"
                                >
                                    {{ formatarData(saida.data) }} ·
                                    {{ formatarReais(saida.valor) }} ·
                                    {{ saida.descricao }}
                                </option>
                            </NativeSelect>
                            <Button
                                type="submit"
                                variant="secondary"
                                size="sm"
                                :disabled="processing"
                            >
                                Paga com este
                            </Button>
                            <InputError :message="errors.pagamento_id" />
                        </Form>
                        <ConfirmDelete
                            :acao="DividaController.destroy.form(divida.id)"
                            titulo="Excluir dívida"
                            :descricao="`“${divida.descricao}” será excluída.`"
                        />
                    </div>
                </div>
            </div>
            <p v-else class="text-sm text-muted-foreground">Nada.</p>

            <Form
                v-bind="DividaController.store.form(pessoa.id)"
                reset-on-success
                class="grid gap-4 rounded-xl border p-4 sm:grid-cols-[1fr_8rem_10rem_auto] sm:items-end"
                #default="{ errors, processing }"
            >
                <div class="grid gap-2">
                    <Label for="descricao">Anotar dívida</Label>
                    <Input
                        id="descricao"
                        name="descricao"
                        maxlength="255"
                        :placeholder="`O que ${pessoa.nome} pagou por você`"
                        required
                    />
                    <InputError :message="errors.descricao" />
                </div>
                <div class="grid gap-2">
                    <Label for="valor">Valor (R$)</Label>
                    <Input
                        id="valor"
                        name="valor"
                        inputmode="decimal"
                        placeholder="0,00"
                        required
                    />
                    <InputError :message="errors.valor" />
                </div>
                <div class="grid gap-2">
                    <Label for="data">Data</Label>
                    <Input
                        id="data"
                        name="data"
                        type="date"
                        :default-value="hoje"
                        required
                    />
                    <InputError :message="errors.data" />
                </div>
                <Button :disabled="processing">Anotar</Button>
            </Form>
        </section>

        <section class="flex flex-col gap-4 border-t pt-6">
            <h2 class="text-sm font-medium">Dados da pessoa</h2>
            <Form
                v-bind="PessoaController.update.form(pessoa.id)"
                class="grid gap-4"
                #default="{ errors, processing }"
            >
                <div class="grid gap-2">
                    <Label for="nome">Nome</Label>
                    <Input
                        id="nome"
                        name="nome"
                        maxlength="100"
                        required
                        :default-value="pessoa.nome"
                    />
                    <InputError :message="errors.nome" />
                </div>
                <div class="grid gap-2">
                    <Label for="apelidos">Como aparece no extrato</Label>
                    <textarea
                        id="apelidos"
                        name="apelidos"
                        rows="2"
                        placeholder="Um por linha. Ex.: AYUMI MIZUTA"
                        class="rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs"
                        :value="pessoa.apelidos ?? ''"
                    />
                    <InputError :message="errors.apelidos" />
                </div>
                <div>
                    <Button :disabled="processing">Salvar</Button>
                </div>
            </Form>
            <div>
                <ConfirmDelete
                    :acao="PessoaController.destroy.form(pessoa.id)"
                    titulo="Excluir pessoa"
                    :descricao="`${pessoa.nome} sai do app com as partes e as dívidas dela. Os reembolsos continuam abatendo os gastos.`"
                />
            </div>
        </section>
    </div>
</template>
