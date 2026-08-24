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

namespace block_aiassistant\local\chat;

/**
 * A tool definition offered to the provider for one request.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class chat_tool {
    /**
     * Create a tool definition, rejecting a blank name or description.
     *
     * @param string $name
     * @param string $description
     * @param array $parameters (array<string, mixed>.) JSON schema object describing accepted arguments.
     */
    public function __construct(
        /** @var string Machine name sent to the provider. */
        public string $name,
        /** @var string Natural-language description guiding tool selection. */
        public string $description,
        /** @var array JSON schema object describing accepted arguments. */
        public array $parameters
    ) {
        if (trim($name) === '' || trim($description) === '') {
            throw new \InvalidArgumentException('invalid_chat_tool');
        }
    }
}
