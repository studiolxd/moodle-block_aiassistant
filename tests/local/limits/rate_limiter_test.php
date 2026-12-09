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

namespace block_aiassistant\local\limits;

use advanced_testcase;
use block_aiassistant\local\conversation\repository;
use block_aiassistant\local\conversation\run_repository;
use context_block;
use context_course;
use moodle_exception;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\limits\rate_limiter::class)]
/**
 * Rate, daily quota, and concurrency limit enforcement tests.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\local\limits\rate_limiter
 */
final class rate_limiter_test extends advanced_testcase {
    /**
     * A user is blocked once they reach the rolling window request limit.
     */
    public function test_enforce_blocks_at_window_limit(): void {
        global $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('ratelimitwindow', 600, 'block_aiassistant');
        set_config('ratelimitrequests', 2, 'block_aiassistant');
        set_config('dailyrequests', 0, 'block_aiassistant');
        set_config('maxconcurrentuser', 0, 'block_aiassistant');
        set_config('maxconcurrentcourse', 0, 'block_aiassistant');
        [$placementid, $connectionid, , $blockcontext] = $this->create_placement_and_connection();
        $conversation = (new repository())->create($placementid);
        $runs = new run_repository();
        $limiter = new rate_limiter();

        $limiter->enforce($blockcontext, (int) $USER->id);
        $runs->start((int) $conversation->id, 'window-1', 'Hi', $connectionid, 'test-chat-model');
        $limiter->enforce($blockcontext, (int) $USER->id);
        $runs->start((int) $conversation->id, 'window-2', 'Hi', $connectionid, 'test-chat-model');

        $this->expectException(moodle_exception::class);
        $limiter->enforce($blockcontext, (int) $USER->id);
    }

    /**
     * A user is blocked once they reach the daily request limit.
     */
    public function test_enforce_blocks_at_daily_limit(): void {
        global $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('ratelimitrequests', 0, 'block_aiassistant');
        set_config('dailyrequests', 1, 'block_aiassistant');
        set_config('maxconcurrentuser', 0, 'block_aiassistant');
        set_config('maxconcurrentcourse', 0, 'block_aiassistant');
        [$placementid, $connectionid, , $blockcontext] = $this->create_placement_and_connection();
        $conversation = (new repository())->create($placementid);
        (new run_repository())->start((int) $conversation->id, 'daily-1', 'Hi', $connectionid, 'test-chat-model');

        $this->expectException(moodle_exception::class);
        (new rate_limiter())->enforce($blockcontext, (int) $USER->id);
    }

    /**
     * A user is blocked once their active generations reach the concurrency limit.
     */
    public function test_enforce_blocks_at_concurrent_user_limit(): void {
        global $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('ratelimitrequests', 0, 'block_aiassistant');
        set_config('dailyrequests', 0, 'block_aiassistant');
        set_config('maxconcurrentuser', 1, 'block_aiassistant');
        set_config('maxconcurrentcourse', 0, 'block_aiassistant');
        [$placementid, $connectionid, , $blockcontext] = $this->create_placement_and_connection();
        $conversation = (new repository())->create($placementid);
        (new run_repository())->start((int) $conversation->id, 'active-1', 'Hi', $connectionid, 'test-chat-model');

        $this->expectException(moodle_exception::class);
        (new rate_limiter())->enforce($blockcontext, (int) $USER->id);
    }

    /**
     * A course is blocked once its active generations reach the course concurrency limit.
     */
    public function test_enforce_blocks_at_concurrent_course_limit(): void {
        global $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('ratelimitrequests', 0, 'block_aiassistant');
        set_config('dailyrequests', 0, 'block_aiassistant');
        set_config('maxconcurrentuser', 0, 'block_aiassistant');
        set_config('maxconcurrentcourse', 1, 'block_aiassistant');
        [$placementid, $connectionid, $course, $blockcontext] = $this->create_placement_and_connection();
        $conversation = (new repository())->create($placementid);
        (new run_repository())->start((int) $conversation->id, 'course-1', 'Hi', $connectionid, 'test-chat-model');

        $coursecontext = context_course::instance($course->id);
        $this->expectException(moodle_exception::class);
        (new rate_limiter())->enforce($coursecontext, (int) $USER->id);
    }

    /**
     * Create a course, block placement, assistant, and connection for rate-limit tests.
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
