# Resumo de mudanças do PR

Ao abrir um PR para a branch padrão, consulte a execução **Resumo de mudanças do PR** em Actions. O resumo mostra a revisão, a base e o estado e as contagens de linhas por arquivo, conforme o GitHub. A consulta abrange até 100 arquivos e indica se a lista for parcial. O artefato com a prévia fica disponível por três dias, sujeito à visibilidade do repositório e da execução. Para preparar outra prévia, execute o workflow na branch padrão com a operação `local` e o número do PR.

## Autorizar um resumo funcional

O workflow mantém a geração funcional suspensa. O resumo e os artefatos de Actions podem ser vistos antes da aprovação conforme a visibilidade do repositório. Antes de habilitar IA, implemente a entrega em um canal com acesso limitado aos revisores autorizados e verifique que texto, logs e artefatos do provedor ficam fora do Actions. O futuro envio exige aprovação por PR, por SHA e pelo identificador SHA-256 do material elegível que aparece na prévia local. Antes de aprovar, confira as linhas adicionadas e removidas nos arquivos explicitamente permitidos, no diff daquela revisão, e confirme que podem sair do GitHub. Retire qualquer arquivo da lista se houver dúvida. O filtro automatizado bloqueia padrões comuns de dados sensíveis. A inspeção humana é necessária para dados que dependem de contexto.

Antes de habilitar o modo, documente a aprovação do proprietário para a rota OpenRouter → provedor escolhido e para o tratamento e a retenção aplicáveis. Configure o ambiente `pr-summary-external` com revisores obrigatórios, prevenção de autoaprovação e acesso somente da branch padrão. Configure a variável de repositório `PR_SUMMARY_MODEL_POLICY` com `approval` (identificador da aprovação documentada), `provider` (identificador do provedor no OpenRouter) e `paths` (lista de caminhos exatos). Guarde `OPENROUTER_API_KEY` como segredo desse ambiente, em chave dedicada com teto mensal de até US$ 1. Confirme também que o endpoint do Muse Ember da rota aprovada aceita Zero Data Retention e que o contrato do OpenRouter cobre a retenção aprovada. A opção de retenção do endpoint do modelo não cobre por si só os metadados operacionais do OpenRouter.

Quando houver um canal restrito, a autorização deve informar o PR, o SHA completo e o identificador do material. Somente as linhas alteradas dos arquivos permitidos e seus identificadores numéricos entram no pedido. Renomeações e cópias ficam fora do material elegível. O modo limita a entrada serializada a 3.500 bytes, a saída a 400 tokens e o preço unitário aceito. Uma execução externa por vez pode usar a chave, cujo teto e saldo são verificados antes da geração. Roteamento alternativo, coleta de dados pelo provedor e endpoints sem retenção zero ficam desabilitados. Diff ausente, truncado, conteúdo bloqueado, política ausente, orçamento indisponível e falhas da API deixam disponível a prévia local com um diagnóstico. O workflow não repete chamadas automaticamente.

## Aprovar a publicação

Confira no resumo da execução a revisão e os fatos por arquivo. Gere novamente as prévias preparadas antes deste controle. Para aprovar, execute `publish` na branch padrão com o número do PR, o SHA completo, o número da execução que preparou a prévia e o SHA-256 para publicação. O comentário do workflow aponta para a revisão específica. A descrição escrita pelo autor permanece intacta, inclusive durante edições concorrentes.

Em caso de mudança na revisão ou na base, prepare outra prévia. Se houver falha ou interrupção ao publicar, confira os comentários antes de repetir. A mesma aprovação é detectada nos comentários existentes. A publicação automática é interrompida quando o fluxo não consegue verificar todos os comentários com uma leitura.

## Testar localmente

Execute `PYTHONDONTWRITEBYTECODE=1 python3 -m unittest discover -s .github/scripts -v`. Os testes simulam as APIs.
