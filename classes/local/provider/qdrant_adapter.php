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

use stdClass;

/**
 * Qdrant connectivity check. Qdrant is a vector store, not a model provider, so
 * there is no catalogue to discover — health_check verifies the endpoint responds
 * and returns a single synthetic descriptor rather than reusing the base
 * catalogue-driven default (an empty catalogue would otherwise read as failure).
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class qdrant_adapter extends base_adapter {
    /**
     * Return this adapter's provider code.
     */
    public function get_provider_code(): string {
        return 'qdrant';
    }

    /**
     * Qdrant has no chat/embedding model catalogue to list.
     *
     * @param stdClass $connection
     * @param string $apikey
     */
    public function list_models(stdClass $connection, string $apikey): array {
        return [];
    }

    /**
     * Check whether the connection is reachable and its credentials are valid.
     * @param stdClass $connection
     * @param string $apikey
     */
    public function health_check(stdClass $connection, string $apikey): health_result {
        $options = json_decode((string) $connection->nonsecretjson, true) ?: [];
        $endpoint = rtrim((string) ($options['endpoint'] ?? ''), '/');
        if ($endpoint === '') {
            return new health_result(false, [], 'missing_endpoint');
        }
        $headers = $apikey !== '' ? ['api-key' => $apikey] : [];
        try {
            $this->get_json($endpoint . '/collections', $headers);
        } catch (remote_exception $exception) {
            return new health_result(false, [], $exception->errorcategory);
        } catch (\Throwable $exception) {
            return new health_result(false, [], 'unexpected');
        }
        return new health_result(true, [
            new model_descriptor('qdrant', 'Qdrant vector store'),
        ]);
    }
}
