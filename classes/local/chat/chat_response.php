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
 * Completed normalised response.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class chat_response {
    /**
     * Create a completed normalised response, rejecting an empty answer with no tool calls.
     *
     * @param string $providerrequestid
     * @param string $model
     * @param string $text
     * @param string $finishreason
     * @param chat_usage $usage
     * @param chat_tool_call[] $toolcalls Present when the provider wants to call tools.
     */
    public function __construct(
        /** @var string The provider's own identifier for this response. */
        public string $providerrequestid,
        /** @var string The model that actually produced the response. */
        public string $model,
        /** @var string The response text. */
        public string $text,
        /** @var string Why generation stopped. */
        public string $finishreason,
        /** @var chat_usage Normalised token accounting for this response. */
        public chat_usage $usage,
        /** @var array Present when the provider wants to call tools. */
        public array $toolcalls = []
    ) {
        if ($text === '' && !$toolcalls) {
            throw new \InvalidArgumentException('empty_chat_response');
        }
        foreach ($toolcalls as $toolcall) {
            if (!$toolcall instanceof chat_tool_call) {
                throw new \InvalidArgumentException('invalid_chat_tool_call');
            }
        }
    }
}
