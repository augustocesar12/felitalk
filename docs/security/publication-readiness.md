# Gate de publicação pública — 14/12/2026

## Veredito

**NO-GO. O repositório deve permanecer privado.**

O histórico Git publicável foi saneado e aplicado às branches e à tag preservadas, mas referências antigas de pull requests continuam sob controle do GitHub. A publicação fica bloqueada até a confirmação da limpeza dessas referências pelo GitHub Support e até a validação das proteções administrativas finais.

Nenhum deploy, migration, dado de cliente, configuração de produção ou valor de credencial foi alterado ou divulgado nesta operação.

## Resultado comprovado

- backup espelho privado criado e validado com `git fsck --full`;
- histórico reescrito com `git-filter-repo` e aplicado ao remoto privado;
- 80 branches reduzidas a 8: `main` e sete branches com commits exclusivos;
- uma tag preservada e reescrita;
- PR #130 encerrado após suas correções de CI serem incorporadas ao candidato;
- 458 execuções históricas de Actions removidas;
- 78 artefatos ainda ativos removidos, após preservação e revisão privada das evidências disponíveis;
- cache de Actions removido;
- runner self-hosted Windows desconectado do repositório, sem desinstalar o ambiente local;
- GitHub Actions desabilitado durante a transição;
- repositório mantido privado.

## Conteúdo removido do histórico publicável

- banco SQLite de teste responsivo;
- três pacotes antigos de correção/implantação;
- snapshot compactado da aplicação que continha ambiente, banco e sessões;
- arquivos compactados, propostas e planilhas comerciais;
- PDF interno de auditoria;
- cópias binárias DOCX/RTF de manual, mantendo a documentação textual versionada;
- arquivo temporário de editor;
- endereço pessoal presente em documentação e metadados Git, substituído por conteúdo neutro e endereço `noreply`.

## Verificação de segredos

O Gitleaks 8.30.1 foi executado com redação integral dos valores sobre o histórico candidato final. Foram classificados 36 alertas `generic-api-key`, todos não credenciais:

- 28 hashes SHA-1 do baseline do Pint;
- 8 ocorrências históricas da mesma senha sintética em teste automatizado.

Não permaneceu credencial ativa, dado pessoal, dump, backup ou finding pendente de classificação no conjunto normal de branches e tags publicáveis. As credenciais Asaas, Mailgun, Brevo, Notifications e `APP_KEY` foram informadas como regularizadas e não foram rotacionadas novamente.

## GitHub Actions

Os quatro workflows foram revisados. O candidato:

- usa `contents: read` como permissão padrão;
- não usa `pull_request_target`;
- mantém publicação exclusivamente manual, condicionada à `main` e ao ambiente `Prod`;
- executa testes antes do job de publicação;
- usa Actions externas fixadas por SHA imutável;
- não depende de SHAs do histórico anterior para o baseline do Pint;
- mantém workflows de PR em runners hospedados pelo GitHub e sem secrets de produção.

Actions permanece desabilitado até que proteção da `main`, política de Actions, ambiente `Prod`, scanners e regras para contribuições externas estejam efetivamente configurados. Os secrets existentes foram inventariados somente por metadados e não foram modificados.

## Propriedade intelectual

O projeto é disponibilizado como código-fonte proprietário, e não como software open source. O candidato declara `proprietary`, contém `LICENSE`, aviso no `README.md` e `THIRD_PARTY_NOTICES.md`. Dependências continuam regidas por suas próprias licenças.

A publicação ainda requer confirmação do titular sobre direitos de todos os assets e documentos remanescentes e sobre a redação jurídica definitiva dos termos proprietários.

## Validação funcional

- PHP/PHPUnit: 1.043 testes, 1.036 aprovados, 6.470 assertions e 7 skips;
- JavaScript: 43 de 43 testes aprovados;
- Pint: aprovado em 17 arquivos pelo baseline independente do histórico;
- Vite 8.4.3: build aprovado;
- `composer audit`: zero advisories após atualização compatível dos locks;
- `npm audit`: zero advisories após atualização compatível dos locks;
- scripts shell: sintaxe aprovada com Git Bash;
- `git fsck --full`: aprovado;
- caminhos proibidos e binários adicionais: ausentes das referências publicáveis.

O teste Python específico de permissões POSIX não é executável nativamente no Windows. A CI hospedada pelo GitHub deverá ser repetida sem deploy quando Actions puder ser reabilitado com segurança.

## Bloqueios para publicação

1. Solicitar ao GitHub Support a remoção das referências antigas de PR, objetos e visualizações em cache associados ao histórico anterior, e aguardar confirmação.
2. Criar um clone independente após a limpeza do provedor e repetir Gitleaks, inspeção de objetos e testes aplicáveis.
3. Aplicar e validar proteção da `main`, rulesets, proteção do ambiente `Prod`, política restrita de Actions, Secret Scanning, Push Protection e Dependabot.
4. Validar definitivamente os direitos de publicação dos assets e os termos proprietários.
5. Executar CI sem deploy e confirmar que nenhum workflow de publicação foi disparado.

Até que todos esses itens tenham evidência positiva, a visibilidade deve permanecer privada.
