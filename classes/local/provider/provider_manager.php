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
use moodle_exception;

/**
 * Resolve provider adapters without leaking provider conditionals into callers.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider_manager {
    /** @var array<string, provider_adapter_interface> */
    private array $overrides;

    /**
     * Create the manager, optionally injecting test/extension adapters keyed by provider code.
     *
     * @param array $overrides (array<string, provider_adapter_interface>.) Test or extension adapters.
     * @param ?http_client $client
     */
    public function __construct(
        array $overrides = [], /** @var ?http_client Injected HTTP client, or null to create the default one. */
        private ?http_client $client = null
    ) {
        $this->overrides = $overrides;
    }

    /**
     * Resolve the discovery adapter for a provider code, preferring an injected override.
     * @param string $providercode
     */
    public function get(string $providercode): provider_adapter_interface {
        if (isset($this->overrides[$providercode])) {
            return $this->overrides[$providercode];
        }
        return match ($providercode) {
            'openai' => new openai_adapter($this->client),
            'anthropic' => new anthropic_adapter($this->client),
            'gemini' => new gemini_adapter($this->client),
            'qdrant' => new qdrant_adapter($this->client),
            default => throw new moodle_exception('error:providercheckunsupported', 'block_aiassistant'),
        };
    }
}
