# FeliTalk school legacy map

Snapshot: 2026-09-14. Search terms: `Student`, `Classroom`, school/ETEC/portal escolar, guardian/responsável, turma/aluno/matrícula. The scan found 102 files. This is an architectural inventory, not authorization to delete data.

## Classification summary

| Classification | Files / scope | Decision |
|---|---|---|
| CORE VIOLATION | `Contact` school relations and fields; `Conversation` inventory/event relations; direct school queries in generic conversation/contact controllers and catalog | Removed from the core models; remaining UI behavior routed through the compatibility boundary |
| COMPATIBILITY BOUNDARY | `app/Legacy/School/SchoolContactCompatibility.php`; `ContactCatalogService`; legacy portions of contact controllers/privacy | Frozen adapter direction: legacy → generic contact IDs. The core never calls it |
| LEGACY MODULE | `Student`, `Classroom`, student settings, event sales, school payment questions, legacy ticket/inventory services, school seeders and their routes | Retain and maintain only; no new core dependencies |
| UI LEGACY | school settings, ticket/inventory screens, school fields in contact modals/sidebar, old redesign prototypes | Keep only where explicitly legacy; remove progressively from generic workspace |
| OBSOLETE | old RTF/manual, static redesign HTML and superseded roadmap copy | Archive candidate after usage confirmation |
| UNKNOWN | textual matches in auth/help/mail/tutorial copy and old tests whose business ownership is unclear | Product-owner review before reclassification |

## Exhaustive file inventory by ownership

### Core violations found and disposition

- `app/Models/Contact.php`: `students()` / `classrooms()`, `student_name` fillable and school contact types — removed from the entity.
- `app/Models/Conversation.php`: event-cart and inventory-movement relations — removed from the entity.
- `app/Http/Controllers/ConversationController.php`, `ContactSettingsController.php`: direct model imports — replaced by explicit legacy UI hydration.
- `app/Services/WhatsApp/ContactCatalogService.php`, `app/Services/Privacy/ContactAnonymizationService.php`: school persistence calls — delegated to the compatibility boundary.
- `resources/views/conversations/index.blade.php`, `partials/contact-edit-modal.blade.php`, `partials/contact-sidebar.blade.php`: still UI LEGACY and fed only by the boundary; scheduled for removal from the generic workspace.

### Legacy module

- Models: `app/Models/Student.php`, `Classroom.php`, `DepartmentPaymentProduct.php`, school/event fields in `Department.php`, compatibility fields in `CrmOpportunity.php` and `User.php`.
- Controllers: `StudentSettingsController.php`, legacy sections of `ConversationContactController.php`, `ConversationContextSearchController.php`, `DepartmentSettingsController.php` and the two compatibility-enabled controllers listed above.
- Services: school-specific portions under `Services/Payments`, `Services/AI`, `Services/Tutorial`, `Services/WhatsApp`, plus event/ticket/inventory services.
- Persistence: migrations `2026_04_29_000002`, `2026_05_06_180000`, `2026_05_07_100000`, `2026_06_25_105000`; seeders `SchoolSupportBaseSeeder`, `SchoolSupportDemoSeeder`, `SchoolSupportUserSeeder`.
- Routes: student settings and legacy event/ticket routes in `routes/web.php`; legacy scheduled jobs in `routes/console.php`.

### UI legacy

- `resources/views/settings/students/*`, `settings/contacts/*`, `settings/departments/form.blade.php`, `tickets/*`.
- School copy remains in portions of `conversations/*`, `crm/index.blade.php`, staff/attendant forms, reports/help/internal requests and the sidebar.
- Static material under `docs/product-redesign/*`, old manuals/tutorials and payment/event documentation is not a source of core domain rules.

### Tests and documentation

- 19 feature-test files and two unit-test files mention school vocabulary. They protect legacy compatibility or validate that the new core rejects vertical dependencies.
- Documentation matches are historical/current-state evidence. New target documents define the dependency rule and supersede conflicting architectural recommendations.

## Enforcement

`CoreBoundaryArchitectureTest` scans the core entities, conversation domain/application services, assignments, automation, contacts, opportunities, SLA, timeline and the phase migration for forbidden vertical names and foreign keys. Legacy references are allowed only outside those roots.

