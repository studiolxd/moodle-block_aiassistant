<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\chat;

use advanced_testcase;
use block_aiassistant\local\contract\cancellation_interface;
use block_aiassistant\local\contract\chat_provider_interface;
use block_aiassistant\local\conversation\message_content;
use block_aiassistant\local\provider\chat_provider_manager;
use block_aiassistant\local\provider\remote_exception;
use context_course;
use stdClass;

defined('MOODLE_INTERNAL') || die();

/** Application chat service tests with an in-memory provider boundary. */
final class service_test extends advanced_testcase {
    /** Buffered execution resolves config, persists output, and avoids duplicate calls. */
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

    /** Streaming events are persisted before exposure and retries cannot call twice. */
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

    /** Provider errors become safe terminal runs without leaking remote details. */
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

    /** A rate limit blocks a genuinely new request but never an idempotent retry. */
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

    /** @return array{0: int, 1: int} */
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
        return [(int) (new \block_aiassistant\local\conversation\repository())->create($placementid)->id, $connectionid];
    }
}

/** Deterministic provider double used only at the contract boundary. */
final class test_chat_provider implements chat_provider_interface {
    public int $bufferedcalls = 0;
    public int $streamcalls = 0;
    public string $lastapikey = '';
    public ?chat_request $lastrequest = null;

    public function __construct(private bool $fail = false) {
    }

    public function get_provider_code(): string {
        return 'openai';
    }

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
