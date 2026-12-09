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

namespace block_aiassistant\external;

use advanced_testcase;
use block_aiassistant\local\chat\response_event;
use block_aiassistant\local\conversation\repository as conversation_repository;
use block_aiassistant\local\conversation\run_repository;
use context_course;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\external\get_conversation_state::class)]
/**
 * Conversation state external API tests.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\external\get_conversation_state
 */
final class get_conversation_state_test extends advanced_testcase {
    /**
     * The API returns only the current user's navigation and completed history.
     */
    public function test_returns_owned_conversation_state(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $context = context_course::instance($course->id);
        $block = $generator->create_block('aiassistant', ['parentcontextid' => $context->id]);
        $assistantid = (new \block_aiassistant\local\assistant\repository())->create($context, [
            'name' => 'History assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $placementid = (new \block_aiassistant\local\placement\repository())->save(
            (int) $block->id,
            $assistantid
        );
        $placement = $DB->get_record('block_aiassistant_place', ['id' => $placementid], '*', MUST_EXIST);
        $now = time();
        $connectionid = (int) $DB->insert_record('block_aiassistant_conn', (object) [
            'name' => 'History connection',
            'providercode' => 'openai',
            'adapterversion' => '1',
            'enabled' => 1,
            'status' => 'ready',
            'nonsecretjson' => '{}',
            'lastchecked' => $now,
            'lastcheckerror' => null,
            'createdby' => (int) $USER->id,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        $conversations = new conversation_repository();
        $conversation = $conversations->create($placementid);
        $runs = new run_repository($conversations);
        $run = $runs->start(
            (int) $conversation->id,
            'history-request-1',
            'A title-worthy first message',
            $connectionid,
            'test-model'
        );
        $runs->apply_event((int) $run->id, new response_event('response.started', 0));
        $runs->apply_event((int) $run->id, new response_event('text.delta', 1, [
            'text' => '**Answer** <script>alert(1)</script>',
        ]));
        $runs->apply_event((int) $run->id, new response_event('response.completed', 2, [
            'finishreason' => 'stop',
        ]));

        $state = get_conversation_state::execute($placement->publicid, $conversation->publicid);

        $this->assertSame($conversation->publicid, $state['selected']);
        $this->assertCount(1, $state['conversations']);
        $this->assertSame('A title-worthy first message', $state['conversations'][0]['title']);
        $this->assertSame($conversation->publicid, $state['conversations'][0]['publicid']);
        $this->assertCount(2, $state['messages']);
        $this->assertSame(['user', 'assistant'], array_column($state['messages'], 'role'));
        $this->assertSame(
            ['A title-worthy first message', '**Answer** <script>alert(1)</script>'],
            array_column($state['messages'], 'text')
        );
        $this->assertSame('', $state['messages'][0]['formattedtext']);
        $this->assertStringContainsString('<strong>Answer</strong>', $state['messages'][1]['formattedtext']);
        $this->assertStringNotContainsString('<script>', $state['messages'][1]['formattedtext']);
    }

    /**
     * A conversation that used a tool round exposes only its final visible messages.
     */
    public function test_tool_round_messages_are_hidden_and_do_not_error(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $context = context_course::instance($course->id);
        $block = $generator->create_block('aiassistant', ['parentcontextid' => $context->id]);
        $assistantid = (new \block_aiassistant\local\assistant\repository())->create($context, [
            'name' => 'Tool history assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $placementid = (new \block_aiassistant\local\placement\repository())->save((int) $block->id, $assistantid);
        $placement = $DB->get_record('block_aiassistant_place', ['id' => $placementid], '*', MUST_EXIST);
        $now = time();
        $connectionid = (int) $DB->insert_record('block_aiassistant_conn', (object) [
            'name' => 'Tool history connection',
            'providercode' => 'openai',
            'adapterversion' => '1',
            'enabled' => 1,
            'status' => 'ready',
            'nonsecretjson' => '{}',
            'lastchecked' => $now,
            'lastcheckerror' => null,
            'createdby' => (int) $USER->id,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        $conversations = new conversation_repository();
        $conversation = $conversations->create($placementid);
        $runs = new run_repository($conversations);
        $run = $runs->start(
            (int) $conversation->id,
            'history-tool-1',
            'How am I doing?',
            $connectionid,
            'test-model'
        );
        $runs->apply_event((int) $run->id, new response_event('response.started', 0));
        $runs->apply_event((int) $run->id, new response_event('tool_call.requested', 1, [
            'toolcalls' => [['id' => 'call_1', 'name' => 'course_progress', 'arguments' => []]],
        ]));
        $runs->apply_event((int) $run->id, new response_event('tool_result.received', 2, [
            'toolcallid' => 'call_1',
            'result' => ['progresspercent' => 42],
        ]));
        $runs->apply_event((int) $run->id, new response_event('text.delta', 3, ['text' => 'You are 42% done.']));
        $runs->apply_event((int) $run->id, new response_event('response.completed', 4, ['finishreason' => 'stop']));

        $state = get_conversation_state::execute($placement->publicid, $conversation->publicid);

        $this->assertCount(2, $state['messages']);
        $this->assertSame(['user', 'assistant'], array_column($state['messages'], 'role'));
        $this->assertSame(
            ['How am I doing?', 'You are 42% done.'],
            array_column($state['messages'], 'text')
        );
    }
}
