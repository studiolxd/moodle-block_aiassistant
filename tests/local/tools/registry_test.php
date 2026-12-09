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

namespace block_aiassistant\local\tools;

use advanced_testcase;
use context_block;
use context_course;
use context_system;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\tools\registry::class)]
/**
 * Built-in read tool tests against a real course, run, and grade fixture.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\local\tools\registry
 */
final class registry_test extends advanced_testcase {
    /**
     * The registry resolves every known tool name and drops unknown ones.
     */
    public function test_registry_resolves_known_tools_only(): void {
        $tools = registry::resolve(['course_info', 'not_a_real_tool', 'course_progress']);

        $this->assertCount(2, $tools);
        $this->assertSame('course_info', $tools[0]->get_name());
        $this->assertSame('course_progress', $tools[1]->get_name());
        $this->assertContains('course_participants', registry::names());
    }

    /**
     * course_info reports only sections and activities visible to the acting user.
     */
    public function test_course_info_tool_reports_visible_content(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['fullname' => 'Tool Test Course']);
        $context = context_course::instance($course->id);
        $page = $generator->create_module('page', ['course' => $course->id, 'name' => 'Visible page']);
        $hidden = $generator->create_module('page', [
            'course' => $course->id,
            'name' => 'Hidden page',
            'visible' => 0,
        ]);
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');

        $result = (new course_info_tool())->execute($context, (int) $student->id, []);

        $this->assertTrue($result['available']);
        $this->assertSame('Tool Test Course', $result['fullname']);
        $activitynames = array_column($result['sections'][0]['activities'] ?? [], 'name');
        $this->assertContains('Visible page', $activitynames);
        $this->assertNotContains('Hidden page', $activitynames);
    }

    /**
     * course_info reports as unavailable outside a course context.
     */
    public function test_course_info_tool_unavailable_outside_course(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $block = $generator->create_block('aiassistant', ['parentcontextid' => context_system::instance()->id]);

        $result = (new course_info_tool())->execute(
            context_block::instance($block->id),
            2,
            []
        );

        $this->assertFalse($result['available']);
        $this->assertSame('not_in_a_course', $result['reason']);
    }

    /**
     * course_progress reports the user's own completion percentage and incomplete activities.
     */
    public function test_progress_tool_reports_incomplete_activities(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        set_config('enablecompletion', 1);
        $course = $generator->create_course(['enablecompletion' => 1]);
        $context = context_course::instance($course->id);
        $generator->create_module('page', [
            'course' => $course->id,
            'name' => 'Tracked page',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);

        $result = (new progress_tool())->execute($context, (int) $student->id, []);

        $this->assertTrue($result['available']);
        $this->assertSame(0.0, $result['progresspercent']);
        $this->assertContains('Tracked page', $result['incompleteactivities']);
    }

    /**
     * course_participants requires the view-participants capability.
     */
    public function test_participants_tool_requires_capability(): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $context = context_course::instance($course->id);
        $teacher = $generator->create_user();
        $student = $generator->create_user();
        $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
        $generator->enrol_user($student->id, $course->id, 'student');
        $studentrole = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
        role_change_permission($studentrole->id, $context, 'moodle/course:viewparticipants', CAP_PREVENT);

        $tool = new participants_tool();
        $asteacher = $tool->execute($context, (int) $teacher->id, []);
        $asstudent = $tool->execute($context, (int) $student->id, []);

        $this->assertTrue($asteacher['available']);
        $this->assertContains(fullname($student), $asteacher['participants']);
        $this->assertFalse($asstudent['available']);
        $this->assertSame('no_permission', $asstudent['reason']);
    }

    /**
     * course_submissions reports the user's own assignment status and due date.
     */
    public function test_submissions_tool_reports_status(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $context = context_course::instance($course->id);
        $duedate = time() + WEEKSECS;
        $generator->create_module('assign', [
            'course' => $course->id,
            'name' => 'Essay',
            'duedate' => $duedate,
        ]);
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');

        $result = (new submissions_tool())->execute($context, (int) $student->id, []);

        $this->assertTrue($result['available']);
        $this->assertCount(1, $result['submissions']);
        $this->assertSame('Essay', $result['submissions'][0]['name']);
        $this->assertSame('new', $result['submissions'][0]['status']);
        $this->assertNotNull($result['submissions'][0]['duedate']);
    }

    /**
     * calendar_events lists an upcoming course event within the requested window.
     */
    public function test_calendar_tool_lists_upcoming_events(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $context = context_course::instance($course->id);
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $generator->create_event([
            'name' => 'Live session',
            'eventtype' => 'course',
            'courseid' => $course->id,
            'timestart' => time() + DAYSECS,
        ]);

        $result = (new calendar_tool())->execute($context, (int) $student->id, ['daysahead' => 7]);

        $this->assertTrue($result['available']);
        $this->assertContains('Live session', array_column($result['events'], 'name'));
    }
}
