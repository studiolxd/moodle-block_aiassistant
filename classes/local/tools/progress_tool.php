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

/**
 * The user's own completion progress in the current course.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class progress_tool extends course_scoped_tool {
    /**
     * Return the tool's stable machine name sent to the provider.
     */
    public function get_name(): string {
        return 'course_progress';
    }

    /**
     * Return the tool's natural-language description guiding provider tool selection.
     */
    public function get_description(): string {
        return 'Get the user\'s own activity completion progress in the current course, '
            . 'as a percentage and a list of incomplete activities.';
    }

    /**
     * Return the JSON schema describing this tool's accepted arguments.
     */
    public function get_parameters_schema(): array {
        return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
    }

    /**
     * Return the acting user's own course completion progress.
     * @param context $context
     * @param int $userid
     * @param array $arguments
     */
    public function execute(context $context, int $userid, array $arguments): array {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');

        $course = $this->resolve_course($context);
        if (!$course) {
            return ['available' => false, 'reason' => 'not_in_a_course'];
        }
        $completion = new \completion_info($course);
        if (!$completion->is_enabled()) {
            return ['available' => false, 'reason' => 'completion_tracking_disabled'];
        }
        $percentage = \core_completion\progress::get_course_progress_percentage($course, $userid);
        $incomplete = [];
        foreach ($completion->get_activities() as $cm) {
            $cmcompletion = $completion->get_data($cm, false, $userid);
            if ((int) $cmcompletion->completionstate === COMPLETION_INCOMPLETE) {
                $incomplete[] = $cm->get_formatted_name();
            }
        }
        return [
            'available' => true,
            'progresspercent' => $percentage === null ? null : round($percentage, 1),
            'incompleteactivities' => $incomplete,
        ];
    }
}
