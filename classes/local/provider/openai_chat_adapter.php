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
 * OpenAI Responses API adapter.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class openai_chat_adapter extends base_chat_adapter {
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
        $data = $this->post_json(
            'https://api.openai.com/v1/responses',
            $this->headers($connection, $apikey),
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
        $terminal = false;
        $toolcalls = [];
        try {
            $payload = $this->payload($request);
            $payload['stream'] = true;
            foreach (
                $this->post_sse(
                    'https://api.openai.com/v1/responses',
                    $this->headers($connection, $apikey),
                    $payload,
                    $cancellation
                ) as $event
            ) {
                $type = (string) ($event['type'] ?? '');
                if ($type === 'response.created') {
                    yield new response_event('response.started', $sequence++, [
                        'providerrequestid' => (string) ($event['response']['id'] ?? ''),
                    ]);
                } else if ($type === 'response.output_text.delta' && isset($event['delta'])) {
                    yield new response_event('text.delta', $sequence++, ['text' => (string) $event['delta']]);
                } else if ($type === 'response.output_item.done') {
                    $item = is_array($event['item'] ?? null) ? $event['item'] : [];
                    $toolcall = $this->decode_function_call($item);
                    if ($toolcall !== null) {
                        $toolcalls[] = $toolcall;
                    }
                } else if (in_array($type, ['response.completed', 'response.incomplete'], true)) {
                    $response = is_array($event['response'] ?? null) ? $event['response'] : [];
                    if ($toolcalls) {
                        yield new response_event('tool_call.requested', $sequence, ['toolcalls' => $toolcalls]);
                    } else {
                        $usage = is_array($response['usage'] ?? null) ? $response['usage'] : [];
                        yield new response_event('usage.updated', $sequence++, $this->usage_payload($usage));
                        yield new response_event('response.completed', $sequence++, [
                            'providerrequestid' => (string) ($response['id'] ?? ''),
                            'finishreason' => $this->finish_reason($response['incomplete_details']['reason'] ?? 'stop'),
                        ]);
                    }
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

    /**
     * Build the OpenAI Responses API request headers, including an optional organisation/project.
     *
     * @param stdClass $connection
     * @param string $apikey
     * @return array<string, string>
     */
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

    /**
     * Serialise a normalised chat request into an OpenAI Responses API payload.
     *
     * @param chat_request $request
     * @return array<string, mixed>
     */
    private function payload(chat_request $request): array {
        $input = [];
        foreach ($request->messages as $message) {
            foreach ($this->input_items($message) as $item) {
                $input[] = $item;
            }
        }
        $payload = [
            'model' => $request->model,
            'store' => false,
            'input' => $input,
        ];
        if ($request->instructions !== '') {
            $payload['instructions'] = $request->instructions;
        }
        if ($request->maxoutputtokens !== null) {
            $payload['max_output_tokens'] = $request->maxoutputtokens;
        }
        $tools = array_map(static fn($tool): array => [
            'type' => 'function',
            'name' => $tool->name,
            'description' => $tool->description,
            'parameters' => $tool->parameters,
        ], $request->tools);
        if ($request->websearch) {
            $tools[] = ['type' => 'web_search'];
        }
        if ($tools) {
            $payload['tools'] = $tools;
        }
        return $payload;
    }

    /**
     * Convert one normalised message into OpenAI Responses API input items.
     *
     * @param chat_message $message
     * @return array<int, array<string, mixed>>
     */
    private function input_items(chat_message $message): array {
        if ($message->role === 'tool') {
            return [[
                'type' => 'function_call_output',
                'call_id' => $message->toolcallid,
                'output' => $message->text,
            ]];
        }
        if ($message->role === 'assistant' && $message->toolcalls) {
            return array_map(static fn(chat_tool_call $call): array => [
                'type' => 'function_call',
                'call_id' => $call->id,
                'name' => $call->name,
                'arguments' => json_encode($call->arguments, JSON_THROW_ON_ERROR),
            ], $message->toolcalls);
        }
        return [[
            'type' => 'message',
            'role' => $message->role,
            // Use the Responses API easy-message form for replayed conversation history.
            // input_text is an input content part and must not be used for assistant output.
            'content' => $message->text,
        ]];
    }

    /**
     * Convert a raw OpenAI Responses API response into a normalised chat response.
     * @param array $data
     * @param chat_request $request
     */
    private function normalise_response(array $data, chat_request $request): chat_response {
        $text = '';
        $toolcalls = [];
        foreach ($data['output'] ?? [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (($item['type'] ?? '') === 'message') {
                foreach ($item['content'] ?? [] as $content) {
                    if (is_array($content) && ($content['type'] ?? '') === 'output_text') {
                        $text .= (string) ($content['text'] ?? '');
                    }
                }
            } else {
                $toolcall = $this->decode_function_call($item);
                if ($toolcall !== null) {
                    $toolcalls[] = $toolcall;
                }
            }
        }
        if ($text === '' && !$toolcalls) {
            throw new remote_exception('invalid_response');
        }
        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $normalisedusage = $this->usage_payload($usage);
        return new chat_response(
            (string) ($data['id'] ?? ''),
            (string) ($data['model'] ?? $request->model),
            $text,
            $toolcalls ? 'tool_call' : $this->finish_reason($data['incomplete_details']['reason'] ?? 'stop'),
            new chat_usage(
                $normalisedusage['inputtokens'],
                $normalisedusage['outputtokens'],
                $normalisedusage['cachedtokens'],
                $normalisedusage['reasoningtokens'],
                $this->scalar_usage($usage)
            ),
            array_map(static fn(array $call): chat_tool_call => new chat_tool_call(
                (string) $call['id'],
                (string) $call['name'],
                (array) $call['arguments']
            ), $toolcalls)
        );
    }

    /**
     * Decode one OpenAI output item into a normalised tool call, or null if it isn't one.
     *
     * @param array $item (array<string, mixed>.)
     * @return array{id: string, name: string, arguments: array<string, mixed>}|null
     */
    private function decode_function_call(array $item): ?array {
        if (($item['type'] ?? '') !== 'function_call') {
            return null;
        }
        $callid = (string) ($item['call_id'] ?? $item['id'] ?? '');
        $name = (string) ($item['name'] ?? '');
        if ($callid === '' || $name === '') {
            return null;
        }
        $arguments = json_decode((string) ($item['arguments'] ?? '{}'), true);
        return ['id' => $callid, 'name' => $name, 'arguments' => is_array($arguments) ? $arguments : []];
    }

    /**
     * Normalise OpenAI's token usage payload into the plugin's common shape.
     *
     * @param array $usage
     * @return array{inputtokens: int, outputtokens: int, cachedtokens: int, reasoningtokens: int}
     */
    private function usage_payload(array $usage): array {
        return [
            'inputtokens' => (int) ($usage['input_tokens'] ?? 0),
            'outputtokens' => (int) ($usage['output_tokens'] ?? 0),
            'cachedtokens' => (int) ($usage['input_tokens_details']['cached_tokens'] ?? 0),
            'reasoningtokens' => (int) ($usage['output_tokens_details']['reasoning_tokens'] ?? 0),
        ];
    }

    /**
     * Keep only the scalar/null entries of a raw usage payload, for safe persistence.
     *
     * @param array $usage
     * @return array<string, int|float|string|bool|null>
     */
    private function scalar_usage(array $usage): array {
        return array_filter($usage, static fn($value): bool => is_scalar($value) || $value === null);
    }
}
