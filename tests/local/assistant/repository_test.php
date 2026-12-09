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

namespace block_aiassistant\local\assistant;

use advanced_testcase;
use context_course;
use context_coursecat;
use context_module;
use context_system;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\assistant\repository::class)]
/**
 * Assistant repository tests.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\local\assistant\repository
 */
final class repository_test extends advanced_testcase {
    /**
     * Creation owns a scope and knowledge base; deletion removes that graph.
     */
    public function test_assistant_lifecycle(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $repository = new repository();
        $context = context_system::instance();

        $assistantid = $repository->create($context, $this->assistant_data());
        $assistant = $repository->get_managed($assistantid);
        $scope = $DB->get_record(
            'block_aiassistant_cfgscope',
            ['id' => $assistant->configscopeid],
            '*',
            MUST_EXIST
        );
        $globalscope = $DB->get_record(
            'block_aiassistant_cfgscope',
            ['scopekind' => 'global'],
            '*',
            MUST_EXIST
        );

        $this->assertSame('pending_configuration', $assistant->status);
        $this->assertSame('assistant', $scope->scopekind);
        $this->assertSame($globalscope->id, $scope->parentid);
        $this->assertTrue($DB->record_exists('block_aiassistant_kbase', [
            'scopeid' => $scope->id,
            'kind' => 'assistant',
        ]));
        $this->assertTrue($DB->record_exists('block_aiassistant_audit', [
            'actioncode' => 'assistant.created',
            'targetid' => $assistantid,
        ]));

        $repository->update($assistantid, $this->assistant_data([
            'name' => 'Updated assistant',
            'enabled' => 0,
        ]));
        $updated = $repository->get_managed($assistantid);
        $this->assertSame('Updated assistant', $updated->name);
        $this->assertSame('disabled', $updated->status);

        $repository->delete($assistantid);
        $this->assertFalse($DB->record_exists('block_aiassistant_asst', ['id' => $assistantid]));
        $this->assertFalse($DB->record_exists('block_aiassistant_cfgscope', ['id' => $scope->id]));
        $this->assertFalse($DB->record_exists('block_aiassistant_kbase', ['scopeid' => $scope->id]));
        $this->assertTrue($DB->record_exists('block_aiassistant_audit', [
            'actioncode' => 'assistant.deleted',
            'targetid' => $assistantid,
        ]));
    }

    /**
     * A course sees assistants owned by itself and its ancestors, but not siblings.
     */
    public function test_visible_assistants_follow_context_ancestry(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $category = $generator->create_category();
        $course = $generator->create_course(['category' => $category->id]);
        $sibling = $generator->create_course(['category' => $category->id]);
        $repository = new repository();

        $siteid = $repository->create(context_system::instance(), $this->assistant_data(['name' => 'Site']));
        $categoryid = $repository->create(
            context_coursecat::instance($category->id),
            $this->assistant_data(['name' => 'Category'])
        );
        $courseid = $repository->create(
            context_course::instance($course->id),
            $this->assistant_data(['name' => 'Course'])
        );
        $repository->create(
            context_course::instance($sibling->id),
            $this->assistant_data(['name' => 'Sibling'])
        );
        $disabledid = $repository->create(
            context_system::instance(),
            $this->assistant_data(['name' => 'Disabled', 'enabled' => 0])
        );

        $visibleids = array_map(
            static fn($assistant): int => (int) $assistant->id,
            $repository->get_visible(context_course::instance($course->id))
        );
        $this->assertContains($siteid, $visibleids);
        $this->assertContains($categoryid, $visibleids);
        $this->assertContains($courseid, $visibleids);
        $this->assertNotContains($disabledid, $visibleids);
        $this->assertCount(3, $visibleids);
        $allids = array_map(
            static fn($assistant): int => (int) $assistant->id,
            $repository->get_all_managed()
        );
        $this->assertContains($siteid, $allids);
        $this->assertContains($categoryid, $allids);
        $this->assertContains($courseid, $allids);
        $this->assertContains($disabledid, $allids);
        $this->assertCount(5, $allids);
    }

    /**
     * Activity-module contexts cannot own reusable assistants in v1.
     */
    public function test_invalid_owner_context_is_rejected(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $repository = new repository();

        $this->expectException(\moodle_exception::class);
        $repository->create(context_module::instance($page->cmid), $this->assistant_data());
    }

    /**
     * The avatar filemanager area round-trips: save, resolve URL, replace, and delete.
     */
    public function test_avatar_is_saved_resolved_and_cleaned_up(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $repository = new repository();
        $context = context_system::instance();

        $assistantid = $repository->create($context, $this->assistant_data([
            'avatarfile' => $this->create_draft_avatar('first.png'),
        ]));
        $assistant = $repository->get_managed($assistantid);
        $this->assertNotNull($repository->get_avatar_url($assistant));

        $defaults = (object) [];
        $repository->prepare_avatar_draft_area($assistant, $defaults);
        $this->assertNotEmpty($defaults->avatarfile);

        $repository->update($assistantid, $this->assistant_data([
            'avatarfile' => $this->create_draft_avatar('second.png'),
        ]));
        $files = get_file_storage()->get_area_files(
            $context->id,
            'block_aiassistant',
            'avatar',
            $assistantid,
            'itemid',
            false
        );
        $this->assertCount(1, $files);
        $this->assertSame('second.png', reset($files)->get_filename());

        $repository->delete($assistantid);
        $this->assertSame([], get_file_storage()->get_area_files(
            $context->id,
            'block_aiassistant',
            'avatar',
            $assistantid,
            'itemid',
            false
        ));
    }

    /**
     * Create a draft-area image file and return its draft item id.
     *
     * @param string $filename
     */
    private function create_draft_avatar(string $filename): int {
        global $USER;

        $draftitemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => $filename,
        ], 'fake image bytes');
        return $draftitemid;
    }

    /**
     * Construct valid repository input with selected overrides.
     *
     * @param array $overrides (array<string, mixed>.)
     * @return array<string, mixed>
     */
    private function assistant_data(array $overrides = []): array {
        return array_replace([
            'name' => 'Test assistant',
            'description' => 'Test description',
            'enabled' => 1,
        ], $overrides);
    }
}
