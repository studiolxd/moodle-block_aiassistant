<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\provider;

use stdClass;

defined('MOODLE_INTERNAL') || die();

/** Google Gemini batchEmbedContents API adapter. */
final class gemini_embedding_adapter extends base_embedding_adapter {
    public function get_provider_code(): string {
        return 'gemini';
    }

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
