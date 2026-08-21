<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\conversation;

defined('MOODLE_INTERNAL') || die();

/** Versioned serialisation for locally persisted message content. */
final class message_content {
    /** Encode one text content block. Draft assistant messages may be empty. */
    public static function encode_text(string $text): string {
        return json_encode([
            'version' => 1,
            'blocks' => [[
                'type' => 'text',
                'version' => 1,
                'text' => $text,
            ]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Append a streamed text delta while preserving the versioned envelope. */
    public static function append_text(string $contentjson, string $delta): string {
        $content = json_decode($contentjson, true, 32, JSON_THROW_ON_ERROR);
        if (($content['version'] ?? null) !== 1
                || ($content['blocks'][0]['type'] ?? null) !== 'text'
                || ($content['blocks'][0]['version'] ?? null) !== 1
                || !is_string($content['blocks'][0]['text'] ?? null)) {
            throw new \coding_exception('Invalid persisted message content');
        }
        $content['blocks'][0]['text'] .= $delta;
        return json_encode(
            $content,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /** Extract text for domain checks and provider request construction. */
    public static function get_text(string $contentjson): string {
        $content = json_decode($contentjson, true, 32, JSON_THROW_ON_ERROR);
        $text = $content['blocks'][0]['text'] ?? null;
        if (($content['version'] ?? null) !== 1 || !is_string($text)) {
            throw new \coding_exception('Invalid persisted message content');
        }
        return $text;
    }
}
