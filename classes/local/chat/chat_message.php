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
 * Normalised message used at the provider boundary, including tool rounds.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class chat_message {
    /**
     * Create a normalised conversation message.
     *
     * @param string $role 'user' | 'assistant' | 'tool'.
     * @param string $text Visible text. Empty for an assistant turn that only requests tools.
     * @param chat_tool_call[] $toolcalls Tool calls requested by an assistant turn.
     * @param string|null $toolcallid The call this tool-role message answers.
     * @param string|null $toolname The name of the tool this tool-role message answers.
     */
    public function __construct(
        /** @var string 'user' | 'assistant' | 'tool'. */
        public string $role,
        /** @var string Visible text; empty for an assistant turn that only requests tools. */
        public string $text = '',
        /** @var array Tool calls requested by an assistant turn. */
        public array $toolcalls = [],
        /** @var ?string The call this tool-role message answers. */
        public ?string $toolcallid = null,
        /** @var ?string The name of the tool this tool-role message answers. */
        public ?string $toolname = null
    ) {
        if (!in_array($role, ['user', 'assistant', 'tool'], true)) {
            throw new \InvalidArgumentException('invalid_chat_message');
        }
        foreach ($toolcalls as $toolcall) {
            if (!$toolcall instanceof chat_tool_call) {
                throw new \InvalidArgumentException('invalid_chat_message');
            }
        }
        if ($role === 'tool') {
            if ($this->toolcallid === null || trim($text) === '') {
                throw new \InvalidArgumentException('invalid_chat_message');
            }
        } else if ($role === 'assistant') {
            if (trim($text) === '' && !$toolcalls) {
                throw new \InvalidArgumentException('invalid_chat_message');
            }
        } else if (trim($text) === '') {
            throw new \InvalidArgumentException('invalid_chat_message');
        }
    }
}
