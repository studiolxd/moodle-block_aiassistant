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

/**
 * Tests for the chat orchestration service.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace block_aiassistant\local\chat;

use advanced_testcase;
use block_aiassistant\local\contract\cancellation_interface;
use block_aiassistant\local\contract\chat_provider_interface;
use block_aiassistant\local\contract\embedding_provider_interface;
use block_aiassistant\local\conversation\message_content;
use block_aiassistant\local\knowledge\indexer;
use block_aiassistant\local\knowledge\repository as knowledge_repository;
use block_aiassistant\local\knowledge\retriever;
use block_aiassistant\local\provider\chat_provider_manager;
use block_aiassistant\local\provider\embedding_provider_manager;
use block_aiassistant\local\provider\remote_exception;
use context_course;
use context_user;
use stdClass;

defined('MOODLE_INTERNAL') || die();

/**
 * Application chat service tests with an in-memory provider boundary.
 */
final class service_test extends advanced_testcase {
    /**
     * Buffered execution resolves config, persists output, and avoids duplicate calls.
     */
    public function test_execute_is_durable_and_idempotent(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        [$conversationid] = $this->create_configured_conversation();
        $provider = new test_chat_provider();
        $service = new service(providers: new chat_provider_manager(['openai' => $provider]));

        $run = $service->execute($conversationid, 'buffered-1', 'Hello provider');
        set_config('defaultchatconnection', 0, 'block_aiassistant');
        set_config('defaultchatmodel', '', 'block_aiassistant');
        $retried = $service->execute($conversationid, 'buffered-1', 'Ignored retry body');

        $this->assertSame('completed', $run->status);
        $this->assertSame((int) $run->id, (int) $retried->id);
        $this->assertSame(1, $provider->bufferedcalls);
        $this->assertSame('unit-test-key', $provider->lastapikey);
        $this->assertSame('test-chat-model', $provider->lastrequest->model);
        $this->assertSame('Use course facts only.', $provider->lastrequest->instructions);
        $this->assertSame('Hello provider', $provider->lastrequest->messages[0]->text);
        $message = $DB->get_record('block_aiassistant_msg', ['id' => $run->responsemessageid], '*', MUST_EXIST);
        $this->assertSame('Provider answer', message_content::get_text($message->contentjson));
        $this->assertSame(1, $DB->count_records('block_aiassistant_usage', ['runid' => $run->id]));
    }

    /**
     * Streaming events are persisted before exposure and retries cannot call twice.
     */
    public function test_stream_persists_events_and_claims_run_once(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        [$conversationid] = $this->create_configured_conversation();
        $provider = new test_chat_provider();
        $service = new service(providers: new chat_provider_manager(['openai' => $provider]));

        $execution = $service->stream($conversationid, 'stream-service-1', 'Stream this');
        $events = iterator_to_array($execution->events, false);
        $run = $DB->get_record('block_aiassistant_run', ['id' => $execution->run->id], '*', MUST_EXIST);
        $message = $DB->get_record('block_aiassistant_msg', ['id' => $run->responsemessageid], '*', MUST_EXIST);

        $this->assertTrue($execution->claimed);
        $this->assertSame(1, $provider->streamcalls);
        $this->assertSame(
            ['response.started', 'text.delta', 'usage.updated', 'response.completed'],
            array_map(static fn(response_event $event): string => $event->type, $events)
        );
        $this->assertSame('completed', $run->status);
        $this->assertSame('Streamed answer', message_content::get_text($message->contentjson));

        $retry = $service->stream($conversationid, 'stream-service-1', 'Ignored retry body');
        $this->assertFalse($retry->claimed);
        $this->assertSame([], iterator_to_array($retry->events, false));
        $this->assertSame(1, $provider->streamcalls);
    }

    /**
     * Provider errors become safe terminal runs without leaking remote details.
     */
    public function test_provider_failure_is_sanitised(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        [$conversationid] = $this->create_configured_conversation();
        $provider = new test_chat_provider(true);
        $service = new service(providers: new chat_provider_manager(['openai' => $provider]));

        $run = $service->execute($conversationid, 'failed-service-1', 'Fail safely');
        $message = $DB->get_record('block_aiassistant_msg', ['id' => $run->responsemessageid], '*', MUST_EXIST);

        $this->assertSame('failed', $run->status);
        $this->assertSame('transport', $run->errorcode);
        $this->assertNull($run->errormessage);
        $this->assertSame('failed', $message->status);
    }

    /**
     * A rate limit blocks a genuinely new request but never an idempotent retry.
     */
    public function test_rate_limit_blocks_new_requests_not_retries(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('ratelimitwindow', 600, 'block_aiassistant');
        set_config('ratelimitrequests', 1, 'block_aiassistant');
        [$conversationid] = $this->create_configured_conversation();
        $provider = new test_chat_provider();
        $service = new service(providers: new chat_provider_manager(['openai' => $provider]));

        $first = $service->execute($conversationid, 'limited-1', 'Hello provider');
        $this->assertSame('completed', $first->status);

        $retry = $service->execute($conversationid, 'limited-1', 'Ignored retry body');
        $this->assertSame((int) $first->id, (int) $retry->id);

        $this->expectException(\moodle_exception::class);
        $service->execute($conversationid, 'limited-2', 'This should be blocked');
    }

    /**
     * A tool call round trips through the buffered path and lands in the final answer.
     */
    public function test_execute_runs_a_tool_round_before_answering(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        [$conversationid] = $this->create_configured_conversation_with_tools();
        $provider = new test_tool_calling_provider();
        $service = new service(providers: new chat_provider_manager(['openai' => $provider]));

        $run = $service->execute($conversationid, 'tool-execute-1', 'How am I doing?');

        $this->assertSame('completed', $run->status);
        $this->assertSame(2, $provider->bufferedcalls);
        $message = $DB->get_record('block_aiassistant_msg', ['id' => $run->responsemessageid], '*', MUST_EXIST);
        $this->assertSame('You are 0% done, keep going.', message_content::get_text($message->contentjson));
        $toolcall = $DB->get_record('block_aiassistant_toolcall', ['runid' => $run->id], '*', MUST_EXIST);
        $this->assertSame('succeeded', $toolcall->status);
        $this->assertSame('course_progress', $toolcall->toolname);
        $secondrequest = $provider->requests[1];
        $this->assertSame('tool', $secondrequest->messages[2]->role);
        $this->assertSame('call_progress_1', $secondrequest->messages[2]->toolcallid);
    }

    /**
     * A tool call round trips through the streaming path with real turn-by-turn events.
     */
    public function test_stream_runs_a_tool_round_before_answering(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        [$conversationid] = $this->create_configured_conversation_with_tools();
        $provider = new test_tool_calling_provider();
        $service = new service(providers: new chat_provider_manager(['openai' => $provider]));

        $execution = $service->stream($conversationid, 'tool-stream-1', 'How am I doing?');
        $events = iterator_to_array($execution->events, false);

        $this->assertSame(2, $provider->streamcalls);
        $this->assertSame(
            ['response.started', 'tool_call.requested', 'response.started', 'text.delta', 'usage.updated', 'response.completed'],
            array_map(static fn(response_event $event): string => $event->type, $events)
        );
        $run = $DB->get_record('block_aiassistant_run', ['id' => $execution->run->id], '*', MUST_EXIST);
        $this->assertSame('completed', $run->status);
        $message = $DB->get_record('block_aiassistant_msg', ['id' => $run->responsemessageid], '*', MUST_EXIST);
        $this->assertSame('You are 0% done, keep going.', message_content::get_text($message->contentjson));
    }

    /**
     * Automatic context appends the current course's information to every turn's instructions.
     */
    public function test_autocontext_appends_course_information_to_instructions(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$conversationid, $connectionid, $assistantid] = $this->create_configured_conversation();
        (new \block_aiassistant\local\configuration\repository())->save_assistant_configuration($assistantid, [
            'autocontextmode' => 'value',
        ]);
        $provider = new test_chat_provider();
        $service = new service(providers: new chat_provider_manager(['openai' => $provider]));

        $service->execute($conversationid, 'autocontext-1', 'What course is this?');

        $this->assertStringContainsString('Use course facts only.', $provider->lastrequest->instructions);
        $this->assertStringContainsString('Current Moodle course context:', $provider->lastrequest->instructions);
    }

    /**
     * A ready knowledge base is offered as a search tool and its results reach the final answer.
     */
    public function test_knowledge_base_is_searchable_as_a_tool(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        [$conversationid, , $assistantid] = $this->create_configured_conversation();
        (new \block_aiassistant\local\configuration\repository())->save_assistant_configuration($assistantid, [
            'knowledgemode' => 'value',
        ]);
        $assistant = $DB->get_record('block_aiassistant_asst', ['id' => $assistantid], '*', MUST_EXIST);
        $kbase = $DB->get_record('block_aiassistant_kbase', ['scopeid' => $assistant->configscopeid], '*', MUST_EXIST);
        $context = \context::instance_by_id((int) $assistant->contextid, MUST_EXIST);

        $documenttext = 'The enrolment key for this course is "moodle-rocks".';
        $draftitemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => 'enrolment.txt',
            'mimetype' => 'text/plain',
        ], $documenttext);
        $doc = (new knowledge_repository())->upload_document(
            (int) $kbase->id,
            $context,
            $draftitemid,
            (int) $USER->id
        );
        $query = 'What is the enrolment key?';
        $embeddingmanager = new embedding_provider_manager([
            'openai' => new test_embedding_provider([
                $documenttext => [1.0, 0.0],
                $query => [1.0, 0.0],
            ]),
        ]);
        (new indexer(providers: $embeddingmanager))->process((int) $doc->currentversion);

        $chatprovider = new test_knowledge_tool_provider();
        $service = new service(
            providers: new chat_provider_manager(['openai' => $chatprovider]),
            retriever: new retriever(providers: $embeddingmanager)
        );

        $run = $service->execute($conversationid, 'knowledge-1', $query);

        $this->assertSame('completed', $run->status);
        $message = $DB->get_record('block_aiassistant_msg', ['id' => $run->responsemessageid], '*', MUST_EXIST);
        $this->assertSame('The enrolment key is moodle-rocks.', message_content::get_text($message->contentjson));
        $toolcall = $DB->get_record('block_aiassistant_toolcall', ['runid' => $run->id], '*', MUST_EXIST);
        $this->assertSame('search_knowledge_base', $toolcall->toolname);
        $this->assertSame('succeeded', $toolcall->status);
        $this->assertStringContainsString('enrolment key', json_decode($toolcall->resultjson, true)['matches'][0]['text']);
    }

    /**
     * The default "inherit" knowledge mode searches only the global knowledge base, not the assistant's own.
     */
    public function test_default_knowledgemode_searches_only_the_global_knowledge_base(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        [$conversationid, , $assistantid] = $this->create_configured_conversation();
        $assistant = $DB->get_record('block_aiassistant_asst', ['id' => $assistantid], '*', MUST_EXIST);
        $assistantkbase = $DB->get_record(
            'block_aiassistant_kbase',
            ['scopeid' => $assistant->configscopeid],
            '*',
            MUST_EXIST
        );
        $globalscope = $DB->get_record(
            'block_aiassistant_cfgscope',
            ['scopekind' => 'global', 'parentid' => null],
            '*',
            MUST_EXIST
        );
        $globalkbase = $DB->get_record('block_aiassistant_kbase', ['scopeid' => $globalscope->id]);
        if (!$globalkbase) {
            $now = time();
            $globalkbaseid = $DB->insert_record('block_aiassistant_kbase', (object) [
                'scopeid' => $globalscope->id,
                'kind' => 'global',
                'status' => 'active',
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
            $globalkbase = $DB->get_record('block_aiassistant_kbase', ['id' => $globalkbaseid], '*', MUST_EXIST);
        }
        $context = \context::instance_by_id((int) $assistant->contextid, MUST_EXIST);

        $globaltext = 'Global platform policy: be respectful in all conversations.';
        $assistanttext = 'This assistant-only fact should not surface under the default mode.';
        $repository = new knowledge_repository();
        $globaldoc = $repository->upload_document(
            (int) $globalkbase->id,
            \context_system::instance(),
            $this->create_text_draft('policy.txt', $globaltext),
            (int) $USER->id
        );
        $assistantdoc = $repository->upload_document(
            (int) $assistantkbase->id,
            $context,
            $this->create_text_draft('assistant-only.txt', $assistanttext),
            (int) $USER->id
        );
        $query = 'What should I know?';
        $embeddingmanager = new embedding_provider_manager([
            'openai' => new test_embedding_provider([
                $globaltext => [1.0, 0.0],
                $assistanttext => [0.0, 1.0],
                $query => [1.0, 0.0],
            ]),
        ]);
        (new indexer(providers: $embeddingmanager))->process((int) $globaldoc->currentversion);
        (new indexer(providers: $embeddingmanager))->process((int) $assistantdoc->currentversion);

        $chatprovider = new test_knowledge_tool_provider();
        $service = new service(
            providers: new chat_provider_manager(['openai' => $chatprovider]),
            retriever: new retriever(providers: $embeddingmanager)
        );
        $run = $service->execute($conversationid, 'knowledgemode-1', $query);

        $toolcall = $DB->get_record('block_aiassistant_toolcall', ['runid' => $run->id], '*', MUST_EXIST);
        $matches = json_decode($toolcall->resultjson, true)['matches'];
        $documents = array_column($matches, 'document');
        $this->assertContains('policy.txt', $documents);
        $this->assertNotContains('assistant-only.txt', $documents);
    }

    /**
     * Create a filemanager draft area containing one plain-text file.
     */
    private function create_text_draft(string $filename, string $content): int {
        global $USER;

        $draftitemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => $filename,
            'mimetype' => 'text/plain',
        ], $content);
        return $draftitemid;
    }

    /**
     * Build a conversation whose assistant has the course_progress tool enabled, owned by an
     * enrolled student on a course with completion tracking on.
     *
     * @return array{0: int, 1: int}
     */
    private function create_configured_conversation_with_tools(): array {
        global $DB;

        set_config('enablecompletion', 1);
        [$conversationid, $connectionid, $assistantid] = $this->create_configured_conversation();
        (new \block_aiassistant\local\configuration\repository())->save_assistant_configuration($assistantid, [
            'toolsmode' => 'value',
            'tools' => ['course_progress'],
        ]);
        $conversation = $DB->get_record('block_aiassistant_conv', ['id' => $conversationid], '*', MUST_EXIST);
        $blockcontext = \context::instance_by_id((int) $conversation->contextid);
        $coursecontext = $blockcontext->get_course_context(false);
        $course = $DB->get_record('course', ['id' => $coursecontext->instanceid], '*', MUST_EXIST);
        $DB->set_field('course', 'enablecompletion', 1, ['id' => $course->id]);
        $course->enablecompletion = 1;
        $generator = $this->getDataGenerator();
        $generator->create_module('page', [
            'course' => $course->id,
            'name' => 'Tracked page',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);
        $DB->update_record('block_aiassistant_conv', (object) [
            'id' => $conversationid,
            'userid' => $student->id,
        ]);
        return [$conversationid, $connectionid];
    }

    /**
     * Build a fully configured course, assistant, OpenAI connection/model, and conversation.
     *
     * @return array{0: int, 1: int, 2: int} Conversation id, connection id, assistant id.
     */
    private function create_configured_conversation(): array {
        global $DB;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $context = context_course::instance($course->id);
        $block = $generator->create_block('aiassistant', ['parentcontextid' => $context->id]);
        $assistantid = (new \block_aiassistant\local\assistant\repository())->create($context, [
            'name' => 'Service test assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $placementid = (new \block_aiassistant\local\placement\repository())->save(
            (int) $block->id,
            $assistantid
        );
        $connections = new \block_aiassistant\local\connection\repository();
        $connectionid = $connections->create([
            'name' => 'Service test OpenAI',
            'providercode' => 'openai',
            'enabled' => 1,
            'endpoint' => '',
            'organization' => '',
            'project' => '',
            'region' => '',
            'apikey' => 'unit-test-key',
        ]);
        $now = time();
        $DB->insert_record('block_aiassistant_model', (object) [
            'connectionid' => $connectionid,
            'modelcode' => 'test-chat-model',
            'displayname' => 'Test chat model',
            'enabled' => 1,
            'capabilitiesjson' => '{}',
            'metadatajson' => null,
            'source' => 'manual',
            'fetchedat' => $now,
            'expiresat' => null,
        ]);
        set_config('defaultchatconnection', $connectionid, 'block_aiassistant');
        set_config('defaultchatmodel', 'test-chat-model', 'block_aiassistant');
        set_config('defaultinstructions', 'Use course facts only.', 'block_aiassistant');
        return [
            (int) (new \block_aiassistant\local\conversation\repository())->create($placementid)->id,
            $connectionid,
            $assistantid,
        ];
    }
}

/**
 * Deterministic provider double used only at the contract boundary.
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

/**
 * Provider double that requests one tool call, then answers using its result.
 */
final class test_tool_calling_provider implements chat_provider_interface {
    /** @var int Number of buffered create_response() calls made. */
    public int $bufferedcalls = 0;
    /** @var int Number of stream_response() calls made. */
    public int $streamcalls = 0;
    /** @var chat_request[] */
    public array $requests = [];

    /**
     * Return this adapter's provider code.
     */
    public function get_provider_code(): string {
        return 'openai';
    }

    /**
     * Generate a buffered chat response.
     */
    public function create_response(stdClass $connection, string $apikey, chat_request $request): chat_response {
        $this->bufferedcalls++;
        $this->requests[] = $request;
        if ($this->bufferedcalls === 1) {
            return new chat_response(
                'remote-tool-1',
                $request->model,
                '',
                'tool_call',
                new chat_usage(4, 0, 0, 0, []),
                [new chat_tool_call('call_progress_1', 'course_progress', [])]
            );
        }
        return new chat_response(
            'remote-tool-2',
            $request->model,
            'You are 0% done, keep going.',
            'stop',
            new chat_usage(6, 3, 0, 0, [])
        );
    }

    /**
     * Stream a chat response as normalised, ordered provider events.
     */
    public function stream_response(
        stdClass $connection,
        string $apikey,
        chat_request $request,
        cancellation_interface $cancellation
    ): \Traversable {
        $this->streamcalls++;
        $this->requests[] = $request;
        if ($this->streamcalls === 1) {
            yield new response_event('response.started', 0, ['providerrequestid' => 'remote-tool-stream-1']);
            yield new response_event('tool_call.requested', 1, [
                'toolcalls' => [['id' => 'call_progress_1', 'name' => 'course_progress', 'arguments' => []]],
            ]);
            return;
        }
        yield new response_event('response.started', 0, ['providerrequestid' => 'remote-tool-stream-2']);
        yield new response_event('text.delta', 1, ['text' => 'You are 0% done, keep going.']);
        yield new response_event('usage.updated', 2, ['inputtokens' => 6, 'outputtokens' => 3]);
        yield new response_event('response.completed', 3, [
            'providerrequestid' => 'remote-tool-stream-2',
            'finishreason' => 'stop',
        ]);
    }
}

/**
 * Provider double that requests the knowledge base search tool, then answers using its result.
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

/**
 * Deterministic embedding double keyed by exact input text.
 */
final class test_embedding_provider implements embedding_provider_interface {
    /**
     * Fake embedding provider returning a fixed vector for each known input text.
     *
     * @param array $vectorsbytext (array<string, float[]>.)
     */
    public function __construct(/** @var array Fixed embedding vector to return for each known input text. */
        private array $vectorsbytext
    ) {
    }

    /**
     * Return this adapter's provider code.
     */
    public function get_provider_code(): string {
        return 'openai';
    }

    /**
     * Generate embedding vectors for the given texts.
     */
    public function embed(stdClass $connection, string $apikey, string $model, array $texts): array {
        $vectors = array_map(fn(string $text): array => $this->vectorsbytext[$text]
            ?? throw new \coding_exception('Unexpected embedding input: ' . $text), $texts);
        return ['vectors' => $vectors, 'dimension' => count(reset($vectors))];
    }
}
