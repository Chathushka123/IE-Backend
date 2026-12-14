<?php

namespace Tests\Unit\Support\TimeStudy;

use App\Support\TimeStudy\StudyTypes;
use PHPUnit\Framework\TestCase;

class StudyTypesTest extends TestCase
{
    public function testConditionIdsAreUniqueAndTheFirstTwoKeepTheirMeaning(): void
    {
        $ids = array_filter(array_column(StudyTypes::CATEGORIES + StudyTypes::TYPES, 'id'));

        $this->assertSame(count($ids), count(array_unique($ids)));
        $this->assertSame('Interview & Training', StudyTypes::conditionLabels()[1]);
        $this->assertSame('Production Floor', StudyTypes::conditionLabels()[2]);
    }

    public function testEveryTypeBelongsToAKnownCategory(): void
    {
        foreach (StudyTypes::TYPES as $definition) {
            $this->assertArrayHasKey($definition['category'], StudyTypes::CATEGORIES);
        }
    }

    public function testACategoryCoversItsTypesButNotARetiredOne(): void
    {
        $this->assertSame(['tc_interview', 'tc_operation', 'tc_transfer'], StudyTypes::covered([1]));
        $this->assertSame(['qco_capacity_study', 'skill_dev_capacity_study'], StudyTypes::covered([3]));
        $this->assertSame(['yamazumi_study'], StudyTypes::covered([9]));
        $this->assertSame(StudyTypes::selectable(), StudyTypes::covered([]));
        $this->assertNotContains('interview_training', StudyTypes::selectable());
    }

    public function testAnUnknownTypeSatisfiesNoConditionAndNoRule(): void
    {
        foreach ([null, '', 'production_floor'] as $type) {
            $this->assertSame([], StudyTypes::matchIds($type));
            $this->assertFalse(StudyTypes::requiresStyle($type));
            $this->assertFalse(StudyTypes::countsInMatrix($type));
        }
    }
}
