<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\provider;

use block_aiassistant\local\chat\chat_request;
use block_aiassistant\local\chat\chat_response;
use block_aiassistant\local\chat\chat_usage;
use block_aiassistant\local\chat\cancelled_exception;
use block_aiassistant\local\chat\response_event;
use block_aiassistant\local\contract\cancellation_interface;
use stdClass;

defined('MOODLE_INTERNAL') || die();

/** Anthropic Messages API adapter. */
final class anthropic_chat_adapter extends base_chat_adapter {
    public function get_provider_code(): string {
        return 'anthropic';
    }

    public function create_response(stdClass $connection, string $apikey, chat_request $request): chat_response {
        $data = $this->post_json(
            'https://api.anthropic.com/v1/messages',
            $this->headers($apikey),
            $this->payload($request)
        );
        return $this->normalise_response($data, $request);
    }

    public function stream_response(
        stdClass $connection,
        string $apikey,
        chat_request $request,
        cancellation_interface $cancellation
    ): \Traversable {
        $sequence = 0;
        $requestid = '';
        $finishreason = 'other';
        $terminal = false;
        try {
            $payload = $this->payload($request);
            $payload['stream'] = true;
            foreach ($this->post_sse(
                'https://api.anthropic.com/v1/messages',
                $this->headers($apikey),
                $payload,
                $cancellation
            ) as $event) {
                $type = (string) ($event['type'] ?? '');
                if ($type === 'message_start') {
                    $requestid = (string) ($event['message']['id'] ?? '');
                    yield new response_event('response.started', $sequence++, [
                        'providerrequestid' => $requestid,
                    ]);
                    $usage = is_array($event['message']['usage'] ?? null) ? $event['message']['usage'] : [];
                    if ($usage) {
                        yield new response_event('usage.updated', $sequence++, $this->usage_payload($usage));
                    }
                } else if ($type === 'content_block_delta'
                        && ($event['delta']['type'] ?? '') === 'text_delta') {
                    yield new response_event('text.delta', $sequence++, [
                        'text' => (string) ($event['delta']['text'] ?? ''),
                    ]);
                } else if ($type === 'message_delta') {
                    $finishreason = $this->finish_reason($event['delta']['stop_reason'] ?? null);
                    $usage = is_array($event['usage'] ?? null) ? $event['usage'] : [];
                    if ($usage) {
                        yield new response_event('usage.updated', $sequence++, $this->usage_payload($usage));
                    }
                } else if ($type === 'message_stop') {
                    yield new response_event('response.completed', $sequence++, [
                        'providerrequestid' => $requestid,
                        'finishreason' => $finishreason,
                    ]);
                    $terminal = true;
                } else if ($type === 'error') {
                    yield new response_event('response.failed', $sequence++, ['errorcode' => 'provider_failed']);
                    return;
                }
            }
            if (!$terminal) {
                yield new response_event('response.failed', $sequence, ['errorcode' => 'unexpected_end']);
            }
        } catch (cancelled_exception $exception) {
            yield new response_event('response.cancelled', $sequence);
        } catch (remote_exception $exception) {
            yield new response_event('response.failed', $sequence, ['errorcode' => $exception->errorcategory]);
        }
    }

    /** @return array<string, string> */
    private function headers(string $apikey): array {
        return ['x-api-key' => $apikey, 'anthropic-version' => '2023-06-01'];
    }

    /** @return array<string, mixed> */
    private function payload(chat_request $request): array {
        $payload = [
            'model' => $request->model,
            'max_tokens' => $request->maxoutputtokens ?? 4096,
            'messages' => array_map(static fn($message): array => [
                'role' => $message->role,
                'content' => [['type' => 'text', 'text' => $message->text]],
            ], $request->messages),
        ];
        if ($request->instructions !== '') {
            $payload['system'] = $request->instructions;
        }
        return $payload;
    }

    private function normalise_response(array $data, chat_request $request): chat_response {
        $text = '';
        foreach ($data['content'] ?? [] as $content) {
            if (is_array($content) && ($content['type'] ?? '') === 'text') {
                $text .= (string) ($content['text'] ?? '');
            }
        }
        if ($text === '') {
            throw new remote_exception('invalid_response');
        }
        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        return new chat_response(
            (string) ($data['id'] ?? ''),
            (string) ($data['model'] ?? $request->model),
            $text,
            $this->finish_reason($data['stop_reason'] ?? null),
            new chat_usage(
                (int) ($usage['input_tokens'] ?? 0)
                    + (int) ($usage['cache_creation_input_tokens'] ?? 0)
                    + (int) ($usage['cache_read_input_tokens'] ?? 0),
                (int) ($usage['output_tokens'] ?? 0),
                (int) ($usage['cache_read_input_tokens'] ?? 0),
                (int) ($usage['output_tokens_details']['thinking_tokens'] ?? 0),
                array_filter($usage, static fn($value): bool => is_scalar($value) || $value === null)
            )
        );
    }

    /** @return array{inputtokens: int, outputtokens: int, cachedtokens: int, reasoningtokens: int} */
    private function usage_payload(array $usage): array {
        return [
            'inputtokens' => (int) ($usage['input_tokens'] ?? 0)
                + (int) ($usage['cache_creation_input_tokens'] ?? 0)
                + (int) ($usage['cache_read_input_tokens'] ?? 0),
            'outputtokens' => (int) ($usage['output_tokens'] ?? 0),
            'cachedtokens' => (int) ($usage['cache_read_input_tokens'] ?? 0),
            'reasoningtokens' => (int) ($usage['output_tokens_details']['thinking_tokens'] ?? 0),
        ];
    }
}
