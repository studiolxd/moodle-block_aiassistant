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
use stdClass;

/**
      * Shared helpers for tools that operate on the course containing the placement.
      *
      * @package    block_aiassistant
      * @copyright  2026 StudioLXD
      * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
      */
abstract class course_scoped_tool implements tool_interface {
    /**
     * Resolve the course record for the placement's context, or null outside a course.
     *
     * @param context $context
     */
    protected function resolve_course(context $context): ?stdClass {
        global $DB;

        $coursecontext = $context->get_course_context(false);
        if (!$coursecontext) {
            return null;
        }
        return $DB->get_record('course', ['id' => $coursecontext->instanceid], '*', MUST_EXIST);
    }
}
