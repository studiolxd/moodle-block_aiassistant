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

use block_aiassistant\local\contract\vector_store_interface;
use stdClass;

/**
 * Default portable vector backend: stores vectors in the Moodle database and
 * searches them by brute-force cosine similarity. Safe for the modest knowledge
 * base sizes expected in v1.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class moodle_vector_store implements vector_store_interface {
    /**
     * No backend-side index/collection to provision; the generic table is shared.
     *
     * @param stdClass $index
     * @param int $dimension
     */
    public function create_index(stdClass $index, int $dimension): void {
    }

    /**
     * Upsert chunk vectors into the Moodle database, keyed by chunk id.
     * @param stdClass $index
     * @param array $vectorsbychunkid
     */
    public function upsert(stdClass $index, array $vectorsbychunkid): void {
        global $DB;

        $now = time();
        foreach ($vectorsbychunkid as $chunkid => $vector) {
            $DB->delete_records('block_aiassistant_vector', ['indexid' => $index->id, 'chunkid' => $chunkid]);
            $DB->insert_record('block_aiassistant_vector', (object) [
                'indexid' => $index->id,
                'chunkid' => $chunkid,
                'vectorformat' => 'json_float32',
                'vectorblob' => json_encode($vector, JSON_THROW_ON_ERROR),
                'normvalue' => sqrt(array_sum(array_map(static fn(float $v): float => $v * $v, $vector))),
                'remoteid' => null,
                'timecreated' => $now,
            ]);
        }
    }

    /**
     * Delete the given chunks' stored vector rows.
     * @param stdClass $index
     * @param array $chunkids
     */
    public function delete(stdClass $index, array $chunkids): void {
        global $DB;

        if (!$chunkids) {
            return;
        }
        [$insql, $inparams] = $DB->get_in_or_equal($chunkids, SQL_PARAMS_NAMED);
        $inparams['indexid'] = $index->id;
        $DB->delete_records_select('block_aiassistant_vector', "indexid = :indexid AND chunkid $insql", $inparams);
    }

    /**
     * Brute-force cosine-similarity search over this index's stored vectors.
     * @param stdClass $index
     * @param array $queryvector
     * @param int $topk
     */
    public function search(stdClass $index, array $queryvector, int $topk): array {
        global $DB;

        $querynorm = sqrt(array_sum(array_map(static fn(float $v): float => $v * $v, $queryvector)));
        if ($querynorm <= 0.0) {
            return [];
        }

        $scored = [];
        $vectorrows = $DB->get_records('block_aiassistant_vector', ['indexid' => $index->id]);
        foreach ($vectorrows as $vectorrow) {
            $vector = json_decode((string) $vectorrow->vectorblob, true);
            if (!is_array($vector) || count($vector) !== count($queryvector)) {
                continue;
            }
            $dot = 0.0;
            foreach ($vector as $position => $value) {
                $dot += ((float) $value) * $queryvector[$position];
            }
            $norm = (float) $vectorrow->normvalue;
            if ($norm <= 0.0) {
                continue;
            }
            $scored[(int) $vectorrow->chunkid] = $dot / ($norm * $querynorm);
        }
        // The caller merges scores across several indexes before slicing to the
        // final top-k, so this backend deliberately returns every match rather
        // than pre-truncating (kept identical to the pre-refactor behaviour).
        return $scored;
    }

    /**
     * Delete all of this index's stored vector rows.
     * @param stdClass $index
     */
    public function drop_index(stdClass $index): void {
        global $DB;

        $DB->delete_records('block_aiassistant_vector', ['indexid' => $index->id]);
    }

    /**
     * Always available: it is the Moodle database the plugin already depends on.
     *
     * @param stdClass $index
     */
    public function health_check(stdClass $index): bool {
        return true;
    }
}
