# Vendas de materiais digitais

## Escopo inicial

O módulo usa o catálogo e o armazenamento privado existentes do FeliTalk. O prefixo
é isolado por UUID de armazenamento da organização e os bytes entram na quota.
A implementação usa o bucket configurado no disco Laravel, sem criar buckets físicos.
O cadastro de produtos, respostas aprovadas e gestão financeira ficam no painel web.
O aplicativo oferece pedidos manuais, cobrança, cortesias e consulta de catálogo.

## Ativação

1. Publique o catálogo de entitlement digital_sales no ERPRO e contrate/libere a
   capacidade para a organização. A licença precisa estar sincronizada no FeliTalk.
   Não existe liberação automática para todas as empresas.
2. Configure o disco privado r2 e a quota de armazenamento. DIGITAL_SALES_DISK
   usa r2 por padrão. Ajuste limites de upload do PHP e Nginx para o tamanho dos PDFs.
3. Configure e valide a conta Asaas no departamento existente. Configure um segredo
   de webhook de pelo menos 32 caracteres. O webhook já utilizado pelo departamento
   em /webhooks/asaas reconhece referências digital-. O endpoint alternativo é
   /api/webhooks/digital-sales/asaas. Use os mesmos eventos de pagamento e estorno.
4. Configure o envio de e-mail e a fila Laravel. O comprador recebe o endereço permanente do portal
   após confirmação do Asaas. O portal /digital-portal/empresa/{id} permite solicitar
   um novo acesso por e-mail. A cortesia gera acesso sem cobrança.
5. Cadastre os PDFs e respostas no menu Vendas digitais. O endereço do portal para cortesia pode
   ser copiado pelo administrador. Não use telefone como senha do PDF.
6. Para o app, mantenha a permissão mobile.access e o acesso móvel existentes.
   A navegação de agenda continua dependente do entitlement da agenda.

## n8n

Importe resources/automation/workflows/digital-sales-1.0.0.json como subworkflow.
No nó de configuração, informe a origem HTTPS do FeliTalk e o Client ID da aplicação
de integração. No nó HTTP, selecione uma credencial Header Auth com nome Authorization
e valor Bearer seguido do segredo. Crie a aplicação no painel de automações da empresa,
com read e, apenas se necessário, digital:write. Nunca coloque o segredo no JSON.

O subworkflow recebe action com catalog, knowledge, order ou charge. Para order,
envie confirmed=true, idempotency_key estável, buyer_name, buyer_email, products
com IDs do catálogo e conversation_id opcional. Para charge, envie confirmed=true,
order_id (public_id retornado), department_id e document. Use o mesmo identificador
de idempotência para repetir o mesmo pedido. O backend valida organização, valores
e permissões. O subworkflow não envia mensagens e não recebe webhooks de pagamento.

No fluxo de atendimento existente, consulte catálogo e respostas antes de chamar
a IA. Use a transcrição existente para áudios e solicite confirmação explícita
antes de criar pedidos. Respostas da base são dados de referência. Se faltar uma
resposta, encaminhe para uma pessoa. Nunca permita que o modelo escolha preço,
empresa, credenciais ou confirme pagamento. Configure no n8n a retenção de dados
sensíveis de execução. O perfil do catálogo permanece em rascunho até homologação.
A ativação e o vínculo do webhook de atendimento continuam pelo painel existente.

## Validação

Execute php artisan test --filter=DigitalSalesTest. Valide em sandbox o pagamento,
o estorno, a repetição de webhooks, o envio de e-mail e o download. Teste também
cota, exclusão de organização e expiração de links. Nenhum pagamento real ou
publicação em produção é efetuado pela migração.

O gateway implementado nesta etapa é Asaas. InfinitePay e Meta seguem como
integrações futuras. A configuração Evolution usa os canais existentes do FeliTalk.
A implantação de um fluxo de atendimento completo com IA e transcrição exige
homologação do fluxo chamador e das credenciais da empresa.

### Interpretação com IA

Importe também digital-sales-interpretation-1.0.0.json. Configure as duas URLs
do FeliTalk e o Client ID nos nós Catálogo e Respostas. Selecione a credencial
Header Auth do FeliTalk nesses nós e uma credencial Authorization Bearer da
OpenAI no nó OpenAI. O chamador fornece message_text, incluindo a transcrição
de áudio obtida no fluxo existente. A saída contém intenção, IDs válidos,
resposta sugerida e indicação de atendimento humano.

O chamador deve tratar falhas HTTP e indisponibilidade de IA como encaminhamento
humano. Confirme produtos e dados com o comprador antes de chamar o subworkflow
de pedido. Configure os webhooks de atendimento pelo registro existente no painel.

## Venda pelo WhatsApp e automação opcional

A automação de vendas começa desligada. Em Vendas digitais, o administrador
pode habilitá-la por empresa no painel web ou no aplicativo. O atendimento
humano continua disponível nos dois modos.

No aplicativo, abra a conversa WhatsApp, toque no ícone de venda, selecione os
materiais e crie o pedido. Confira o pagamento fora do sistema e confirme no
pedido. A confirmação registra o usuário e a data, cria os acessos e coloca a
mensagem com os links na fila de envio pelo canal da conversa. Confira o estado
da mensagem no histórico. A confirmação exige o e-mail do comprador. Vendas sem e-mail podem ser mantidas como pendentes e vinculadas pelo administrador em Pedidos.

A integração n8n consulta GET /api/v1/integrations/digital-sales/state com
credencial de leitura. Use um nó IF para seguir o fluxo de vendas somente
quando enabled for true. As rotas específicas de catálogo, conhecimento,
pedido e cobrança também exigem essa habilitação. O fluxo pai deve aplicar
a condição antes de responder ou executar ações de vendas. Outros fluxos de
atendimento permanecem independentes. Desabilitar a opção não desliga um
workflow já publicado no n8n nem interrompe mensagens já enviadas.

## Catálogo e combos

Na tela Vendas digitais, cadastre cada PDF como produto. Em **Novo produto ou combo**,
selecione Combo, escolha pelo menos dois PDFs ativos da empresa e informe o preço do conjunto.
O comprador recebe um link para uma página com os arquivos individuais. O portal é permanente, e cada download verifica a sessão do titular e a revogação do acesso. Combos reutilizam os arquivos existentes no armazenamento.

É possível editar nome, descrição e preço no catálogo e editar respostas da base.
A composição do combo pode ser alterada até o primeiro pedido ou cortesia. Depois disso,
cadastre um novo combo para preservar o acesso contratado. A edição de produto não substitui o PDF.
Pedidos pagos preservam os valores registrados no pedido. As tabelas oferecem busca e paginação
local para o catálogo e para os últimos 100 pedidos e acessos.


## Portal protegido e marca d'água individual (issue #171)

- Endereço permanente: `/digital-portal/empresa/{id}`. O comprador informa seu e-mail e recebe um link de autenticação de uso único, válido por 15 minutos. A sessão tem limite absoluto configurável (12 horas por padrão). O endereço do portal não vence.
- Cada abertura de PDF e de arquivo de combo verifica organização, e-mail autenticado, grant ativo e, em compras, pedido pago. Links antigos para `/digital-download/` redirecionam ao portal quando não existe sessão. Não existe fallback para o original sem marca.
- Pedidos legados sem e-mail: um administrador deve conferir o e-mail e vinculá-lo uma única vez no painel Vendas digitais → Pedidos. Um pedido pago recebe envio de acesso por e-mail. O sistema não cria uma nova cobrança. O app anterior pode criar um pedido sem e-mail, mas sua confirmação será bloqueada até o vínculo.
- O PDF original permanece privado no R2. O derivado tem identificação do titular, data da compra/liberação, pedido/cortesia, marca diagonal sobreposta e identificação nas duas laterais da página. Cortesias antigas sem nome e clientes de versões antigas do app usam o e-mail como identificação. No novo formulário web informe o nome do beneficiário.
- O cache local privado fica em `storage/app/private/digital-watermarks`, é separado por grant e versão do produto e usa TTL de 24h e limite global de 512 MiB por padrão. Não entra na quota de objetos R2, pois é temporário. O scheduler remove artefatos expirados a cada hora. A sessão e o grant são validados antes e após a geração. Não exponha esse diretório no Nginx. Uma geração simultânea recebe 503 para limitar recursos deste piloto.
- PDF protegido por senha, inválido ou com mais de mil páginas falha de forma segura. O subprocesso Linux tem limite de memória (768 MiB), arquivo (128 MiB) e timeout. Em caso de falha, o usuário recebe mensagem genérica e o original nunca é entregue. A marca d'água é rastreabilidade, não DRM.

### Pré-requisitos da VPS antes do deploy

Instale o ambiente Python fora de `current` (por exemplo, em `/opt/felitalk-pdf`), com Python 3.12 e as dependências fixadas neste PR. Use um checkout revisado desta versão para o arquivo de requisitos.

```bash
python3 -m venv /opt/felitalk-pdf
/opt/felitalk-pdf/bin/python -m pip install -r scripts/digital-sales/requirements.txt
/opt/felitalk-pdf/bin/python -m unittest discover -s scripts/digital-sales -p 'test_*.py'
sudo -u www /opt/felitalk-pdf/bin/python -c 'import pypdf, reportlab'
```

Configuração no .env compartilhado (preserve as demais variáveis):

```dotenv
DIGITAL_SALES_WATERMARK_PYTHON=/opt/felitalk-pdf/bin/python
DIGITAL_SALES_WATERMARK_CACHE_MB=512
DIGITAL_SALES_WATERMARK_CACHE_MINUTES=1440
DIGITAL_SALES_WATERMARK_TIMEOUT=45
DIGITAL_SALES_SESSION_MINUTES=720
```

Confirme que `proc_open` está permitido para o PHP-FPM que serve o site, que o usuário www pode executar o interpretador e gravar no storage privado compartilhado, que a sessão e o SMTP/fila estão operacionais e que o timeout HTTP/PHP permite a geração. Não desabilite globalmente outras restrições de execução. Execute a migration pelo fluxo normal de deploy. Homologue com a empresa 9: pedido, cortesia, combo, login, acesso sem sessão, e-mail errado, expiração, estorno, dois compradores distintos, PDF real visualizado/impresso, arquivo grande, cache e falha do executor. Não publique antes de validar essas condições.
