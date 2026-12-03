# 0026 — Modelo reserva do Gemini e pergunta de "por quê"

**Marco:** M8

## Contexto

No primeiro uso real (02/12/2026), o `gemini-3.6-flash` do plano grátis respondia 503 ("high demand") ou estourava o tempo, e o assistente só mostrava erro. Os outros "flash" estavam iguais; só os "flash-lite" respondiam. Com o `gemini-3.5-flash-lite` fixo no `.env`, o assistente respondeu, mas a pergunta "por que eu gasto tanto?" voltou só com o resumo do mês: o modelo leve consultou uma ferramenta e parou, e as instruções pediam resposta de uma ou duas frases.

## Decisão

- **Modelo reserva (`GEMINI_MODEL_RESERVA`, padrão `gemini-3.5-flash-lite`).** O principal tem uma chance só. Se ele der 500 ou 503, ou não responder a tempo, a pergunta vai para a reserva, com as duas novas tentativas de sempre. Os outros erros (chave, cota, modelo) não passam para a reserva: a reserva não resolveria e esconderia o problema.
- **A troca vale para o resto da pergunta.** As rodadas de uma mesma resposta não alternam de modelo, e a próxima pergunta começa de novo pelo principal.
- **A resposta grava o modelo que respondeu** (já era assim), então a tela mostra quando foi a reserva.
- **Instruções para "por quê":** consultar o resumo do mês, os maiores lançamentos de despesa do mês e o resumo dos dois meses anteriores, e responder em até 5 frases, cada uma apoiada num valor ou lançamento consultado. A regra dos números ([0016](0016-a-ia-nao-faz-conta.md)) não muda: nenhuma conta feita pelo modelo.

## Alternativas descartadas

- **Fixar o "lite" no `.env`.** Funciona, mas perde o modelo melhor quando ele está de pé, e a escolha fica na mão da pessoa a cada sobrecarga.
- **Mais tentativas no principal.** Cada uma esperava até o tempo limite; a pessoa ficava 1 a 3 minutos olhando a tela para receber erro.
- **Pagar o plano do Gemini ou voltar ao Claude.** Resolve a sobrecarga, mas custa; o dono do app quer ficar no plano grátis.
- **Liberar o modelo para calcular médias.** Quebraria a 0016; os dois meses anteriores dizem "se repete ou não" sem conta.

## Consequências

- Com o principal sobrecarregado, a resposta vem do modelo leve, mais rasa; a tela mostra qual modelo respondeu.
- Uma pergunta que trocou de modelo no meio leva para a reserva a rodada que o principal já tinha feito, com a assinatura de pensamento dele. Se a reserva recusar, a pessoa vê o erro e pergunta de novo.
- Pergunta de "por quê" custa mais chamadas (até 4 consultas), dentro do teto de rodadas por pergunta.

## Como é verificado

- `GeminiTest::test_principal_sobrecarregado_a_pergunta_vai_inteira_para_a_reserva`
- `GeminiTest::test_erro_que_nao_e_sobrecarga_nao_passa_para_a_reserva`
- `GeminiTest::test_reserva_tambem_sobrecarregada_vira_a_mensagem_de_sempre`
- `GeminiTest::test_responde_consultando_o_banco_e_a_resposta_do_modelo_volta_intacta`
