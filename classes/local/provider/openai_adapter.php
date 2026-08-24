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
 * OpenAI model discovery adapter.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class openai_adapter extends base_adapter {
    /**
     * Return this adapter's provider code.
     */
    public function get_provider_code(): string {
        return 'openai';
    }

    /**
     * List the provider's available chat models.
     * @param stdClass $connection
     * @param string $apikey
     */
    public function list_models(stdClass $connection, string $apikey): array {
        $headers = ['Authorization' => 'Bearer ' . $apikey];
        $options = json_decode((string) $connection->nonsecretjson, true) ?: [];
        if (!empty($options['organization'])) {
            $headers['OpenAI-Organization'] = (string) $options['organization'];
        }
        if (!empty($options['project'])) {
            $headers['OpenAI-Project'] = (string) $options['project'];
        }
        $response = $this->get_json('https://api.openai.com/v1/models', $headers);
        if (!isset($response['data']) || !is_array($response['data'])) {
            throw new remote_exception('invalid_response');
        }
        $models = [];
        foreach ($response['data'] as $model) {
            if (!is_array($model) || empty($model['id'])) {
                continue;
            }
            $modelcode = (string) $model['id'];
            if (!$this->is_chat_model($modelcode)) {
                continue;
            }
            $models[] = new model_descriptor(
                $modelcode,
                $modelcode,
                ['chat' => ['available' => null]],
                [
                    'created' => isset($model['created']) ? (int) $model['created'] : null,
                    'owned_by' => isset($model['owned_by']) ? (string) $model['owned_by'] : null,
                ]
            );
        }
        return $models;
    }

    /**
     * The OpenAI models endpoint has no capability field, so retain only known
     * text/reasoning families and reject specialised non-chat variants.
     * Unknown future models remain usable through the manual model option.
     * @param string $modelcode
     */
    private function is_chat_model(string $modelcode): bool {
        $normalised = strtolower($modelcode);
        $basecode = str_starts_with($normalised, 'ft:')
            ? substr($normalised, 3)
            : $normalised;
        $familycode = explode(':', $basecode, 2)[0];
        if (!preg_match('/^(gpt-|chatgpt-|o[1-9](?:-|$))/', $familycode)) {
            return false;
        }
        foreach (['audio', 'realtime', 'transcribe', 'tts', 'image', 'embedding', 'moderation'] as $excluded) {
            if (str_contains($familycode, $excluded)) {
                return false;
            }
        }
        return true;
    }
}
