# Como agentes trabalham neste repositório

Este projeto é construído com agentes de IA (Claude Code) e revisado por mim, Caio. As regras abaixo valem para qualquer agente que mexa aqui.

## O critério

**Eu preciso saber explicar cada decisão.** Código que funciona, mas que eu não consigo defender numa conversa técnica, não entra.

## Este app guarda dado financeiro real

- **Nenhum dado real no repositório.** Seed, teste e exemplo usam dado fictício. Extrato, OFX e banco de dados ficam fora do Git.
- **Não existe cadastro público.** Cada pessoa é criada por `php artisan usuario:criar`; qualquer rota nova exige login.
- **Um banco por pessoa** (`docs/decisoes/0028`). Tabela de dado financeiro fica em `database/migrations/` e vai para o banco de cada pessoa; o banco central (`database/migrations/central/`) só tem o que é do app todo. Migration se aplica com `php artisan bancos:migrar`, não com o `migrate`.
- **Segredo só no `.env`** (chaves da Anthropic e do Google, senha de banco) **ou cifrado no banco da pessoa** (chaves do Pluggy, `docs/decisoes/0029`). Nunca em código, teste, log ou commit.
- **A IA nunca faz conta.** Total, soma e comparação são calculados no código e testados; o modelo só recebe os números prontos.
- **O mínimo de dado sai para a API de IA:** só o necessário para responder a pergunta. E nada de quem está com a IA desligada: rota nova que chama a IA entra no grupo do `ExigeIaLigada` (`docs/decisoes/0029`).

## Fluxo

- Um marco do roteiro = uma branch = um PR. Nada vai direto para o `main`.
- Commits pequenos e lógicos, em português, com mensagem curta e direta.
- Descrição de PR resumida: o que entra, em poucos tópicos.
- Commits e PRs sem trailer ou rodapé automático (`Co-Authored-By`, link de sessão, "Generated with").
- Quem mergeia sou eu, depois de ler.

## Código

- Domínio em português (lançamento, conta, categoria); o framework continua em inglês.
- Teste junto com a funcionalidade. `composer ci:check` precisa passar (lint, tipos, PHPStan, testes).
- Toda tela funciona no celular: o app é usado pelo navegador do telefone.
- Comentário explica o porquê, não o quê.
- Escolha de arquitetura entre alternativas reais vira uma decisão em `docs/decisoes/`, no mesmo modelo das outras e apontando o teste que a prova. Decisão que mudou ganha texto novo, não é apagada.
