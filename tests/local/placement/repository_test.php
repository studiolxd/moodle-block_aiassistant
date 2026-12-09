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

namespace block_aiassistant\local\placement;

use advanced_testcase;
use context_block;
use context_course;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\placement\repository::class)]
/**
 * Placement repository tests.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\local\placement\repository
 */
final class repository_test extends advanced_testcase {
    /**
     * A placement owns an inherited scope and an overlay knowledge base.
     */
    public function test_placement_lifecycle_and_assistant_switch(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $coursecontext = context_course::instance($course->id);
        $block = $generator->create_block('aiassistant', ['parentcontextid' => $coursecontext->id]);
        $assistantrepository = new \block_aiassistant\local\assistant\repository();
        $firstid = $assistantrepository->create($coursecontext, $this->assistant_data('First'));
        $secondid = $assistantrepository->create($coursecontext, $this->assistant_data('Second'));
        $repository = new repository();

        $placementid = $repository->save((int) $block->id, $firstid);
        $placement = $repository->get_by_block_instance((int) $block->id);
        $first = $DB->get_record('block_aiassistant_asst', ['id' => $firstid], '*', MUST_EXIST);
        $scope = $DB->get_record('block_aiassistant_cfgscope', [
            'id' => $placement->configscopeid,
        ], '*', MUST_EXIST);

        $this->assertSame($placementid, (int) $placement->id);
        $this->assertSame($firstid, (int) $placement->assistantid);
        $this->assertSame(context_block::instance($block->id)->id, (int) $placement->contextid);
        $this->assertSame('placement', $scope->scopekind);
        $this->assertSame((int) $first->configscopeid, (int) $scope->parentid);
        $this->assertTrue($DB->record_exists('block_aiassistant_kbase', [
            'scopeid' => $scope->id,
            'kind' => 'placement',
        ]));

        $this->assertSame($placementid, $repository->save((int) $block->id, $secondid));
        $updated = $repository->get_by_block_instance((int) $block->id);
        $second = $DB->get_record('block_aiassistant_asst', ['id' => $secondid], '*', MUST_EXIST);
        $updatedscope = $DB->get_record('block_aiassistant_cfgscope', [
            'id' => $updated->configscopeid,
        ], '*', MUST_EXIST);
        $this->assertSame($secondid, (int) $updated->assistantid);
        $this->assertSame((int) $second->configscopeid, (int) $updatedscope->parentid);
        $this->assertSame(2, (int) $updatedscope->revision);

        $repository->delete_by_block_instance((int) $block->id);
        $this->assertNull($repository->get_by_block_instance((int) $block->id));
        $this->assertFalse($DB->record_exists('block_aiassistant_cfgscope', ['id' => $scope->id]));
        $this->assertTrue($DB->record_exists('block_aiassistant_asst', ['id' => $secondid]));
    }

    /**
     * Assistants from unrelated course contexts cannot be placed.
     */
    public function test_unrelated_assistant_is_rejected(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $block = $generator->create_block('aiassistant', [
            'parentcontextid' => context_course::instance($course->id)->id,
        ]);
        $assistantid = (new \block_aiassistant\local\assistant\repository())->create(
            context_course::instance($othercourse->id),
            $this->assistant_data('Other course')
        );

        $this->expectException(\moodle_exception::class);
        (new repository())->save((int) $block->id, $assistantid);
    }

    /**
     * Build minimal valid assistant creation data with the given name.
     *
     * @param string $name
     * @return array<string, mixed>
     */
    private function assistant_data(string $name): array {
        return ['name' => $name, 'description' => '', 'enabled' => 1];
    }
}
