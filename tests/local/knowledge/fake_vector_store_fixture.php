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

use stdClass;

/**
 * In-memory double standing in for an external vector store (e.g. Qdrant) in tests.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class fake_vector_store implements \block_aiassistant\local\contract\vector_store_interface {
    /** @var bool Whether create_index() has been called. */
    public bool $indexcreated = false;
    /** @var array<int, float[]> */
    public array $vectors = [];

    /**
     * Record that an index was created, without any real backend storage.
     * @param stdClass $index
     * @param int $dimension
     */
    public function create_index(stdClass $index, int $dimension): void {
        $this->indexcreated = true;
    }

    /**
     * Store chunk vectors in memory, keyed by chunk id.
     * @param stdClass $index
     * @param array $vectorsbychunkid
     */
    public function upsert(stdClass $index, array $vectorsbychunkid): void {
        $this->vectors += $vectorsbychunkid;
    }

    /**
     * Remove the given chunks' vectors from memory.
     * @param stdClass $index
     * @param array $chunkids
     */
    public function delete(stdClass $index, array $chunkids): void {
        foreach ($chunkids as $chunkid) {
            unset($this->vectors[$chunkid]);
        }
    }

    /**
     * Brute-force cosine-similarity search over the in-memory vectors.
     * @param stdClass $index
     * @param array $queryvector
     * @param int $topk
     */
    public function search(stdClass $index, array $queryvector, int $topk): array {
        $querynorm = sqrt(array_sum(array_map(static fn(float $v): float => $v * $v, $queryvector)));
        $scored = [];
        foreach ($this->vectors as $chunkid => $vector) {
            $norm = sqrt(array_sum(array_map(static fn(float $v): float => $v * $v, $vector)));
            if ($norm <= 0.0 || $querynorm <= 0.0) {
                continue;
            }
            $dot = 0.0;
            foreach ($vector as $position => $value) {
                $dot += $value * $queryvector[$position];
            }
            $scored[$chunkid] = $dot / ($norm * $querynorm);
        }
        arsort($scored);
        return array_slice($scored, 0, max(1, $topk), true);
    }

    /**
     * Clear all in-memory vectors.
     * @param stdClass $index
     */
    public function drop_index(stdClass $index): void {
        $this->vectors = [];
    }

    /**
     * Check whether the connection is reachable and its credentials are valid.
     * @param stdClass $index
     */
    public function health_check(stdClass $index): bool {
        return true;
    }
}
