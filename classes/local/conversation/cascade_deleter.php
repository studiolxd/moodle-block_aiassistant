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

namespace block_aiassistant\local\conversation;

/**
      * Shared cascade deletion for conversations, used by retention cleanup and the Privacy API.
      *
      * @package    block_aiassistant
      * @copyright  2026 StudioLXD
      * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
      */
final class cascade_deleter {
    /**
     * Delete conversations and everything that references them: tool calls, usage,
     * runs, and messages.
     *
     * @param int[] $conversationids
     */
    public static function delete(array $conversationids): void {
        global $DB;

        $conversationids = array_values(array_unique(array_map('intval', $conversationids)));
        if (!$conversationids) {
            return;
        }
        foreach (array_chunk($conversationids, 200) as $chunk) {
            [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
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
    }
}
