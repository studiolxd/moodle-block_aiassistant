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
 * One ordered event emitted by a provider stream.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class response_event {
    /** @var string[] The event types a stream may emit. */
    public const TYPES = [
        'response.started', 'text.delta', 'usage.updated', 'response.completed',
        'response.cancelled', 'response.failed', 'tool_call.requested', 'tool_result.received',
    ];

    /**
     * Create one ordered stream event, rejecting an unknown type or negative sequence.
     *
     * @param string $type
     * @param int $sequence
     * @param array $payload (array<string, mixed>.)
     */
    public function __construct(/** @var string Event type, one of self::TYPES. */
        public string $type, /** @var int Monotonic ordering of this event within the run. */
        public int $sequence, /** @var array Event-type-specific data. */
        public array $payload = []
    ) {
        if (!in_array($type, self::TYPES, true) || $sequence < 0) {
            throw new \InvalidArgumentException('invalid_response_event');
        }
    }
}
