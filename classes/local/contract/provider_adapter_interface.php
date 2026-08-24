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

namespace block_aiassistant\local\contract;

use block_aiassistant\local\provider\health_result;
use stdClass;

defined('MOODLE_INTERNAL') || die();

/**
 * Provider-neutral discovery and health contract.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface provider_adapter_interface {
    /**
     * Stable provider code.
     */
    public function get_provider_code(): string;

    /**
     * Fetch the model catalogue available to one credential.
     *
     * @param stdClass $connection
     * @param string $apikey
     * @return \block_aiassistant\local\provider\model_descriptor[]
     */
    public function list_models(stdClass $connection, string $apikey): array;

    /**
     * Verify credentials and connectivity without generating content.
     * @param stdClass $connection
     * @param string $apikey
     */
    public function health_check(stdClass $connection, string $apikey): health_result;
}
