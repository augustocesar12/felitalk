# Plano de Anexos no WhatsApp

## Objetivo

Permitir que:

- quando o cliente enviar `documentos`, `fotos`, `videos` e `audios`, o atendente visualize o anexo dentro da conversa;
- quando o atendente enviar esses mesmos tipos, o cliente receba o arquivo pelo WhatsApp via Evolution.

## Situacao atual

Hoje o sistema ja possui parte da base pronta:

- a tabela `conversation_messages` ja possui:
  - `message_type`
  - `media_url`
  - `media_mime_type`
- o parser do webhook em `EvolutionGoService::parseIncomingMessage()` ja identifica:
  - `image`
  - `audio`
  - `video`
  - `document`
- mensagens recebidas com `media_url` ja podem ser armazenadas.

Limitacoes atuais:

- o atendente ainda nao faz upload/envio de anexos pelo painel;
- o backend so implementa `sendText`;
- o chat nao possuia visualizacao adequada dos anexos;
- nao existe politica de armazenamento local ou espelhamento dos arquivos;
- nao existe validacao de tamanho, extensao ou MIME para envio.

## Ganho imediato ja aplicado

No chat, mensagens que possuam `media_url` agora passam a renderizar:

- imagem: preview inline
- audio: player HTML5
- video: player HTML5
- documento/outros: botao para abrir o anexo

Arquivo impactado:

- `resources/views/conversations/partials/message-bubble.blade.php`

## Decisoes de produto recomendadas

Antes de implementar envio de anexos, alinhar estas regras:

1. Quais tipos serao aceitos?
   - imagem: jpg, jpeg, png, webp
   - documento: pdf, doc, docx, xls, xlsx
   - audio: mp3, ogg, m4a
   - video: mp4, webm

2. Qual limite por arquivo?
   - imagem: ate 10 MB
   - documento: ate 20 MB
   - audio: ate 20 MB
   - video: ate 30 MB

3. O sistema vai:
   - apenas referenciar URL entregue pela Evolution
   - ou copiar os anexos para storage proprio

4. Arquivos poderao expirar?
   - se a Evolution entregar URL temporaria, precisamos decidir se vamos persistir localmente.

## Arquitetura recomendada

### Fase 1: Recebimento completo

Objetivo:

- garantir que todo anexo recebido seja salvo e exibido corretamente no painel.

Passos:

1. Auditar payloads reais da Evolution para cada tipo:
   - `imageMessage`
   - `audioMessage`
   - `videoMessage`
   - `documentMessage`

2. Confirmar de onde vem:
   - URL do arquivo
   - mimetype
   - nome original do documento
   - caption/legenda

3. Estender `conversation_messages.payload` para guardar metadados como:
   - `file_name`
   - `file_size`
   - `provider_media_id`
   - `caption`

4. Melhorar o front para:
   - preview de imagem
   - player de audio/video
   - link de download

### Fase 2: Envio de anexos pelo atendente

Objetivo:

- permitir upload no painel e envio ao cliente via Evolution.

Componentes necessarios:

1. UI do chat
   - botao de anexar
   - input de arquivo
   - preview simples
   - barra/estado de envio

2. Backend de upload
   - novo endpoint no `ConversationMessageController`
   - validacao por MIME e tamanho
   - armazenamento temporario em `storage/app`

3. Integracao Evolution
   - confirmar endpoint correto da sua instalacao para envio de midia
   - exemplos comuns esperados:
     - `sendMedia`
     - `sendFile`
     - ou variacao equivalente da Evolution Go

4. Persistencia
   - criar mensagem outbound com:
     - `message_type`
     - `media_url`
     - `media_mime_type`
     - `payload.file_name`

5. Retry
   - reaproveitar a estrategia de retry atual apenas para falhas transitorias

### Fase 3: Robustez operacional

Objetivo:

- garantir estabilidade e governanca.

Itens:

- sanitizacao de nome de arquivo
- antivirus opcional
- expurgo de temporarios
- thumbnails
- fallback quando a URL do provider expirar
- controle de permissao para abrir anexos

## Mudancas tecnicas sugeridas

### Banco

Se quisermos deixar isso mais forte, vale considerar adicionar:

- `media_name`
- `media_size`
- `media_storage_disk`
- `media_storage_path`
- `media_provider_id`

Esses campos podem ficar no `payload` no MVP, mas colunas dedicadas facilitam busca e manutencao.

### Backend

Criar no `EvolutionGoService` novos metodos, por exemplo:

- `sendImage(...)`
- `sendDocument(...)`
- `sendAudio(...)`
- `sendVideo(...)`
- ou um unico `sendMedia(...)`

Sugestao:

- preferir um unico metodo `sendMedia()` com:
  - `phone`
  - `path/url`
  - `mime`
  - `caption`
  - `fileName`

### Frontend

Adicionar no chat:

- icone de clipe
- preview do arquivo
- estado `enviando`
- erro amigavel por tipo/tamanho

## Ordem recomendada de implementacao

1. Confirmar payload real da Evolution para anexos recebidos
2. Confirmar endpoint real da Evolution para anexos enviados
3. Fechar UI minima de upload no chat
4. Implementar envio de `imagem` e `documento` primeiro
5. Depois `audio` e `video`
6. Adicionar retry para midia
7. Adicionar persistencia/local mirror, se necessario

## Riscos principais

1. URL de anexo recebida pela Evolution pode ser temporaria
2. Endpoint de envio de midia pode variar conforme a versao/configuracao da Evolution
3. Videos e audios podem elevar bem o uso de disco
4. Upload sincrono pode deixar o chat lento se nao houver tratamento cuidadoso

## Recomendacao pratica

Implementar em duas entregas:

### Entrega A

- visualizar anexos recebidos
- enviar `imagem` e `documento`

### Entrega B

- enviar `audio` e `video`
- armazenar copia local
- melhorar auditoria e UX

## Arquivos mais provaveis da proxima etapa

- `app/Http/Controllers/ConversationMessageController.php`
- `app/Services/WhatsApp/EvolutionGoService.php`
- `app/Services/WhatsApp/MessageService.php`
- `resources/views/conversations/show.blade.php`
- `resources/views/conversations/partials/message-bubble.blade.php`
- nova migration para metadados de anexo, se optarmos por colunas dedicadas
