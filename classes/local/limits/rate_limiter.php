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

use block_aiassistant\local\conversation\run_repository;
use context;
use moodle_exception;

/**
 * Enforces the site-wide request rate, daily quota, and concurrency limits.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class rate_limiter {
    /**
     * Reject a new generation request that would exceed a configured limit.
     *
     * Only genuinely new requests should call this; idempotent retries of an
     * already-accepted request must not be re-checked or re-counted.
     *
     * @param context $context
     * @param int $userid
     * @throws moodle_exception
     */
    public function enforce(context $context, int $userid): void {
        $now = time();
        $this->enforce_window($userid, $now);
        $this->enforce_daily($userid, $now);
        $this->enforce_concurrent_user($userid);
        $this->enforce_concurrent_course($context);
    }

    /**
     * Throw if the user has exceeded the configured per-window request rate.
     * @param int $userid
     * @param int $now
     */
    private function enforce_window(int $userid, int $now): void {
        global $DB;

        $max = (int) get_config('block_aiassistant', 'ratelimitrequests');
        if ($max <= 0) {
            return;
        }
        $windowsecs = max(1, (int) get_config('block_aiassistant', 'ratelimitwindow'));
        $count = $DB->count_records_select(
            'block_aiassistant_run',
            'timecreated >= :windowstart AND conversationid IN ('
                . 'SELECT id FROM {block_aiassistant_conv} WHERE userid = :userid)',
            ['windowstart' => $now - $windowsecs, 'userid' => $userid]
        );
        if ($count >= $max) {
            throw new moodle_exception('error:ratelimitexceeded', 'block_aiassistant');
        }
    }

    /**
     * Throw if the user has exceeded the configured daily request quota.
     * @param int $userid
     * @param int $now
     */
    private function enforce_daily(int $userid, int $now): void {
        global $DB;

        $max = (int) get_config('block_aiassistant', 'dailyrequests');
        if ($max <= 0) {
            return;
        }
        $count = $DB->count_records_select(
            'block_aiassistant_run',
            'timecreated >= :windowstart AND conversationid IN ('
                . 'SELECT id FROM {block_aiassistant_conv} WHERE userid = :userid)',
            ['windowstart' => $now - DAYSECS, 'userid' => $userid]
        );
        if ($count >= $max) {
            throw new moodle_exception('error:dailyrequestlimitexceeded', 'block_aiassistant');
        }
    }

    /**
     * Throw if the user already has too many generations running concurrently.
     * @param int $userid
     */
    private function enforce_concurrent_user(int $userid): void {
        global $DB;

        $max = (int) get_config('block_aiassistant', 'maxconcurrentuser');
        if ($max <= 0) {
            return;
        }
        [$statusinsql, $statusparams] = $DB->get_in_or_equal(
            run_repository::ACTIVE_STATUSES,
            SQL_PARAMS_NAMED
        );
        $count = $DB->count_records_select(
            'block_aiassistant_run',
            "status $statusinsql AND conversationid IN ("
                . 'SELECT id FROM {block_aiassistant_conv} WHERE userid = :userid)',
            array_merge($statusparams, ['userid' => $userid])
        );
        if ($count >= $max) {
            throw new moodle_exception('error:concurrentuserlimitexceeded', 'block_aiassistant');
        }
    }

    /**
     * Throw if the course already has too many generations running concurrently.
     * @param context $context
     */
    private function enforce_concurrent_course(context $context): void {
        global $DB;

        $max = (int) get_config('block_aiassistant', 'maxconcurrentcourse');
        if ($max <= 0) {
            return;
        }
        $coursecontext = $context->get_course_context(false);
        if (!$coursecontext) {
            return;
        }
        [$statusinsql, $statusparams] = $DB->get_in_or_equal(
            run_repository::ACTIVE_STATUSES,
            SQL_PARAMS_NAMED
        );
        $count = $DB->count_records_select(
            'block_aiassistant_run',
            "status $statusinsql AND conversationid IN ("
                . 'SELECT c.id FROM {block_aiassistant_conv} c '
                . 'JOIN {context} ctx ON ctx.id = c.contextid '
                . 'WHERE ctx.id = :coursecontextid OR ' . $DB->sql_like('ctx.path', ':coursepathlike') . ')',
            array_merge($statusparams, [
                'coursecontextid' => $coursecontext->id,
                'coursepathlike' => $coursecontext->path . '/%',
            ])
        );
        if ($count >= $max) {
            throw new moodle_exception('error:concurrentcourselimitexceeded', 'block_aiassistant');
        }
    }
}
