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

namespace block_aiassistant\local\provider;

use block_aiassistant\local\chat\chat_message;
use block_aiassistant\local\chat\chat_request;
use block_aiassistant\local\chat\chat_response;
use block_aiassistant\local\chat\chat_tool_call;
use block_aiassistant\local\chat\chat_usage;
use block_aiassistant\local\chat\cancelled_exception;
use block_aiassistant\local\chat\response_event;
use block_aiassistant\local\contract\cancellation_interface;
use stdClass;

/**
 * Google Gemini generateContent adapter.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class gemini_chat_adapter extends base_chat_adapter {
    /**
     * Return this adapter's provider code.
     */
    public function get_provider_code(): string {
        return 'gemini';
    }

    /**
     * Generate a buffered chat response.
     * @param stdClass $connection
     * @param string $apikey
     * @param chat_request $request
     */
    public function create_response(stdClass $connection, string $apikey, chat_request $request): chat_response {
        $data = $this->post_json(
            $this->url($request, false),
            ['x-goog-api-key' => $apikey],
            $this->payload($request)
        );
        return $this->normalise_response($data, $request);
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
        $sequence = 0;
        $started = false;
        $requestid = '';
        $terminal = false;
        $toolcalls = [];
        try {
            foreach (
                $this->post_sse(
                    $this->url($request, true),
                    ['x-goog-api-key' => $apikey],
                    $this->payload($request),
                    $cancellation
                ) as $chunk
            ) {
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
                    if (!is_array($part)) {
                        continue;
                    }
                    if (isset($part['text']) && empty($part['thought'])) {
                        yield new response_event('text.delta', $sequence++, ['text' => (string) $part['text']]);
                    } else if (is_array($part['functionCall'] ?? null)) {
                        $toolcall = $this->decode_function_call($part['functionCall'], count($toolcalls));
                        if ($toolcall !== null) {
                            $toolcalls[] = $toolcall;
                        }
                    }
                }
                $usage = is_array($chunk['usageMetadata'] ?? null) ? $chunk['usageMetadata'] : [];
                if ($usage) {
                    yield new response_event('usage.updated', $sequence++, $this->usage_payload($usage));
                }
                if (!empty($candidate['finishReason'])) {
                    if ($toolcalls) {
                        yield new response_event('tool_call.requested', $sequence, ['toolcalls' => $toolcalls]);
                    } else {
                        yield new response_event('response.completed', $sequence++, [
                            'providerrequestid' => $requestid,
                            'finishreason' => $this->finish_reason((string) $candidate['finishReason']),
                        ]);
                    }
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

    /**
     * Serialise a normalised chat request into a Gemini generateContent payload.
     *
     * @param chat_request $request
     * @return array<string, mixed>
     */
    private function payload(chat_request $request): array {
        $payload = ['contents' => array_map(fn(chat_message $message): array => [
            'role' => $message->role === 'assistant' ? 'model' : 'user',
            'parts' => $this->parts($message),
        ], $request->messages)];
        if ($request->instructions !== '') {
            $payload['systemInstruction'] = ['parts' => [['text' => $request->instructions]]];
        }
        if ($request->maxoutputtokens !== null) {
            $payload['generationConfig'] = ['maxOutputTokens' => $request->maxoutputtokens];
        }
        $tools = [];
        if ($request->tools) {
            $tools[] = ['functionDeclarations' => array_map(static fn($tool): array => [
                'name' => $tool->name,
                'description' => $tool->description,
                'parameters' => $tool->parameters,
            ], $request->tools)];
        }
        if ($request->websearch) {
            $tools[] = ['googleSearch' => new \stdClass()];
        }
        if ($tools) {
            $payload['tools'] = $tools;
        }
        return $payload;
    }

    /**
     * Convert one normalised message into Gemini content parts.
     *
     * @param chat_message $message
     * @return array<int, array<string, mixed>>
     */
    private function parts(chat_message $message): array {
        if ($message->role === 'tool') {
            return [['functionResponse' => [
                'id' => $message->toolcallid,
                'name' => $message->toolname ?? '',
                'response' => json_decode($message->text, true) ?? ['result' => $message->text],
            ]]];
        }
        if ($message->role === 'assistant' && $message->toolcalls) {
            return array_map(static fn(chat_tool_call $call): array => [
                'functionCall' => [
                    'id' => $call->id,
                    'name' => $call->name,
                    'args' => $call->arguments,
                ],
            ], $message->toolcalls);
        }
        return [['text' => $message->text]];
    }

    /**
     * Build the Gemini generateContent (or streaming) endpoint URL for a request's model.
     * @param chat_request $request
     * @param bool $stream
     */
    private function url(chat_request $request, bool $stream): string {
        return 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($request->model)
            . ($stream ? ':streamGenerateContent?alt=sse' : ':generateContent');
    }

    /**
     * Convert a raw Gemini generateContent response into a normalised chat response.
     * @param array $data
     * @param chat_request $request
     */
    private function normalise_response(array $data, chat_request $request): chat_response {
        $candidate = $data['candidates'][0] ?? null;
        $text = '';
        $toolcalls = [];
        if (is_array($candidate)) {
            foreach ($candidate['content']['parts'] ?? [] as $part) {
                if (!is_array($part)) {
                    continue;
                }
                if (isset($part['text']) && empty($part['thought'])) {
                    $text .= (string) $part['text'];
                } else if (is_array($part['functionCall'] ?? null)) {
                    $decoded = $this->decode_function_call($part['functionCall'], count($toolcalls));
                    if ($decoded !== null) {
                        $toolcalls[] = new chat_tool_call(
                            $decoded['id'],
                            $decoded['name'],
                            $decoded['arguments']
                        );
                    }
                }
            }
        }
        if ($text === '' && !$toolcalls) {
            throw new remote_exception('invalid_response');
        }
        $usage = is_array($data['usageMetadata'] ?? null) ? $data['usageMetadata'] : [];
        return new chat_response(
            (string) ($data['responseId'] ?? ''),
            (string) ($data['modelVersion'] ?? $request->model),
            $text,
            $toolcalls ? 'tool_call' : $this->finish_reason($candidate['finishReason'] ?? null),
            new chat_usage(
                (int) ($usage['promptTokenCount'] ?? 0),
                (int) ($usage['candidatesTokenCount'] ?? 0)
                    + (int) ($usage['thoughtsTokenCount'] ?? 0),
                (int) ($usage['cachedContentTokenCount'] ?? 0),
                (int) ($usage['thoughtsTokenCount'] ?? 0),
                array_filter($usage, static fn($value): bool => is_scalar($value) || $value === null)
            ),
            $toolcalls
        );
    }

    /**
     * Decode one Gemini functionCall part into a normalised tool call, synthesising an id
     * from the fallback index since Gemini does not send one.
     *
     * @param array $call (array<string, mixed>.)
     * @param int $fallbackindex
     * @return array{id: string, name: string, arguments: array<string, mixed>}|null
     */
    private function decode_function_call(array $call, int $fallbackindex): ?array {
        $name = (string) ($call['name'] ?? '');
        if ($name === '') {
            return null;
        }
        $id = (string) ($call['id'] ?? '');
        if ($id === '') {
            // Gemini does not always echo an id for a single function call: synthesise a
            // stable one from its position so the round trip can still correlate results.
            $id = 'call_' . $fallbackindex;
        }
        $arguments = $call['args'] ?? [];
        return ['id' => $id, 'name' => $name, 'arguments' => is_array($arguments) ? $arguments : []];
    }

    /**
     * Normalise Gemini's token usage payload into the plugin's common shape.
     *
     * @param array $usage
     * @return array{inputtokens: int, outputtokens: int, cachedtokens: int, reasoningtokens: int}
     */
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
