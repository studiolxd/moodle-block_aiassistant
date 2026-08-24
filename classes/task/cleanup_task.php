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

use block_aiassistant\local\conversation\cascade_deleter;

/**
 * Enforce the configured retention windows for conversations, usage, and audit records.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cleanup_task extends \core\task\scheduled_task {
    /**
     * Return the task's name shown in the scheduled tasks admin page.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:cleanup', 'block_aiassistant');
    }

    /**
     * Purge expired conversations and prune usage, audit, and stale run error detail.
     */
    public function execute(): void {
        $now = time();
        $this->purge_expired_conversations($now);
        $this->purge_old_usage($now);
        $this->purge_old_audit($now);
        $this->scrub_old_run_errors($now);
    }

    /**
     * Delete conversations past their per-conversation retention deadline, cascading their data.
     *
     * @param int $now
     */
    private function purge_expired_conversations(int $now): void {
        global $DB;

        $conversationids = $DB->get_fieldset_select(
            'block_aiassistant_conv',
            'id',
            'expiresat IS NOT NULL AND expiresat < :now',
            ['now' => $now]
        );
        cascade_deleter::delete($conversationids);
    }

    /**
     * Drop raw usage records once they age past the configured retention window.
     *
     * @param int $now
     */
    private function purge_old_usage(int $now): void {
        global $DB;

        $days = (int) get_config('block_aiassistant', 'usageretentiondays');
        if ($days <= 0) {
            return;
        }
        $DB->delete_records_select('block_aiassistant_usage', 'timecreated < :cutoff', [
            'cutoff' => $now - $days * DAYSECS,
        ]);
    }

    /**
     * Drop audit records once they age past the configured retention window.
     *
     * @param int $now
     */
    private function purge_old_audit(int $now): void {
        global $DB;

        $days = (int) get_config('block_aiassistant', 'auditretentiondays');
        if ($days <= 0) {
            return;
        }
        $DB->delete_records_select('block_aiassistant_audit', 'timecreated < :cutoff', [
            'cutoff' => $now - $days * DAYSECS,
        ]);
    }

    /**
     * Scrub provider error detail from old failed runs, keeping the run outcome itself.
     *
     * @param int $now
     */
    private function scrub_old_run_errors(int $now): void {
        global $DB;

        $days = (int) get_config('block_aiassistant', 'errorretentiondays');
        if ($days <= 0) {
            return;
        }
        $cutoff = $now - $days * DAYSECS;
        $runs = $DB->get_records_select(
            'block_aiassistant_run',
            'status = :failed AND timecreated < :cutoff '
                . 'AND (errormessage IS NOT NULL OR providerrequestid IS NOT NULL)',
            ['failed' => 'failed', 'cutoff' => $cutoff]
        );
        foreach ($runs as $run) {
            $DB->update_record('block_aiassistant_run', (object) [
                'id' => $run->id,
                'errormessage' => null,
                'providerrequestid' => null,
            ]);
        }
    }
}
