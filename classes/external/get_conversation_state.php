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

namespace block_aiassistant\external;

use block_aiassistant\local\conversation\message_content;
use block_aiassistant\local\conversation\repository as conversation_repository;
use block_aiassistant\local\placement\repository as placement_repository;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Load the current user's conversation navigation and one message history.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_conversation_state extends external_api {
    /**
     * Describe this external function's accepted parameters.
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'placement' => new external_value(PARAM_ALPHANUMEXT, 'Placement public UUID'),
            'conversation' => new external_value(
                PARAM_ALPHANUMEXT,
                'Optional conversation public UUID',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /**
     * Return the caller's conversation history and welcome message for a placement.
     *
     * @param string $placement
     * @param string $conversation
     * @return array<string, mixed>
     */
    public static function execute(string $placement, string $conversation = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'placement' => $placement,
            'conversation' => $conversation,
        ]);
        $placementrecord = (new placement_repository())->get_by_publicid($params['placement']);
        if (!$placementrecord || $placementrecord->status !== 'active') {
            throw new \moodle_exception('error:placementnotavailable', 'block_aiassistant');
        }
        $context = \context::instance_by_id((int) $placementrecord->contextid, MUST_EXIST);
        self::validate_context($context);
        require_capability('block/aiassistant:use', $context);

        $repository = new conversation_repository();
        $conversations = $repository->get_own_for_placement((int) $placementrecord->id);
        $selected = null;
        if ($params['conversation'] !== '') {
            $selected = $repository->get_for_use_by_publicid($params['conversation']);
            if ((int) $selected->placementid !== (int) $placementrecord->id) {
                throw new \moodle_exception('error:conversationnotwritable', 'block_aiassistant');
            }
        } else {
            foreach ($conversations as $candidate) {
                if ($candidate->status === 'active') {
                    $selected = $candidate;
                    break;
                }
            }
        }

        $messages = [];
        if ($selected) {
            foreach ($repository->get_messages_for_use((int) $selected->id) as $message) {
                if ($message->status === 'draft' || $message->status === 'deleted') {
                    continue;
                }
                if (
                    !in_array($message->role, ['user', 'assistant'], true)
                        || message_content::block_type($message->contentjson) !== 'text'
                ) {
                    // Tool-request and tool-result turns are internal orchestration detail,
                    // not part of the visible conversation.
                    continue;
                }
                $text = message_content::get_text($message->contentjson);
                $messages[] = [
                    'publicid' => $message->publicid,
                    'role' => $message->role,
                    'status' => $message->status,
                    'text' => $text,
                    'formattedtext' => $message->role === 'assistant'
                        ? format_text($text, FORMAT_MARKDOWN, ['context' => $context, 'filter' => false])
                        : '',
                    'timecreated' => (int) $message->timecreated,
                ];
            }
        }

        return [
            'selected' => $selected ? $selected->publicid : '',
            'conversations' => array_map(static fn($record): array => [
                'publicid' => $record->publicid,
                'title' => $record->title ?: get_string('chat:untitledconversation', 'block_aiassistant'),
                'status' => $record->status,
                'timemodified' => (int) $record->timemodified,
            ], $conversations),
            'messages' => $messages,
        ];
    }

    /**
     * Describe this external function's return structure.
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'selected' => new external_value(PARAM_ALPHANUMEXT, 'Selected conversation UUID'),
            'conversations' => new external_multiple_structure(new external_single_structure([
                'publicid' => new external_value(PARAM_ALPHANUMEXT, 'Conversation UUID'),
                'title' => new external_value(PARAM_TEXT, 'Conversation title'),
                'status' => new external_value(PARAM_ALPHA, 'Conversation lifecycle status'),
                'timemodified' => new external_value(PARAM_INT, 'Last modification timestamp'),
            ])),
            'messages' => new external_multiple_structure(new external_single_structure([
                'publicid' => new external_value(PARAM_ALPHANUMEXT, 'Message UUID'),
                'role' => new external_value(PARAM_ALPHA, 'Normalised role'),
                'status' => new external_value(PARAM_ALPHA, 'Message lifecycle status'),
                'text' => new external_value(PARAM_RAW, 'Plain message text'),
                'formattedtext' => new external_value(PARAM_RAW, 'Sanitised Markdown rendered by Moodle'),
                'timecreated' => new external_value(PARAM_INT, 'Creation timestamp'),
            ])),
        ]);
    }
}
