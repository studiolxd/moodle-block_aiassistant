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

/**
 * Normalised token accounting.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class chat_usage {
    /**
     * Create a normalised token-usage record, rejecting a negative count.
     *
     * @param int $inputtokens
     * @param int $outputtokens
     * @param int $cachedtokens
     * @param int $reasoningtokens
     * @param array $providerusage (array<string, int|float|string|bool|null>.)
     */
    public function __construct(
        public int $inputtokens = 0,
        public int $outputtokens = 0,
        public int $cachedtokens = 0,
        public int $reasoningtokens = 0,
        public array $providerusage = []
    ) {
        foreach ([$inputtokens, $outputtokens, $cachedtokens, $reasoningtokens] as $value) {
            if ($value < 0) {
                throw new \InvalidArgumentException('invalid_chat_usage');
            }
        }
    }

    public function total_tokens(): int {
        return $this->inputtokens + $this->outputtokens;
    }
}
