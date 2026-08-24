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

namespace block_aiassistant\local\connection;

defined('MOODLE_INTERNAL') || die();

/**
 * Registry of provider connection types supported by the first release.
 *
 * This is deliberately local and deterministic. Remote model discovery belongs
 * to provider adapters and must not affect validation of stored credentials.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider_registry {
    /** @var string[] */
    private const PROVIDERS = ['openai', 'anthropic', 'gemini', 'voyage', 'qdrant'];

    /**
     * Return provider codes suitable for a Moodle select element.
     *
     * @return array<string, string>
     */
    public static function choices(): array {
        $choices = [];
        foreach (self::PROVIDERS as $providercode) {
            $choices[$providercode] = get_string('provider:' . $providercode, 'block_aiassistant');
        }

        return $choices;
    }

    /**
     * Whether a provider code is registered.
     * @param string $providercode
     */
    public static function is_supported(string $providercode): bool {
        return in_array($providercode, self::PROVIDERS, true);
    }

    /**
     * Whether an API key is required when creating this connection type.
     * @param string $providercode
     */
    public static function requires_api_key(string $providercode): bool {
        return $providercode !== 'qdrant';
    }

    /**
     * Whether an explicit endpoint is required.
     * @param string $providercode
     */
    public static function requires_endpoint(string $providercode): bool {
        return $providercode === 'qdrant';
    }
}
