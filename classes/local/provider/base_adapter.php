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

use block_aiassistant\local\contract\provider_adapter_interface;
use core\http_client;
use GuzzleHttp\Exception\GuzzleException;
use stdClass;

/**
 * Shared safe HTTP behaviour for provider discovery adapters.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class base_adapter implements provider_adapter_interface {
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
     * Check whether the connection is reachable and its credentials are valid.
     * @param stdClass $connection
     * @param string $apikey
     */
    public function health_check(stdClass $connection, string $apikey): health_result {
        try {
            $models = $this->list_models($connection, $apikey);
            if (!$models) {
                return new health_result(false, [], 'empty_catalogue');
            }
            return new health_result(true, $models);
        } catch (remote_exception $exception) {
            return new health_result(false, [], $exception->errorcategory);
        } catch (\Throwable $exception) {
            $status = (int) $exception->getCode();
            if ($status >= 400 && $status <= 599) {
                return new health_result(false, [], 'http_' . $status);
            }
            return new health_result(false, [], 'unexpected');
        }
    }

    /**
     * Perform a GET and decode a JSON object without retaining remote error bodies.
     *
     * @param string $url
     * @param array $headers (array<string, string>.)
     * @return array<string, mixed>
     */
    protected function get_json(string $url, array $headers): array {
        $timeout = (int) get_config('block_aiassistant', 'requesttimeout');
        $timeout = max(5, min($timeout > 0 ? $timeout : 30, 30));
        try {
            $response = $this->client->get($url, [
                'headers' => $headers,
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
    }
}
