# G0.3 — inventário consolidado

Base remota verificada: `c53cfe7f686295b3263faff3def5b92e68762c27`.
Código consolidado: `7f8b6acaec2c73396faf489396f812b025d7b07e`.
A = arquivo adicionado; M = arquivo modificado. Nenhum arquivo de código removido.

```text
M	.env.example
A	app/Console/Commands/ConfigureMessageGovernor.php
M	app/Http/Controllers/ConversationController.php
M	app/Http/Controllers/ConversationMessageController.php
M	app/Http/Controllers/IntegrationCommandController.php
M	app/Http/Controllers/TicketController.php
M	app/Jobs/ProcessDomainEvent.php
M	app/Models/ConversationMessage.php
M	app/Providers/AppServiceProvider.php
M	app/Services/Automation/ActionRegistry.php
M	app/Services/Events/EventCartService.php
M	app/Services/Events/EventSalesFlowService.php
M	app/Services/Meetings/MeetingManager.php
A	app/Services/Messaging/ContextualMessageIdentity.php
A	app/Services/Messaging/ConversationAutomationState.php
A	app/Services/Messaging/ConversationAutomationStateResolver.php
A	app/Services/Messaging/ConversationCooldownKey.php
A	app/Services/Messaging/ConversationCooldownPolicy.php
A	app/Services/Messaging/ConversationHandoffService.php
A	app/Services/Messaging/DeliveryUncertainException.php
A	app/Services/Messaging/DeterministicMessageGovernor.php
A	app/Services/Messaging/DispatchSafetyRevalidator.php
A	app/Services/Messaging/DuplicateSuppressionPolicy.php
M	app/Services/Messaging/EventCatalog.php
A	app/Services/Messaging/GovernorConfigurationWriter.php
A	app/Services/Messaging/GovernorContextFactory.php
A	app/Services/Messaging/GovernorDecision.php
A	app/Services/Messaging/GovernorDecisionRecorder.php
A	app/Services/Messaging/GovernorDecisionType.php
A	app/Services/Messaging/GovernorEvaluationContext.php
A	app/Services/Messaging/GovernorMode.php
A	app/Services/Messaging/GovernorPolicy.php
A	app/Services/Messaging/GovernorPolicyId.php
A	app/Services/Messaging/GovernorPolicyVersion.php
A	app/Services/Messaging/GovernorReasonCode.php
A	app/Services/Messaging/GovernorScopeResolution.php
A	app/Services/Messaging/GovernorScopeResolver.php
A	app/Services/Messaging/GovernorStatus.php
A	app/Services/Messaging/HumanPrecedencePolicy.php
A	app/Services/Messaging/MessageGovernor.php
A	app/Services/Messaging/OutboundDispatchService.php
A	app/Services/Messaging/OutboundFailureClass.php
A	app/Services/Messaging/OutboundIntentService.php
A	app/Services/Messaging/OutboundMessageIntent.php
A	app/Services/Messaging/OutboundMessagePriority.php
A	app/Services/Messaging/OutboundMessagePurpose.php
M	app/Services/Messaging/OutboundMessageSender.php
A	app/Services/Messaging/OutboundMessageSource.php
A	app/Services/Messaging/OutboundRetryPolicy.php
A	app/Services/Messaging/PassThroughMessageGovernor.php
A	app/Services/Messaging/PendingAutomationCancellationService.php
M	app/Services/Payments/PaymentFlowService.php
M	app/Services/Payments/SalesMenuService.php
M	app/Services/WhatsApp/AutoReplyService.php
M	app/Services/WhatsApp/ConversationService.php
M	app/Services/WhatsApp/DepartmentSelectionService.php
M	app/Services/WhatsApp/InternalServiceFlowService.php
M	app/Services/WhatsApp/MessageService.php
M	app/Services/WhatsApp/OutboundMessageRetryService.php
A	config/message_governor.php
A	database/migrations/2026_10_07_000001_add_message_governor_foundation_to_conversation_messages.php
A	database/migrations/2026_10_07_000002_add_outbound_idempotency_to_conversation_messages.php
A	docs/architecture/message-governor-phase-1.md
A	docs/architecture/message-governor-phase-2.md
M	docs/integrations/n8n-operacao-superadmin.md
A	docs/operations/message-governor-g01-integration.md
A	docs/operations/message-governor-g02a.md
A	docs/operations/message-governor-g02b.md
A	docs/operations/message-governor-g02c.md
A	docs/operations/message-governor-g02d.md
A	docs/operations/message-governor-g02e.md
A	docs/operations/message-governor-g03-runbook.md
A	docs/operations/message-governor-rollout.md
M	resources/views/conversations/show.blade.php
M	routes/event-engine.php
A	tests/Feature/Architecture/OutboundProviderBoundaryTest.php
M	tests/Feature/ConversationInterfaceTest.php
M	tests/Feature/EventEngineTest.php
M	tests/Feature/EvolutionGoWebhookTest.php
A	tests/Feature/MessageGovernorAtomicMySqlTest.php
A	tests/Feature/MessageGovernorContextualMenusTest.php
A	tests/Feature/MessageGovernorPhaseOneTest.php
A	tests/Feature/MessageGovernorPhaseThreeATest.php
A	tests/Feature/MessageGovernorPhaseThreeBTest.php
A	tests/Feature/MessageGovernorPhaseThreeCTest.php
A	tests/Feature/MessageGovernorPhaseThreeDTest.php
A	tests/Feature/MessageGovernorPhaseTwoATest.php
A	tests/Feature/MessageGovernorReleaseMySqlTest.php
A	tests/Feature/MessageGovernorScopedActivationTest.php
A	tests/Support/GovernorScopeFixture.php
A	tests/Support/mysql_atomic_worker.php
```

O commit documental final acrescenta somente `docs/operations/message-governor-g03.md` e este inventário. Fonte reproduzível: `git diff --name-status c53cfe7f686295b3263faff3def5b92e68762c27..HEAD`.

Excluídos: alterações preexistentes de follow/navigation/infinite-list/CSS do checkout original, migrations/model/controllers de follow, arquivos temporários, configurações reais, dumps e chaves. Scheduling e hotfix de departamentos/pagamento da main foram preservados. O diff não modifica MASTER_PLAN, workflow, scripts operacionais, composer.lock ou package-lock.json. Os ajustes de estilo são exclusivamente os exigidos pelo Pint no conjunto de arquivos do Governor.

