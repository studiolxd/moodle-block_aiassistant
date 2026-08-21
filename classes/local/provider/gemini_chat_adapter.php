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

/** Google Gemini generateContent adapter. */
final class gemini_chat_adapter extends base_chat_adapter {
    public function get_provider_code(): string {
        return 'gemini';
    }

    public function create_response(stdClass $connection, string $apikey, chat_request $request): chat_response {
        $data = $this->post_json(
            $this->url($request, false),
            ['x-goog-api-key' => $apikey],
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
        $started = false;
        $requestid = '';
        $terminal = false;
        try {
            foreach ($this->post_sse(
                $this->url($request, true),
                ['x-goog-api-key' => $apikey],
                $this->payload($request),
                $cancellation
            ) as $chunk) {
                if (!empty($chunk['promptFeedback']['blockReason'])) {
                    yield new response_event('response.failed', $sequence++, ['errorcode' => 'content_filter']);
                    return;
                }
                $candidate = is_array($chunk['candidates'][0] ?? null) ? $chunk['candidates'][0] : [];
                if (!$started) {
                    $started = true;
                    $requestid = (string) ($chunk['responseId'] ?? '');
                    yield new response_event('response.started', $sequence++, [
                        'providerrequestid' => $requestid,
                    ]);
                }
                foreach ($candidate['content']['parts'] ?? [] as $part) {
                    if (is_array($part) && isset($part['text']) && empty($part['thought'])) {
                        yield new response_event('text.delta', $sequence++, ['text' => (string) $part['text']]);
                    }
                }
                $usage = is_array($chunk['usageMetadata'] ?? null) ? $chunk['usageMetadata'] : [];
                if ($usage) {
                    yield new response_event('usage.updated', $sequence++, $this->usage_payload($usage));
                }
                if (!empty($candidate['finishReason'])) {
                    yield new response_event('response.completed', $sequence++, [
                        'providerrequestid' => $requestid,
                        'finishreason' => $this->finish_reason((string) $candidate['finishReason']),
                    ]);
                    $terminal = true;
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

    /** @return array<string, mixed> */
    private function payload(chat_request $request): array {
        $payload = ['contents' => array_map(static fn($message): array => [
            'role' => $message->role === 'assistant' ? 'model' : 'user',
            'parts' => [['text' => $message->text]],
        ], $request->messages)];
        if ($request->instructions !== '') {
            $payload['systemInstruction'] = ['parts' => [['text' => $request->instructions]]];
        }
        if ($request->maxoutputtokens !== null) {
            $payload['generationConfig'] = ['maxOutputTokens' => $request->maxoutputtokens];
        }
        return $payload;
    }

    private function url(chat_request $request, bool $stream): string {
        return 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($request->model)
            . ($stream ? ':streamGenerateContent?alt=sse' : ':generateContent');
    }

    private function normalise_response(array $data, chat_request $request): chat_response {
        $candidate = $data['candidates'][0] ?? null;
        $text = '';
        if (is_array($candidate)) {
            foreach ($candidate['content']['parts'] ?? [] as $part) {
                if (is_array($part) && isset($part['text']) && empty($part['thought'])) {
                    $text .= (string) $part['text'];
                }
            }
        }
        if ($text === '') {
            throw new remote_exception('invalid_response');
        }
        $usage = is_array($data['usageMetadata'] ?? null) ? $data['usageMetadata'] : [];
        return new chat_response(
            (string) ($data['responseId'] ?? ''),
            (string) ($data['modelVersion'] ?? $request->model),
            $text,
            $this->finish_reason($candidate['finishReason'] ?? null),
            new chat_usage(
                (int) ($usage['promptTokenCount'] ?? 0),
                (int) ($usage['candidatesTokenCount'] ?? 0)
                    + (int) ($usage['thoughtsTokenCount'] ?? 0),
                (int) ($usage['cachedContentTokenCount'] ?? 0),
                (int) ($usage['thoughtsTokenCount'] ?? 0),
                array_filter($usage, static fn($value): bool => is_scalar($value) || $value === null)
            )
        );
    }

    /** @return array{inputtokens: int, outputtokens: int, cachedtokens: int, reasoningtokens: int} */
    private function usage_payload(array $usage): array {
        return [
            'inputtokens' => (int) ($usage['promptTokenCount'] ?? 0),
            'outputtokens' => (int) ($usage['candidatesTokenCount'] ?? 0)
                + (int) ($usage['thoughtsTokenCount'] ?? 0),
            'cachedtokens' => (int) ($usage['cachedContentTokenCount'] ?? 0),
            'reasoningtokens' => (int) ($usage['thoughtsTokenCount'] ?? 0),
        ];
    }
}
