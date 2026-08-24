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

namespace block_aiassistant\local\conversation;

/**
      * Versioned serialisation for locally persisted message content.
      *
      * @package    block_aiassistant
      * @copyright  2026 StudioLXD
      * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
      */
final class message_content {
    /**
     * Encode one text content block. Draft assistant messages may be empty.
     *
     * @param string $text
     */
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

    /**
     * Append a streamed text delta while preserving the versioned envelope.
     *
     * @param string $contentjson
     * @param string $delta
     */
    public static function append_text(string $contentjson, string $delta): string {
        $content = json_decode($contentjson, true, 32, JSON_THROW_ON_ERROR);
        if (
            ($content['version'] ?? null) !== 1
                || ($content['blocks'][0]['type'] ?? null) !== 'text'
                || ($content['blocks'][0]['version'] ?? null) !== 1
                || !is_string($content['blocks'][0]['text'] ?? null)
        ) {
            throw new \coding_exception('Invalid persisted message content');
        }
        $content['blocks'][0]['text'] .= $delta;
        return json_encode(
            $content,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * Extract text for domain checks and provider request construction.
     *
     * @param string $contentjson
     */
    public static function get_text(string $contentjson): string {
        $content = json_decode($contentjson, true, 32, JSON_THROW_ON_ERROR);
        $text = $content['blocks'][0]['text'] ?? null;
        if (($content['version'] ?? null) !== 1 || !is_string($text)) {
            throw new \coding_exception('Invalid persisted message content');
        }
        return $text;
    }

    /**
     * The persisted block type: 'text', 'tool_calls', or 'tool_result'.
     *
     * @param string $contentjson
     */
    public static function block_type(string $contentjson): string {
        $content = json_decode($contentjson, true, 32, JSON_THROW_ON_ERROR);
        $type = $content['blocks'][0]['type'] ?? null;
        if (($content['version'] ?? null) !== 1 || !is_string($type)) {
            throw new \coding_exception('Invalid persisted message content');
        }
        return $type;
    }

    /**
     * Encode the tool calls an assistant turn requested, with no visible text.
     *
     * @param array $toolcalls (array<int, array{id: string, name: string, arguments: array<string, mixed>}>.)
     */
    public static function encode_tool_calls(array $toolcalls): string {
        return json_encode([
            'version' => 1,
            'blocks' => [[
                'type' => 'tool_calls',
                'version' => 1,
                'toolcalls' => $toolcalls,
            ]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Extract the tool calls from an assistant tool-request turn.
     *
     * @param string $contentjson
     * @return array<int, array{id: string, name: string, arguments: array<string, mixed>}>
     */
    public static function get_tool_calls(string $contentjson): array {
        $content = json_decode($contentjson, true, 32, JSON_THROW_ON_ERROR);
        $toolcalls = $content['blocks'][0]['toolcalls'] ?? null;
        if (
            ($content['version'] ?? null) !== 1
                || ($content['blocks'][0]['type'] ?? null) !== 'tool_calls'
                || !is_array($toolcalls)
        ) {
            throw new \coding_exception('Invalid persisted message content');
        }
        return $toolcalls;
    }

    /**
     * Encode one tool's result as the content of a 'tool' role message.
     *
     * @param string $toolcallid
     * @param string $name
     * @param array $result
     */
    public static function encode_tool_result(string $toolcallid, string $name, array $result): string {
        return json_encode([
            'version' => 1,
            'blocks' => [[
                'type' => 'tool_result',
                'version' => 1,
                'toolcallid' => $toolcallid,
                'name' => $name,
                'result' => $result,
            ]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Extract one tool's result.
     *
     * @param string $contentjson
     * @return array{toolcallid: string, name: string, result: array<string, mixed>}
     */
    public static function get_tool_result(string $contentjson): array {
        $content = json_decode($contentjson, true, 32, JSON_THROW_ON_ERROR);
        $block = $content['blocks'][0] ?? null;
        if (
            ($content['version'] ?? null) !== 1
                || !is_array($block)
                || ($block['type'] ?? null) !== 'tool_result'
                || !is_string($block['toolcallid'] ?? null)
                || !is_string($block['name'] ?? null)
                || !is_array($block['result'] ?? null)
        ) {
            throw new \coding_exception('Invalid persisted message content');
        }
        return [
            'toolcallid' => $block['toolcallid'],
            'name' => $block['name'],
            'result' => $block['result'],
        ];
    }
}
