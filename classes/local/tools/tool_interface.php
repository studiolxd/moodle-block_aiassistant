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
 * A read-only tool the model may call, scoped to the acting user's own data.
 *
 * Implementations must resolve the user from the trusted $userid parameter
 * only. They must never accept a userid, courseid, or other scope-widening
 * identifier from $arguments, since arguments originate from the model and
 * are not trustworthy input.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface tool_interface {
    /**
     * Stable machine name sent to the provider, e.g. 'course_info'.
     */
    public function get_name(): string;

    /**
     * Natural-language description sent to the provider to guide tool selection.
     */
    public function get_description(): string;

    /**
     * Describe the arguments this tool accepts, for the provider to validate calls against.
     *
     * @return array<string, mixed> JSON schema object describing accepted arguments.
     */
    public function get_parameters_schema(): array;

    /**
     * Execute the tool for the acting user in the placement's context.
     *
     * @param context $context
     * @param int $userid
     * @param array $arguments (array<string, mixed>.) Model-supplied arguments, already
     *     validated against get_parameters_schema() shape by the caller.
     * @return array<string, mixed> JSON-serialisable result.
     */
    public function execute(context $context, int $userid, array $arguments): array;
}
