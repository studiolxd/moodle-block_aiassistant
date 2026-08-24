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

use context;
use core\uuid;
use core_text;
use moodle_exception;
use stdClass;

/**
 * Authorised persistence boundary for user conversations.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class repository {
    /**
     * Create an active conversation owned by the authenticated user.
     *
     * @param int $placementid
     * @param ?string $title
     */
    public function create(int $placementid, ?string $title = null): stdClass {
        global $DB, $USER;

        $placement = $this->get_active_placement($placementid);
        $context = context::instance_by_id((int) $placement->contextid, MUST_EXIST);
        require_capability('block/aiassistant:use', $context);
        if (!isloggedin() || isguestuser()) {
            throw new moodle_exception('error:persistentguestconversation', 'block_aiassistant');
        }

        $now = time();
        $cleanedtitle = trim((string) $title);
        $record = (object) [
            'publicid' => uuid::generate(),
            'placementid' => $placementid,
            'contextid' => $context->id,
            'userid' => (int) $USER->id,
            'title' => $cleanedtitle === '' ? null : core_text::substr($cleanedtitle, 0, 255),
            'status' => 'active',
            'nextsequence' => 1,
            'expiresat' => $this->expiry_from($now),
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $record->id = (int) $DB->insert_record('block_aiassistant_conv', $record);
        return $record;
    }

    /**
     * Return one conversation after applying owner or oversight permissions.
     *
     * @param int $conversationid
     */
    public function get(int $conversationid): stdClass {
        global $DB;

        $conversation = $DB->get_record('block_aiassistant_conv', ['id' => $conversationid], '*', MUST_EXIST);
        $this->require_can_view($conversation);
        return $conversation;
    }

    /**
     * Return one active conversation and require permission to generate in it.
     *
     * @param int $conversationid
     */
    public function get_for_use(int $conversationid): stdClass {
        global $DB, $USER;

        $conversation = $DB->get_record('block_aiassistant_conv', ['id' => $conversationid], '*', MUST_EXIST);
        $context = context::instance_by_id((int) $conversation->contextid, MUST_EXIST);
        require_capability('block/aiassistant:use', $context);
        if ((int) $conversation->userid !== (int) $USER->id || $conversation->status !== 'active') {
            throw new moodle_exception('error:conversationnotwritable', 'block_aiassistant');
        }
        return $conversation;
    }

    /**
     * Resolve a public UUID without weakening normal use authorisation.
     *
     * @param string $publicid
     */
    public function get_for_use_by_publicid(string $publicid): stdClass {
        global $DB;

        $conversationid = $DB->get_field('block_aiassistant_conv', 'id', ['publicid' => $publicid], MUST_EXIST);
        return $this->get_for_use((int) $conversationid);
    }

    /**
     * List a conversation's messages after checking the caller may view it.
     *
     * @param int $conversationid
     * @return stdClass[] Messages in stable conversation order.
     */
    public function get_messages(int $conversationid): array {
        $this->get($conversationid);
        return $this->load_messages($conversationid);
    }

    /**
     * List a conversation's messages after checking the caller owns it and it isn't archived.
     *
     * @param int $conversationid
     * @return stdClass[] Messages for an owned, writable conversation.
     */
    public function get_messages_for_use(int $conversationid): array {
        $this->get_for_use($conversationid);
        return $this->load_messages($conversationid);
    }

    /**
     * Fetch a conversation's messages in sequence order, without any permission check.
     *
     * @param int $conversationid
     * @return stdClass[]
     */
    private function load_messages(int $conversationid): array {
        global $DB;

        return array_values($DB->get_records(
            'block_aiassistant_msg',
            ['conversationid' => $conversationid],
            'sequence ASC'
        ));
    }

    /**
     * List conversations for a placement, own or supervised, after a capability check.
     *
     * @param int $placementid
     * @param int $limitfrom
     * @param int $limitnum
     * @return stdClass[] Visible conversations for one placement.
     */
    public function get_for_placement(int $placementid, int $limitfrom = 0, int $limitnum = 50): array {
        global $DB, $USER;

        $placement = $DB->get_record('block_aiassistant_place', ['id' => $placementid], '*', MUST_EXIST);
        $context = context::instance_by_id((int) $placement->contextid, MUST_EXIST);
        if (has_capability('block/aiassistant:viewallconversations', $context)) {
            $params = ['placementid' => $placementid];
            $where = 'placementid = :placementid';
        } else {
            require_capability('block/aiassistant:viewownconversations', $context);
            $params = ['placementid' => $placementid, 'userid' => (int) $USER->id];
            $where = 'placementid = :placementid AND userid = :userid';
        }
        return array_values($DB->get_records_select(
            'block_aiassistant_conv',
            $where,
            $params,
            'timemodified DESC, id DESC',
            '*',
            max(0, $limitfrom),
            min(100, max(1, $limitnum))
        ));
    }

    /**
     * List only the current user's own conversations for a placement, never anyone else's.
     *
     * @param int $placementid
     * @param int $limitnum
     * @return stdClass[] Only the current user's conversations, including for supervisors.
     */
    public function get_own_for_placement(int $placementid, int $limitnum = 50): array {
        global $DB, $USER;

        $placement = $DB->get_record('block_aiassistant_place', ['id' => $placementid], '*', MUST_EXIST);
        $context = context::instance_by_id((int) $placement->contextid, MUST_EXIST);
        require_capability('block/aiassistant:viewownconversations', $context);
        return array_values($DB->get_records(
            'block_aiassistant_conv',
            ['placementid' => $placementid, 'userid' => (int) $USER->id],
            'timemodified DESC, id DESC',
            '*',
            0,
            min(100, max(1, $limitnum))
        ));
    }

    /**
     * Archive an owned conversation; completed history remains readable.
     *
     * @param int $conversationid
     */
    public function archive(int $conversationid): void {
        global $DB, $USER;

        $conversation = $this->get($conversationid);
        if ((int) $conversation->userid !== (int) $USER->id) {
            throw new moodle_exception('error:conversationnotwritable', 'block_aiassistant');
        }
        if ($conversation->status === 'active') {
            $DB->update_record('block_aiassistant_conv', (object) [
                'id' => $conversationid,
                'status' => 'archived',
                'timemodified' => time(),
            ]);
        }
    }

    /**
     * Throw unless the current user may view this conversation, own or supervised.
     * @param stdClass $conversation
     */
    private function require_can_view(stdClass $conversation): void {
        global $USER;

        $context = context::instance_by_id((int) $conversation->contextid, MUST_EXIST);
        if ((int) $conversation->userid === (int) $USER->id) {
            require_capability('block/aiassistant:viewownconversations', $context);
            return;
        }
        require_capability('block/aiassistant:viewallconversations', $context);
    }

    /**
     * Fetch an active placement row, or throw if it is missing or inactive.
     * @param int $placementid
     */
    private function get_active_placement(int $placementid): stdClass {
        global $DB;

        $record = $DB->get_record_sql(
            'SELECT p.*
               FROM {block_aiassistant_place} p
               JOIN {block_aiassistant_asst} a ON a.id = p.assistantid
              WHERE p.id = :placementid
                    AND p.status = :placementstatus
                    AND a.status <> :disabled
                    AND a.status <> :deleting',
            [
                'placementid' => $placementid,
                'placementstatus' => 'active',
                'disabled' => 'disabled',
                'deleting' => 'deleting',
            ]
        );
        if (!$record) {
            throw new moodle_exception('error:placementnotavailable', 'block_aiassistant');
        }
        return $record;
    }

    /**
     * Recalculate retention from the latest user-visible activity.
     *
     * @param int $timestamp
     */
    public function expiry_from(int $timestamp): ?int {
        $days = (int) get_config('block_aiassistant', 'conversationretentiondays');
        return $days > 0 ? $timestamp + ($days * DAYSECS) : null;
    }
}
