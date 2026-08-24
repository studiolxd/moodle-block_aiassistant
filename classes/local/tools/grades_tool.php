<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace block_aiassistant\local\tools;

use context;
use grade_grade;
use grade_item;

/**
 * The user's own grades in the current course.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class grades_tool extends course_scoped_tool {
    /**
     * Return the tool's stable machine name sent to the provider.
     */
    public function get_name(): string {
        return 'course_grades';
    }

    /**
     * Return the tool's natural-language description guiding provider tool selection.
     */
    public function get_description(): string {
        return 'Get the user\'s own overall course grade and per-activity grades in the '
            . 'current course. Only returns grades the user is allowed to see.';
    }

    /**
     * Return the JSON schema describing this tool's accepted arguments.
     */
    public function get_parameters_schema(): array {
        return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
    }

    /**
     * Return the acting user's own grades for the course.
     * @param context $context
     * @param int $userid
     * @param array $arguments
     */
    public function execute(context $context, int $userid, array $arguments): array {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');

        $course = $this->resolve_course($context);
        if (!$course) {
            return ['available' => false, 'reason' => 'not_in_a_course'];
        }
        if (
            !has_capability('moodle/grade:view', $context, $userid)
                || !grade_get_setting((int) $course->id, 'report_user_showgrades', true)
        ) {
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
