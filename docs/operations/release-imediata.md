# Release imediata: alinhar código PHP e arquivos públicos

> Registro histórico da árvore mutável de 23/09/2026. O cutover foi concluído em 24/09/2026 na revisão `60e6f2f33e085eac6cc4f1602f51c575390117d7`. As instruções abaixo são evidência histórica, não um procedimento vigente. Use `deployment/deploy-release.sh` e o baseline operacional para novos releases.

## Diagnóstico de 23/09/2026

Em leitura HTTP, `atendimento.felitalk.com.br` respondeu:

| Origem | Revisão |
| --- | --- |
| Git `main` local | `ccd90b7` |
| `/deploy-revision.txt` (arquivo público) | `5f21c50` |
| `/health/release` (Laravel em execução) | `63926c3` |
| `/js/meta-embedded-signup.js` | HTTP 404 |

O FTP está configurado para `/www/wwwroot/atendimento.felitalk.com.br`, confirmado como a pasta do projeto e raiz do usuário FTP. No aaPanel, o site aponta para `/www/wwwroot/atendimento.felitalk.com.br/public`. O `public/index.php` instalado carrega `../vendor/autoload.php` e `../bootstrap/app.php`, ambos da raiz do projeto. A pasta `/www/wwwroot/atendimento.felitalk.com.br/.current-release` existe, mas não é usada por esse `index.php`. O exemplo versionado `deployment/public-index-current-release.php` não está ativo.

A divergência entre os dois indicadores de revisão não prova, por si só, que o PHP está sendo servido de outra árvore: `/health/release` usa `APP_COMMIT_SHA`, que pode permanecer antigo em cache. A ausência de `/js/meta-embedded-signup.js` confirma que o arquivo necessário ao fluxo ainda não está disponível no site.

Os templates versionados de Supervisor e cron apontam para `.current-release` (e alguns exemplos usam outro domínio), mas a configuração instalada no aaPanel em `/www/server/panel/plugin/supervisor/profile/*.ini` usa `/www/wwwroot/atendimento.felitalk.com.br` para os workers, scheduler e Reverb. O scheduler instalado roda por Supervisor (`artisan schedule:work`); não apareceu uma tarefa FeliTalk na lista de cron do aaPanel. Os processos instalados, portanto, estão configurados para a mesma árvore do site e do FTP.

Entre o SHA público observado (`5f21c50`) e `HEAD` (`ccd90b7`), não há alterações em migrations nem em `composer.json`/`composer.lock`. O SHA de `/health/release` é antigo e não representa necessariamente a versão do código PHP instalado.

## Correção operacional antes do próximo deploy

1. Fazer backup da árvore ativa e confirmar que o usuário FTP publica na raiz do projeto. Não alterar o document root nem apontar `index.php` para `.current-release` neste reparo imediato.
2. Após CI verde, publicar os arquivos alterados pela conta SSH `deploy_felitalk`, que é proprietária do código instalado. O usuário FTP do aaPanel não consegue substituir arquivos dessa conta; o workflow FTP foi removido para não indicar falsamente que o release ocorreu. Executar os comandos operacionais de cache e reiniciar workers e scheduler conforme `production-baseline.md` e a configuração instalada.
3. Confirmar **o mesmo SHA** em `/deploy-revision.txt` e `/health/release`, HTTP 200 e hash esperado do JavaScript do Embedded Signup, e HTTP 200 em `/health/ready`. Conferir também os processos e heartbeats do Supervisor. Só então repetir o Embedded Signup real.

O marcador público é a fonte de revisão usada também por `/health/release`. O release atual já tem indicadores divergentes, então a verificação ocorre após a publicação para permitir a correção. Marcadores iguais não provam que todos os arquivos PHP foram transferidos nem que processos em memória foram reiniciados; a checagem operacional acima continua necessária. A automação de deploy deve ser recriada somente quando houver uma credencial de publicação com acesso coerente à árvore ativa e uma etapa pós-deploy capaz de reiniciar os processos.

## Arquitetura vigente desde 24/09/2026

Nginx serve `current/public`; `current` aponta para `releases/<SHA>`, com `.env` e storage em `shared/`. O único cron FeliTalk executa `schedule:run` como `www` a cada minuto. Supervisor continua operando os workers e Reverb com `current/artisan`. O bootstrap inicial foi realizado por `deployment/bootstrap-cutover.sh`; novos releases usam `deployment/deploy-release.sh`. O deploy troca código e assets pelo symlink e restaura o ponteiro anterior se o health falhar. Migrations permanecem aditivas e não são revertidas automaticamente.
