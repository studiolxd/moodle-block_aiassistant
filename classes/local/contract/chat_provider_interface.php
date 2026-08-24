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

namespace block_aiassistant\local\contract;

use block_aiassistant\local\chat\chat_request;
use block_aiassistant\local\chat\chat_response;
use stdClass;

/**
 * Provider-neutral content generation contract.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface chat_provider_interface {
    /**
     * Return this adapter's provider code.
     */
    public function get_provider_code(): string;

    /**
     * Generate a buffered chat response.
     * @param stdClass $connection
     * @param string $apikey
     * @param chat_request $request
     */
    public function create_response(stdClass $connection, string $apikey, chat_request $request): chat_response;

    /**
     * Stream a chat response as normalised, ordered provider events.
     *
     * @param stdClass $connection
     * @param string $apikey
     * @param chat_request $request
     * @param cancellation_interface $cancellation
     * @return \Traversable<\block_aiassistant\local\chat\response_event>
     */
    public function stream_response(
        stdClass $connection,
        string $apikey,
        chat_request $request,
        cancellation_interface $cancellation
    ): \Traversable;
}
