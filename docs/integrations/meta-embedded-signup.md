# Meta Embedded Signup no FeliTalk

## Objetivo

Permitir que o administrador de cada empresa conecte a própria conta do WhatsApp Business Platform sem copiar senha, access token, App Secret, WABA ID ou Phone Number ID para o FeliTalk.

O login, a escolha dos ativos e a confirmação do telefone acontecem na janela oficial da Meta. O navegador entrega ao backend somente um código temporário e os identificadores selecionados. O backend troca o código, confirma que o telefone pertence ao WABA, registra o número, assina o webhook e grava a credencial criptografada.

Documentação oficial de referência:

- https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/overview/
- https://www.postman.com/meta/whatsapp-business-platform/documentation/du6gzjv/embedded-signup
- https://whatsappbusiness.com/partners/become-a-partner/

## Responsabilidades

### Super Admin do FeliTalk

Configura uma única vez em **Plataforma > Meta WhatsApp**:

- App ID;
- App Secret;
- Configuration ID do Facebook Login for Business;
- Business Portfolio ID da ERPro;
- versão da Graph API;
- System User Token, somente se o modelo aprovado pela Meta exigir operações administrativas;
- ativação do botão para os clientes.

O FeliTalk gera o Verify Token. App Secret, System User Token e Verify Token são criptografados no banco. O App Secret e os tokens nunca são enviados ao JavaScript.

### Administrador do cliente

Em **Configurações > Instâncias WhatsApp**, clica em **Conectar com a Meta** e:

1. entra na conta Facebook que administra a empresa;
2. seleciona ou cria o portfólio empresarial;
3. seleciona ou cria a conta WhatsApp Business;
4. seleciona e verifica o telefone;
5. autoriza o aplicativo da ERPro;
6. aguarda a confirmação do FeliTalk.

O código de SMS/ligação, quando solicitado, é informado dentro da janela da Meta. A equipe da ERPro não deve solicitar esse código.

## Preparação no painel da Meta

Os nomes dos menus podem mudar. Consulte a documentação oficial antes da homologação.

1. Verifique o Business Portfolio da ERPro.
2. Crie um aplicativo do tipo **Business** e adicione o caso de uso do WhatsApp.
3. Conclua o onboarding de **Tech Provider** ou associe o aplicativo a um Solution Partner.
4. Em **Facebook Login for Business > Configurations**, crie uma configuração de WhatsApp Embedded Signup.
5. Cadastre `atendimento.erpro.cloud` como domínio do aplicativo e use somente HTTPS.
6. Configure Política de Privacidade, Termos de Uso e exclusão de dados.
7. Solicite App Review e acesso avançado para as permissões exigidas pelo fluxo, em especial `business_management`, `whatsapp_business_management` e `whatsapp_business_messaging`.
8. Em **WhatsApp > Configuration**, configure o webhook exibido no Super Admin.

### Cadastro manual do número da plataforma

Antes de liberar o Embedded Signup aos clientes, a própria plataforma pode precisar concluir o teste técnico com um número real. No WhatsApp Manager, adicione um número pertencente à ERPro. Depois, em **Plataforma > Meta WhatsApp**, informe a WABA ID e a Phone Number ID, solicite o código por SMS ou ligação, informe o código recebido e defina um PIN de seis dígitos.

O FeliTalk confirma via Graph API que a WABA pertence ao Business Portfolio configurado, confirma que o telefone pertence à WABA, usa `/{PHONE_NUMBER_ID}/request_code` e `/{PHONE_NUMBER_ID}/verify_code`, chama `/{PHONE_NUMBER_ID}/register` e assina `/{WABA_ID}/subscribed_apps`. O PIN é criptografado no banco. Esse cadastro é reservado à validação técnica da plataforma e não cria uma instância em uma empresa cliente.
9. Copie o Verify Token exibido no Super Admin e assine o campo `messages`.
10. Coloque o aplicativo em modo Live somente depois da homologação com usuários de teste.

Callback do webhook de produção:

```text
https://atendimento.erpro.cloud/webhooks/whatsapp-cloud-api
```

O fluxo incorporado roda na página autenticada:

```text
https://atendimento.erpro.cloud/settings/whatsapp-instances
```

## Segurança implementada

- autorização limitada a administradores/gestores que já podem administrar instâncias;
- CSRF e sessão autenticada do Laravel;
- rate limit de 10/minuto para obter configuração e 5/minuto para concluir conexão;
- nonce aleatório de 64 caracteres, vinculado à empresa, válido por 10 minutos e consumido uma única vez;
- WABA ID e Phone Number ID aceitam somente dígitos;
- confirmação via Graph API de que o telefone pertence ao WABA autorizado;
- bloqueio do mesmo Phone Number ID em empresas diferentes;
- Access Token, App Secret e PIN técnico criptografados;
- nenhum segredo retornado ao navegador, ao n8n ou às mensagens de erro;
- validação `X-Hub-Signature-256` nos webhooks;
- trilha de auditoria para configuração, teste, conexão e desconexão;
- exclusão local da credencial ao desconectar.

## O que é armazenado por empresa

- WABA ID;
- Phone Number ID;
- número de exibição;
- nome verificado;
- qualidade e estado de verificação informados pela Meta;
- Access Token criptografado;
- vencimento informado pela troca do token, quando disponível;
- PIN técnico de registro criptografado;
- data e modo da conexão;
- URL e versão da Cloud API;
- estado da instância.

## Homologação

1. Rode a migration.
2. Preencha a tela **Plataforma > Meta WhatsApp** sem ativar o cadastro.
3. Clique em **Testar credenciais**.
4. Valide o callback do webhook no painel Meta.
5. Adicione administradores de teste ao aplicativo.
6. Ative o cadastro para clientes.
7. Conecte uma empresa de homologação.
8. Confira se a instância ficou `connected` e com o modo `embedded_signup`.
9. Envie uma mensagem real para o número e confirme o recebimento.
10. Responda pelo FeliTalk e confirme a entrega.
11. Confira assinatura inválida, repetição do mesmo evento, reconexão e desconexão.

## Operação e suporte

- **Autorização cancelada:** o cliente pode iniciar novamente sem intervenção do Super Admin.
- **Código expirado ou repetido:** o FeliTalk exige um novo clique em Conectar com a Meta.
- **Telefone vinculado a outra empresa:** o Super Admin deve identificar o vínculo anterior; o sistema não transfere automaticamente por segurança.
- **Token expirado:** o cliente deve usar novamente Conectar com a Meta. O vencimento é salvo para permitir alertas operacionais futuros.
- **Aplicativo removido na Meta:** desconecte localmente e refaça o onboarding.
- **Desconectar no FeliTalk:** apaga a credencial local. O cliente também deve remover a integração em Configurações da Meta para revogar a autorização remotamente.
- **Coexistência com o WhatsApp Business App:** habilite e homologue a variação específica do Embedded Signup na Meta antes de oferecê-la; o fluxo padrão não deve prometer coexistência automaticamente.

## Publicação

Depois de enviar os arquivos ao servidor:

```bash
cd /www/wwwroot/atendimento.erpro.cloud
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Não é necessário adicionar credenciais Meta ao `.env`: elas são administradas na área restrita do Super Admin.
