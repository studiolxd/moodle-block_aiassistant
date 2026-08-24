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

namespace block_aiassistant\local\knowledge;

use block_aiassistant\local\connection\repository as connection_repository;
use block_aiassistant\local\contract\vector_store_interface;
use block_aiassistant\local\provider\remote_exception;
use stdClass;

/**
 * Resolve the vector store backend for one knowledge index.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class vector_store_manager {
    /**
     * Create the manager, optionally injecting test vector store backends.
     *
     * @param ?connection_repository $connections
     * @param ?array $overrides (array<string, vector_store_interface>|null.) Test doubles keyed
     *        by backend code (e.g. 'qdrant'), bypassing real connection resolution.
     */
    public function __construct(
        /** @var ?connection_repository Connection repository. */
        private ?connection_repository $connections = null,
        /** @var ?array Test vector store backends keyed by backend code. */
        private ?array $overrides = null
    ) {
        $this->connections = $connections ?? new connection_repository();
    }

    /**
     * Resolve the vector store backend an index's own row declares it uses.
     * @param stdClass $index
     */
    public function for_index(stdClass $index): vector_store_interface {
        $backend = (string) $index->vectorbackend;
        if (isset($this->overrides[$backend])) {
            return $this->overrides[$backend];
        }
        return match ($backend) {
            'qdrant' => $this->qdrant_store((int) $index->vectorconnid),
            default => new moodle_vector_store(),
        };
    }

    /**
     * Build a Qdrant vector store client for the given connection.
     * @param ?int $connectionid
     */
    private function qdrant_store(?int $connectionid): qdrant_vector_store {
        if (!$connectionid) {
            throw new remote_exception('missing_vector_connection');
        }
        $connection = $this->connections->get($connectionid);
        $options = json_decode((string) $connection->nonsecretjson, true) ?: [];
        $endpoint = (string) ($options['endpoint'] ?? '');
        $apikey = $this->connections->has_api_key($connectionid) ? $this->connections->get_api_key($connection) : '';
        $prefix = (string) get_config('block_aiassistant', 'ragqdrantcollectionprefix') ?: 'aiassistant';

        return new qdrant_vector_store($endpoint, $apikey, $prefix);
    }
}
