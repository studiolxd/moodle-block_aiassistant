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
 * Participants of the current course the user has permission to view.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class participants_tool extends course_scoped_tool {
    /**
     * Return the tool's stable machine name sent to the provider.
     */
    public function get_name(): string {
        return 'course_participants';
    }

    /**
     * Return the tool's natural-language description guiding provider tool selection.
     */
    public function get_description(): string {
        return 'List the participants of the current course, only when the user has '
            . 'permission to view the participant list.';
    }

    /**
     * Return the JSON schema describing this tool's accepted arguments.
     */
    public function get_parameters_schema(): array {
        return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
    }

    /**
     * Return the course's enrolled participants visible to the acting user.
     * @param context $context
     * @param int $userid
     * @param array $arguments
     */
    public function execute(context $context, int $userid, array $arguments): array {
        $course = $this->resolve_course($context);
        if (!$course) {
            return ['available' => false, 'reason' => 'not_in_a_course'];
        }
        $coursecontext = $context->get_course_context(false);
        if (!has_capability('moodle/course:viewparticipants', $coursecontext, $userid)) {
            return ['available' => false, 'reason' => 'no_permission'];
        }
        $namefields = \core_user\fields::for_name()->get_sql('u')->selects;
        $participants = [];
        foreach (get_enrolled_users($coursecontext, '', 0, 'u.id' . $namefields) as $user) {
            $participants[] = fullname($user);
        }
        return ['available' => true, 'participants' => $participants];
    }
}
