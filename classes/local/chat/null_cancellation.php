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

namespace block_aiassistant\local\chat;

use block_aiassistant\local\contract\cancellation_interface;

defined('MOODLE_INTERNAL') || die();

/** Cancellation token for callers that do not expose cancellation yet. */
final class null_cancellation implements cancellation_interface {
    public function is_cancelled(): bool {
        return false;
    }

    public function throw_if_cancelled(): void {
    }
}
