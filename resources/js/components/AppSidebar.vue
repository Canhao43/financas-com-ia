<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    ArrowLeftRight,
    ChartColumn,
    FileUp,
    HandCoins,
    LayoutGrid,
    ListFilter,
    Sparkles,
    Tags,
    Wallet,
} from '@lucide/vue';
import { computed } from 'vue';
import AppLogo from '@/components/AppLogo.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { dashboard, relatorios } from '@/routes';
import { index as assistente } from '@/routes/assistente';
import { index as categorias } from '@/routes/categorias';
import { index as contas } from '@/routes/contas';
import { index as importacoes } from '@/routes/importacoes';
import { index as pessoas } from '@/routes/pessoas';
import { index as regras } from '@/routes/regras';
import { index as lancamentos } from '@/routes/lancamentos';
import type { NavItem } from '@/types';

const page = usePage();

// Com a IA desligada para a pessoa, o assistente não aparece no menu.
const mainNavItems = computed<NavItem[]>(() => [
    {
        title: 'Painel',
        href: dashboard(),
        icon: LayoutGrid,
    },
    ...(page.props.ia.ligada
        ? [
              {
                  title: 'Assistente',
                  href: assistente(),
                  icon: Sparkles,
              },
          ]
        : []),
    {
        title: 'Lançamentos',
        href: lancamentos(),
        icon: ArrowLeftRight,
    },
    {
        title: 'Relatórios',
        href: relatorios(),
        icon: ChartColumn,
    },
    {
        title: 'Quem me deve',
        href: pessoas(),
        icon: HandCoins,
    },
    {
        title: 'Importações',
        href: importacoes(),
        icon: FileUp,
    },
    {
        title: 'Contas',
        href: contas(),
        icon: Wallet,
    },
    {
        title: 'Categorias',
        href: categorias(),
        icon: Tags,
    },
    {
        title: 'Regras',
        href: regras(),
        icon: ListFilter,
    },
]);
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="dashboard()">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="mainNavItems" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
