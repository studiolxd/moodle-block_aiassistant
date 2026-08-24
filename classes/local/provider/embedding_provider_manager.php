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

/**
 * Resolve embedding adapters by stable provider code.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class embedding_provider_manager {
    /** @var array<string, embedding_provider_interface> */
    private array $providers;

    /**
     * Create the manager, optionally injecting test embedding provider adapters.
     *
     * @param ?array $providers (array<string, embedding_provider_interface>|null.)
     */
    public function __construct(?array $providers = null) {
        $this->providers = $providers ?? [
            'openai' => new openai_embedding_adapter(),
            'gemini' => new gemini_embedding_adapter(),
            'voyage' => new voyage_embedding_adapter(),
        ];
    }

    /**
     * Resolve the embedding provider adapter for a provider code.
     * @param string $providercode
     */
    public function get(string $providercode): embedding_provider_interface {
        if (!isset($this->providers[$providercode])) {
            throw new remote_exception('unsupported');
        }
        return $this->providers[$providercode];
    }
}
