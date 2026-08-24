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
use backup;
use backup_controller;
use context_block;
use context_course;
use context_user;
use restore_controller;
use restore_dbops;

/**
 * Course backup/restore/duplication tests for the aiassistant block.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \backup_aiassistant_block_structure_step
 * @covers \restore_aiassistant_block_structure_step
 */
final class backup_restore_test extends advanced_testcase {
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        parent::setUpBeforeClass();
    }

    /**
     * A course-owned assistant is fully cloned on backup/restore: its own scope,
     * settings, chat binding (when the connection still exists), and knowledge
     * document all reappear under new ids. Conversations, usage, audit, and
     * connection secrets are never included.
     */
    public function test_course_owned_assistant_is_cloned_on_restore(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $coursecontext = context_course::instance($course->id);
        $block = $generator->create_block('aiassistant', ['parentcontextid' => $coursecontext->id]);

        $connectionid = $this->create_openai_connection();
        $assistantrepository = new \block_aiassistant\local\assistant\repository();
        $assistantid = $assistantrepository->create($coursecontext, [
            'name' => 'Course assistant',
            'description' => 'Owned by the course being backed up.',
            'enabled' => 1,
        ]);
        $configrepository = new \block_aiassistant\local\configuration\repository();
        $configrepository->save_assistant_configuration($assistantid, [
            'chatmode' => 'value',
            'connectionid' => $connectionid,
            'modelcode' => 'gpt-test-model',
            'instructionsmode' => 'value',
            'instructions' => 'Answer using the course terminology.',
            'knowledgemode' => 'value',
        ]);

        $assistant = $DB->get_record('block_aiassistant_asst', ['id' => $assistantid], '*', MUST_EXIST);
        $kbase = $DB->get_record('block_aiassistant_kbase', ['scopeid' => $assistant->configscopeid], '*', MUST_EXIST);
        $knowledgerepository = new \block_aiassistant\local\knowledge\repository();
        $knowledgerepository->upload_document(
            (int) $kbase->id,
            $coursecontext,
            $this->create_draft_file('policy.txt', 'The course knowledge document content.'),
            (int) $USER->id
        );

        $placementrepository = new \block_aiassistant\local\placement\repository();
        $placementrepository->save((int) $block->id, $assistantid);

        // A conversation must never survive backup/restore.
        $conversationrepository = new \block_aiassistant\local\conversation\repository();
        $placement = $DB->get_record('block_aiassistant_place', ['blockinstanceid' => $block->id], '*', MUST_EXIST);
        $conversationrepository->create((int) $placement->id, 'Should not survive restore');

        $this->assertSame(1, $DB->count_records('block_aiassistant_conv'));
        $this->assertTrue($DB->record_exists('block_aiassistant_connsec', ['connectionid' => $connectionid]));

        $backupid = $this->backup_course($course);

        // The connection secret must never be written into the backup file pool payload.
        $this->assert_backup_excludes_secret($backupid, $connectionid);

        $newcourseid = $this->restore_course($backupid);
        $newcoursecontext = context_course::instance($newcourseid);

        $newblocks = $DB->get_records('block_instances', [
            'blockname' => 'aiassistant',
            'parentcontextid' => $newcoursecontext->id,
        ]);
        $this->assertCount(1, $newblocks);
        $newblock = reset($newblocks);

        $newplacement = $DB->get_record('block_aiassistant_place', ['blockinstanceid' => $newblock->id], '*', MUST_EXIST);
        $this->assertNotEquals((int) $placement->id, (int) $newplacement->id);
        $this->assertSame(context_block::instance((int) $newblock->id)->id, (int) $newplacement->contextid);

        $newassistant = $DB->get_record('block_aiassistant_asst', ['id' => $newplacement->assistantid], '*', MUST_EXIST);
        $this->assertNotEquals($assistantid, (int) $newassistant->id);
        $this->assertSame('Course assistant', $newassistant->name);
        $this->assertSame((int) $newcoursecontext->id, (int) $newassistant->contextid);
        $this->assertSame('active', $newassistant->status);

        $chatbinding = $configrepository->get_chat_binding((int) $newassistant->id);
        $this->assertNotNull($chatbinding);
        $this->assertSame('value', $chatbinding->valuemode);
        $this->assertSame($connectionid, (int) $chatbinding->connectionid);

        $settings = $configrepository->get_settings((int) $newassistant->id);
        $this->assertSame('Answer using the course terminology.', json_decode($settings['instructions']->valuejson, true));

        $newkbase = $DB->get_record('block_aiassistant_kbase', ['scopeid' => $newassistant->configscopeid], '*', MUST_EXIST);
        $newdocs = $DB->get_records('block_aiassistant_doc', ['knowledgebaseid' => $newkbase->id]);
        $this->assertCount(1, $newdocs);
        $newdoc = reset($newdocs);
        $this->assertSame('policy.txt', $newdoc->name);
        $this->assertNotNull($newdoc->currentversion);
        $newdocver = $DB->get_record('block_aiassistant_docver', ['id' => $newdoc->currentversion], '*', MUST_EXIST);
        // Chunks/vectors are never restored directly: the document is queued pending re-indexing.
        $this->assertSame('pending', $newdocver->status);
        $this->assertSame(0, $DB->count_records('block_aiassistant_chunk', ['documentversionid' => $newdocver->id]));
        $fs = get_file_storage();
        $files = $fs->get_area_files(
            (int) $newcoursecontext->id,
            'block_aiassistant',
            'knowledgedoc',
            (int) $newdocver->id,
            'id',
            false
        );
        $this->assertNotEmpty($files, 'The restored document file must exist in the new course context.');

        // Conversations, usage, and audit are never cloned.
        $this->assertSame(0, $DB->count_records('block_aiassistant_conv', ['placementid' => $newplacement->id]));
        $this->assertSame(0, $DB->count_records('block_aiassistant_usage'));

        // No connection secret row was ever created for the restored site's own use here.
        $this->assertSame(1, $DB->count_records('block_aiassistant_connsec'));
    }

    /**
     * A shared, system-owned assistant is never cloned: restoring the same site
     * re-links the placement to the very same assistant by its public id.
     */
    public function test_shared_assistant_is_referenced_not_cloned(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $coursecontext = context_course::instance($course->id);
        $systemcontext = \context_system::instance();
        $block = $generator->create_block('aiassistant', ['parentcontextid' => $coursecontext->id]);

        $assistantrepository = new \block_aiassistant\local\assistant\repository();
        $assistantid = $assistantrepository->create($systemcontext, [
            'name' => 'Shared platform assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $placementrepository = new \block_aiassistant\local\placement\repository();
        $placementrepository->save((int) $block->id, $assistantid);

        $backupid = $this->backup_course($course);
        $newcourseid = $this->restore_course($backupid);
        $newcoursecontext = context_course::instance($newcourseid);

        $newblocks = $DB->get_records('block_instances', [
            'blockname' => 'aiassistant',
            'parentcontextid' => $newcoursecontext->id,
        ]);
        $newblock = reset($newblocks);
        $newplacement = $DB->get_record('block_aiassistant_place', ['blockinstanceid' => $newblock->id], '*', MUST_EXIST);

        // Same site, assistant still exists: the placement re-links to the very same assistant.
        $this->assertSame($assistantid, (int) $newplacement->assistantid);
        $this->assertSame(1, $DB->count_records('block_aiassistant_asst', ['name' => 'Shared platform assistant']));
    }

    /**
     * A shared assistant that can no longer be resolved falls back to a pending placeholder.
     */
    public function test_unresolvable_shared_assistant_falls_back_to_pending_placeholder(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $coursecontext = context_course::instance($course->id);
        $systemcontext = \context_system::instance();
        $block = $generator->create_block('aiassistant', ['parentcontextid' => $coursecontext->id]);

        $assistantrepository = new \block_aiassistant\local\assistant\repository();
        $assistantid = $assistantrepository->create($systemcontext, [
            'name' => 'Deleted-before-restore assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $placementrepository = new \block_aiassistant\local\placement\repository();
        $placementrepository->save((int) $block->id, $assistantid);

        $backupid = $this->backup_course($course);

        // Simulate a genuinely cross-site restore: the original shared assistant no longer resolves.
        $placementrepository->delete_by_block_instance((int) $block->id);
        $assistantrepository->delete($assistantid);

        $newcourseid = $this->restore_course($backupid);
        $newcoursecontext = context_course::instance($newcourseid);

        $newblocks = $DB->get_records('block_instances', [
            'blockname' => 'aiassistant',
            'parentcontextid' => $newcoursecontext->id,
        ]);
        $newblock = reset($newblocks);
        $newplacement = $DB->get_record('block_aiassistant_place', ['blockinstanceid' => $newblock->id], '*', MUST_EXIST);
        $newassistant = $DB->get_record('block_aiassistant_asst', ['id' => $newplacement->assistantid], '*', MUST_EXIST);

        $this->assertSame('pending_configuration', $newassistant->status);
        $this->assertSame('Deleted-before-restore assistant', $newassistant->name);
        $this->assertSame((int) $newcoursecontext->id, (int) $newassistant->contextid);
    }

    /**
     * Assert the generated backup XML never contains the connection's ciphertext or table name.
     * @param string $backupid
     * @param int $connectionid
     */
    private function assert_backup_excludes_secret(string $backupid, int $connectionid): void {
        global $DB;

        $secret = $DB->get_record('block_aiassistant_connsec', ['connectionid' => $connectionid], '*', MUST_EXIST);
        // The stepslib never emits connsec rows/ciphertext at all; assert no ciphertext string
        // leaked into any generated aiassistant.xml file in the extracted backup tree.
        $xmlfiles = glob($this->basepath($backupid) . '/course/blocks/*/aiassistant.xml') ?: [];
        $this->assertNotEmpty($xmlfiles, 'The block should have produced its own aiassistant.xml file.');
        foreach ($xmlfiles as $xmlfile) {
            $contents = file_get_contents($xmlfile);
            $this->assertStringNotContainsString((string) $secret->ciphertext, $contents);
            $this->assertStringNotContainsString('connsec', $contents);
        }
    }

    /**
     * Return the extracted temp directory for a backup id.
     * @param string $backupid
     */
    private function basepath(string $backupid): string {
        return make_backup_temp_directory($backupid, false);
    }

    /**
     * Create a filemanager draft area containing one plain-text file.
     * @param string $filename
     * @param string $content
     */
    private function create_draft_file(string $filename, string $content): int {
        global $USER;

        $draftitemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => $filename,
            'mimetype' => 'text/plain',
        ], $content);
        return $draftitemid;
    }

    /**
     * Create an enabled OpenAI connection with a real-shaped secret, to test secret exclusion.
     */
    private function create_openai_connection(): int {
        return (new \block_aiassistant\local\connection\repository())->create([
            'name' => 'Backup test OpenAI',
            'providercode' => 'openai',
            'apikey' => 'sk-test-secret-value',
            'enabled' => 1,
        ]);
    }

    /**
     * Run a full-course, import-mode backup and return its backup id.
     * @param \stdClass $course
     */
    private function backup_course(\stdClass $course): string {
        global $CFG, $USER;

        $CFG->backup_file_logger_level = backup::LOG_NONE;
        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $course->id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_IMPORT,
            $USER->id
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        return $backupid;
    }

    /**
     * Restore a backup into a brand new course and return its id.
     * @param string $backupid
     */
    private function restore_course(string $backupid): int {
        global $CFG, $DB, $USER;

        $CFG->backup_file_logger_level = backup::LOG_NONE;
        $defaultcategoryid = $DB->get_field('course_categories', 'id', ['parent' => 0], IGNORE_MULTIPLE);

        $newcourseid = restore_dbops::create_new_course('Restored course', 'R1' . $backupid, $defaultcategoryid);
        $rc = new restore_controller(
            $backupid,
            $newcourseid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_NEW_COURSE
        );
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        return $newcourseid;
    }
}
