# PagBank Connect: configuração e homologação

Esta aplicação usa uma única aplicação PagBank Connect e permite que cada cliente autorize sua própria conta recebedora. Os tokens dos vendedores são vinculados ao departamento, armazenados criptografados e renovados automaticamente.

## 1. Cadastre a aplicação no sandbox

Crie uma aplicação Connect no ambiente sandbox do PagBank com:

- Nome e descrição da plataforma.
- Site público da aplicação.
- Logotipo público HTTPS.
- URL de retorno exata: `https://atendimento.etecdeolimpia.com.br/settings/pagbank-connect/callback`.
- Escopos usados: `payments.read payments.create payments.refund accounts.read`.

Guarde com segurança o `client_id`, o `client_secret` e o token da conta da plataforma. Nenhuma dessas credenciais deve ser cadastrada pelo cliente final.

O cadastro pode ser feito diretamente no painel: edite um departamento configurado com PagBank, abra **Configurar / testar** e use o bloco **Aplicação Connect da plataforma**. O modal envia a requisição ao PagBank e salva `client_id`, `client_secret` e o token da plataforma criptografados nas configurações da organização.

## 2. Configure o servidor

Como alternativa ao cadastro pelo modal, as credenciais também podem ser fornecidas pelo `.env` do servidor:

```dotenv
PAGBANK_CONNECT_REDIRECT_URI=https://atendimento.etecdeolimpia.com.br/settings/pagbank-connect/callback

PAGBANK_CONNECT_SANDBOX_CLIENT_ID=
PAGBANK_CONNECT_SANDBOX_CLIENT_SECRET=
PAGBANK_CONNECT_SANDBOX_PLATFORM_TOKEN=

PAGBANK_CONNECT_PRODUCTION_CLIENT_ID=
PAGBANK_CONNECT_PRODUCTION_CLIENT_SECRET=
PAGBANK_CONNECT_PRODUCTION_PLATFORM_TOKEN=
```

Depois de alterar o `.env`:

```bash
php artisan optimize:clear
```

Não há migration nova para este recurso.

## 3. Teste o Connect

1. Abra **Configurações > Departamentos**.
2. Edite o departamento recebedor.
3. Selecione **PagBank**, ambiente **Sandbox**, e salve.
4. Abra **Configurar / testar**.
5. Clique em **Conectar conta PagBank**.
6. Entre com uma conta vendedor sandbox e aprove as permissões.
7. Ao retornar ao sistema, confira o status **Conectada**.
8. Clique em **Testar comunicação**.
9. Gere uma cobrança, simule o pagamento e confirme o processamento do webhook `PAID`.

O código de autorização recebido no retorno é de uso único e expira em 10 minutos. Se o fluxo for interrompido, inicie a conexão novamente.

## 4. Material para homologação

Envie ao PagBank:

- Descrição: plataforma SaaS multiempresa; cada vendedor autoriza sua própria conta PagBank via Connect e recebe diretamente suas vendas.
- URL pública e credenciais temporárias de acesso ao painel, se solicitadas.
- Vídeo ou sequência de telas mostrando autorização, criação da cobrança, pagamento, webhook e confirmação ao comprador.
- Request e response da criação da cobrança.
- Request e response do webhook `PAID`.
- Evidência de que tokens não são exibidos ao usuário e são armazenados criptografados.
- Evidência de renovação do `refresh_token`; cada renovação substitui o refresh token anterior.
- URL de webhook utilizada pela aplicação.

Os quatro arquivos transacionais podem ser baixados em **Relatórios > Pagamentos**, na coluna **Homologação PagBank**, ou nos detalhes da mesa vendida.

No chamado, peça explicitamente a homologação como **plataforma/SaaS PagBank Connect com múltiplos vendedores**, e solicite confirmação por escrito de que os vendedores conectados ficam dispensados de homologação individual.

## 5. Produção

Após a aprovação:

1. Obtenha ou crie as credenciais Connect de produção conforme a orientação do PagBank.
2. Preencha as três variáveis `PAGBANK_CONNECT_PRODUCTION_*`.
3. Limpe o cache de configuração.
4. Troque o departamento para **Produção** e salve. A troca de ambiente remove a conexão sandbox daquele departamento.
5. Conecte novamente a conta real do vendedor.
6. Execute uma cobrança real de baixo valor e valide o webhook.

Nunca reutilize credenciais, access tokens ou refresh tokens do sandbox em produção.

## Referências oficiais

- https://developer.pagbank.com.br/docs/connect
- https://developer.pagbank.com.br/docs/connect-authorization
- https://developer.pagbank.com.br/reference/criar-aplicacao
- https://developer.pagbank.com.br/reference/obter-access-token
- https://developer.pagbank.com.br/reference/renovar-access-token
- https://developer.pagbank.com.br/docs/solicitar-homologacao
