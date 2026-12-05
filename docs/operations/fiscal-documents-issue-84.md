# Issue #84 — Documentos contábeis: incremento 1

## Causa e entrega
A lista de extensões de ConversationAttachmentService, o seletor e os MIME mappings não contemplavam XML/TXT. O serviço antigo detecta formatos legados por MIME ou extensão; não se ampliou esse fallback para os novos formatos. O novo caminho exige extensão, MIME detectado no servidor e conteúdo válido. XML UTF-8 bem formado, sem DTD, sem resolução externa e sem transformação dos bytes. Não valida assinatura digital, XSD, autorização fiscal ou procedência. TXT UTF-8 sem controles binários e sem marcador reconhecível de chave privada. Não constitui antivírus ou DLP.

| Formato | Evolution Go | Cloud API |
| --- | --- | --- |
| XML | permitido no upload; smoke de envio real pendente | bloqueio explícito antes de upload/dispatch |
| TXT | permitido no upload; smoke pendente | permitido no upload; smoke pendente |
| PDF/DOC/DOCX/XLS/XLSX | legado preservado | legado preservado |
| CSV/ZIP/RAR/CER | não adicionados nesta etapa | não adicionados nesta etapa |
| PFX/P12/KEY/PEM/P8 | upload bloqueado por extensão ou MIME reconhecível | idem |

Referência de compatibilidade: https://docs.aws.amazon.com/social-messaging/latest/userguide/supported-media-types.html (text/plain listado, XML não listado); https://api.support.vonage.com/hc/en-us/articles/10900821425308-What-file-types-and-sizes-are-supported-on-WhatsApp. Não mascarar XML como PDF/TXT nem oferecer link público para contornar restrições. Confirmar suporte do Evolution Go na instalação real antes do aceite.

## Recebimento e armazenamento
- Captura usa storage e quota existentes, conserva bytes e nome original, normaliza XML para application/xml.
- Captura de XML/TXT inválido e formatos de chave privada reconhecidos registra rejected_document sem armazenar bytes nem perder a mensagem. Não retroage sobre anexos já existentes. Não constitui detector geral de credenciais disfarçadas.
- Download obrigatório de XML/TXT pela rota autenticada compartilhada web/mobile; permissões existentes, storage privado e expiração de URLs continuam intactos. Não altera o OCR, autenticação, regras comerciais ou limites de tamanho.
- Sem migration. Limite de documentos existente (20 MB por padrão); limites de lote e quota preservados.

## Homologação
Executar AttachmentStorageHardeningTest e regressão completa em banco de testes. Usar somente arquivos sintéticos, comparar hash/bytes originais após upload/recebimento, testar lote, tamanho e isolamento de organizações; em instância de homologação Evolution Go, enviar/receber XML e TXT, confirmar download, nome, status e ID do provedor. Em Meta, confirmar rejeição XML antes de envio e envio/recebimento TXT. Confirmar comportamento no app móvel. Avaliar CSV/ZIP/RAR/CER em segundo incremento e tratar certificados privados separadamente. Não usar certificados reais, documentos de clientes ou credenciais nos testes.
