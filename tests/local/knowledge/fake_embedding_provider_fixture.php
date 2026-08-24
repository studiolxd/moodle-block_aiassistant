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

use block_aiassistant\local\contract\embedding_provider_interface;
use stdClass;

/**
 * Deterministic embedding double keyed by exact input text, for indexer_retriever_test.php.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class fake_embedding_provider implements embedding_provider_interface {
    /**
     * Fake embedding provider returning a fixed vector for each known input text.
     *
     * @param array $vectorsbytext (array<string, float[]>.)
     */
    public function __construct(/** @var array Fixed embedding vector to return for each known input text. */
        private array $vectorsbytext
    ) {
    }

    /**
     * Return this adapter's provider code.
     */
    public function get_provider_code(): string {
        return 'openai';
    }

    /**
     * Generate embedding vectors for the given texts.
     * @param stdClass $connection
     * @param string $apikey
     * @param string $model
     * @param array $texts
     */
    public function embed(stdClass $connection, string $apikey, string $model, array $texts): array {
        $vectors = array_map(fn(string $text): array => $this->vectorsbytext[$text]
            ?? throw new \coding_exception('Unexpected embedding input: ' . $text), $texts);
        return ['vectors' => $vectors, 'dimension' => count(reset($vectors))];
    }
}
