# Saneamento antes de publicação

**Estado: NÃO autorizado para publicação.** Este PR remove artefatos da árvore atual e reforça exclusões. Não reescreve o histórico e não revoga credenciais.

## Escopo

- Removido da árvore atual: `storage/browser-responsive-test.sqlite`.
- Removido da árvore atual: `felitalk-conversation-delete-20260909-1230.tar.gz`.
- Removido da árvore atual: `felitalk-hotfix-20260908-160000.tar.gz`.
- Removido da árvore atual: `felitalk-rabbitmq-reverb-20260908-2105.tar.gz`.

Preservar exemplos de ambiente sem segredos, código de migrations e scripts SQL administrativos deliberadamente versionados. Não utilizar dumps de produção como fixtures. Gerar bancos de testes com dados sintéticos. Não armazenar backups, pacotes de deploy, relatórios de scanners ou credenciais em Git.

## Bloqueios antes de tornar público

- Inspecionar SQLite e pacotes históricos em ambiente isolado; presumir que podem conter dados sensíveis até comprovação. Se necessário, revogar credenciais e tratar dados pessoais conforme o procedimento de incidentes.
- Em clone espelho isolado e autorizado, executar scanner de segredos redigido sobre todas as referências e histórico, além da árvore atual. Revisar arquivos binários, archives, logs, issues, PRs, releases e artefatos. Não anexar resultados brutos contendo segredos.
- Planejar saneamento de histórico com backup seguro, congelamento de pushes, coordenação com colaboradores, revisão de refs e PRs, e validação independente. A remoção da árvore atual não elimina objetos Git anteriores. Não fazer force push sem autorização específica.
- Revisar licenças de dependências, dados pessoais e código proprietário.
- Antes de publicar, remover/desconectar runners self-hosted e revisar permissões, proteção de ambientes e logs dos workflows. Não liberar execução de PRs externos em máquinas locais.
- Publicar apenas depois de auditoria final e autorização explícita.

## Validação

Executar CI normal e confirmar que as migrations, os builds e os fluxos existentes não dependem dos artefatos removidos. Confirmar que arquivos de exemplo continuam rastreáveis e que arquivos locais de configuração, dumps, certificados privados e pacotes gerados são ignorados. Usar `git check-ignore -v --no-index` para testar padrões com nomes fictícios. Não exibir conteúdo de segredos.
