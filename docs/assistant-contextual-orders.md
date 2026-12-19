# Pedidos do assistente

## Funcionamento

O assistente reconhece pedidos curtos com quantidade e sabor, como “Caio Marcatto 1 de calabresa” e “Eu 1 de presunto”. Uma mensagem “Mais 1” pode usar o sabor da mensagem imediatamente anterior do mesmo autor, no mesmo grupo e operação, dentro de 30 minutos. Quando o autor escreve sobre outra pessoa, o nome informado é preservado. A identificação de um cliente em texto livre continua sujeita à conferência.

Receitas, listas de ingredientes, embalagens e quantidades por pizza são descartadas do registro de vendas. Textos fora da gramática conservadora seguem para a interpretação por IA e pedidos ambíguos ficam para revisão. A IA recebe até seis mensagens anteriores do mesmo grupo e operação, limitadas aos últimos 30 minutos. O contexto serve apenas para esclarecer o texto atual.

Pedidos explícitos podem ser registrados com quantidade e sabor mesmo sem preço. O painel sinaliza os valores financeiros incompletos. Configure os sabores e preços em **Assistente FeliTalk → Catálogo e preços**. O preço só se aplica a mensagens a partir da data de vigência. O botão de aplicação atualiza pedidos sem preço que ainda não tenham registros financeiros relacionados e registra a alteração no histórico de revisões. Não há recálculo automático de pedidos já precificados.

## Histórico

Após importar o arquivo, selecione o grupo e use **Analisar histórico (até 200)**. Os trabalhos são encadeados em ordem cronológica na fila assistant. O lote inclui mensagens históricas ainda não analisadas e registros antigos exclusivamente pendentes, sem registros já lançados na mesma mensagem. A reclassificação de registros antigos usa somente as regras determinísticas e registra as alterações. Casos ambíguos permanecem pendentes. Repita para os lotes restantes. Mídias ausentes e erros de análise exigem verificação.

O histórico nunca envia mensagens ao WhatsApp nem confirma pagamentos. O registro automático depende de ASSISTANT_AUTO_POST_ENABLED. A fila assistant precisa de um worker permanente e das permissões existentes do módulo. A análise por IA continua sujeita aos limites de orçamento e ao modelo configurado.

## Publicação

Execute as migrações antes de abrir o painel atualizado. Atualize o cache de configuração e reinicie os workers da aplicação conforme o processo de deploy. Valide primeiro em ambiente de teste com um pedido, uma receita e um pedido sem preço. Confira os registros e os totais antes de habilitar o lançamento automático.


## Pedidos em duas linhas e listas

O reconhecimento aceita sabores compostos, nomes antes ou depois dos itens e pedidos em duas linhas. Pedidos meio a meio sem sabores informados mantêm a quantidade e sinalizam o sabor pendente. Listas com nomes e quantidades são exibidas para conciliação, fora dos totais de vendas. O painel compara nomes exatos com pedidos lançados no mesmo grupo e operação. Listas repetidas são fotografias independentes e não são somadas entre si.

Depois de publicar esta versão, execute a análise em lote novamente para reclassificar pendências antigas. A reanálise preserva lançamentos já publicados e registra revisões automáticas. Itens não reconhecidos continuam pendentes.
