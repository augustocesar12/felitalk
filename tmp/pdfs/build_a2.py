from pathlib import Path
from PIL import Image, ImageDraw, ImageFont
from reportlab.platypus import SimpleDocTemplate, Paragraph, Spacer, Table, TableStyle, Image as RLImage, PageBreak, KeepTogether
from reportlab.lib import colors
from reportlab.lib.styles import getSampleStyleSheet, ParagraphStyle
from reportlab.lib.enums import TA_CENTER
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.lib.units import mm
from xml.sax.saxutils import escape

ROOT = Path(r"C:\laragon\www\etec-pro")
TMP = ROOT / "tmp" / "pdfs"
OUT = ROOT / "output" / "pdf" / "felitalk-a2-auditoria-automacao-n8n.pdf"
TMP.mkdir(parents=True, exist_ok=True)
OUT.parent.mkdir(parents=True, exist_ok=True)

pdfmetrics.registerFont(TTFont("Arial", r"C:\Windows\Fonts\arial.ttf"))
pdfmetrics.registerFont(TTFont("Arial-Bold", r"C:\Windows\Fonts\arialbd.ttf"))
FONT = ImageFont.truetype(r"C:\Windows\Fonts\arial.ttf", 25)
BOLD = ImageFont.truetype(r"C:\Windows\Fonts\arialbd.ttf", 25)

styles = getSampleStyleSheet()
styles.add(ParagraphStyle(name="TitleA2", fontName="Arial-Bold", fontSize=20, leading=24, textColor=colors.HexColor("#17324d"), spaceAfter=9))
styles.add(ParagraphStyle(name="SubA2", fontName="Arial", fontSize=10, leading=15, textColor=colors.HexColor("#486174"), spaceAfter=15))
styles.add(ParagraphStyle(name="H1A2", fontName="Arial-Bold", fontSize=13, leading=17, textColor=colors.HexColor("#17324d"), spaceBefore=13, spaceAfter=7))
styles.add(ParagraphStyle(name="H2A2", fontName="Arial-Bold", fontSize=10.5, leading=14, textColor=colors.HexColor("#206280"), spaceBefore=9, spaceAfter=5))
styles.add(ParagraphStyle(name="BodyA2", fontName="Arial", fontSize=8.7, leading=13.2, spaceAfter=6))
styles.add(ParagraphStyle(name="SmallA2", fontName="Arial", fontSize=7.6, leading=11, spaceAfter=4))
styles.add(ParagraphStyle(name="CellA2", fontName="Arial", fontSize=7.6, leading=10.7))
styles.add(ParagraphStyle(name="CellBoldA2", fontName="Arial-Bold", fontSize=7.6, leading=10.7, textColor=colors.white))
styles.add(ParagraphStyle(name="CaptionA2", fontName="Arial", fontSize=7.7, leading=10, textColor=colors.HexColor("#506579"), alignment=TA_CENTER, spaceAfter=7))

story = []

def para(text, style="BodyA2"):
    story.append(Paragraph(text, styles[style]))

def heading(text, level=1):
    story.append(Paragraph(text, styles["H1A2" if level == 1 else "H2A2"]))

def bullets(items):
    for item in items:
        para("• " + item)

def table(headers, rows, widths=None):
    data = [[Paragraph(escape(str(c)), styles["CellBoldA2"]) for c in headers]]
    data += [[Paragraph(str(c), styles["CellA2"]) for c in row] for row in rows]
    t = Table(data, colWidths=widths, repeatRows=1, hAlign="LEFT")
    t.setStyle(TableStyle([
        ("BACKGROUND", (0, 0), (-1, 0), colors.HexColor("#206280")),
        ("ROWBACKGROUNDS", (0, 1), (-1, -1), [colors.white, colors.HexColor("#f2f6f8")]),
        ("VALIGN", (0, 0), (-1, -1), "TOP"),
        ("LEFTPADDING", (0, 0), (-1, -1), 6),
        ("RIGHTPADDING", (0, 0), (-1, -1), 6),
        ("TOPPADDING", (0, 0), (-1, -1), 6),
        ("BOTTOMPADDING", (0, 0), (-1, -1), 6),
        ("LINEBELOW", (0, 0), (-1, 0), 0.5, colors.HexColor("#17324d")),
    ]))
    story.append(t)
    story.append(Spacer(1, 7))

def diagram(name, labels, caption, width=1050):
    height = 210
    img = Image.new("RGB", (width, height), "white")
    d = ImageDraw.Draw(img)
    left, right, top, bottom = 22, 22, 32, 155
    gap = 28
    boxw = (width-left-right-gap*(len(labels)-1))/len(labels)
    for i, label in enumerate(labels):
        x0 = int(left+i*(boxw+gap)); x1 = int(x0+boxw)
        d.rounded_rectangle((x0, top, x1, bottom), radius=14, fill="#e8f1f5", outline="#206280", width=3)
        lines = label.split("\n")
        total = len(lines)*31
        for j, line in enumerate(lines):
            base = BOLD if j == 0 else FONT
            size = 25
            while size > 13 and d.textbbox((0,0), line, font=ImageFont.truetype(r"C:\Windows\Fonts\arialbd.ttf" if j == 0 else r"C:\Windows\Fonts\arial.ttf", size))[2] > boxw-14:
                size -= 1
            f = ImageFont.truetype(r"C:\Windows\Fonts\arialbd.ttf" if j == 0 else r"C:\Windows\Fonts\arial.ttf", size)
            box = d.textbbox((0,0), line, font=f)
            tw = box[2]-box[0]
            d.text((x0+(boxw-tw)/2, top+(bottom-top-total)/2+j*31), line, fill="#17324d", font=f)
        if i < len(labels)-1:
            xa = x1+4; xb = x1+gap-3; y = (top+bottom)//2
            d.line((xa,y,xb,y), fill="#206280", width=4)
            d.polygon([(xb,y),(xb-12,y-8),(xb-12,y+8)], fill="#206280")
    path = TMP / f"{name}.png"
    img.save(path, dpi=(180,180))
    story.append(RLImage(str(path), width=174*mm, height=174*mm*height/width))
    para(caption, "CaptionA2")

para("FeliTalk A2 | Auditoria da arquitetura de automação via n8n", "TitleA2")
para("Relatório para compartilhamento com GPT • revisto em 29/10/2026 • código: checkout local e main remoto de FeliTalk/ERPRO", "SubA2")

heading("1. Resumo executivo")
para("<b>Conclusão:</b> o FeliTalk possui a base de eventos, receptores por organização, API de integração e envio governado no estado de trabalho atual. Ainda não está pronto para o piloto conversacional: faltam contexto versionado acessível ao n8n, seleção de um único workflow responsável por mensagem e bloqueio efetivo de respostas do n8n após handoff humano.")
para("Repositório confirmado: <b>FeliTalk</b>, commit <b>1219534</b>, branch <b>codex/conversation-follow-up-infinite-list</b>. O checkout contém alterações locais e classes do Message Governor não versionadas no commit. Código presente não comprova migration aplicada, flag ativa nem deploy. O ERPRO continua responsável pela agenda; o ETEC é somente referência do fluxo guiado de mesas.")
para("<b>Correção de 29/10:</b> o main remoto do FeliTalk já usa uma API autenticada de agendamento do ERPRO no painel da conversa. O main remoto do ERPRO expõe serviços, profissionais, disponibilidade, clientes, criação e atualização de agendamentos e SSO. O checkout local de FeliTalk é anterior a essa integração. Ainda não foi comprovado que o n8n use a API ou que ela esteja ativa em produção.")

heading("2. Principais descobertas")
bullets([
    "Meta e Evolution persistem a mensagem e registram <b>message.received</b> pelo DomainEventBus. Há unicidade de mensagem externa por organização e instância.",
    "DomainEventBus mantém evento durável, chave de deduplicação e despacho após commit; o scheduler recupera pendências.",
    "Receptores n8n têm organização, evento, ambiente, publicação e versão, porém todos os receptores elegíveis recebem o evento; não há workflow_key ou exclusividade.",
    "No checkout local, <b>message.send</b> usa OutboundIntentService e OutboundDispatchService. A origem integration está isenta de HumanPrecedencePolicy.",
    "conversation_contexts existe, mas não oferece por API leitura, escrita condicional por versão, expiração ou vínculo com workflow.",
    "automation_engine=external impede respostas locais em IncomingMessageProcessor; a seleção de receptores não depende dessa opção, permitindo coexistência de efeitos internos e externos.",
])

heading("3. Bloqueadores reais")
table(["Bloqueador", "Efeito no piloto"], [
    ["Handoff não cobre origem integration", "Resposta tardia do n8n pode ser enviada após tomada por atendente."],
    ["Sem contexto versionado por API", "Duas mensagens ou execuções podem avançar o mesmo fluxo sem detectar conflito."],
    ["Sem responsável único por evento", "Dois receptores podem executar workflows conversacionais conflitantes."],
    ["Governor local sem baseline publicado verificado", "Não é possível inferir a proteção real em produção."],
    ["Uso da API ERPRO pelo n8n não verificado", "A API existe para o painel FeliTalk; falta definir identidade, credenciais e autorização do workflow n8n e homologar o uso."],
], [55*mm, 119*mm])

story.append(PageBreak())
heading("4. Arquitetura recomendada")
diagram("arquitetura-recomendada", ["Provedores\nMeta e Evolution", "FeliTalk\nconversa e eventos", "n8n\nfluxo e decisões", "ERPRO\nagenda e regras"], "Figura 1. Mensagens saem pelo FeliTalk; a integração de agendamento existente no ERPRO deve ser reaproveitada com autorização adequada ao n8n.")
para("Recomendação: <b>FeliTalk guarda contexto genérico, tenant-aware e versionado; n8n conduz o fluxo; ERPRO valida e grava agendamentos.</b> Cada execução n8n processa uma mensagem e termina. A mensagem seguinte recupera o estado persistido. Para o MVP, reaproveitar a API de agendamento já existente. Avaliar se o n8n deve acessá-la diretamente com identidade própria e escopo de tenant ou via FeliTalk; as credenciais FeliTalk atuais não autorizam automaticamente o n8n.")
para("<b>Próxima fase:</b> fechar o contrato mensagem → workflow responsável → contexto versionado → resposta sujeita ao handoff, com testes de concorrência e isolamento. Validar o caminho de autenticação e os contratos existentes do ERPRO para o piloto.")

heading("5. Inventário técnico")
table(["Componente", "Estado", "Reutilização / lacuna"], [
    ["Webhooks Meta e Evolution", "Implementado no código", "Reutilizar. Validar envio e recebimento real por provedor."],
    ["DomainEventBus e domain_events", "Implementado no código", "Reutilizar outbox equivalente, deduplicação e afterCommit."],
    ["ProcessDomainEvent e DeliverDomainEvent", "Implementado no código", "Reutilizar entregas; selecionar um único workflow conversacional."],
    ["AutomationWebhook", "Parcial para roteamento", "Já registra tenant, evento e versão; falta identidade lógica e prioridade."],
    ["API v1/integrations", "Contrato limitado", "Reutilizar autenticação, leitura e comandos; acrescentar operações genéricas."],
    ["conversation_contexts", "Parcial", "Inspecionar usos e dados; avaliar versão, expiração e API."],
    ["Message Governor", "Código local; ativação não verificada", "Reaproveitar dispatch; corrigir origem integration para handoff."],
    ["Agendamento FeliTalk → ERPRO", "Implementado em main remoto", "Reaproveitar cliente e API existentes; validar operação n8n e ambiente."],
    ["Painel superadmin", "Implementado no código", "Reutilizar receptores, entregas, alertas e métricas; falta trilha por execução."],
    ["Workflow da barbearia", "Não encontrado neste repo", "Verificar separadamente na instância n8n."],
], [43*mm, 42*mm, 89*mm])

heading("6. Mapas dos fluxos atuais")
diagram("entrada", ["WhatsApp\nMeta ou Evolution", "Webhook\nautentica canal", "FeliTalk\npersiste mensagem", "DomainEventBus\nmessage.received"], "Figura 2. Entrada comprovada nos dois webhooks.")
diagram("eventos", ["Evento\noutbox", "Processamento\nordem por conversa", "Entregas\npor receptor", "Envio HTTP\nHTTPS + HMAC", "n8n\nreceptor"], "Figura 3. Entrega ao n8n. O consumidor deve deduplicar event_id, pois o reenvio é possível.")
diagram("comandos", ["n8n\nBearer + Client ID", "Autenticação\ntenant e licença", "Comando\npermissão e chave", "Registro\nresultado persistido"], "Figura 4. Entrada de comandos: message.send e opportunity.create.")
diagram("governor", ["message.send\ntexto", "Intent de envio\nevento durável", "Governor\ndecisão", "Sender\nclaim atômico", "Provider\nMeta ou Evolution"], "Figura 5. Saída no checkout local; o Governor não garante bloqueio de integration após handoff.")
diagram("handoff", ["Atendente\nassume conversa", "Handoff\nregistra evento", "Cancelamento\npendentes", "Revalidação\nantes do provedor"], "Figura 6. Handoff presente no código local, com isenção atual para integration.")

heading("7. Eventos de saída e operação")
para("Os webhooks Meta e Evolution registram <b>message.received</b> após persistir contato, conversa e mensagem. DomainEventBus verifica tenant e conversa, usa firstOrCreate por chave de deduplicação e despacha após commit. ProcessDomainEvent serializa por conversa usando lock e impede avanço enquanto houver evento anterior pendente, processando ou falho. Cria event_deliveries para cada receptor ativo, de ambiente/publicação elegíveis, no mesmo tenant; message.send_requested e eventos internal.* não são entregues aos receptores.")
para("DeliverDomainEvent revalida o vínculo tenant, entitlement automation_advanced, URL HTTPS autorizada e segredo. Assina o corpo com timestamp, não segue redirecionamento, aplica timeout e registra status HTTP, latência, tentativas e falha. Erros de conexão, 408, 429 e 5xx podem ser retentados até o limite; falha final fica em status failed. O painel permite reenvio administrativo. Unicidade de entrega por evento/receptor evita duas linhas, mas não entrega exatamente uma vez: após aceitação remota e perda da resposta, pode haver reenvio. O n8n precisa persistir deduplicação por event_id.")
para("O catálogo de eventos lista nomes possíveis, mas só produtores encontrados comprovam publicação. EventEnvelopeFactory envia id, event, version, occurred_at, tenant_id, correlation_id e data. Para mensagem, data inclui id, body, message_type, direction, status, contact_phone e conversation_id. channel, workflow_key e identificador lógico de opção do exemplo proposto ainda não constam desse envelope.")

story.append(PageBreak())
heading("8. Comandos n8n → FeliTalk")
para("A API v1/integrations usa X-Client-Id e Bearer token. AuthenticateIntegration verifica hash da credencial, organização ativa e comercialmente autorizada, validade, IP permitido e limite por aplicação. GET /capabilities, GET /conversations/{id} e GET /conversations/{id}/messages são filtrados pela organização da credencial. POST /commands aceita apenas message.send e opportunity.create; exige Idempotency-Key de 1 a 128 caracteres permitidos, permissão correspondente e feature conversations ou crm. O controller trava aplicação e conversa em transação, compara hash do payload se a chave já existe e persiste o resultado em integration_commands. Retorna HTTP 202, inclusive quando o envio ainda está pendente.")
para("No estado local, message.send cria intenção com origem integration e evento message.send_requested. A intenção recebe chave de idempotência própria; o sender faz claim atômico pending → sending. Resultado incerto permanece sending para reconciliação baseada em evidência, sem reenvio cego. O Governor tem chave mestre e shadow; defaults do repositório são false. As flags efetivas de produção, migrations aplicadas e operação dos workers não foram consultadas.")

heading("9. Contexto, concorrência e workflow")
para("Conversation possui metadata genérico. conversation_contexts guarda organization_id, conversation_id, type, status, source, metadata e datas; ConversationContextService.start encerra contextos ativos e cria outro, mas não oferece atualização condicional por versão. A API de integração não expõe contexto. Para o piloto, um registro conceitual precisa de workflow_key, workflow_version, estado opaco, dados, context_version, expiração e last_processed_message_id. O FeliTalk deve verificar tenant, atualizar somente se context_version coincidir, serializar por conversa ou usar mecanismo equivalente e rejeitar confirmação de opção expirada. Handoff suspende o fluxo e invalida respostas pendentes.")
para("Uma conversa com fluxo ativo deve manter a versão do workflow até término ou migração explícita. A nova mensagem inicia execução n8n curta, lê estado, decide, grava estado com controle de versão e solicita resposta. Eventos de notificação não devem alterar o contexto. Dois eventos recebidos rapidamente, redelivery, retorno tardio e troca de versão precisam de testes específicos.")
para("AutomationWebhook já associa organização e versão textual a um receptor, mas não escolhe um workflow único. Para o MVP, limitar a um receptor principal de message.received por organização pode evitar uma tabela de catálogo. Quando houver múltiplos fluxos, acrescentar identidade lógica, prioridade e regra de seleção por organização, canal/instância, evento e contexto ativo; palavras do segmento não devem ser a única chave de roteamento.")

heading("10. Segurança, provedores e observabilidade")
para("WebhookSignature oferece assinatura HMAC e janela de replay, mas a verificação efetiva no workflow n8n não foi inspecionada. AutomationEndpointPolicy exige HTTPS e host autorizado; DeliverDomainEvent não segue redirecionamento. A allowlist é por nome de host; proteção contra resolução DNS para endereços internos não foi comprovada. Corpos de eventos podem conter texto e telefone, exigindo acesso e retenção adequados no n8n. Credenciais de integração são por organização e têm rotação, expiração e permissões; comandos não podem escolher outra organização.")
para("O contrato de comando envia texto simples. Os adaptadores de provider suportam texto e mídia persistida; botões, listas e templates não estão no comando genérico. Meta normaliza respostas interativas para o título textual, sem expor identificador lógico pela API. A primeira versão pode usar texto e opções numeradas; recursos ricos precisam de contrato, fallback e testes por provedor.")
para("O painel superadmin oferece receptores, teste, entregas pendentes/falhas, reenvio, alertas, sucesso agregado e heartbeat dos workers. Há logs de claim, decisão do Governor e falha de entrega; falta correlacionar em uma visão única mensagem recebida, event_id, execução do workflow, context_version, command key e mensagem enviada. Uma falha final de entrega pode acionar alerta, retorno ao motor interno, desativação do receptor ou encaminhamento humano conforme configuração.")

story.append(PageBreak())
heading("11. Alternativas de contexto")
table(["Alternativa", "Vantagem", "Limite / decisão"], [
    ["A. FeliTalk mantém estado e significado de etapas", "Controle central", "Acrescenta lógica de segmento no Laravel. Não recomendada."],
    ["B. n8n mantém todo o contexto", "Autonomia do workflow", "Dificulta concorrência, handoff e auditoria uniforme. Não recomendada."],
    ["C. FeliTalk guarda estado genérico versionado; n8n decide", "Consistência e reutilização", "Recomendada. Exige API genérica e controle de versão."],
], [49*mm, 41*mm, 84*mm])
para("Não é obrigatório criar tabela nova de imediato: conversation_contexts é candidata à extensão, após inspeção dos usos e dados existentes. Novos comandos genéricos para ler e atualizar contexto e solicitar handoff são necessários para o MVP; comandos por barbearia não são. A biblioteca n8n pode conter core.message.receive, core.context.load/save, core.message.send e subworkflows scheduling.* reutilizáveis. Versionamento, publicação, rollback e credenciais devem ser por tenant, mantendo conversas em andamento na versão iniciada.")

heading("12. Matriz de reutilização")
table(["Requisito", "Decisão"], [
    ["Webhooks, conversas, outbox, assinatura e credenciais", "Reutilizar sem alteração inicial"],
    ["Receptores e configuração por organização", "Reutilizar com pequena adaptação"],
    ["conversation_contexts", "Reutilizar com adaptação ou refatorar após inspeção de dados"],
    ["message.send e Governor", "Refatorar classificação da resposta n8n para handoff"],
    ["API de contexto e handoff", "Desenvolver contrato genérico"],
    ["Motor Laravel por segmento e envio direto n8n → WhatsApp", "Não necessário"],
    ["Botões, listas, IA e alteração administrativa de agenda", "Fase posterior"],
], [88*mm, 86*mm])

heading("13. Plano incremental e estimativas")
para("Premissas: uma pessoa familiarizada com os projetos; horas incluem desenvolvimento e testes automatizados; excluem espera por credenciais, homologação de provedor e migração de produção. A API ERPRO existente será reaproveitada; eventual adaptação de autenticação para n8n precisa de estimativa própria após desenho de identidade e escopo.")
table(["Fase", "Objetivo e aceite", "Horas"], [
    ["0. Baseline", "Isolar código local necessário; commit identificado; migration e flags testadas em ambiente compatível.", "8–16"],
    ["1. Exclusividade", "Um workflow por mensagem, motor interno/externo sem resposta dupla, integration sujeita a handoff; testes tenant e retorno tardio.", "16–28"],
    ["2. Contexto", "Inspecionar dados, adaptar schema/serviço, API com versão e expiração; testar corrida, timeout e versão antiga.", "24–40"],
    ["3. Biblioteca n8n", "Workflow principal e subworkflows de contexto, texto, opções e handoff; integração com API ERPRO. Testar conversa de barbearia.", "24–44"],
    ["4. Homologação", "Meta/Evolution, n8n indisponível, redelivery, comando duplicado, envio incerto, retomada humana; trilha sem resposta dupla.", "16–28"],
], [31*mm, 128*mm, 15*mm])

heading("14. Backlog e GO/NO-GO")
bullets([
    "<b>P0:</b> baseline incorporado do Governor; remover isenção de handoff para resposta n8n; responsável único por mensagem; contexto atômico; validar o contrato ERPRO existente e sua proteção contra reserva dupla.",
    "<b>P1:</b> API genérica de contexto e handoff, vínculo tenant/workflow, biblioteca n8n, texto livre, até três opções, confirmação, consulta autorizada da agenda e testes integrados.",
    "<b>P2:</b> mensagens estruturadas, catálogo com múltiplos workflows, comandos administrativos que alteram agenda, lembretes, IA opcional e relatórios por execução.",
])
para("<b>GO</b> quando commit e ambiente de teste comprovarem tenant e entitlement em toda chamada; workflow único; conflito de context_version; redelivery e comando duplicado sem segundo efeito; resposta bloqueada após handoff; flags e workers conhecidos; recuperação de falhas; ERPRO autenticado com confirmação atômica; smoke Meta e Evolution. <b>NO-GO</b> se integration contornar handoff, duas execuções avançarem o mesmo contexto, dois receptores conversacionais responderem ou ERPRO permitir dupla reserva.")
para("O proprietário pode consultar agenda e horários pelo WhatsApp no MVP somente após vínculo de identidade, organização e permissão no backend. O painel web existente permanece disponível. Comandos que alterem agenda, lembretes avançados e IA ficam para fase posterior. Licenciamento/comercialização do n8n para SaaS segue como pendência de validação externa; nenhuma conformidade foi presumida.")

heading("15. Evidências principais")
refs = [
    ("Entrada Meta", "app/Http/Controllers/WhatsAppCloudApiWebhookController.php:169"),
    ("Entrada Evolution", "app/Http/Controllers/EvolutionGoWebhookController.php:149"),
    ("Outbox e tenant", "app/Services/Messaging/DomainEventBus.php:17"),
    ("Processamento, ordenação e receptores", "app/Jobs/ProcessDomainEvent.php:75"),
    ("Entrega HMAC, timeout e tentativas", "app/Jobs/DeliverDomainEvent.php:45"),
    ("Receptor e elegibilidade", "app/Models/AutomationWebhook.php:68"),
    ("API de integração", "routes/api.php:14"),
    ("Autenticação da integração", "app/Http/Middleware/AuthenticateIntegration.php:15"),
    ("Comandos e idempotência", "app/Http/Controllers/IntegrationCommandController.php:45"),
    ("Isenção integration no handoff", "app/Services/Messaging/HumanPrecedencePolicy.php:22"),
    ("Contexto e schema", "database/migrations/2026_09_14_000002_consolidate_generic_conversation_core.php:45"),
    ("Administração n8n", "app/Http/Controllers/PlatformAutomationController.php:20"),
    ("Configuração Governor", "config/message_governor.php:4"),
    ("Sender e envio incerto", "app/Services/Messaging/OutboundMessageSender.php:20"),
]
for label, ref in refs:
    para(f"<b>{escape(label)}:</b> C:\\laragon\\www\\etec-pro\\{escape(ref.replace('/', '\\'))}", "SmallA2")
para("<b>Integração de agendamento em main remoto:</b> FeliTalk origin/main:app/Services/Scheduling/ErproSchedulingClient.php; origin/main:app/Http/Controllers/ConversationSchedulingController.php; origin/main:routes/web.php. ERPRO origin/main:routes/api.php; origin/main:app/Http/Controllers/Api/FeliTalkSchedulingController.php; origin/main:app/Http/Middleware/AuthenticateFeliTalkScheduling.php; origin/main:tests/Feature/FeliTalkSchedulingIntegrationTest.php.", "SmallA2")

heading("16. Limites desta auditoria")
para("A auditoria original inspecionou o checkout local; a revisão de 29/10 também verificou o main remoto de FeliTalk e ERPRO. Nenhum teste foi executado nesta revisão; produção, instância n8n, migrations aplicadas, flags efetivas e chamadas reais a provedores não foram verificados. A exportação alterou somente este PDF e seus arquivos temporários de geração; não alterou código de aplicação, banco, filas, workflows ou serviços externos. Ausência no checkout local antigo não significa ausência no main remoto.")

def footer(canvas, doc):
    canvas.saveState()
    canvas.setStrokeColor(colors.HexColor("#d6e3e9"))
    canvas.line(18*mm, 17*mm, 192*mm, 17*mm)
    canvas.setFont("Arial", 7)
    canvas.setFillColor(colors.HexColor("#60788b"))
    canvas.drawString(18*mm, 12*mm, "FeliTalk A2 | Auditoria técnica | revisão 29/10/2026")
    canvas.drawRightString(192*mm, 12*mm, str(doc.page))
    canvas.restoreState()

doc = SimpleDocTemplate(str(OUT), pagesize=(210*mm, 297*mm), leftMargin=18*mm, rightMargin=18*mm,
                        topMargin=16*mm, bottomMargin=22*mm, title="FeliTalk A2 - Auditoria de automação via n8n",
                        author="Codex", subject="Auditoria técnica para compartilhamento com GPT")
doc.build(story, onFirstPage=footer, onLaterPages=footer)
print(OUT)
