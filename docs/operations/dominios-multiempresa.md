# Domínios e subdomínios na mesma instalação

## Arquitetura recomendada

Não faça uma cópia da aplicação para cada cliente. Use uma única instalação, banco e fila, mantendo o isolamento por `organization_id` e resolvendo a empresa pelo cabeçalho `Host`.

```text
portal.cliente.com.br ──CNAME──▶ app.seudominio.com.br
                                      │
                         proxy HTTPS / certificado
                                      │
                         mesma instalação Laravel
                                      │
                     organization_domains → empresa
```

## Ativação

1. Em **Super Admin → Domínios dos clientes**, cadastre o domínio e a empresa.
2. Entregue ao cliente o host TXT e o token exibidos.
3. O cliente publica o TXT de verificação.
4. O cliente cria um CNAME apontando para o host central.
5. Clique em **Verificar** no Super Admin.
6. Provisione certificado TLS para o domínio no proxy.
7. Adicione o host ao virtual host/reverse proxy sem criar nova instalação.
8. Teste login correto, login cruzado, webhook, links assinados e retorno do checkout.

O TXT comprova controle do domínio antes de ativá-lo. Domínios desconhecidos recebem HTTP 400, e um usuário de outra empresa não consegue autenticar naquele host.

## Mesmo domínio ou subdomínio próprio

- `app.seudominio.com.br/cliente`: simples, mas não entrega marca/domínio próprio e exige resolver tenant por caminho ou sessão.
- `cliente.seudominio.com.br`: melhor opção operacional; DNS e certificado wildcard podem automatizar o onboarding.
- `portal.dominio-do-cliente.com.br`: melhor white-label; exige CNAME, TXT e certificado individual automatizado.

Recomendação: use `cliente.seudominio.com.br` como padrão e ofereça domínio próprio como adicional. Ambos continuam na mesma instalação.

## Proxy e certificados

O DNS apenas aponta tráfego; ele não instala certificado. Use um proxy capaz de emitir/renovar ACME automaticamente. O document root deve continuar apontando exclusivamente para `public/`.

Não defina `SESSION_DOMAIN` como um domínio amplo quando usar domínios próprios de clientes. Com valor vazio, o cookie fica preso ao host acessado, reduzindo vazamento de sessão entre domínios.

Webhooks financeiros usam o `APP_URL` central, não o domínio do cliente. Assim, trocar ou remover um domínio white-label não interrompe a conciliação de pagamentos.
