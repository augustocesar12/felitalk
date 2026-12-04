# Notificações de agendamentos guiados — Android e lembretes

## Escopo e dependências
- ERPRO registra o evento da reserva confirmada (idempotência original guided:).
- FeliTalk consulta a outbox por integração autenticada e seleciona somente o profissional vinculado e os administradores ativos da organização. Os dispositivos são registrados por sessão autenticada e os tokens FCM ficam criptografados.
- Android recebe push de dados de alta prioridade e exibe a notificação local, inclusive quando a interface não está aberta (sujeito à permissão, conectividade e restrições do sistema). O texto é genérico para não expor clientes na tela bloqueada.
- Lembretes D-1 e no dia usam as preferências já existentes no ERPRO e o pipeline canônico OutboundIntentService. Somente reservas guiadas com conversa e contato verificáveis. O envio legado de e-mail/SMS não é alterado.
- Meta fora da janela de atendimento: bloqueado até existir suporte homologado a template utility aprovado. Não usar texto livre ou canal alternativo para contornar a regra.

## Configuração (após merge e testes)
1. Registrar aplicativo Android `br.com.feliciosolucoes.felitalkservicos` no Firebase. Configurar a variável GitHub Actions `FIREBASE_ANDROID_CONFIG` com o JSON de configuração Android do mesmo projeto. Não usar JSON da conta de serviço nessa variável.
2. Habilitar FCM HTTP v1 no projeto. Provisionar credencial de conta de serviço dedicada com permissão de envio FCM, armazenada fora do webroot do FeliTalk, protegida contra leitura não autorizada. Nunca colocar no Git ou no APK.
3. Aplicar migrations do FeliTalk em homologação e conferir a tabela de entregas existente no ERPRO.
4. Configurar no ambiente de homologação do FeliTalk:
```dotenv
SCHEDULING_PUSH_ENABLED=false
SCHEDULING_WHATSAPP_REMINDERS_ENABLED=false
SCHEDULING_NOTIFICATION_ORGANIZATION_IDS=
FCM_SERVICE_ACCOUNT_PATH=
```
5. Configurar somente os IDs autorizados do piloto e o caminho protegido da credencial FCM. Validar scheduler, filas e entitlements antes de habilitar as flags. O comando `php artisan scheduling:deliver-notifications --dry-run` verifica a seleção de organizações sem consultar o ERPRO nem enviar.
6. Instalar o APK com configuração Firebase e entrar em dois dispositivos (profissional e administrador). Em Mais > Notificações de agendamentos, conceder permissão. Verificar registro e logout.

## Aceite
- Reserva confirmada pelo cliente gera um aviso ao profissional escolhido e aos administradores ativos; nenhum aviso a outro tenant ou profissional não escolhido.
- Repetição da mesma operação não cria outro evento; profissional que também é administrador não recebe duas vezes no mesmo dispositivo.
- Testar tela fechada, primeiro plano, permissão negada, logout, troca de conta, token inválido, reinstalação e falta de rede.
- Testar D-1 e D0 no fuso da empresa, confirmação de envio no pipeline, cancelamento e reagendamento, alteração das preferências e indisponibilidade do provider. A janela de coleta inicial é de 30 minutos, sem envio tardio de lembretes antigos.
- Conferir cancelamento/reagendamento entre consulta e envio assíncrono (risco residual até revalidação final no sender), concorrência, renovação do token FCM e recuperação de falhas. Não repetir automaticamente entrega push de resultado incerto.
- Validar recebimento em aparelhos reais; aceitação FCM não comprova exibição.
- Flags desligadas por padrão. Não ativar em produção antes de todos os testes e da homologação da credencial/canal.
