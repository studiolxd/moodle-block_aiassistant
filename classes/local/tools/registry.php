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

/**
 * Registry of the built-in v1 read-only Moodle tools.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class registry {
    /** @var array<string, class-string<tool_interface>> */
    private const TOOLS = [
        'course_info' => course_info_tool::class,
        'calendar_events' => calendar_tool::class,
        'course_progress' => progress_tool::class,
        'course_grades' => grades_tool::class,
        'course_submissions' => submissions_tool::class,
        'course_participants' => participants_tool::class,
    ];

    /**
     * List the tool names offered by this plugin.
     *
     * @return string[] All known tool names, in a stable order.
     */
    public static function names(): array {
        return array_keys(self::TOOLS);
    }

    /**
     * Instantiate one tool by name.
     *
     * @param string $name
     */
    public static function get(string $name): tool_interface {
        if (!isset(self::TOOLS[$name])) {
            throw new \coding_exception('Unknown block_aiassistant tool: ' . $name);
        }
        $class = self::TOOLS[$name];
        return new $class();
    }

    /**
     * Instantiate every enabled tool, silently dropping unknown stored names.
     *
     * @param string[] $enabled
     * @return tool_interface[]
     */
    public static function resolve(array $enabled): array {
        $tools = [];
        foreach ($enabled as $name) {
            if (isset(self::TOOLS[$name])) {
                $tools[] = self::get($name);
            }
        }
        return $tools;
    }
}
