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

namespace block_aiassistant;

use advanced_testcase;
use context_course;
use moodle_page;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/blocks/moodleblock.class.php');
require_once($CFG->dirroot . '/blocks/aiassistant/block_aiassistant.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant::class)]
/**
 * Block lifecycle integration tests.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant
 */
final class block_aiassistant_test extends advanced_testcase {
    /**
     * Saving the block creates its placement while configdata remains minimal.
     */
    public function test_instance_config_saves_only_placement_reference(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $coursecontext = context_course::instance($course->id);
        $assistantid = (new \block_aiassistant\local\assistant\repository())->create($coursecontext, [
            'name' => 'Reusable assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $block = $this->create_block($course);

        $block->instance_config_save((object) [
            'method' => 'existing',
            'assistantid' => $assistantid,
            'newassistantname' => 'Must not be stored',
        ]);

        $placement = $DB->get_record('block_aiassistant_place', [
            'blockinstanceid' => $block->instance->id,
        ], '*', MUST_EXIST);
        $configdata = $DB->get_field('block_instances', 'configdata', [
            'id' => $block->instance->id,
        ], MUST_EXIST);
        $config = unserialize_object(base64_decode($configdata));

        $this->assertSame($assistantid, (int) $placement->assistantid);
        $this->assertEquals((object) [
            'placementid' => (int) $placement->id,
            'presentation' => 'inherit',
        ], $config);
        $content = $block->get_content();
        $this->assertStringContainsString('Reusable assistant', $block->get_title());
        $this->assertStringContainsString('Pending configuration', $content->text);
    }

    /**
     * With no explicit override, a placement follows the site-wide default presentation.
     */
    public function test_instance_config_inherits_site_default_presentation(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('defaultpresentation', 'modal', 'block_aiassistant');
        $course = $this->getDataGenerator()->create_course();
        $coursecontext = context_course::instance($course->id);
        $assistantid = (new \block_aiassistant\local\assistant\repository())->create($coursecontext, [
            'name' => 'Inherited presentation assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $block = $this->create_block($course);

        $block->instance_config_save((object) [
            'method' => 'existing',
            'assistantid' => $assistantid,
        ]);
        $configdata = $DB->get_field('block_instances', 'configdata', [
            'id' => $block->instance->id,
        ], MUST_EXIST);
        $block->config = unserialize_object(base64_decode($configdata));

        $this->assertSame('inherit', $block->config->presentation);
        $content = $block->get_content()->text;
        $this->assertStringContainsString('data-bs-toggle="modal"', $content);
    }

    /**
     * Inline creation owns the new assistant at the closest supported context.
     */
    public function test_instance_config_can_create_assistant_inline(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $block = $this->create_block($course);

        $block->instance_config_save((object) [
            'method' => 'new',
            'newassistantname' => 'Inline assistant',
            'newassistantdescription' => 'Created from the block form',
            'newassistantenabled' => 1,
        ]);

        $placement = $DB->get_record('block_aiassistant_place', [
            'blockinstanceid' => $block->instance->id,
        ], '*', MUST_EXIST);
        $assistant = $DB->get_record('block_aiassistant_asst', [
            'id' => $placement->assistantid,
        ], '*', MUST_EXIST);
        $this->assertSame('Inline assistant', $assistant->name);
        $this->assertSame(context_course::instance($course->id)->id, (int) $assistant->contextid);
    }

    /**
     * Presentation is selected independently for each block placement.
     */
    public function test_instance_config_saves_presentation_mode(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $coursecontext = context_course::instance($course->id);
        $assistantid = (new \block_aiassistant\local\assistant\repository())->create($coursecontext, [
            'name' => 'Modal assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $block = $this->create_block($course);

        $block->instance_config_save((object) [
            'method' => 'existing',
            'assistantid' => $assistantid,
            'presentation' => 'modal',
        ]);
        $configdata = $DB->get_field('block_instances', 'configdata', [
            'id' => $block->instance->id,
        ], MUST_EXIST);
        $block->config = unserialize_object(base64_decode($configdata));

        $this->assertSame('modal', $block->config->presentation);
        $content = $block->get_content()->text;
        $this->assertStringContainsString('data-bs-toggle="modal"', $content);
        $this->assertStringContainsString('data-aiassistant-portal', $content);

        $block->config->presentation = 'floating';
        $block->content = null;
        $floatingcontent = $block->get_content()->text;
        $this->assertStringContainsString('data-aiassistant-portal', $floatingcontent);
        $placement = (new \block_aiassistant\local\placement\repository())
            ->get_with_assistant((int) $block->instance->id);
        $view = \block_aiassistant\local\output\chat_view::build(
            $placement,
            $block->context,
            'test-floating-root',
            true
        );
        $jsconfig = json_decode($view['jsconfig'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($jsconfig['hideBlockShell']);
        $this->assertFalse($jsconfig['chatReady']);
        $this->assertSame('', $jsconfig['welcomeMessage']);
        $this->assertNotEmpty($jsconfig['userAvatarUrl']);
    }

    /**
     * Construct a course page and return a loaded assistant block instance.
     * @param \stdClass $course
     */
    private function create_block(\stdClass $course): \block_aiassistant {
        $page = $this->construct_page($course);
        $page->blocks->add_block_at_end_of_default_region('aiassistant');

        $page = $this->construct_page($course);
        $page->blocks->load_blocks();
        $blocks = $page->blocks->get_blocks_for_region($page->blocks->get_default_region());
        return end($blocks);
    }

    /**
     * Construct a block-capable course page.
     * @param \stdClass $course
     */
    private function construct_page(\stdClass $course): moodle_page {
        $page = new moodle_page();
        $page->set_context(context_course::instance($course->id));
        $page->set_course($course);
        $page->set_pagelayout('standard');
        $page->set_pagetype('course-view');
        $page->blocks->load_blocks();
        return $page;
    }
}
