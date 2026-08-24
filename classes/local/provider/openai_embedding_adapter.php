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

use stdClass;

/**
 * OpenAI embeddings API adapter.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class openai_embedding_adapter extends base_embedding_adapter {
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
        $headers = ['Authorization' => 'Bearer ' . $apikey];
        $options = json_decode((string) $connection->nonsecretjson, true) ?: [];
        if (!empty($options['organization'])) {
            $headers['OpenAI-Organization'] = (string) $options['organization'];
        }
        $data = $this->post_json('https://api.openai.com/v1/embeddings', $headers, [
            'model' => $model,
            'input' => array_values($texts),
        ]);
        $items = is_array($data['data'] ?? null) ? $data['data'] : [];
        if (count($items) !== count($texts)) {
            throw new remote_exception('invalid_response');
        }
        usort($items, static fn(array $a, array $b): int => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));
        $vectors = array_map(static function (array $item): array {
            $vector = $item['embedding'] ?? null;
            if (!is_array($vector) || !$vector) {
                throw new remote_exception('invalid_response');
            }
            return array_map('floatval', $vector);
        }, $items);
        return ['vectors' => $vectors, 'dimension' => count($vectors[0])];
    }
}
