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
use context_module;

/**
 * The user's own assignment submission status in the current course.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class submissions_tool extends course_scoped_tool {
    /**
     * Return the tool's stable machine name sent to the provider.
     */
    public function get_name(): string {
        return 'course_submissions';
    }

    /**
     * Return the tool's natural-language description guiding provider tool selection.
     */
    public function get_description(): string {
        return 'Get the user\'s own submission status (submitted, not submitted, draft, '
            . 'due date) for the assignments in the current course.';
    }

    /**
     * Return the JSON schema describing this tool's accepted arguments.
     */
    public function get_parameters_schema(): array {
        return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
    }

    /**
     * Return the acting user's own assignment submission statuses.
     * @param context $context
     * @param int $userid
     * @param array $arguments
     */
    public function execute(context $context, int $userid, array $arguments): array {
        global $CFG;

        $course = $this->resolve_course($context);
        if (!$course) {
            return ['available' => false, 'reason' => 'not_in_a_course'];
        }
        require_once($CFG->dirroot . '/mod/assign/locallib.php');

        $modinfo = get_fast_modinfo($course, $userid);
        $submissions = [];
        foreach ($modinfo->get_instances_of('assign') as $cm) {
            if (!$cm->uservisible) {
                continue;
            }
            $assigncontext = context_module::instance($cm->id);
            $assign = new \assign($assigncontext, $cm, $course);
            $duedate = (int) $assign->get_instance()->duedate;
            $submission = $assign->get_user_submission($userid, false);
            $submissions[] = [
                'name' => $cm->get_formatted_name(),
                'duedate' => $duedate > 0 ? userdate($duedate) : null,
                'status' => $submission ? $submission->status : 'new',
            ];
        }
        return ['available' => true, 'submissions' => $submissions];
    }
}
