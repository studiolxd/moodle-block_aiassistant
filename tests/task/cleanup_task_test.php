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

namespace block_aiassistant\task;

use advanced_testcase;
use block_aiassistant\local\chat\response_event;
use block_aiassistant\local\conversation\repository;
use block_aiassistant\local\conversation\run_repository;
use context_course;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\task\cleanup_task::class)]
/**
 * Retention cleanup task tests.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\task\cleanup_task
 */
final class cleanup_task_test extends advanced_testcase {
    /**
     * Conversations past their retention deadline are cascade-deleted with their runs and usage.
     */
    public function test_cleanup_deletes_expired_conversations_and_cascades(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        [$placementid, $connectionid] = $this->create_placement_and_connection();
        $conversation = (new repository())->create($placementid);
        $runs = new run_repository();
        $run = $runs->start(
            (int) $conversation->id,
            'cleanup-request',
            'Hello',
            $connectionid,
            'test-chat-model'
        );
        $runs->apply_event((int) $run->id, new response_event('response.started', 1));
        $runs->apply_event((int) $run->id, new response_event('usage.updated', 2, ['inputtokens' => 5]));
        $runs->apply_event((int) $run->id, new response_event('text.delta', 3, ['text' => 'Hi']));
        $runs->apply_event((int) $run->id, new response_event('response.completed', 4, ['finishreason' => 'stop']));

        $DB->set_field('block_aiassistant_conv', 'expiresat', time() - DAYSECS, ['id' => $conversation->id]);

        $task = new cleanup_task();
        $task->execute();

        $this->assertFalse($DB->record_exists('block_aiassistant_conv', ['id' => $conversation->id]));
        $this->assertFalse($DB->record_exists('block_aiassistant_msg', ['conversationid' => $conversation->id]));
        $this->assertFalse($DB->record_exists('block_aiassistant_run', ['id' => $run->id]));
        $this->assertFalse($DB->record_exists('block_aiassistant_usage', ['runid' => $run->id]));
    }

    /**
     * Usage and audit records are pruned by age, and old failed-run error detail is scrubbed in place.
     */
    public function test_cleanup_prunes_old_usage_audit_and_scrubs_run_errors(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('usageretentiondays', 30, 'block_aiassistant');
        set_config('auditretentiondays', 30, 'block_aiassistant');
        set_config('errorretentiondays', 30, 'block_aiassistant');
        [$placementid, $connectionid, $course] = $this->create_placement_and_connection();
        $coursecontext = context_course::instance($course->id);
        $old = time() - (60 * DAYSECS);

        $usageid = (int) $DB->insert_record('block_aiassistant_usage', (object) [
            'connectionid' => $connectionid,
            'contextid' => $coursecontext->id,
            'operation' => 'chat',
            'inputunits' => 1,
            'outputunits' => 1,
            'cachedunits' => 0,
            'estimatedcost' => 0,
            'currency' => 'USD',
            'timecreated' => $old,
        ]);
        $auditid = (int) $DB->insert_record('block_aiassistant_audit', (object) [
            'contextid' => $coursecontext->id,
            'actorid' => $USER->id,
            'actioncode' => 'test:old-action',
            'timecreated' => $old,
        ]);

        $conversation = (new repository())->create($placementid);
        $run = (new run_repository())->start(
            (int) $conversation->id,
            'error-request',
            'Hello',
            $connectionid,
            'test-chat-model'
        );
        $DB->update_record('block_aiassistant_run', (object) [
            'id' => $run->id,
            'status' => 'failed',
            'errorcode' => 'provider_failed',
            'errormessage' => 'Old provider failure detail',
            'providerrequestid' => 'remote/old-request',
            'timecreated' => $old,
        ]);

        (new cleanup_task())->execute();

        $this->assertFalse($DB->record_exists('block_aiassistant_usage', ['id' => $usageid]));
        $this->assertFalse($DB->record_exists('block_aiassistant_audit', ['id' => $auditid]));
        $scrubbedrun = $DB->get_record('block_aiassistant_run', ['id' => $run->id], '*', MUST_EXIST);
        $this->assertSame('failed', $scrubbedrun->status);
        $this->assertSame('provider_failed', $scrubbedrun->errorcode);
        $this->assertNull($scrubbedrun->errormessage);
        $this->assertNull($scrubbedrun->providerrequestid);
    }

    /**
     * Create a course, block placement, and assistant for cleanup task tests.
     *
     * @return array{0: int, 1: int, 2: object}
     */
    private function create_placement_and_connection(): array {
        global $DB, $USER;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $coursecontext = context_course::instance($course->id);
        $block = $generator->create_block('aiassistant', ['parentcontextid' => $coursecontext->id]);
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
        return [$placementid, $connectionid, $course];
    }
}
