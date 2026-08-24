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
 * Anthropic model discovery adapter.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class anthropic_adapter extends base_adapter {
    /**
     * Return this adapter's provider code.
     */
    public function get_provider_code(): string {
        return 'anthropic';
    }

    /**
     * List the provider's available chat models.
     * @param stdClass $connection
     * @param string $apikey
     */
    public function list_models(stdClass $connection, string $apikey): array {
        $response = $this->get_json('https://api.anthropic.com/v1/models?limit=1000', [
            'x-api-key' => $apikey,
            'anthropic-version' => '2023-06-01',
        ]);
        if (!isset($response['data']) || !is_array($response['data'])) {
            throw new remote_exception('invalid_response');
        }
        $models = [];
        foreach ($response['data'] as $model) {
            if (!is_array($model) || empty($model['id'])) {
                continue;
            }
            $capabilities = is_array($model['capabilities'] ?? null)
                ? $model['capabilities']
                : [];
            $capabilities['chat'] = ['available' => true];
            $models[] = new model_descriptor(
                (string) $model['id'],
                (string) ($model['display_name'] ?? $model['id']),
                $capabilities,
                [
                    'created_at' => $model['created_at'] ?? null,
                    'max_input_tokens' => isset($model['max_input_tokens'])
                        ? (int) $model['max_input_tokens'] : null,
                    'max_output_tokens' => isset($model['max_tokens'])
                        ? (int) $model['max_tokens'] : null,
                ]
            );
        }
        return $models;
    }
}
