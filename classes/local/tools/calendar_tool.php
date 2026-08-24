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
 * Upcoming calendar events visible to the user in the current course.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calendar_tool extends course_scoped_tool {
    /**
     * Return the tool's stable machine name sent to the provider.
     */
    public function get_name(): string {
        return 'calendar_events';
    }

    /**
     * Return the tool's natural-language description guiding provider tool selection.
     */
    public function get_description(): string {
        return 'List the user\'s upcoming calendar events and due dates for the current '
            . 'course over a given number of days ahead (default 14, maximum 90).';
    }

    /**
     * Return the JSON schema describing this tool's accepted arguments.
     */
    public function get_parameters_schema(): array {
        return [
            'type' => 'object',
            'properties' => [
                'daysahead' => [
                    'type' => 'integer',
                    'description' => 'How many days ahead to look, from 1 to 90.',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * Return the course's upcoming calendar events visible to the acting user.
     * @param context $context
     * @param int $userid
     * @param array $arguments
     */
    public function execute(context $context, int $userid, array $arguments): array {
        global $CFG;
        require_once($CFG->dirroot . '/calendar/lib.php');

        $course = $this->resolve_course($context);
        $daysahead = (int) ($arguments['daysahead'] ?? 14);
        $daysahead = max(1, min(90, $daysahead ?: 14));
        $now = time();
        $courses = $course ? [(int) $course->id, SITEID] : true;

        $events = calendar_get_events($now, $now + ($daysahead * DAYSECS), [$userid], false, $courses);
        $result = [];
        foreach ($events as $event) {
            $result[] = [
                'name' => format_string($event->name),
                'eventtype' => $event->eventtype,
                'timestart' => userdate($event->timestart),
            ];
        }
        return ['available' => true, 'events' => $result];
    }
}
