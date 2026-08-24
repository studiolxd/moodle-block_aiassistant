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
 * Immutable provider-neutral chat request.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class chat_request {
    /**
     * Create a provider-neutral chat request, rejecting an empty model or message list.
     *
     * @param string $model
     * @param chat_message[] $messages
     * @param string $instructions
     * @param ?int $maxoutputtokens
     * @param array $metadata (array<string, string|int|float|bool>.)
     * @param chat_tool[] $tools Tools the provider may call in its response.
     * @param bool $websearch Enable the provider's own native web search tool.
     */
    public function __construct(
        public string $model,
        public array $messages,
        public string $instructions = '',
        public ?int $maxoutputtokens = null,
        public array $metadata = [],
        public array $tools = [],
        public bool $websearch = false
    ) {
        if (trim($model) === '' || !$messages) {
            throw new \InvalidArgumentException('invalid_chat_request');
        }
        foreach ($messages as $message) {
            if (!$message instanceof chat_message) {
                throw new \InvalidArgumentException('invalid_chat_message');
            }
        }
        foreach ($tools as $tool) {
            if (!$tool instanceof chat_tool) {
                throw new \InvalidArgumentException('invalid_chat_tool');
            }
        }
        if ($maxoutputtokens !== null && $maxoutputtokens < 1) {
            throw new \InvalidArgumentException('invalid_max_output_tokens');
        }
    }
}
