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

/**
 * Normalised immutable model catalogue item.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class model_descriptor {
    /**
     * Create a normalised, cacheable description of one remote model.
     *
     * @param string $modelcode
     * @param string $displayname
     * @param array $capabilities (array<string, mixed>.)
     * @param array $metadata (array<string, mixed>.)
     */
    public function __construct(
        /** @var string The provider's own model identifier. */
        public string $modelcode,
        /** @var string Human-readable model name. */
        public string $displayname,
        /** @var array Provider-reported model capabilities. */
        public array $capabilities = [],
        /** @var array Additional provider-reported model metadata. */
        public array $metadata = []
    ) {
    }
}
