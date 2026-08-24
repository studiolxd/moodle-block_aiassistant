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
 * Google Gemini model discovery adapter.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class gemini_adapter extends base_adapter {
    /**
     * Return this adapter's provider code.
     */
    public function get_provider_code(): string {
        return 'gemini';
    }

    /**
     * List the provider's available chat models.
     * @param stdClass $connection
     * @param string $apikey
     */
    public function list_models(stdClass $connection, string $apikey): array {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=1000';
        $response = $this->get_json($url, [
            'x-goog-api-key' => $apikey,
            'x-goog-api-client' => 'studiolxd-moodle-aiassistant/0.6',
        ]);
        if (!isset($response['models']) || !is_array($response['models'])) {
            throw new remote_exception('invalid_response');
        }
        $models = [];
        foreach ($response['models'] as $model) {
            if (!is_array($model) || empty($model['name'])) {
                continue;
            }
            $methods = array_map('strval', $model['supportedGenerationMethods'] ?? []);
            if (!in_array('generateContent', $methods, true)) {
                continue;
            }
            $modelcode = preg_replace('~^models/~', '', (string) $model['name']);
            $models[] = new model_descriptor(
                $modelcode,
                (string) ($model['displayName'] ?? $modelcode),
                [
                    'chat' => ['available' => true],
                    'thinking' => ['available' => !empty($model['thinking'])],
                ],
                [
                    'description' => $model['description'] ?? null,
                    'input_token_limit' => isset($model['inputTokenLimit'])
                        ? (int) $model['inputTokenLimit'] : null,
                    'output_token_limit' => isset($model['outputTokenLimit'])
                        ? (int) $model['outputTokenLimit'] : null,
                    'supported_methods' => $methods,
                ]
            );
        }
        return $models;
    }
}
