<?php

namespace App\Support\TimeStudy;

/**
 * The kinds of time study (`time_studies.time_study_type`), grouped into categories, with the rules
 * that differ between them. This is the only place those rules are defined; the frontend mirrors it in
 * src/api/ie/studyTypes.ts.
 *
 * Only the type is stored on a record. Its category is derived from here (3NF).
 *
 * ADR: every type and category also has a numeric id, so a template can scope to either through the same
 * `field` + `ref_id` condition rows as every other kind of scope. A template scoped to a category covers
 * all of its types. Ids 1 and 2 meant "Interview & Training" and "Production Floor" before there were
 * types inside them, so templates saved then keep their meaning. Append new ids; never renumber.
 */
class StudyTypes
{
    public const CATEGORIES = [
        'interview_training' => ['id' => 1, 'label' => 'Interview & Training'],
        'production_floor' => ['id' => 2, 'label' => 'Production Floor'],
        'qco_skill_dev' => ['id' => 3, 'label' => 'QCO & Skill Development'],
    ];

    /**
     * requires_style: the study is of a live order, so a style is needed.
     * counts_in_matrix: may feed skill levels (the template must allow it too).
     * establishes_smv: may be used in an Establish-SMV session.
     * team_optional: the operator may not belong to a team yet.
     * retired: kept for existing records; new studies and plans cannot use it.
     */
    public const TYPES = [
        'tc_interview' => ['id' => 4, 'category' => 'interview_training', 'label' => 'TC - Interview', 'team_optional' => true],
        'tc_operation' => ['id' => 5, 'category' => 'interview_training', 'label' => 'TC - Operation'],
        'tc_transfer' => ['id' => 6, 'category' => 'interview_training', 'label' => 'TC - Transfer'],
        'time_study' => ['id' => 7, 'category' => 'production_floor', 'label' => 'Time Study', 'requires_style' => true, 'counts_in_matrix' => true, 'establishes_smv' => true],
        'production_study' => ['id' => 8, 'category' => 'production_floor', 'label' => 'Production Study', 'requires_style' => true, 'establishes_smv' => true],
        'yamazumi_study' => ['id' => 9, 'category' => 'production_floor', 'label' => 'Yamazumi Study', 'requires_style' => true, 'establishes_smv' => true],
        'qco_capacity_study' => ['id' => 10, 'category' => 'qco_skill_dev', 'label' => 'QCO Capacity Study', 'requires_style' => true, 'establishes_smv' => true],
        'skill_dev_capacity_study' => ['id' => 11, 'category' => 'qco_skill_dev', 'label' => 'Skill Dev Capacity Study', 'requires_style' => true, 'counts_in_matrix' => true, 'establishes_smv' => true],
        // The one type there was before the training center had its own. Studies recorded as this still count.
        'interview_training' => ['id' => null, 'category' => 'interview_training', 'label' => 'Interview & Training (old)', 'counts_in_matrix' => true, 'retired' => true],
    ];

    /** @return string[] every value a stored record may hold */
    public static function values(): array
    {
        return array_keys(self::TYPES);
    }

    /** @return string[] the types a new study or plan may use */
    public static function selectable(): array
    {
        return array_values(array_filter(self::values(), fn ($type) => !self::isRetired($type)));
    }

    /** @return string[] */
    public static function requiringStyle(): array
    {
        return array_values(array_filter(self::values(), fn ($type) => self::requiresStyle($type)));
    }

    /** @return string[] */
    public static function forSmv(): array
    {
        return array_values(array_filter(self::selectable(), fn ($type) => self::flag($type, 'establishes_smv')));
    }

    /** @return string[] an imported efficiency is a skill-matrix baseline, so only types that count may hold one */
    public static function importable(): array
    {
        return array_values(array_filter(self::selectable(), fn ($type) => self::countsInMatrix($type)));
    }

    public static function label(?string $type): string
    {
        return self::TYPES[$type ?? '']['label'] ?? (string) $type;
    }

    public static function requiresStyle(?string $type): bool
    {
        return self::flag($type, 'requires_style');
    }

    public static function countsInMatrix(?string $type): bool
    {
        return self::flag($type, 'counts_in_matrix');
    }

    public static function isRetired(?string $type): bool
    {
        return self::flag($type, 'retired');
    }

    /**
     * The condition ids a study of this type satisfies: its own and its category's.
     *
     * @return int[]
     */
    public static function matchIds(?string $type): array
    {
        $definition = self::TYPES[$type ?? ''] ?? null;
        if ($definition === null) {
            return [];
        }

        return array_values(array_filter([$definition['id'], self::CATEGORIES[$definition['category']]['id']]));
    }

    /**
     * The selectable types a set of condition ids covers; all of them when there are none.
     *
     * @param int[] $conditionIds
     * @return string[]
     */
    public static function covered(array $conditionIds): array
    {
        if ($conditionIds === []) {
            return self::selectable();
        }

        return array_values(array_filter(self::selectable(), fn ($type) => array_intersect(self::matchIds($type), $conditionIds) !== []));
    }

    /** @return array<int,string> every type and category a template can name, by condition id */
    public static function conditionLabels(): array
    {
        $labels = [];
        foreach (self::CATEGORIES + self::TYPES as $definition) {
            if ($definition['id'] !== null) {
                $labels[$definition['id']] = $definition['label'];
            }
        }
        ksort($labels);

        return $labels;
    }

    public static function exists(int $id): bool
    {
        return isset(self::conditionLabels()[$id]);
    }

    public static function isCategoryId(int $id): bool
    {
        return in_array($id, array_column(self::CATEGORIES, 'id'), true);
    }

    private static function flag(?string $type, string $name): bool
    {
        return (bool) (self::TYPES[$type ?? ''][$name] ?? false);
    }
}
