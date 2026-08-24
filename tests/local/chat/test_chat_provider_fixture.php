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
use block_aiassistant\local\provider\remote_exception;
use stdClass;

/**
 * Deterministic provider double used only at the contract boundary, for service_test.php.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class test_chat_provider implements chat_provider_interface {
    /** @var int Number of buffered create_response() calls made. */
    public int $bufferedcalls = 0;
    /** @var int Number of stream_response() calls made. */
    public int $streamcalls = 0;
    /** @var string API key received by the most recent call. */
    public string $lastapikey = '';
    /** @var ?chat_request The chat_request received by the most recent call. */
    public ?chat_request $lastrequest = null;

    /**
     * Fake chat provider that always fails, to test provider-error handling.
     * @param bool $fail
     */
    public function __construct(/** @var bool Whether the next call should throw to simulate a provider failure. */
        private bool $fail = false
    ) {
    }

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
        $this->lastapikey = $apikey;
        $this->lastrequest = $request;
        if ($this->fail) {
            throw new remote_exception('transport');
        }
        return new chat_response(
            'remote-buffered-1',
            $request->model,
            'Provider answer',
            'stop',
            new chat_usage(4, 2, 1, 0, ['region' => 'test'])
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
        $this->streamcalls++;
        $this->lastapikey = $apikey;
        $this->lastrequest = $request;
        yield new response_event('response.started', 0, ['providerrequestid' => 'remote-stream-1']);
        yield new response_event('text.delta', 1, ['text' => 'Streamed answer']);
        yield new response_event('usage.updated', 2, ['inputtokens' => 3, 'outputtokens' => 2]);
        yield new response_event('response.completed', 3, [
            'providerrequestid' => 'remote-stream-1',
            'finishreason' => 'stop',
        ]);
    }
}
