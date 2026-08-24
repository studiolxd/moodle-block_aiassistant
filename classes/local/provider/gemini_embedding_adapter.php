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
 * Google Gemini batchEmbedContents API adapter.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class gemini_embedding_adapter extends base_embedding_adapter {
    /**
     * Return this adapter's provider code.
     */
    public function get_provider_code(): string {
        return 'gemini';
    }

    /**
     * Generate embedding vectors for the given texts.
     * @param stdClass $connection
     * @param string $apikey
     * @param string $model
     * @param array $texts
     */
    public function embed(stdClass $connection, string $apikey, string $model, array $texts): array {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($model) . ':batchEmbedContents';
        $data = $this->post_json($url, ['x-goog-api-key' => $apikey], [
            'requests' => array_map(static fn(string $text): array => [
                'model' => 'models/' . $model,
                'content' => ['parts' => [['text' => $text]]],
            ], array_values($texts)),
        ]);
        $items = is_array($data['embeddings'] ?? null) ? $data['embeddings'] : [];
        if (count($items) !== count($texts)) {
            throw new remote_exception('invalid_response');
        }
        $vectors = array_map(static function ($item): array {
            $vector = is_array($item) ? ($item['values'] ?? null) : null;
            if (!is_array($vector) || !$vector) {
                throw new remote_exception('invalid_response');
            }
            return array_map('floatval', $vector);
        }, $items);
        return ['vectors' => $vectors, 'dimension' => count($vectors[0])];
    }
}
