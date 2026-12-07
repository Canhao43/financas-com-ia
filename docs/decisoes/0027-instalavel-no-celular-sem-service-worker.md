# 0027 — Instalável no celular, sem service worker

**Marco:** M9

## Contexto

O app vai ser usado pelo navegador do celular. Todas as telas já funcionam a 390 px (conferidas uma a uma em 07/12/2026, sem rolagem horizontal). O que faltava era o jeito de abrir: digitar o endereço no navegador, com a barra dele ocupando a tela. Um app nativo está fora de questão desde o M0; um PWA resolve o ícone e a tela cheia sem loja nem segundo código.

Um PWA costuma vir com um _service worker_, o script que guarda páginas e dados no celular para abrir sem internet. Aqui, essas páginas são extrato, saldo e dívida.

## Decisão

- **Manifest** (`public/manifest.webmanifest`): nome, `display: standalone` (abre sem a barra do navegador), início no painel e ícones de 192 e 512 px, mais um "maskable" que o Android recorta no formato do aparelho. Instala pelo menu do navegador: "Instalar app" no Chrome, "Adicionar à Tela de Início" no Safari.
- **Sem service worker.** Nada do app fica guardado no celular além do que o navegador já guarda de qualquer site; sem internet, o app não abre.
- **Ícone próprio** (três barras subindo, em `public/favicon.svg`), no lugar do logo do Laravel que veio com o kit. Os PNGs saem desse SVG.
- **Cor da barra do sistema** igual ao fundo do app, no tema claro e no escuro.

## Alternativas descartadas

- **Service worker com cache das páginas.** Abriria sem internet, mas deixaria dado financeiro gravado no aparelho, fora do login e do 2FA, para quem pegar o celular desbloqueado. E um app que mostra saldo não serve sem a versão atual.
- **Service worker vazio, só para o Chrome mostrar o aviso de instalar.** Desde o Chrome 108 no celular, o menu instala sem ele. Um script que não faz nada só para ganhar um aviso é código sem função.
- **App nativo ou empacotado (Capacitor, TWA na Play Store).** Outro código e outra publicação para o mesmo resultado.

## Consequências

- Sem internet, o app não abre: o celular mostra a página de erro do navegador.
- O Chrome não sugere a instalação sozinho; ela é feita uma vez, pelo menu.
- Mudar o ícone é trocar o SVG e gerar os PNGs de novo, nos tamanhos que o teste confere.

## Como é verificado

- `InstalavelNoCelularTest::test_toda_pagina_aponta_o_manifest_e_a_cor_da_barra`
- `InstalavelNoCelularTest::test_o_manifest_abre_o_app_sem_a_barra_do_navegador_e_no_painel`
- `InstalavelNoCelularTest::test_os_icones_do_manifest_existem_no_tamanho_que_ele_diz`
- `InstalavelNoCelularTest::test_nao_ha_service_worker_guardando_pagina_no_celular`
