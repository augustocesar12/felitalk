# CI após saneamento de histórico

A referência original de formatação foi convertida em inventário versionado de 775 caminhos PHP e respectivos identificadores de blobs Git SHA-1. Esses identificadores são do conteúdo dos arquivos, não de commits; são estáveis quando apenas o histórico é reescrito. Não são credenciais. A comparação em 14/12/2026 confirmou os mesmos 17 arquivos PHP novos/modificados antes desta alteração.

A validação executa Pint sobre todos os arquivos PHP rastreados que não correspondem ao inventário. Arquivos novos e renomeados também entram no escopo. Não atualizar a baseline para esconder regressões. Revisar qualquer alteração nela como alteração de política de CI.

Os três candidatos do sprint de integração já eram ancestrais de main antes da reescrita. O workflow agora valida diretamente o checkout do candidato, preservando as verificações de classes, testes PHP e JS e build.

A publicação continua manual, restrita a main, dependente de CI aprovado e do SHA atual. O runner local permanece disponível enquanto o repositório é privado; desconectá-lo no GitHub antes de eventual publicação. Nenhum histórico remoto é reescrito neste PR.
