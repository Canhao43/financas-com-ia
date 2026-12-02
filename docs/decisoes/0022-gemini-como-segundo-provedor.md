# 0022 — Gemini como segundo provedor, escolhido no `.env`

**Marco:** M8

## Contexto

A [0015](0015-sdk-oficial-da-anthropic.md) escolheu o Claude e aceitou que trocar de provedor seria reescrever `Assistente` e `AnalistaDoMes`. O dono do app quer usar a API do Google: tem chave do Google AI Studio, o plano grátis cobre o uso de uma pessoa, e quem assina o Google AI Pro ganha crédito mensal na API. O Claude continua sendo opção.

## Decisão

- **Uma interface, `ModeloDeIa`, com duas implementações: `Claude` e `Gemini`.** `IA_PROVEDOR` no `.env` escolhe (`claude` é o padrão). O assistente, a análise, a conferência dos valores e as ferramentas são os mesmos para os dois.
- **A conversa sem formato de API:** `Turno` (pessoa, resposta antiga, rodada do modelo, resultados das consultas) e `Rodada` (por que parou, texto, consultas pedidas, consumo). Cada provedor traduz para o seu formato.
- **A rodada do modelo volta crua, como veio.** O raciocínio assinado do Claude e a assinatura de pensamento do Gemini só valem intactos.
- **Gemini pela API REST (`generateContent`), sem SDK.** O Google não tem SDK oficial para PHP, e a chamada é um POST com o cliente HTTP do Laravel.
- **O esquema das ferramentas vai simplificado para o Gemini** (tipo, descrição, enum, obrigatórios, propriedades). O resto, como `additionalProperties`, não faz falta: a entrada é validada em PHP antes de qualquer consulta.
- **Modelo padrão `gemini-3.6-flash`**, que tem plano grátis; troca por `GEMINI_MODEL`.
- **Erros com mensagem para a pessoa:** chave recusada, cota (429), sobrecarga (503, com duas novas tentativas) e modelo indisponível. Parada por chamada malformada vira erro para tentar de novo; bloqueio por política vira recusa.
- **A tela diz quem responde e qual chave falta**, pela mesma interface.

## Alternativas descartadas

- **Trocar o Claude pelo Gemini.** Apagaria código testado e uma opção que pode voltar a valer.
- **`laravel/ai` ou outro pacote multiprovedor.** Os motivos da 0015 continuam: recursos novos chegam primeiro no SDK oficial de cada um.
- **Pacote PHP não oficial do Gemini.** Uma dependência a mais para um POST.
- **Esquema completo no Gemini.** Arriscaria recusa de campo que ele não aceita, sem ganho, porque a validação é do app.

## Consequências

- **Privacidade depende do projeto da chave, não do código.** No plano grátis, o Google pode usar o que é enviado (perguntas, descrições de lançamentos, totais) para melhorar os produtos dele, e pessoas podem ler. Num projeto com faturamento ativo, não. O crédito mensal do Google AI Pro paga o uso e deixa o projeto no plano pago.
- O Gemini nunca foi chamado de verdade nos testes. O formato segue a documentação do `generateContent` e está todo nos testes; a primeira chamada real pode mostrar um detalhe, e o erro vai para o `storage/logs/laravel.log`.
- O Gemini aproveita sozinho o começo repetido das chamadas (cache implícito); o app não marca cache para ele.

## Como é verificado

- `GeminiTest::test_responde_consultando_o_banco_e_a_resposta_do_modelo_volta_intacta`
- `GeminiTest::test_consulta_com_entrada_errada_volta_como_erro_para_o_modelo_corrigir`
- `GeminiTest::test_o_historico_vai_em_texto_com_o_papel_do_modelo`
- `GeminiTest::test_bloqueio_e_resposta_cortada_viram_aviso`
- `GeminiTest::test_chamada_malformada_vira_erro_para_tentar_de_novo`
- `GeminiTest::test_erro_da_api_vira_mensagem`
- `GeminiTest::test_sem_chave_o_assistente_fica_desligado_e_diz_qual_falta`
- `GeminiTest::test_analise_do_mes_com_saida_estruturada_e_correcao`
- `AssistenteTest::test_responde_consultando_o_banco_e_confere_os_valores` — o Claude manda o mesmo JSON de antes da separação
