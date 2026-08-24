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
 * Sanitised result of one provider health check.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class health_result {
    /**
     * Create a credential-safe connection health check result.
     *
     * @param bool $available
     * @param model_descriptor[] $models
     * @param ?string $errorcode
     */
    public function __construct(
        /** @var bool Whether the connection responded successfully. */
        public bool $available,
        /** @var array The refreshed model catalogue, when available. */
        public array $models = [],
        /** @var ?string Sanitised machine-readable error code, when unavailable. */
        public ?string $errorcode = null
    ) {
    }
}
