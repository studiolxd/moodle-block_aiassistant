<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\tools;

use context;
use grade_grade;
use grade_item;

defined('MOODLE_INTERNAL') || die();

/** The user's own grades in the current course. */
final class grades_tool extends course_scoped_tool {
    public function get_name(): string {
        return 'course_grades';
    }

    public function get_description(): string {
        return 'Get the user\'s own overall course grade and per-activity grades in the '
            . 'current course. Only returns grades the user is allowed to see.';
    }

    public function get_parameters_schema(): array {
        return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
    }

    public function execute(context $context, int $userid, array $arguments): array {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');

        $course = $this->resolve_course($context);
        if (!$course) {
            return ['available' => false, 'reason' => 'not_in_a_course'];
        }
        if (!has_capability('moodle/grade:view', $context, $userid)
                || !grade_get_setting((int) $course->id, 'report_user_showgrades', true)) {
            return ['available' => false, 'reason' => 'grades_hidden'];
        }

        $items = [];
        foreach (grade_item::fetch_all(['courseid' => (int) $course->id]) as $item) {
            if ($item->hidden && !has_capability('moodle/grade:viewhidden', $context)) {
                continue;
            }
            $grade = grade_grade::fetch(['itemid' => $item->id, 'userid' => $userid]);
            if (!$grade || $grade->is_hidden()) {
                continue;
            }
            $items[] = [
                'name' => $item->itemtype === 'course'
                    ? get_string('coursetotal', 'grades')
                    : $item->get_name(),
                'grade' => $grade->str_grade ?? $grade->finalgrade,
                'feedback' => $grade->feedback !== null ? format_text(
                    $grade->feedback,
                    $grade->feedbackformat,
                    ['context' => $context]
                ) : null,
            ];
        }
        return ['available' => true, 'grades' => $items];
    }
}
