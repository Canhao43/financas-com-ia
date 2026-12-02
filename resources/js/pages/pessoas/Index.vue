<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import PessoaController from '@/actions/App/Http/Controllers/PessoaController';
import CartaoValor from '@/components/CartaoValor.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatarData } from '@/lib/datas';
import { formatarReais } from '@/lib/dinheiro';
import { index, show } from '@/routes/pessoas';
import type { LancamentoResumido } from '@/types';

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

type Resumo = Omit<LancamentoResumido, 'categoria'>;

defineProps<{
    pessoas: {
        id: number;
        nome: string;
        teDeve: number;
        voceDeve: number;
    }[];
    totais: { teDevem: number; voceDeve: number };
    /** PIX soltos com o nome de quem tem parte em aberto. */
    sugestoes: {
        entrada: Resumo;
        parteId: number;
        pessoa: { id: number; nome: string };
        gasto: Resumo;
        falta: number;
    }[];
}>();
</script>

<template>
    <Head title="Quem me deve" />

    <div class="flex flex-1 flex-col gap-4 p-4">
        <Heading
            variant="small"
            title="Quem me deve"
            description="O que cada pessoa deve dos gastos que você pagou por ela, e o que você deve a quem pagou por você. A parte é dividida no próprio gasto, em Lançamentos."
        />

        <div class="grid gap-4 sm:grid-cols-2">
            <CartaoValor titulo="Te devem" :centavos="totais.teDevem" />
            <CartaoValor titulo="Você deve" :centavos="-totais.voceDeve" />
        </div>

        <section v-if="sugestoes.length" class="flex flex-col gap-2">
            <h2 class="text-sm font-medium">PIX que parecem pagamento</h2>
            <div class="divide-y overflow-hidden rounded-xl border">
                <div
                    v-for="sugestao in sugestoes"
                    :key="sugestao.entrada.id"
                    class="flex flex-wrap items-center justify-between gap-3 px-4 py-3"
                >
                    <div class="min-w-0">
                        <p class="truncate font-medium">
                            {{ formatarData(sugestao.entrada.data) }} ·
                            {{ sugestao.entrada.descricao }} ·
                            {{ formatarReais(sugestao.entrada.valor) }}
                        </p>
                        <p class="truncate text-sm text-muted-foreground">
                            Parte de {{ sugestao.pessoa.nome }} em
                            {{ sugestao.gasto.descricao }} ({{
                                formatarData(sugestao.gasto.data)
                            }}) · falta {{ formatarReais(sugestao.falta) }}
                        </p>
                    </div>
                    <Form
                        v-bind="
                            PessoaController.receber.form(sugestao.pessoa.id)
                        "
                        :options="{ preserveScroll: true }"
                        #default="{ processing, errors }"
                    >
                        <input
                            type="hidden"
                            name="lancamento_id"
                            :value="sugestao.entrada.id"
                        />
                        <input
                            type="hidden"
                            name="parte_id"
                            :value="sugestao.parteId"
                        />
                        <Button
                            type="submit"
                            variant="secondary"
                            :disabled="processing"
                        >
                            Ligar
                        </Button>
                        <InputError
                            :message="errors.lancamento_id ?? errors.parte_id"
                        />
                    </Form>
                </div>
            </div>
        </section>

        <div
            v-if="pessoas.length"
            class="divide-y overflow-hidden rounded-xl border"
        >
            <Link
                v-for="pessoa in pessoas"
                :key="pessoa.id"
                :href="show(pessoa.id)"
                class="flex items-center justify-between gap-4 px-4 py-3 transition-colors hover:bg-muted/50"
            >
                <span class="min-w-0 truncate font-medium">
                    {{ pessoa.nome }}
                </span>
                <span class="shrink-0 text-right text-sm tabular-nums">
                    <span
                        v-if="pessoa.teDeve"
                        class="block text-emerald-600 dark:text-emerald-400"
                    >
                        te deve {{ formatarReais(pessoa.teDeve) }}
                    </span>
                    <span
                        v-if="pessoa.voceDeve"
                        class="block text-rose-600 dark:text-rose-400"
                    >
                        você deve {{ formatarReais(pessoa.voceDeve) }}
                    </span>
                    <span
                        v-if="!pessoa.teDeve && !pessoa.voceDeve"
                        class="text-muted-foreground"
                    >
                        em dia
                    </span>
                </span>
            </Link>
        </div>
        <p
            v-else
            class="rounded-xl border border-dashed p-8 text-center text-sm text-muted-foreground"
        >
            Ninguém ainda. Cadastre quem divide gastos com você; depois, no
            gasto, diga quanto cada um deve.
        </p>

        <section class="rounded-xl border p-4">
            <h2 class="mb-4 text-sm font-medium">Nova pessoa</h2>
            <Form
                v-bind="PessoaController.store.form()"
                reset-on-success
                class="grid gap-4"
                #default="{ errors, processing }"
            >
                <div class="grid gap-2">
                    <Label for="nome">Nome</Label>
                    <Input id="nome" name="nome" maxlength="100" required />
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
                    />
                    <p class="text-sm text-muted-foreground">
                        É por isso que o app reconhece o PIX que a pessoa
                        mandou.
                    </p>
                    <InputError :message="errors.apelidos" />
                </div>
                <div>
                    <Button :disabled="processing">Cadastrar</Button>
                </div>
            </Form>
        </section>
    </div>
</template>
