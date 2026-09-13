# Administração da plataforma

Entrada: `/platform`, usando o login normal. Super admins são direcionados para essa área após autenticar. A permissão `users.is_platform_admin` é separada do administrador de uma empresa e não é editável nos formulários do tenant.

## Recursos

- Métricas agregadas de empresas, usuários, canais, mensagens, atendimentos e motor de eventos; períodos de 7, 30 e 90 dias para volume de mensagens.
- Consulta de empresas e do último estado de licença armazenado do ERPro, sem expor credenciais.
- Empresas → selecionar empresa → informar motivo → Visualizar como usuário.
- A visualização respeita as permissões da pessoa selecionada, é somente leitura e expira em 30 minutos. Não marca mensagens como lidas, não sincroniza canais nem atualiza licenças. Uma licença vencida não é liberada pelo super admin.
- Atendimentos, CRM, relatórios, lista de contatos, notificações e ajuda têm consultas permitidas. Configurações, downloads e alterações são bloqueados no servidor, independentemente dos botões da tela.
- O acesso vale para as abas da mesma sessão do navegador. O botão “Voltar ao super admin” encerra a visualização. A sessão de autenticação continua sendo a do operador: não troca senhas nem a empresa do usuário.
- Auditoria registra operador, usuário visualizado, empresa, motivo, início/fim, requisições, IP e bloqueios. Não copia corpos de mensagens ou chaves para o log.

## Provisionamento administrativo

Executar no servidor, com uma conta já existente e ativa:

```text
php artisan platform:grant email@empresa.com
php artisan platform:revoke email@empresa.com
```

A concessão preserva a senha. A revogação invalida as visualizações em andamento. Contas de plataforma ficam protegidas contra edição e reenvio de credenciais por administradores de tenant.

Aplicar a migração `2026_09_06_000002_create_platform_administration.php` em cada ambiente antes de publicar este recurso. No ambiente local, acesso concedido a `augusto-felicio@hotmail.com` por solicitação do proprietário.

## Limites operacionais

Métricas de canais refletem o último estado persistido, não uma verificação em tempo real do provedor. Memória é da requisição PHP; jobs são os armazenados na fila de banco, não métricas do RabbitMQ. Não há edição em nome do cliente nesta versão.

Antes de produção, definir política de autorização de suporte, retenção e acesso aos registros de auditoria, HTTPS e autenticação adicional para contas privilegiadas. A auditoria de consultas periódicas cresce com o uso e ainda não tem expurgo automático. MFA não foi incluído nesta implementação.

Testes: `php vendor/bin/phpunit --filter PlatformAdministrationTest`.
