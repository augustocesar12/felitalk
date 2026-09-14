<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CoreBoundaryArchitectureTest extends TestCase
{
    #[DataProvider('coreFiles')]
    public function test_new_core_does_not_reference_vertical_entities(string $file): void
    {
        $contents = file_get_contents($file);

        $this->assertDoesNotMatchRegularExpression(
            '/\b(Student|Classroom|School|Guardian|Enrollment|Inventory|EventTable|SchoolTicket)\b/i',
            $contents,
            $file.' contains a forbidden vertical dependency.'
        );
    }

    public function test_new_core_migration_has_no_vertical_foreign_keys(): void
    {
        $migration = file_get_contents(dirname(__DIR__, 2).'/database/migrations/2026_09_14_000002_consolidate_generic_conversation_core.php');

        $this->assertDoesNotMatchRegularExpression(
            "/constrained\(['\"](?:students|classrooms|schools|enrollments|inventory|event_tables)/i",
            $migration
        );
    }

    public static function coreFiles(): array
    {
        $base = dirname(__DIR__, 2);
        $roots = [
            $base.'/app/Models/Contact.php', $base.'/app/Models/ContactIdentity.php',
            $base.'/app/Models/ExternalReference.php', $base.'/app/Models/Conversation.php',
            $base.'/app/Models/ConversationContext.php', $base.'/app/Models/ConversationTopic.php',
            $base.'/app/Models/ConversationAssignment.php', $base.'/app/Models/SlaPolicy.php',
            $base.'/app/Models/Pipeline.php', $base.'/app/Models/PipelineStage.php',
            $base.'/app/Models/Opportunity.php', $base.'/app/Models/OpportunityActivity.php',
            $base.'/app/Domain/Conversations', $base.'/app/Services/Assignments',
            $base.'/app/Services/Automation', $base.'/app/Services/Contacts',
            $base.'/app/Services/Conversations/ConversationContextService.php',
            $base.'/app/Services/Conversations/ConversationLifecycleService.php',
            $base.'/app/Services/Conversations/ConversationApplicationService.php',
            $base.'/app/Services/Conversations/TimelineService.php',
            $base.'/app/Services/Features',
            $base.'/app/Services/Opportunities', $base.'/app/Services/Sla',
        ];
        $files = [];

        foreach ($roots as $root) {
            if (is_file($root)) {
                $files[] = [$root];

                continue;
            }

            foreach (glob($root.'/*.php') ?: [] as $file) {
                $files[] = [$file];
            }
        }

        return $files;
    }
}
