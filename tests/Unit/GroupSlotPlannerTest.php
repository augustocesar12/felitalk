<?php

namespace Tests\Unit;

use App\Services\Scheduling\GroupSlotPlanner;
use PHPUnit\Framework\TestCase;

final class GroupSlotPlannerTest extends TestCase
{
    public function test_relationships_and_conflicts(): void
    {
        $planner = new GroupSlotPlanner;
        $a = ['customer_id' => 1, 'professional_id' => 1, 'start' => 100, 'end' => 130];
        $b = ['customer_id' => 2, 'professional_id' => 1, 'start' => 130, 'end' => 160];
        $c = ['customer_id' => 2, 'professional_id' => 2, 'start' => 100, 'end' => 130];
        $this->assertSame([[$a, $b]], $planner->combine([[$a], [$b, $c]], 'consecutive')['plans']);
        $this->assertSame([[$a, $c]], $planner->combine([[$a], [$b, $c]], 'simultaneous')['plans']);
        $this->assertCount(2, $planner->combine([[$a], [$b, $c]], 'independent')['plans']);
        $this->assertSame([], $planner->combine([[$a], [[...$c, 'customer_id' => 1]]], 'simultaneous')['plans']);
        $this->assertSame([], $planner->combine([[$a], [[...$c, 'professional_id' => 1]]], 'independent')['plans']);
    }
}
