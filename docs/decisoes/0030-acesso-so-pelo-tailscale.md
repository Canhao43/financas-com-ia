# 0030 — Acesso só pelo Tailscale

**Marco:** M9

## Contexto

O plano de publicação (0012) abria as portas 80 e 443 da VM para a internet, com um subdomínio do DuckDNS. O link seria simples de abrir, mas a tela de login de um app com extrato real ficaria ao alcance de qualquer um: robôs tentando senha, varredura atrás de falha no Laravel ou no FrankenPHP. Quem usa o app são duas pessoas, de aparelhos conhecidos.

## Decisão

- **O servidor entra na rede do Tailscale** (plano pessoal, grátis). O `tailscale serve` atende `https://financas.SEU-TAILNET.ts.net` com o certificado do próprio Tailscale e repassa para `127.0.0.1:8080`.
- **O container publica só no `127.0.0.1:8080`, e só HTTP.** O Caddy não pede certificado. A rede da Oracle e o firewall da VM ficam como vêm, só com o SSH aberto.
- **O app confia nos cabeçalhos `X-Forwarded-*` só quando vêm de endereço privado.** O `tailscale serve` chega pela rede do Docker e diz que o pedido veio por HTTPS, em que nome e de que aparelho.
- **Outra pessoa entra pelo compartilhamento da máquina**, e não por convite para a rede. Ela usa a própria conta do Tailscale e enxerga só o servidor do app.
- O DuckDNS sai.

## Alternativas descartadas

- **Internet aberta com DuckDNS** (0012). O link abre em qualquer navegador, mas a tela de login fica exposta.
- **Cloudflare Tunnel com Cloudflare Access.** Também esconde o servidor, mas pede um domínio próprio na Cloudflare, e o tráfego é decifrado lá.
- **Tailscale Funnel.** Publica o endereço na internet, e o problema volta.
- **Tailscale num container ao lado do app.** Tudo ficaria no compose, mas a chave de autenticação iria para o `.env`, e o CI não teria como subir esse container.
- **O Caddy buscando o certificado do Tailscale** (com o socket do `tailscaled` montado no container). O HTTPS ficaria dentro do app, mas com mais peças e permissão de acesso ao socket.

## Consequências

- Cada aparelho precisa do Tailscale ligado para abrir o app. O app instalável continua funcionando, porque o endereço é HTTPS com certificado válido.
- Se o Tailscale sair do ar, o app fica fora de alcance, sem perda de dado. O SSH continua pelo IP público.
- O servidor sai da rede quando a chave dele no Tailscale vence (180 dias), a não ser que o vencimento seja desligado. O passo está em `docs/deploy.md`.
- O HTTPS deixa de ser testado no CI, porque passou a ser do Tailscale. O CI testa que o app só responde no `127.0.0.1` e que entende o que o `tailscale serve` repassa.

## Como é verificado

- `AtrasDoTailscaleTest::test_pela_rede_do_docker_o_app_sabe_que_veio_por_https_em_que_nome_e_de_quem` — sem a confiança no proxy, o teste falha
- `AtrasDoTailscaleTest::test_de_endereco_publico_os_cabecalhos_nao_valem`
- `imagem.yml`: _O site responde só no endereço local, com os cabeçalhos de segurança_ — pelo IP da máquina, nada responde. Com os cabeçalhos do `tailscale serve`, o login manda para o endereço `https://` do Tailscale.

O roteiro com o Tailscale de verdade ainda não rodou: vale quando o app subir.
