<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\task;

use block_aiassistant\local\knowledge\indexer;
use core\task\adhoc_task;

defined('MOODLE_INTERNAL') || die();

/** Extract, chunk, embed, and index one knowledge document version. */
final class process_document_task extends adhoc_task {
    public function execute(): void {
        $documentversionid = (int) ($this->get_custom_data()->documentversionid ?? 0);
        if ($documentversionid < 1) {
            return;
        }
        (new indexer())->process($documentversionid);
    }
}
