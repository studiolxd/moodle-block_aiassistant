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

/** OpenAI Responses API adapter. */
final class openai_chat_adapter extends base_chat_adapter {
    public function get_provider_code(): string {
        return 'openai';
    }

    public function create_response(stdClass $connection, string $apikey, chat_request $request): chat_response {
        $data = $this->post_json(
            'https://api.openai.com/v1/responses',
            $this->headers($connection, $apikey),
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
        $terminal = false;
        try {
            $payload = $this->payload($request);
            $payload['stream'] = true;
            foreach ($this->post_sse(
                'https://api.openai.com/v1/responses',
                $this->headers($connection, $apikey),
                $payload,
                $cancellation
            ) as $event) {
                $type = (string) ($event['type'] ?? '');
                if ($type === 'response.created') {
                    yield new response_event('response.started', $sequence++, [
                        'providerrequestid' => (string) ($event['response']['id'] ?? ''),
                    ]);
                } else if ($type === 'response.output_text.delta' && isset($event['delta'])) {
                    yield new response_event('text.delta', $sequence++, ['text' => (string) $event['delta']]);
                } else if (in_array($type, ['response.completed', 'response.incomplete'], true)) {
                    $response = is_array($event['response'] ?? null) ? $event['response'] : [];
                    $usage = is_array($response['usage'] ?? null) ? $response['usage'] : [];
                    yield new response_event('usage.updated', $sequence++, $this->usage_payload($usage));
                    yield new response_event('response.completed', $sequence++, [
                        'providerrequestid' => (string) ($response['id'] ?? ''),
                        'finishreason' => $this->finish_reason($response['incomplete_details']['reason'] ?? 'stop'),
                    ]);
                    $terminal = true;
                } else if (in_array($type, ['response.failed', 'error'], true)) {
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
    private function headers(stdClass $connection, string $apikey): array {
        $headers = ['Authorization' => 'Bearer ' . $apikey];
        $options = json_decode((string) $connection->nonsecretjson, true) ?: [];
        if (!empty($options['organization'])) {
            $headers['OpenAI-Organization'] = (string) $options['organization'];
        }
        if (!empty($options['project'])) {
            $headers['OpenAI-Project'] = (string) $options['project'];
        }
        return $headers;
    }

    /** @return array<string, mixed> */
    private function payload(chat_request $request): array {
        $payload = [
            'model' => $request->model,
            'store' => false,
            'input' => array_map(static fn($message): array => [
                'type' => 'message',
                'role' => $message->role,
                // Use the Responses API easy-message form for replayed conversation history.
                // input_text is an input content part and must not be used for assistant output.
                'content' => $message->text,
            ], $request->messages),
        ];
        if ($request->instructions !== '') {
            $payload['instructions'] = $request->instructions;
        }
        if ($request->maxoutputtokens !== null) {
            $payload['max_output_tokens'] = $request->maxoutputtokens;
        }
        return $payload;
    }

    private function normalise_response(array $data, chat_request $request): chat_response {
        $text = '';
        foreach ($data['output'] ?? [] as $item) {
            if (!is_array($item) || ($item['type'] ?? '') !== 'message') {
                continue;
            }
            foreach ($item['content'] ?? [] as $content) {
                if (is_array($content) && ($content['type'] ?? '') === 'output_text') {
                    $text .= (string) ($content['text'] ?? '');
                }
            }
        }
        if ($text === '') {
            throw new remote_exception('invalid_response');
        }
        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $normalisedusage = $this->usage_payload($usage);
        return new chat_response(
            (string) ($data['id'] ?? ''),
            (string) ($data['model'] ?? $request->model),
            $text,
            $this->finish_reason($data['incomplete_details']['reason'] ?? 'stop'),
            new chat_usage(
                $normalisedusage['inputtokens'],
                $normalisedusage['outputtokens'],
                $normalisedusage['cachedtokens'],
                $normalisedusage['reasoningtokens'],
                $this->scalar_usage($usage)
            )
        );
    }

    /** @return array{inputtokens: int, outputtokens: int, cachedtokens: int, reasoningtokens: int} */
    private function usage_payload(array $usage): array {
        return [
            'inputtokens' => (int) ($usage['input_tokens'] ?? 0),
            'outputtokens' => (int) ($usage['output_tokens'] ?? 0),
            'cachedtokens' => (int) ($usage['input_tokens_details']['cached_tokens'] ?? 0),
            'reasoningtokens' => (int) ($usage['output_tokens_details']['reasoning_tokens'] ?? 0),
        ];
    }

    /** @return array<string, int|float|string|bool|null> */
    private function scalar_usage(array $usage): array {
        return array_filter($usage, static fn($value): bool => is_scalar($value) || $value === null);
    }
}
