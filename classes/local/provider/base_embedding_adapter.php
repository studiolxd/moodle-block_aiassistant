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

use block_aiassistant\local\contract\embedding_provider_interface;
use core\http_client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Shared safe HTTP behaviour for embedding provider adapters.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class base_embedding_adapter implements embedding_provider_interface {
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
     * @return array<string, mixed>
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
     * Retry only network transport failures, provider rate limiting, and provider
     * server errors — the same categories the chat adapters retry.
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
}
