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

namespace block_aiassistant\local\connection;

use block_aiassistant\local\provider\health_result;
use block_aiassistant\local\provider\provider_manager;
use context_system;

/**
 * Orchestrate a credential-safe provider check and model refresh.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class checker {
    /**
     * Create the checker, optionally injecting its collaborators for tests.
     * @param ?repository $repository
     * @param ?provider_manager $providers
     */
    public function __construct(
        /** @var ?repository Connection repository. */
        private ?repository $repository = null,
        /** @var ?provider_manager Provider manager. */
        private ?provider_manager $providers = null
    ) {
        $this->repository = $repository ?? new repository();
        $this->providers = $providers ?? new provider_manager();
    }

    /**
     * Check a connection's reachability and refresh its cached model catalogue.
     * @param int $connectionid
     */
    public function check(int $connectionid): health_result {
        require_capability('block/aiassistant:managecredentials', context_system::instance());
        $connection = $this->repository->get($connectionid);
        if (!$connection->enabled) {
            return new health_result(false, [], 'disabled');
        }
        $haskey = $this->repository->has_api_key($connectionid);
        if (!$haskey && provider_registry::requires_api_key((string) $connection->providercode)) {
            $result = new health_result(false, [], 'missing_credentials');
            $this->repository->save_failed_check($connectionid, $result->errorcode);
            return $result;
        }
        try {
            $adapter = $this->providers->get((string) $connection->providercode);
            $result = $adapter->health_check(
                $connection,
                $haskey ? $this->repository->get_api_key($connection) : ''
            );
        } catch (\Throwable $exception) {
            $result = new health_result(false, [], 'unsupported');
        }
        if ($result->available) {
            $this->repository->save_successful_check($connectionid, $result->models);
        } else {
            $this->repository->save_failed_check($connectionid, $result->errorcode ?? 'unexpected');
        }
        return $result;
    }
}
