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

/**
 * Cancels provider reads when the browser closes the streaming response.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class http_cancellation implements cancellation_interface {
    /**
     * Whether cancellation has been requested.
     */
    public function is_cancelled(): bool {
        return connection_aborted() !== 0;
    }

    /**
     * Throw if cancellation has been requested.
     */
    public function throw_if_cancelled(): void {
        if ($this->is_cancelled()) {
            throw new cancelled_exception();
        }
    }
}
