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

/**
 * Upgrade block_aiassistant.
 *
 * @param int $oldversion Installed plugin version.
 * @return bool
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
function xmldb_block_aiassistant_upgrade(int $oldversion): bool {
    global $DB;

    if ($oldversion < 2026082011) {
        // Temperature is not portable across the supported providers and models.
        $DB->delete_records('block_aiassistant_setting', ['settingkey' => 'temperature']);

        upgrade_block_savepoint(true, 2026082011, 'aiassistant');
    }

    if ($oldversion < 2026082012) {
        // The new global provider/model defaults use Moodle's config table only.
        upgrade_block_savepoint(true, 2026082012, 'aiassistant');
    }

    if ($oldversion < 2026082013) {
        // Provider checks and catalogues use the existing connection/model schema.
        upgrade_block_savepoint(true, 2026082013, 'aiassistant');
    }

    if ($oldversion < 2026082014) {
        // Model selectors and automatic connection checks require no schema changes.
        upgrade_block_savepoint(true, 2026082014, 'aiassistant');
    }

    if ($oldversion < 2026082015) {
        // The global model catalogue selector requires no schema changes.
        upgrade_block_savepoint(true, 2026082015, 'aiassistant');
    }

    if ($oldversion < 2026082016) {
        // Ensure the global model selector assets and templates are refreshed.
        upgrade_block_savepoint(true, 2026082016, 'aiassistant');
    }

    if ($oldversion < 2026082017) {
        // Assistant list status is now derived from effective configuration.
        upgrade_block_savepoint(true, 2026082017, 'aiassistant');
    }

    if ($oldversion < 2026082018) {
        // Provider-neutral chat and streaming contracts require no schema changes.
        upgrade_block_savepoint(true, 2026082018, 'aiassistant');
    }

    if ($oldversion < 2026082019) {
        // Conversation and run repositories use the initial XMLDB schema unchanged.
        upgrade_block_savepoint(true, 2026082019, 'aiassistant');
    }

    if ($oldversion < 2026082020) {
        // The chat orchestration service and initial SSE UI require no schema changes.
        upgrade_block_savepoint(true, 2026082020, 'aiassistant');
    }

    if ($oldversion < 2026082021) {
        // Conversation history navigation and its AJAX service require no schema changes.
        upgrade_block_savepoint(true, 2026082021, 'aiassistant');
    }

    if ($oldversion < 2026082022) {
        // OpenAI multi-turn history serialization fix requires no schema changes.
        upgrade_block_savepoint(true, 2026082022, 'aiassistant');
    }

    if ($oldversion < 2026082023) {
        // Per-placement presentation modes are stored in block configdata.
        upgrade_block_savepoint(true, 2026082023, 'aiassistant');
    }

    if ($oldversion < 2026082024) {
        // Presentation portal and full-page bootstrap fixes require no schema changes.
        upgrade_block_savepoint(true, 2026082024, 'aiassistant');
    }

    if ($oldversion < 2026082025) {
        // Floating presentation block-shell cleanup requires no schema changes.
        upgrade_block_savepoint(true, 2026082025, 'aiassistant');
    }

    if ($oldversion < 2026082116) {
        // Create the site-wide global knowledge base, used as the default for
        // assistants whose knowledge base mode is "inherit" or "extend".
        $globalscope = $DB->get_record(
            'block_aiassistant_cfgscope',
            ['scopekind' => 'global', 'parentid' => null],
            '*',
            MUST_EXIST
        );
        if (!$DB->record_exists('block_aiassistant_kbase', ['scopeid' => $globalscope->id])) {
            $now = time();
            $DB->insert_record('block_aiassistant_kbase', (object) [
                'scopeid' => $globalscope->id,
                'kind' => 'global',
                'status' => 'active',
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
        }

        upgrade_block_savepoint(true, 2026082116, 'aiassistant');
    }

    return true;
}
