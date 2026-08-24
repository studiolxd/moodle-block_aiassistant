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

namespace block_aiassistant\local\contract;

use stdClass;

/**
 * Provider-neutral text embedding contract for the portable RAG pipeline.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface embedding_provider_interface {
    /**
     * Return this adapter's provider code.
     */
    public function get_provider_code(): string;

    /**
     * Embed a batch of texts with one model, preserving input order.
     *
     * @param stdClass $connection
     * @param string $apikey
     * @param string $model
     * @param string[] $texts
     * @return array{vectors: array<int, float[]>, dimension: int}
     */
    public function embed(stdClass $connection, string $apikey, string $model, array $texts): array;
}
