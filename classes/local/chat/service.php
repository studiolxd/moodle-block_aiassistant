<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\chat;

use block_aiassistant\local\configuration\resolver;
use block_aiassistant\local\connection\repository as connection_repository;
use block_aiassistant\local\contract\cancellation_interface;
use block_aiassistant\local\contract\chat_provider_interface;
use block_aiassistant\local\conversation\message_content;
use block_aiassistant\local\conversation\repository as conversation_repository;
use block_aiassistant\local\conversation\run_repository;
use block_aiassistant\local\limits\rate_limiter;
use block_aiassistant\local\provider\chat_provider_manager;
use block_aiassistant\local\provider\remote_exception;
use context;
use moodle_exception;
use stdClass;

defined('MOODLE_INTERNAL') || die();

/** Orchestrates effective config, durable runs, credentials, and providers. */
final class service {
    public function __construct(
        private ?resolver $resolver = null,
        private ?conversation_repository $conversations = null,
        private ?run_repository $runs = null,
        private ?connection_repository $connections = null,
        private ?chat_provider_manager $providers = null,
        private ?rate_limiter $limiter = null
    ) {
        $this->resolver = $resolver ?? new resolver();
        $this->conversations = $conversations ?? new conversation_repository();
        $this->runs = $runs ?? new run_repository($this->conversations);
        $this->connections = $connections ?? new connection_repository();
        $this->providers = $providers ?? new chat_provider_manager();
        $this->limiter = $limiter ?? new rate_limiter();
    }

    /** Execute a buffered provider response and persist every normalised outcome. */
    public function execute(int $conversationid, string $clientrequestid, string $text): stdClass {
        $run = $this->prepare($conversationid, $clientrequestid, $text);
        if (!$this->runs->claim((int) $run->id)) {
            return $this->reload_run((int) $run->id);
        }

        try {
            [$provider, $connection, $apikey, $request] = $this->provider_request($run);
            $response = $provider->create_response($connection, $apikey, $request);
            $this->runs->apply_event((int) $run->id, new response_event('response.started', 0, [
                'providerrequestid' => $response->providerrequestid,
            ]));
            $this->runs->apply_event((int) $run->id, new response_event('text.delta', 1, [
                'text' => $response->text,
            ]));
            $this->runs->apply_event((int) $run->id, new response_event('usage.updated', 2, [
                'inputtokens' => $response->usage->inputtokens,
                'outputtokens' => $response->usage->outputtokens,
                'cachedtokens' => $response->usage->cachedtokens,
                'reasoningtokens' => $response->usage->reasoningtokens,
                'providerusage' => $response->usage->providerusage,
            ]));
            return $this->runs->apply_event((int) $run->id, new response_event('response.completed', 3, [
                'providerrequestid' => $response->providerrequestid,
                'finishreason' => $response->finishreason,
            ]));
        } catch (remote_exception $exception) {
            return $this->runs->apply_event((int) $run->id, new response_event('response.failed', 0, [
                'errorcode' => $exception->errorcategory,
            ]));
        } catch (\Throwable $exception) {
            $this->runs->apply_event((int) $run->id, new response_event('response.failed', 0, [
                'errorcode' => 'internal_error',
            ]));
            throw $exception;
        }
    }

    /** Start a durable streaming response. Iterating events performs the remote call. */
    public function stream(
        int $conversationid,
        string $clientrequestid,
        string $text,
        ?cancellation_interface $cancellation = null
    ): stream_execution {
        $run = $this->prepare($conversationid, $clientrequestid, $text);
        if (!$this->runs->claim((int) $run->id)) {
            return new stream_execution($this->reload_run((int) $run->id), new \ArrayIterator(), false);
        }
        $cancellation = $cancellation ?? new null_cancellation();
        try {
            [$provider, $connection, $apikey, $request] = $this->provider_request($run);
        } catch (\Throwable $exception) {
            $failure = new response_event('response.failed', 0, [
                'errorcode' => $exception instanceof remote_exception
                    ? $exception->errorcategory
                    : 'internal_error',
            ]);
            $this->runs->apply_event((int) $run->id, $failure);
            return new stream_execution(
                $this->reload_run((int) $run->id),
                new \ArrayIterator([$failure]),
                true
            );
        }
        $events = $this->persisted_stream(
            (int) $run->id,
            $provider->stream_response($connection, $apikey, $request, $cancellation)
        );
        return new stream_execution($this->reload_run((int) $run->id), $events, true);
    }

    private function prepare(int $conversationid, string $clientrequestid, string $text): stdClass {
        $conversation = $this->conversations->get_for_use($conversationid);
        $existing = $this->runs->get_by_client_request($conversationid, $clientrequestid);
        if ($existing) {
            return $existing;
        }
        $configuration = $this->resolver->resolve((int) $conversation->placementid);
        if ($configuration->chat === null || $configuration->chatdisabled) {
            throw new moodle_exception('error:chatnotconfigured', 'block_aiassistant');
        }
        $this->limiter->enforce(
            context::instance_by_id((int) $conversation->contextid, MUST_EXIST),
            (int) $conversation->userid
        );
        $snapshot = [
            'provider' => $configuration->chat->providercode,
            'connectionid' => $configuration->chat->connectionid,
            'model' => $configuration->chat->modelcode,
            'settings' => (array) $configuration->settings,
            'revisions' => $configuration->revisions,
        ];
        $run = $this->runs->start(
            $conversationid,
            $clientrequestid,
            $text,
            (int) $configuration->chat->connectionid,
            (string) $configuration->chat->modelcode,
            $snapshot
        );
        return $run;
    }

    /**
     * @return array{0: chat_provider_interface, 1: stdClass, 2: string, 3: chat_request}
     */
    private function provider_request(stdClass $run): array {
        $snapshot = json_decode($run->configsnapshot, true, 32, JSON_THROW_ON_ERROR);
        if (($snapshot['version'] ?? null) !== 1 || !is_array($snapshot['config'] ?? null)) {
            throw new \coding_exception('Invalid chat run configuration snapshot');
        }
        $config = $snapshot['config'];
        $providercode = (string) ($config['provider'] ?? '');
        $settings = is_array($config['settings'] ?? null) ? $config['settings'] : [];
        $connection = $this->connections->get((int) $run->chatconnectionid);
        if (!$connection->enabled || $connection->providercode !== $providercode) {
            throw new remote_exception('connection_unavailable');
        }
        $provider = $this->providers->get((string) $connection->providercode);
        $apikey = $this->connections->get_api_key($connection);
        $messages = [];
        foreach ($this->conversations->get_messages_for_use((int) $run->conversationid) as $message) {
            if ($message->status !== 'complete' || !in_array($message->role, ['user', 'assistant'], true)) {
                continue;
            }
            $messages[] = new chat_message($message->role, message_content::get_text($message->contentjson));
        }
        $request = new chat_request(
            (string) $run->modelcode,
            $messages,
            (string) ($settings['instructions'] ?? ''),
            isset($settings['maxoutputtokens'])
                ? (int) $settings['maxoutputtokens']
                : null,
            ['runid' => (string) $run->publicid]
        );
        return [$provider, $connection, $apikey, $request];
    }

    /** @param \Traversable<response_event> $events @return \Generator<response_event> */
    private function persisted_stream(int $runid, \Traversable $events): \Generator {
        try {
            foreach ($events as $event) {
                if (!$event instanceof response_event) {
                    throw new \coding_exception('Provider emitted an invalid chat event');
                }
                $this->runs->apply_event($runid, $event);
                yield $event;
            }
            $run = $this->reload_run($runid);
            if (!in_array($run->status, ['completed', 'cancelled', 'failed'], true)) {
                $failure = new response_event('response.failed', PHP_INT_MAX, [
                    'errorcode' => 'unexpected_end',
                ]);
                $this->runs->apply_event($runid, $failure);
                yield $failure;
            }
        } catch (\Throwable $exception) {
            $run = $this->reload_run($runid);
            if (!in_array($run->status, ['completed', 'cancelled', 'failed'], true)) {
                $failure = new response_event('response.failed', PHP_INT_MAX, [
                    'errorcode' => $exception instanceof remote_exception
                        ? $exception->errorcategory
                        : 'internal_error',
                ]);
                $this->runs->apply_event($runid, $failure);
                yield $failure;
            }
        }
    }

    private function reload_run(int $runid): stdClass {
        global $DB;

        return $DB->get_record('block_aiassistant_run', ['id' => $runid], '*', MUST_EXIST);
    }
}
