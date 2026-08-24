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

use block_aiassistant\local\knowledge\indexer;
use core\task\adhoc_task;

/**
 * Extract, chunk, embed, and index one knowledge document version.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class process_document_task extends adhoc_task {
    /**
     * Index the document version named in this task's custom data.
     */
    public function execute(): void {
        $documentversionid = (int) ($this->get_custom_data()->documentversionid ?? 0);
        if ($documentversionid < 1) {
            return;
        }
        (new indexer())->process($documentversionid);
    }
}
