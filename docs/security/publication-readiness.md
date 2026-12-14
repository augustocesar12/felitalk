# Gate de publicação pública — 14/12/2026

## Veredito

**NO-GO. A visibilidade deve permanecer privada.**

O candidato local foi saneado e validado, mas o histórico remoto ainda não foi substituído. A publicação depende de uma janela autorizada para force-push, limpeza das referências/caches do GitHub, exclusões destrutivas de Actions, endurecimento das configurações do repositório e decisão formal sobre propriedade intelectual.

Nenhuma visibilidade, deploy, dado ou configuração de produção foi alterado durante esta auditoria. Nenhum valor de credencial foi registrado neste documento.

## Escopo e fontes

- Repositório: `augustocesar12/felitalk`, ainda privado.
- `main` remota auditada: `22187bf05ac2b9d4ca88380edad7f92e2ae56959`.
- Arquitetura e operação consultadas: `docs/MASTER_PLAN.md`, `docs/operations/production-baseline.md` e `docs/operations/restore-drill-2026-09-24.md`.
- Backup espelho privado: `C:\AuditoriaGit\felitalk\backup-20261214-22187bf.git`.
- Candidato reescrito: `C:\AuditoriaGit\felitalk\candidate-20261214-22187bf.git`.
- Cópia de validação: `C:\AuditoriaGit\felitalk\candidate-worktree-20261214`.
- Evidências privadas de Actions e GitHub: `C:\AuditoriaGit\felitalk\actions-evidence-20261214`.

O backup e o candidato passaram `git fsck --full` e têm ACL restrita ao usuário local, SYSTEM e Administradores.

## Inventário

| Item | Remoto auditado | Candidato local |
| --- | ---: | ---: |
| Branches | 80 | 80 |
| Tags | 1 | 1 |
| Referências `refs/pull/*` | 111 | 111 |
| Referências Git preservadas | 192 | 192 |
| Commits alcançáveis | 508 | 508 antes do commit final de segurança |
| Workflows | 4 | 4 |
| Execuções Actions | 458 | metadados remotos preservados |
| Artefatos ativos | 79 / 118.504.380 bytes | 79/79 copiados, 118.488.467 bytes extraídos |
| Releases | 0 | não se aplica |

Das 79 branches além de `main`, 71 já estão integralmente contidas em `main` e são candidatas a remoção posterior. Oito possuem commits exclusivos e devem ser preservadas até revisão: sete sem PR aberto e `codex/ci-history-independent-format`, vinculada ao PR #130. Nenhuma branch foi apagada.

## Reescrita do histórico

O candidato removeu de todas as 192 referências:

- `storage/browser-responsive-test.sqlite`;
- `felitalk-conversation-delete-20260909-1230.tar.gz`;
- `felitalk-hotfix-20260908-160000.tar.gz`;
- `felitalk-rabbitmq-reverb-20260908-2105.tar.gz`;
- `app.zip`;
- `orcamento-enxuto-infra.xlsx.zip`.

Os dois últimos itens foram encontrados na revisão binária adicional. `app.zip` continha snapshot da aplicação, `.env`, SQLite e arquivos de sessão. A inspeção redigida do arquivo identificou três alertas genéricos dentro de sessões. A planilha compactada continha informação comercial e não pertence ao código publicável.

O conteúdo atual da `main` reescrita preservou a árvore da `main` remota antes das correções de segurança. O PR #130 foi incorporado apenas ao candidato local para retirar dependências de SHAs anteriores à reescrita. Nenhum force-push foi executado.

As referências `refs/pull/*` do GitHub são mantidas pelo provedor e não podem ser substituídas pelo push normal. Depois da reescrita autorizada será necessário solicitar ao suporte do GitHub a remoção de objetos sensíveis, refs de PR e caches antigos, e só publicar após confirmação.

## Gitleaks

- Ferramenta: Gitleaks 8.30.1, com redação de 100% dos valores.
- Histórico candidato: 36 alertas `generic-api-key`, nenhum verificado.
- Classificação: 28 são hashes SHA-1 de blobs no baseline do Pint; 8 são uma única senha sintética repetida em `CompanyOnboardingTest`.
- Arquivos removidos: três alertas genéricos em arquivos de sessão dentro de `app.zip`; tratados como sensíveis e eliminados do candidato.
- Actions preservadas: 632 alertas, exatamente as mesmas oito ocorrências sintéticas repetidas nos 79 artefatos; nenhum alerta em 428 pacotes de log disponíveis.
- Textos de issues, PRs, comentários e 110 conjuntos de reviews: nenhum alerta.

Relatórios redigidos e seus hashes permanecem em `C:\AuditoriaGit\felitalk`. Resultados brutos ou valores detectados não devem ser anexados a issues públicas.

As credenciais Asaas, Mailgun, Brevo, Notifications e `APP_KEY` foram informadas como já regularizadas. Elas não foram rotacionadas novamente e o scan não produziu nova evidência que justificasse rotação adicional. Isso não valida a vigência de credenciais por tentativa de uso.

## GitHub Actions e segurança do repositório

### Estado observado

- Actions habilitadas para qualquer Action externa (`allowed_actions: all`).
- Pin obrigatório por SHA desabilitado.
- Permissão padrão do `GITHUB_TOKEN`: leitura; aprovação de PR desabilitada.
- Ambiente `Prod` sem regras de proteção, aprovadores ou política de branch.
- Sete secrets no ambiente `Prod`, somente metadados: três usados pelo deploy SSH e quatro FTP legados. Não há secrets/variables no nível do repositório e não há variables em `Prod`.
- Um runner `felitalk-windows`, já `offline` e não ocupado; nenhum serviço local de runner foi encontrado. Seu registro não foi removido.
- Proteção de branch/rulesets indisponível no plano privado atual; a API informa que passa a ser possível quando o repositório for público ou o plano for alterado.
- Dependabot alerts e vulnerability alerts estão desabilitados no remoto privado.

### Workflows

`main.yml` publica somente por acionamento manual/reutilizável, exige `publish=true`, restringe os jobs à `main`, testa antes do deploy, usa o ambiente `Prod`, confirma o SHA corrente e chama o release atômico. Não há trigger de deploy em `push`.

`local-ci.yml` é manual, restrito à `main` e ao runner self-hosted. `governor-validation.yml` e `sprint-integration-validation.yml` usam runners GitHub-hosted, token somente leitura e não recebem secrets de produção em PRs. Não existe `pull_request_target`.

No candidato, todas as Actions externas foram fixadas a SHAs imutáveis. A configuração remota de pin obrigatório só pode ser ativada depois que esse candidato estiver aplicado, pois a `main` remota ainda usa tags móveis.

### Logs e artefatos

- 79/79 artefatos foram preservados em armazenamento privado e verificados com scan redigido.
- 428/458 pacotes de log foram preservados e verificados.
- 30 logs de 13 a 15/09/2026 já estavam indisponíveis pela API; vários pertencem aos workflows FTP antigos. Seus metadados foram preservados, mas seu conteúdo não pôde ser auditado.
- Nenhum log, artefato, execução ou secret foi excluído.

A exclusão definitiva dos 79 artefatos, das execuções/logs históricos e dos quatro secrets FTP legados exige autorização destrutiva específica. Preservar os arquivos locais até terminar a janela de publicação e a retenção definida pelo responsável.

## Dependências, assets e propriedade intelectual

Antes da atualização local, `composer audit` encontrou 66 advisories em 14 pacotes (1 crítico, 8 altos, 47 médios e 10 baixos), e `npm audit` encontrou 4 (2 críticos e 2 altos). Os locks foram atualizados dentro das restrições declaradas; os dois audits passaram com zero advisories após a atualização.

Inventário de licenças instalado:

- Composer: MIT, BSD-3-Clause e Apache-2.0 predominantes; `php-amqplib/php-amqplib` em LGPL-2.1-or-later; `nette/schema` e `nette/utils` oferecem BSD-3-Clause ou GPL.
- npm: MIT, ISC, Apache-2.0, 0BSD, BSD-3-Clause e quatro pacotes `lightningcss` em MPL-2.0.

Não foi identificado componente declarado como licença comercial. LGPL e MPL exigem revisão de obrigações de distribuição/avisos. Os manuais DOCX/RTF permanecem na árvore e devem ter autoria e autorização confirmadas pelo titular.

Existe conflito jurídico objetivo: `composer.json` declara o projeto como `MIT`, mas não existe `LICENSE`/`NOTICE` na raiz e o objetivo informado é licença proprietária. A auditoria não alterou automaticamente a licença.

Proposta, sujeita à confirmação do titular e revisão jurídica:

> Copyright © 2026 Felício Soluções Integradas. Todos os direitos reservados. Este software e sua documentação são proprietários e confidenciais. Nenhuma permissão de uso, cópia, modificação, distribuição, sublicenciamento ou exploração comercial é concedida sem autorização prévia e expressa do titular, exceto quanto aos componentes de terceiros regidos por suas próprias licenças.

Antes da publicação, decidir formalmente o titular, retirar ou confirmar a declaração MIT, criar `LICENSE` e `THIRD_PARTY_NOTICES`, e validar a autorização dos assets/documentos.

## Dados pessoais

O snapshot `app.zip` com sessões e banco local foi removido do candidato. Na árvore atual, os identificadores encontrados em testes e no formulário de teste de cartão são fixtures deliberadas. O histórico ainda possui dois endereços de autoria/committer que não usam `noreply`, e a documentação de integração contém um endereço pessoal. A publicação desses metadados/conteúdo exige decisão explícita do titular; eles não foram reescritos automaticamente.

## Validação executada

- `git fsck --full`: aprovado no backup e no candidato.
- Presença dos seis caminhos proibidos em todas as refs do candidato: nenhuma ocorrência.
- Gitleaks redigido no histórico, arquivos compactados, Actions e textos GitHub: executado e classificado acima.
- Composer: configuração válida, instalação e requisitos de plataforma aprovados; audit após atualização com zero advisories.
- npm: instalação aprovada; audit após atualização com zero advisories.
- PHP/PHPUnit em PHP 8.3.30, SQLite em memória e `OPENSSL_CONF` válido: 1.043 testes, 1.036 aprovados, 6.470 assertions e 7 skips.
- JavaScript: 43/43 testes aprovados.
- Pint pelo baseline independente do histórico: 17 arquivos avaliados, aprovado.
- Vite 8.4.3: build aprovado.
- Sintaxe dos scripts shell com Git Bash: aprovada.
- Teste Python de permissões POSIX: não executável nativamente no Windows (`os.getuid`, symlink e hard link). As validações Ubuntu do PR #130 estavam aprovadas antes das alterações finais de locks e pins; é obrigatório repetir CI GitHub-hosted no candidato final.

Não foram criadas migrations nem alterados endpoints. Nenhum teste, migration ou comando foi executado contra produção.

## Autorizações e sequência obrigatória

1. Resolver licença do projeto, avisos de terceiros, autoria dos assets e dados pessoais remanescentes.
2. Autorizar uma janela de freeze e o force-push coordenado das branches/tags saneadas. Não tentar enviar `refs/pull/*`.
3. Executar CI GitHub-hosted no candidato final e manter a publicação desmarcada.
4. Solicitar e aguardar confirmação do GitHub Support para purge de objetos, refs de PR e caches antigos.
5. Autorizar, se desejado, a exclusão de runs/logs, 79 artefatos e secrets FTP legados depois da retenção privada.
6. Ativar restrição/pin obrigatório de Actions, proteção da `main`, aprovação obrigatória no ambiente `Prod`, políticas para PRs externos, alertas de vulnerabilidade e Dependabot.
7. Remover o registro do runner self-hosted antes de tornar público; ele já está offline.
8. Reexecutar inventário e Gitleaks sobre o remoto resultante.
9. Somente então solicitar autorização separada para mudar a visibilidade.

Até a conclusão comprovada desses itens, o veredito permanece **NO-GO**.
