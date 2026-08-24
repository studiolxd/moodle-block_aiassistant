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

use block_aiassistant\local\contract\cancellation_interface;
use block_aiassistant\local\contract\chat_provider_interface;
use stdClass;

/**
 * Provider double that requests the knowledge base search tool, for service_test.php.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class test_knowledge_tool_provider implements chat_provider_interface {
    /** @var int Number of buffered create_response() calls made. */
    public int $bufferedcalls = 0;

    /**
     * Return this adapter's provider code.
     */
    public function get_provider_code(): string {
        return 'openai';
    }

    /**
     * Generate a buffered chat response.
     * @param stdClass $connection
     * @param string $apikey
     * @param chat_request $request
     */
    public function create_response(stdClass $connection, string $apikey, chat_request $request): chat_response {
        $this->bufferedcalls++;
        if ($this->bufferedcalls === 1) {
            $lastuser = null;
            foreach ($request->messages as $message) {
                if ($message->role === 'user') {
                    $lastuser = $message->text;
                }
            }
            return new chat_response(
                'remote-knowledge-1',
                $request->model,
                '',
                'tool_call',
                new chat_usage(4, 0, 0, 0, []),
                [new chat_tool_call('call_kb_1', 'search_knowledge_base', ['query' => $lastuser ?? ''])]
            );
        }
        return new chat_response(
            'remote-knowledge-2',
            $request->model,
            'The enrolment key is moodle-rocks.',
            'stop',
            new chat_usage(6, 4, 0, 0, [])
        );
    }

    /**
     * Stream a chat response as normalised, ordered provider events.
     * @param stdClass $connection
     * @param string $apikey
     * @param chat_request $request
     * @param cancellation_interface $cancellation
     */
    public function stream_response(
        stdClass $connection,
        string $apikey,
        chat_request $request,
        cancellation_interface $cancellation
    ): \Traversable {
        throw new \coding_exception('not used by this test');
        yield;
    }
}
