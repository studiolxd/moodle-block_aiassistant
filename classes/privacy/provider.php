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

namespace block_aiassistant\privacy;

use block_aiassistant\local\conversation\cascade_deleter;
use block_aiassistant\local\conversation\message_content;
use context;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use stdClass;

/**
 * Privacy provider for user conversations, usage, and audit records.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * Declare the personal data this plugin stores, including data sent to chat providers.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('block_aiassistant_conv', [
            'userid' => 'privacy:metadata:block_aiassistant_conv:userid',
            'title' => 'privacy:metadata:block_aiassistant_conv:title',
            'status' => 'privacy:metadata:block_aiassistant_conv:status',
            'timecreated' => 'privacy:metadata:block_aiassistant_conv:timecreated',
            'timemodified' => 'privacy:metadata:block_aiassistant_conv:timemodified',
        ], 'privacy:metadata:block_aiassistant_conv');
        $collection->add_database_table('block_aiassistant_msg', [
            'role' => 'privacy:metadata:block_aiassistant_msg:role',
            'contentjson' => 'privacy:metadata:block_aiassistant_msg:contentjson',
            'createdby' => 'privacy:metadata:block_aiassistant_msg:createdby',
            'timecreated' => 'privacy:metadata:block_aiassistant_msg:timecreated',
        ], 'privacy:metadata:block_aiassistant_msg');
        $collection->add_database_table('block_aiassistant_run', [
            'modelcode' => 'privacy:metadata:block_aiassistant_run:modelcode',
            'status' => 'privacy:metadata:block_aiassistant_run:status',
            'timecreated' => 'privacy:metadata:block_aiassistant_run:timecreated',
        ], 'privacy:metadata:block_aiassistant_run');
        $collection->add_database_table('block_aiassistant_usage', [
            'userid' => 'privacy:metadata:block_aiassistant_usage:userid',
            'inputunits' => 'privacy:metadata:block_aiassistant_usage:inputunits',
            'outputunits' => 'privacy:metadata:block_aiassistant_usage:outputunits',
            'timecreated' => 'privacy:metadata:block_aiassistant_usage:timecreated',
        ], 'privacy:metadata:block_aiassistant_usage');
        $collection->add_database_table('block_aiassistant_audit', [
            'actorid' => 'privacy:metadata:block_aiassistant_audit:actorid',
            'actioncode' => 'privacy:metadata:block_aiassistant_audit:actioncode',
            'timecreated' => 'privacy:metadata:block_aiassistant_audit:timecreated',
        ], 'privacy:metadata:block_aiassistant_audit');
        $collection->add_external_location_link('aiprovider', [
            'message' => 'privacy:metadata:block_aiassistant_msg:contentjson',
        ], 'privacy:metadata:externalpurpose');
        return $collection;
    }

    /**
     * List every context holding personal data for the given user.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $contextlist->add_from_sql(
            'SELECT contextid FROM {block_aiassistant_conv} WHERE userid = :convuserid',
            ['convuserid' => $userid]
        );
        $contextlist->add_from_sql(
            'SELECT contextid FROM {block_aiassistant_usage} WHERE userid = :usageuserid',
            ['usageuserid' => $userid]
        );
        $contextlist->add_from_sql(
            'SELECT contextid FROM {block_aiassistant_audit} WHERE actorid = :auditactorid',
            ['auditactorid' => $userid]
        );
        return $contextlist;
    }

    /**
     * Add every user referenced by conversations, usage, or audit records in the given context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        $userlist->add_from_sql(
            'userid',
            'SELECT userid FROM {block_aiassistant_conv} WHERE contextid = :convcontextid',
            ['convcontextid' => $context->id]
        );
        $userlist->add_from_sql(
            'userid',
            'SELECT userid FROM {block_aiassistant_usage} WHERE contextid = :usagecontextid AND userid IS NOT NULL',
            ['usagecontextid' => $context->id]
        );
        $userlist->add_from_sql(
            'userid',
            'SELECT actorid AS userid FROM {block_aiassistant_audit} '
                . 'WHERE contextid = :auditcontextid AND actorid IS NOT NULL',
            ['auditcontextid' => $context->id]
        );
    }

    /**
     * Export every conversation, usage, and audit record the user owns in the approved contexts.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            self::export_conversations($context, $userid);
            self::export_usage($context, $userid);
            self::export_audit($context, $userid);
        }
    }

    /**
     * Fully erase all placement data within a context, regardless of owner.
     *
     * @param context $context
     */
    public static function delete_data_for_all_users_in_context(context $context): void {
        global $DB;

        $conversationids = $DB->get_fieldset_select(
            'block_aiassistant_conv',
            'id',
            'contextid = :contextid',
            ['contextid' => $context->id]
        );
        cascade_deleter::delete($conversationids);
        $DB->delete_records('block_aiassistant_usage', ['contextid' => $context->id]);
        $DB->set_field('block_aiassistant_audit', 'actorid', null, ['contextid' => $context->id]);
    }

    /**
     * Erase one user's conversations, usage, and audit attribution across the approved contexts.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            self::delete_for_user_in_context($context, $userid);
        }
    }

    /**
     * Erase the approved users' conversations, usage, and audit attribution within one context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        $context = $userlist->get_context();
        foreach ($userlist->get_userids() as $userid) {
            self::delete_for_user_in_context($context, (int) $userid);
        }
    }

    /**
     * Delete one user's conversations and usage, and anonymise their audit records, in a context.
     * @param context $context
     * @param int $userid
     */
    private static function delete_for_user_in_context(context $context, int $userid): void {
        global $DB;

        $conversationids = $DB->get_fieldset_select(
            'block_aiassistant_conv',
            'id',
            'contextid = :contextid AND userid = :userid',
            ['contextid' => $context->id, 'userid' => $userid]
        );
        cascade_deleter::delete($conversationids);
        $DB->delete_records('block_aiassistant_usage', ['contextid' => $context->id, 'userid' => $userid]);
        $DB->set_field('block_aiassistant_audit', 'actorid', null, [
            'contextid' => $context->id,
            'actorid' => $userid,
        ]);
    }

    /**
     * Export one user's conversations and their messages in a context.
     * @param context $context
     * @param int $userid
     */
    private static function export_conversations(context $context, int $userid): void {
        global $DB;

        $conversations = $DB->get_records('block_aiassistant_conv', [
            'contextid' => $context->id,
            'userid' => $userid,
        ]);
        foreach ($conversations as $conversation) {
            $messages = $DB->get_records(
                'block_aiassistant_msg',
                ['conversationid' => $conversation->id],
                'sequence ASC'
            );
            $exportedmessages = array_map(static fn(stdClass $message): stdClass => (object) [
                'role' => $message->role,
                'status' => $message->status,
                'text' => self::export_message_text($message->contentjson),
                'timecreated' => transform::datetime((int) $message->timecreated),
            ], array_values($messages));
            writer::with_context($context)->export_data(
                [get_string('privacy:conversationpath', 'block_aiassistant', $conversation->publicid)],
                (object) [
                    'title' => $conversation->title,
                    'status' => $conversation->status,
                    'timecreated' => transform::datetime((int) $conversation->timecreated),
                    'timemodified' => transform::datetime((int) $conversation->timemodified),
                    'messages' => $exportedmessages,
                ]
            );
        }
    }

    /**
     * Render any persisted message content block as readable export text.
     *
     * @param string $contentjson
     */
    private static function export_message_text(string $contentjson): string {
        return match (message_content::block_type($contentjson)) {
            'tool_calls' => implode(', ', array_map(
                static fn(array $call): string => (string) ($call['name'] ?? ''),
                message_content::get_tool_calls($contentjson)
            )),
            'tool_result' => json_encode(
                message_content::get_tool_result($contentjson)['result'],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
            ),
            default => message_content::get_text($contentjson),
        };
    }

    /**
     * Export one user's normalised token usage records in a context.
     * @param context $context
     * @param int $userid
     */
    private static function export_usage(context $context, int $userid): void {
        global $DB;

        $records = $DB->get_records('block_aiassistant_usage', [
            'contextid' => $context->id,
            'userid' => $userid,
        ]);
        if (!$records) {
            return;
        }
        $exported = array_map(static fn(stdClass $record): stdClass => (object) [
            'modelcode' => $record->modelcode,
            'inputunits' => (int) $record->inputunits,
            'outputunits' => (int) $record->outputunits,
            'timecreated' => transform::datetime((int) $record->timecreated),
        ], array_values($records));
        writer::with_context($context)->export_data(
            [get_string('privacy:metadata:block_aiassistant_usage', 'block_aiassistant')],
            (object) ['usage' => $exported]
        );
    }

    /**
     * Export one user's security audit records in a context.
     * @param context $context
     * @param int $userid
     */
    private static function export_audit(context $context, int $userid): void {
        global $DB;

        $records = $DB->get_records('block_aiassistant_audit', [
            'contextid' => $context->id,
            'actorid' => $userid,
        ]);
        if (!$records) {
            return;
        }
        $exported = array_map(static fn(stdClass $record): stdClass => (object) [
            'actioncode' => $record->actioncode,
            'timecreated' => transform::datetime((int) $record->timecreated),
        ], array_values($records));
        writer::with_context($context)->export_data(
            [get_string('privacy:metadata:block_aiassistant_audit', 'block_aiassistant')],
            (object) ['audit' => $exported]
        );
    }
}
