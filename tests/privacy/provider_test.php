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

use block_aiassistant\local\chat\response_event;
use block_aiassistant\local\conversation\repository;
use block_aiassistant\local\conversation\run_repository;
use context_block;
use context_course;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\privacy\provider::class)]
/**
 * Privacy API export and erasure tests.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\privacy\provider
 */
final class provider_test extends provider_testcase {
    /**
     * A user's conversation context is discoverable and exports its content.
     */
    public function test_get_contexts_for_userid_and_export(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$placementid, $connectionid, , $blockcontext] = $this->create_placement_and_connection();
        $conversation = (new repository())->create($placementid, 'My export test');
        $runs = new run_repository();
        $run = $runs->start((int) $conversation->id, 'privacy-export', 'Hello there', $connectionid, 'test-chat-model');
        $runs->apply_event((int) $run->id, new response_event('response.started', 1));
        $runs->apply_event((int) $run->id, new response_event('text.delta', 2, ['text' => 'Hi!']));
        $runs->apply_event((int) $run->id, new response_event('response.completed', 3, ['finishreason' => 'stop']));

        global $USER;
        $contextlist = provider::get_contexts_for_userid((int) $USER->id);
        $this->assertContains((int) $blockcontext->id, array_map(
            static fn($context): int => (int) $context->id,
            $contextlist->get_contexts()
        ));

        $approved = new approved_contextlist($USER, 'block_aiassistant', [$blockcontext->id]);
        provider::export_user_data($approved);

        $exported = writer::with_context($blockcontext)->get_data([
            get_string('privacy:conversationpath', 'block_aiassistant', $conversation->publicid),
        ]);
        $this->assertNotFalse($exported);
        $this->assertSame('My export test', $exported->title);
        $this->assertCount(2, $exported->messages);
    }

    /**
     * Deleting for a user removes their conversations and usage but keeps the audit trail anonymised.
     */
    public function test_delete_data_for_user(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        [$placementid, $connectionid, , $blockcontext] = $this->create_placement_and_connection();
        $conversation = (new repository())->create($placementid);
        (new run_repository())->start((int) $conversation->id, 'privacy-delete', 'Hello', $connectionid, 'test-chat-model');
        $auditid = (int) $DB->insert_record('block_aiassistant_audit', (object) [
            'contextid' => $blockcontext->id,
            'actorid' => $USER->id,
            'actioncode' => 'test:action',
            'timecreated' => time(),
        ]);

        $approved = new approved_contextlist($USER, 'block_aiassistant', [$blockcontext->id]);
        provider::delete_data_for_user($approved);

        $this->assertFalse($DB->record_exists('block_aiassistant_conv', ['id' => $conversation->id]));
        $auditrecord = $DB->get_record('block_aiassistant_audit', ['id' => $auditid], '*', MUST_EXIST);
        $this->assertNull($auditrecord->actorid);
    }

    /**
     * The userlist provider surfaces conversation owners and honours bulk deletion by user.
     */
    public function test_userlist_provider(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        [$placementid, , , $blockcontext] = $this->create_placement_and_connection();
        (new repository())->create($placementid);

        $userlist = new userlist($blockcontext, 'block_aiassistant');
        provider::get_users_in_context($userlist);
        $this->assertContains((int) $USER->id, array_map('intval', $userlist->get_userids()));

        $approved = new approved_userlist($blockcontext, 'block_aiassistant', [(int) $USER->id]);
        provider::delete_data_for_users($approved);
        $this->assertSame(0, $DB->count_records('block_aiassistant_conv', ['contextid' => $blockcontext->id]));
    }

    /**
     * Create a course, block placement, assistant, and connection for privacy tests.
     *
     * @return array{0: int, 1: int, 2: object, 3: context_block}
     */
    private function create_placement_and_connection(): array {
        global $DB, $USER;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $coursecontext = context_course::instance($course->id);
        $block = $generator->create_block('aiassistant', ['parentcontextid' => $coursecontext->id]);
        $blockcontext = context_block::instance($block->id);
        $assistantid = (new \block_aiassistant\local\assistant\repository())->create($coursecontext, [
            'name' => 'Test assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $placementid = (new \block_aiassistant\local\placement\repository())->save(
            (int) $block->id,
            $assistantid
        );
        $now = time();
        $connectionid = (int) $DB->insert_record('block_aiassistant_conn', (object) [
            'name' => 'Test connection',
            'providercode' => 'openai',
            'adapterversion' => '1',
            'enabled' => 1,
            'status' => 'ready',
            'nonsecretjson' => '{}',
            'lastchecked' => $now,
            'lastcheckerror' => null,
            'createdby' => (int) $USER->id,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        return [$placementid, $connectionid, $course, $blockcontext];
    }
}
