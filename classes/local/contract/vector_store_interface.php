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
 * Backend-neutral vector storage and search for one RAG knowledge index.
 *
 * Implementations receive the {@see block_aiassistant_kindex} record directly
 * (this codebase already passes plain DB records through the knowledge pipeline
 * rather than dedicated value objects — kept consistent here) instead of the
 * dedicated index_definition/index_handle value objects sketched in the design
 * doc, to stay consistent with the rest of the knowledge module.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface vector_store_interface {
    /**
     * Ensure the backend-side index/collection exists for this Moodle index,
     * sized for the given embedding dimension. Idempotent: safe to call before
     * every upsert once the dimension is known.
     * @param stdClass $index
     * @param int $dimension
     */
    public function create_index(stdClass $index, int $dimension): void;

    /**
     * Upsert vectors for a batch of chunks.
     *
     * @param stdClass $index
     * @param array $vectorsbychunkid (array<int, float[]>.) chunkid => embedding vector
     */
    public function upsert(stdClass $index, array $vectorsbychunkid): void;

    /**
     * Remove vectors for the given chunk ids.
     *
     * @param stdClass $index
     * @param int[] $chunkids
     */
    public function delete(stdClass $index, array $chunkids): void;

    /**
     * Search this index for the chunks most similar to the query vector.
     *
     * @param stdClass $index
     * @param float[] $queryvector
     * @param int $topk
     * @return array<int, float> chunkid => similarity score, highest first
     */
    public function search(stdClass $index, array $queryvector, int $topk): array;

    /**
     * Permanently remove the backend-side index/collection and all its vectors.
     *
     * @param stdClass $index
     */
    public function drop_index(stdClass $index): void;

    /**
     * Whether the backend is currently reachable for this index.
     *
     * @param stdClass $index
     */
    public function health_check(stdClass $index): bool;
}
