# Issue #84 — Documentos contábeis: incrementos 1 e 2

## Causa e entrega
A lista de extensões de ConversationAttachmentService, o seletor e os MIME mappings não contemplavam XML/TXT. O serviço antigo detecta formatos legados por MIME ou extensão; não se ampliou esse fallback para os novos formatos. O novo caminho exige extensão, MIME detectado no servidor e conteúdo válido. XML UTF-8 bem formado, sem DTD, sem resolução externa e sem transformação dos bytes. Não valida assinatura digital, XSD, autorização fiscal ou procedência. TXT/CSV UTF-8 sem controles binários e sem marcador reconhecível de chave privada. Não constitui antivírus ou DLP.

| Formato | Evolution Go | Cloud API |
| --- | --- | --- |
| XML | permitido no upload; smoke de envio real pendente | bloqueio explícito antes de upload/dispatch |
| TXT | permitido no upload; smoke pendente | permitido no upload; smoke pendente |
| PDF/DOC/DOCX/XLS/XLSX | legado preservado | legado preservado |
| CSV | permitido UTF-8; smoke pendente | bloqueio explícito |
| CER | certificado público X.509 único em DER ou PEM; smoke pendente | bloqueio explícito |
| ZIP | inspeção do índice via ext-zip; smoke pendente | bloqueio explícito |
| RAR | implementação condicional a ext-rar; não homologado | bloqueio explícito |
| PFX/P12/KEY/PEM/P8 | upload bloqueado por extensão ou MIME reconhecível | idem |

Referência de compatibilidade: https://docs.aws.amazon.com/social-messaging/latest/userguide/supported-media-types.html (text/plain listado, XML não listado); https://api.support.vonage.com/hc/en-us/articles/10900821425308-What-file-types-and-sizes-are-supported-on-WhatsApp. Não mascarar XML como PDF/TXT nem oferecer link público para contornar restrições. Confirmar suporte do Evolution Go na instalação real antes do aceite.

## Recebimento e armazenamento
- Captura usa storage e quota existentes, conserva bytes e nome original, normaliza XML para application/xml.
- Captura de documentos novos inválidos e formatos de chave privada reconhecidos registra rejected_document sem armazenar bytes nem perder a mensagem. Não retroage sobre anexos já existentes. Não constitui detector geral de credenciais disfarçadas.
- Download obrigatório de XML/TXT/CSV/CER/ZIP/RAR pela rota autenticada compartilhada web/mobile; permissões existentes, storage privado e expiração de URLs continuam intactos. Não altera o OCR, autenticação, regras comerciais ou limites de tamanho.
- Sem migration. Limite de documentos existente (20 MB por padrão); limites de lote e quota preservados.

## Homologação
Executar AttachmentStorageHardeningTest e regressão completa em banco de testes. Usar somente arquivos sintéticos, comparar hash/bytes originais após upload/recebimento, testar lote, tamanho e isolamento de organizações; em instância de homologação Evolution Go, enviar/receber XML e TXT, confirmar download, nome, status e ID do provedor. Em Meta, confirmar rejeição XML antes de envio e envio/recebimento TXT. Confirmar comportamento no app móvel. Validar CSV, CER e ZIP com provedor fake e depois em homologação; validar RAR somente se a extensão estiver disponível e usar fixture válida. Tratar certificados privados separadamente. Não usar certificados reais, documentos de clientes ou credenciais nos testes.

## Inspeção de arquivos compactados
ZIP usa ZipArchive com verificação de consistência; RAR usa RarArchive somente quando a extensão PHP rar está disponível. Nenhum conteúdo é extraído ou executado no servidor. O índice deve conter ao menos um arquivo, até 200 entradas, até 20 MiB por entrada e 100 MiB declarados no total; nomes absolutos, travessia de diretórios, entradas criptografadas, tipos especiais Unix, arquivos aninhados compactados e extensões fora da lista de documentos/imagens são rejeitados. Arquivos são preservados byte a byte. Não inspeciona o conteúdo de cada membro, não garante integridade dos dados descompactados nem detecta conteúdo malicioso ou segredo disfarçado. Aplicar antivírus/DLP e política de segurança antes de declarar proteção completa. CER é somente certificado público X.509 estruturalmente válido; não verifica confiança, revogação, validade temporal ou titularidade. CSV não é importado ou executado; atenção a fórmulas ao abrir em planilhas.

Verificar disponibilidade no runtime PHP CLI/FPM/workers (não instalar automaticamente):
```bash
/www/server/php/83/bin/php -r 'foreach (["zip","rar","openssl"] as $e) echo $e.": ".(extension_loaded($e)?"OK":"indisponivel").PHP_EOL;'
```
Na ausência do inspetor, a extensão é omitida do seletor e o backend rejeita explicitamente. O CI usa ext-zip; ext-rar não é instalada no CI atual. O caminho positivo RAR requer validação em ambiente que possua a extensão. Não liberar arquivos por alteração do MIME ou da extensão.
