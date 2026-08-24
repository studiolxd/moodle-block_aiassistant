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

namespace block_aiassistant\local\knowledge;

/**
      * Splits extracted document text into overlapping, citable chunks.
      *
      * @package    block_aiassistant
      * @copyright  2026 StudioLXD
      * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
      */
final class chunker {
    /** Rough characters-per-token ratio used only to size embedding batches. */
    private const CHARS_PER_TOKEN_ESTIMATE = 4;

    /**
     * Split text into chunks of at most $maxchars characters, breaking on paragraph
     * boundaries where possible, with $overlapchars of trailing context carried
     * into the next chunk so a fact split across chunks is still retrievable.
     *
     * @param string $text
     * @param int $maxchars
     * @param int $overlapchars
     * @return string[]
     */
    public function chunk(string $text, int $maxchars = 2000, int $overlapchars = 200): array {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        $overlapchars = max(0, min($overlapchars, $maxchars - 1));
        $paragraphs = preg_split('/\R{2,}/u', $text) ?: [$text];
        $chunks = [];
        $current = '';
        foreach ($paragraphs as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }
            if ($current !== '' && mb_strlen($current) + mb_strlen($paragraph) + 2 > $maxchars) {
                $chunks[] = $current;
                $tail = mb_substr($current, max(0, mb_strlen($current) - $overlapchars));
                $current = $tail !== '' ? $tail . "\n\n" . $paragraph : $paragraph;
            } else {
                $current = $current === '' ? $paragraph : $current . "\n\n" . $paragraph;
            }
            while (mb_strlen($current) > $maxchars) {
                $chunks[] = mb_substr($current, 0, $maxchars);
                $current = mb_substr($current, $maxchars - $overlapchars);
            }
        }
        if (trim($current) !== '') {
            $chunks[] = $current;
        }
        return array_values(array_filter(array_map('trim', $chunks), static fn(string $c): bool => $c !== ''));
    }

    /**
     * A cheap, provider-agnostic token estimate used to size embedding batches.
     *
     * @param string $text
     */
    public function estimate_tokens(string $text): int {
        return (int) ceil(mb_strlen($text) / self::CHARS_PER_TOKEN_ESTIMATE);
    }
}
