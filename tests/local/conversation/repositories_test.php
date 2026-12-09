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

namespace block_aiassistant\local\conversation;

use advanced_testcase;
use block_aiassistant\local\chat\response_event;
use context_course;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\conversation\repository::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\conversation\run_repository::class)]
/**
 * Conversation, message, run, and usage persistence tests.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\local\conversation\repository
 * @covers \block_aiassistant\local\conversation\run_repository
 */
final class repositories_test extends advanced_testcase {
    /**
     * Conversations carry ownership, placement isolation, and configured retention.
     */
    public function test_conversation_creation_and_listing(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('conversationretentiondays', 30, 'block_aiassistant');
        [$placementid] = $this->create_placement_and_connection();
        $repository = new repository();

        $before = time();
        $conversation = $repository->create($placementid, '  My first conversation  ');

        $this->assertSame((int) $USER->id, (int) $conversation->userid);
        $this->assertSame('My first conversation', $conversation->title);
        $this->assertSame(1, (int) $conversation->nextsequence);
        $this->assertGreaterThanOrEqual($before + (30 * DAYSECS), (int) $conversation->expiresat);
        $this->assertSame([(int) $conversation->id], array_map(
            static fn($record): int => (int) $record->id,
            $repository->get_for_placement($placementid)
        ));
        $this->assertSame([], $repository->get_messages((int) $conversation->id));
        $this->assertTrue($DB->record_exists('block_aiassistant_conv', ['publicid' => $conversation->publicid]));
    }

    /**
     * A repeated client request returns the same run and never duplicates messages.
     */
    public function test_run_start_is_idempotent_and_allocates_stable_sequences(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        [$placementid, $connectionid] = $this->create_placement_and_connection();
        $conversation = (new repository())->create($placementid);
        $runs = new run_repository();

        $first = $runs->start(
            (int) $conversation->id,
            'client-request-1',
            'Hello',
            $connectionid,
            'test-chat-model',
            ['instructions' => 'Be concise', 'api_key' => 'must-not-persist']
        );
        $duplicate = $runs->start(
            (int) $conversation->id,
            'client-request-1',
            'A retry may contain a different body',
            $connectionid,
            'test-chat-model'
        );
        $second = $runs->start(
            (int) $conversation->id,
            'client-request-2',
            'Continue',
            $connectionid,
            'test-chat-model'
        );

        $this->assertSame((int) $first->id, (int) $duplicate->id);
        $this->assertNotSame((int) $first->id, (int) $second->id);
        $messages = array_values($DB->get_records(
            'block_aiassistant_msg',
            ['conversationid' => $conversation->id],
            'sequence ASC'
        ));
        $this->assertSame([1, 2, 3, 4], array_map(static fn($message): int => (int) $message->sequence, $messages));
        $this->assertSame(['user', 'assistant', 'user', 'assistant'], array_column($messages, 'role'));
        $this->assertSame(['complete', 'draft', 'complete', 'draft'], array_column($messages, 'status'));
        $this->assertSame((int) $messages[0]->id, (int) $messages[1]->parentmessageid);
        $this->assertSame(5, (int) $DB->get_field('block_aiassistant_conv', 'nextsequence', [
            'id' => $conversation->id,
        ]));
        $snapshot = json_decode($first->configsnapshot, true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $snapshot['version']);
        $this->assertSame('[redacted]', $snapshot['config']['api_key']);
        $this->assertStringNotContainsString('must-not-persist', $first->configsnapshot);
    }

    /**
     * Stream events update only drafts, persist usage, and make terminal state immutable.
     */
    public function test_stream_event_lifecycle_and_terminal_immutability(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        [$placementid, $connectionid] = $this->create_placement_and_connection();
        $conversation = (new repository())->create($placementid);
        $repository = new run_repository();
        $run = $repository->start(
            (int) $conversation->id,
            'stream-1',
            'Explain this',
            $connectionid,
            'test-chat-model'
        );

        $repository->apply_event((int) $run->id, new response_event('response.started', 0, [
            'providerrequestid' => 'remote/request 1',
        ]));
        $repository->apply_event((int) $run->id, new response_event('text.delta', 1, ['text' => 'Hello ']));
        $repository->apply_event((int) $run->id, new response_event('text.delta', 2, ['text' => 'world']));
        $repository->apply_event((int) $run->id, new response_event('usage.updated', 3, [
            'inputtokens' => 12,
            'cachedtokens' => 4,
            'reasoningtokens' => 1,
            'providerusage' => ['request_token' => 'must-not-persist', 'region' => 'eu'],
        ]));
        $repository->apply_event((int) $run->id, new response_event('usage.updated', 4, [
            'outputtokens' => 2,
            'providerusage' => ['finish_source' => 'provider'],
        ]));
        $completed = $repository->apply_event((int) $run->id, new response_event('response.completed', 5, [
            'providerrequestid' => 'remote-request-1',
            'finishreason' => 'stop',
        ]));

        $message = $DB->get_record('block_aiassistant_msg', ['id' => $run->responsemessageid], '*', MUST_EXIST);
        $usage = $DB->get_record('block_aiassistant_usage', ['runid' => $run->id], '*', MUST_EXIST);
        $this->assertSame('completed', $completed->status);
        $this->assertSame('complete', $message->status);
        $this->assertSame('Hello world', message_content::get_text($message->contentjson));
        $this->assertSame('remote-request-1', $completed->providerrequestid);
        $this->assertSame('stop', $completed->finishreason);
        $this->assertSame(12, (int) $usage->inputunits);
        $this->assertSame(2, (int) $usage->outputunits);
        $this->assertSame(4, (int) $usage->cachedunits);
        $this->assertStringNotContainsString('must-not-persist', (string) $usage->providerusagejson);
        $this->assertSame(1, $DB->count_records('block_aiassistant_usage', ['runid' => $run->id]));

        $same = $repository->apply_event((int) $run->id, new response_event('response.completed', 5));
        $this->assertSame('completed', $same->status);
        $this->expectException(\moodle_exception::class);
        $repository->apply_event((int) $run->id, new response_event('text.delta', 6, ['text' => '!']));
    }

    /**
     * A tool round persists its own messages and toolcall rows, then resumes the run.
     */
    public function test_tool_call_round_trip_persists_messages_and_resumes(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        [$placementid, $connectionid] = $this->create_placement_and_connection();
        $conversation = (new repository())->create($placementid);
        $repository = new run_repository();
        $run = $repository->start(
            (int) $conversation->id,
            'tool-round-1',
            'What is my progress?',
            $connectionid,
            'test-chat-model'
        );

        $repository->apply_event((int) $run->id, new response_event('response.started', 0));
        $waiting = $repository->apply_event((int) $run->id, new response_event('tool_call.requested', 1, [
            'toolcalls' => [
                ['id' => 'call_1', 'name' => 'course_progress', 'arguments' => []],
            ],
        ]));
        $this->assertSame('waiting_tool', $waiting->status);

        $resumed = $repository->apply_event((int) $run->id, new response_event('tool_result.received', 2, [
            'toolcallid' => 'call_1',
            'result' => ['available' => true, 'progresspercent' => 42.0],
        ]));
        $this->assertSame('running', $resumed->status);

        $completed = $repository->apply_event((int) $run->id, new response_event('text.delta', 3, ['text' => 'You are 42% done.']));
        $completed = $repository->apply_event(
            (int) $run->id,
            new response_event('response.completed', 4, ['finishreason' => 'stop'])
        );
        $this->assertSame('completed', $completed->status);

        $messages = array_values($DB->get_records(
            'block_aiassistant_msg',
            ['conversationid' => $conversation->id],
            'sequence ASC'
        ));
        $this->assertSame(['user', 'assistant', 'tool', 'assistant'], array_column($messages, 'role'));
        $this->assertSame('tool_calls', message_content::block_type($messages[1]->contentjson));
        $this->assertSame('tool_result', message_content::block_type($messages[2]->contentjson));
        $toolresult = message_content::get_tool_result($messages[2]->contentjson);
        $this->assertSame('call_1', $toolresult['toolcallid']);
        $this->assertEqualsWithDelta(42.0, $toolresult['result']['progresspercent'], 0.001);
        $this->assertSame((int) $run->responsemessageid, (int) $messages[3]->id);
        $this->assertSame('You are 42% done.', message_content::get_text($messages[3]->contentjson));

        $toolcall = $DB->get_record('block_aiassistant_toolcall', ['runid' => $run->id], '*', MUST_EXIST);
        $this->assertSame('succeeded', $toolcall->status);
        $this->assertSame('course_progress', $toolcall->toolname);
    }

    /**
     * Users cannot read or write another user's placement conversation.
     */
    public function test_conversations_are_isolated_by_owner(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        [$placementid, $connectionid, $course] = $this->create_placement_and_connection();
        $firstuser = $generator->create_user();
        $seconduser = $generator->create_user();
        $generator->enrol_user($firstuser->id, $course->id, 'student');
        $generator->enrol_user($seconduser->id, $course->id, 'student');

        $this->setUser($firstuser);
        $conversation = (new repository())->create($placementid);
        (new run_repository())->start(
            (int) $conversation->id,
            'owner-request',
            'Private question',
            $connectionid,
            'test-chat-model'
        );

        $this->setUser($seconduser);
        $this->assertSame([], (new repository())->get_for_placement($placementid));
        $this->expectException(\required_capability_exception::class);
        (new repository())->get((int) $conversation->id);
    }

    /**
     * Create a course, block placement, and assistant for conversation repository tests.
     *
     * @return array{0: int, 1: int, 2: object}
     */
    private function create_placement_and_connection(): array {
        global $DB, $USER;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $coursecontext = context_course::instance($course->id);
        $block = $generator->create_block('aiassistant', ['parentcontextid' => $coursecontext->id]);
        $assistantid = (new \block_aiassistant\local\assistant\repository())->create($coursecontext, [
            'name' => 'Test assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $placementid = (new \block_aiassistant\local\placement\repository())->save(
            (int) $block->id,
            $assistantid
        );
        $now = time();
        $connectionid = (int) $DB->insert_record('block_aiassistant_conn', (object) [
            'name' => 'Test connection',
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
        return [$placementid, $connectionid, $course];
    }
}
