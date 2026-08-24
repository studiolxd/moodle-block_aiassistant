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
 * General information and the accessible content structure of the current course.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_info_tool extends course_scoped_tool {
    /**
     * Return the tool's stable machine name sent to the provider.
     */
    public function get_name(): string {
        return 'course_info';
    }

    /**
     * Return the tool's natural-language description guiding provider tool selection.
     */
    public function get_description(): string {
        return 'Get the current course name, summary, and the sections and activities '
            . 'currently visible to the user.';
    }

    /**
     * Return the JSON schema describing this tool's accepted arguments.
     */
    public function get_parameters_schema(): array {
        return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
    }

    /**
     * Return the course's name, summary, and section structure.
     * @param context $context
     * @param int $userid
     * @param array $arguments
     */
    public function execute(context $context, int $userid, array $arguments): array {
        $course = $this->resolve_course($context);
        if (!$course) {
            return ['available' => false, 'reason' => 'not_in_a_course'];
        }
        $modinfo = get_fast_modinfo($course, $userid);
        $sections = [];
        foreach ($modinfo->get_section_info_all() as $section) {
            if (!$section->uservisible) {
                continue;
            }
            $activities = [];
            foreach ($modinfo->sections[$section->section] ?? [] as $cmid) {
                $cm = $modinfo->get_cm($cmid);
                if (!$cm->uservisible) {
                    continue;
                }
                $activities[] = [
                    'name' => $cm->get_formatted_name(),
                    'modtype' => $cm->modname,
                ];
            }
            $sections[] = [
                'name' => $section->name !== '' ? $section->name : get_section_name($course, $section),
                'activities' => $activities,
            ];
        }
        return [
            'available' => true,
            'fullname' => format_string($course->fullname, true, ['context' => $context]),
            'summary' => format_text($course->summary ?? '', $course->summaryformat ?? FORMAT_PLAIN, [
                'context' => $context,
            ]),
            'sections' => $sections,
        ];
    }
}
