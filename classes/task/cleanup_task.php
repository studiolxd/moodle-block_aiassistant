<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\task;

defined('MOODLE_INTERNAL') || die();

/**
 * Enforce the configured retention windows for conversations, usage, and audit records.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cleanup_task extends \core\task\scheduled_task {
    /** @return string */
    public function get_name(): string {
        return get_string('task:cleanup', 'block_aiassistant');
    }

    /** Purge expired conversations and prune usage, audit, and stale run error detail. */
    public function execute(): void {
        $now = time();
        $this->purge_expired_conversations($now);
        $this->purge_old_usage($now);
        $this->purge_old_audit($now);
        $this->scrub_old_run_errors($now);
    }

    /** Delete conversations past their per-conversation retention deadline, cascading their data. */
    private function purge_expired_conversations(int $now): void {
        global $DB;

        $conversationids = $DB->get_fieldset_select(
            'block_aiassistant_conv',
            'id',
            'expiresat IS NOT NULL AND expiresat < :now',
            ['now' => $now]
        );
        foreach (array_chunk($conversationids, 200) as $chunk) {
            $this->delete_conversations($chunk);
        }
    }

    /**
     * Cascade-delete a batch of conversations and everything that references them.
     *
     * @param int[] $conversationids
     */
    private function delete_conversations(array $conversationids): void {
        global $DB;

        if (!$conversationids) {
            return;
        }
        [$insql, $inparams] = $DB->get_in_or_equal($conversationids, SQL_PARAMS_NAMED);
        $DB->delete_records_select(
            'block_aiassistant_toolcall',
            "runid IN (SELECT id FROM {block_aiassistant_run} WHERE conversationid $insql)",
            $inparams
        );
        $DB->delete_records_select(
            'block_aiassistant_usage',
            "runid IN (SELECT id FROM {block_aiassistant_run} WHERE conversationid $insql)",
            $inparams
        );
        $DB->delete_records_select('block_aiassistant_run', "conversationid $insql", $inparams);
        $DB->delete_records_select('block_aiassistant_msg', "conversationid $insql", $inparams);
        $DB->delete_records_select('block_aiassistant_conv', "id $insql", $inparams);
    }

    /** Drop raw usage records once they age past the configured retention window. */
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

    /** Drop audit records once they age past the configured retention window. */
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

    /** Scrub provider error detail from old failed runs, keeping the run outcome itself. */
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
