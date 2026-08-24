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

use block_aiassistant\local\contract\chat_provider_interface;
use block_aiassistant\local\contract\cancellation_interface;
use block_aiassistant\local\chat\cancelled_exception;
use block_aiassistant\local\chat\chat_request;
use block_aiassistant\local\chat\response_event;
use core\http_client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Shared safe HTTP behaviour for content generation adapters.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class base_chat_adapter implements chat_provider_interface {
    /**
     * Create the adapter, optionally injecting an HTTP client for tests.
     * @param ?http_client $client
     */
    public function __construct(/** @var ?http_client Injected HTTP client, or null to create the default one. */
        protected ?http_client $client = null
    ) {
        $this->client = $client ?? new http_client();
    }

    /**
     * POST a JSON payload with retry-with-backoff, decoding the JSON response body.
     *
     * @param string $url
     * @param array $headers (array<string, string>.)
     * @param array $payload (array<string, mixed>.)
     */
    protected function post_json(string $url, array $headers, array $payload): array {
        $timeout = (int) get_config('block_aiassistant', 'requesttimeout');
        $timeout = max(5, $timeout > 0 ? $timeout : 120);
        return $this->with_retries(function () use ($url, $headers, $payload, $timeout): array {
            try {
                $response = $this->client->post($url, [
                    'headers' => ['Content-Type' => 'application/json'] + $headers,
                    'json' => $payload,
                    'connect_timeout' => min(10, $timeout),
                    'timeout' => $timeout,
                    'http_errors' => false,
                    'allow_redirects' => false,
                ]);
            } catch (GuzzleException $exception) {
                throw new remote_exception('transport');
            }
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                throw new remote_exception('http_' . $status);
            }
            try {
                $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new remote_exception('invalid_response');
            }
            if (!is_array($decoded)) {
                throw new remote_exception('invalid_response');
            }
            return $decoded;
        });
    }

    /**
     * Retry only the categories of failure that a fresh identical request could plausibly
     * fix: network transport failures, provider rate limiting, and provider server errors.
     * Never retries once any response content has been produced (see post_sse).
     *
     * @param callable $attempt Callable returning whatever the caller needs retried.
     * @return mixed Whatever $attempt returned.
     */
    private function with_retries(callable $attempt) {
        $maxretries = max(0, (int) get_config('block_aiassistant', 'maxretries'));
        for ($attemptnumber = 0;; $attemptnumber++) {
            try {
                return $attempt();
            } catch (remote_exception $exception) {
                if ($attemptnumber >= $maxretries || !$this->is_retryable($exception)) {
                    throw $exception;
                }
                usleep(min(2000000, 200000 * (2 ** $attemptnumber)));
            }
        }
    }

    /**
     * Whether a sanitised remote exception represents a transient failure worth retrying.
     * @param remote_exception $exception
     */
    private function is_retryable(remote_exception $exception): bool {
        if ($exception->errorcategory === 'transport') {
            return true;
        }
        if (preg_match('/^http_(\d{3})$/', $exception->errorcategory, $matches) === 1) {
            $status = (int) $matches[1];
            return $status === 429 || $status >= 500;
        }
        return false;
    }

    /**
     * POST a request and yield decoded Server-Sent Event data objects.
     *
     * @param string $url
     * @param array $headers (array<string, string>.)
     * @param array $payload (array<string, mixed>.)
     * @param cancellation_interface $cancellation
     * @return \Traversable<array<string, mixed>>
     */
    protected function post_sse(
        string $url,
        array $headers,
        array $payload,
        cancellation_interface $cancellation
    ): \Traversable {
        $timeout = (int) get_config('block_aiassistant', 'requesttimeout');
        $timeout = max(5, $timeout > 0 ? $timeout : 120);
        $cancellation->throw_if_cancelled();
        // Only the connection attempt itself is retried: once headers are back with a
        // success status, any failure while reading the body may follow partially
        // delivered output, so it must surface as a terminal failure, not a retry.
        $response = $this->with_retries(function () use ($url, $headers, $payload, $timeout) {
            try {
                $response = $this->client->post($url, [
                    'headers' => ['Content-Type' => 'application/json', 'Accept' => 'text/event-stream'] + $headers,
                    'json' => $payload,
                    'connect_timeout' => min(10, $timeout),
                    'timeout' => $timeout,
                    'read_timeout' => min(15, $timeout),
                    'stream' => true,
                    'http_errors' => false,
                    'allow_redirects' => false,
                ]);
            } catch (GuzzleException $exception) {
                throw new remote_exception('transport');
            }
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                throw new remote_exception('http_' . $status);
            }
            return $response;
        });

        $body = $response->getBody();
        $buffer = '';
        try {
            while (!$body->eof()) {
                $cancellation->throw_if_cancelled();
                $buffer .= $body->read(8192);
                while (preg_match('/\r?\n\r?\n/', $buffer, $match, PREG_OFFSET_CAPTURE)) {
                    $offset = $match[0][1];
                    $block = substr($buffer, 0, $offset);
                    $buffer = substr($buffer, $offset + strlen($match[0][0]));
                    $decoded = $this->decode_sse_block($block);
                    if ($decoded !== null) {
                        yield $decoded;
                    }
                }
            }
            if (trim($buffer) !== '') {
                $decoded = $this->decode_sse_block($buffer);
                if ($decoded !== null) {
                    yield $decoded;
                }
            }
        } catch (cancelled_exception | remote_exception $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new remote_exception('transport');
        }
    }

    /**
     * Decode one buffered SSE "data:" block into its JSON payload, or null if it has none.
     *
     * @param string $block
     * @return array<string, mixed>|null
     */
    private function decode_sse_block(string $block): ?array {
        $datalines = [];
        foreach (preg_split('/\r?\n/', $block) ?: [] as $line) {
            if (str_starts_with($line, 'data:')) {
                $datalines[] = ltrim(substr($line, 5));
            }
        }
        if (!$datalines || ($data = implode("\n", $datalines)) === '[DONE]') {
            return null;
        }
        try {
            $decoded = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new remote_exception('invalid_response');
        }
        if (!is_array($decoded)) {
            throw new remote_exception('invalid_response');
        }
        return $decoded;
    }

    /**
     * Normalise a provider's own finish-reason string to the plugin's common vocabulary.
     * @param ?string $reason
     */
    protected function finish_reason(?string $reason): string {
        return match ($reason) {
            'stop', 'end_turn', 'STOP' => 'stop',
            'length', 'max_tokens', 'MAX_TOKENS' => 'length',
            'tool_use', 'tool_call' => 'tool_call',
            'content_filter', 'SAFETY', 'BLOCKLIST', 'PROHIBITED_CONTENT' => 'content_filter',
            default => 'other',
        };
    }

    /**
     * Buffered compatibility stream. Provider-specific SSE implementations will
     * override this while preserving the same event contract.
     * @param \stdClass $connection
     * @param string $apikey
     * @param chat_request $request
     * @param cancellation_interface $cancellation
     */
    public function stream_response(
        \stdClass $connection,
        string $apikey,
        chat_request $request,
        cancellation_interface $cancellation
    ): \Traversable {
        $sequence = 0;
        try {
            $cancellation->throw_if_cancelled();
            yield new response_event('response.started', $sequence++);
            $response = $this->create_response($connection, $apikey, $request);
            $cancellation->throw_if_cancelled();
            yield new response_event('text.delta', $sequence++, ['text' => $response->text]);
            yield new response_event('usage.updated', $sequence++, [
                'inputtokens' => $response->usage->inputtokens,
                'outputtokens' => $response->usage->outputtokens,
                'cachedtokens' => $response->usage->cachedtokens,
                'reasoningtokens' => $response->usage->reasoningtokens,
            ]);
            yield new response_event('response.completed', $sequence, [
                'providerrequestid' => $response->providerrequestid,
                'finishreason' => $response->finishreason,
            ]);
        } catch (cancelled_exception $exception) {
            yield new response_event('response.cancelled', $sequence);
        } catch (remote_exception $exception) {
            yield new response_event('response.failed', $sequence, [
                'errorcode' => $exception->errorcategory,
            ]);
        }
    }
}
