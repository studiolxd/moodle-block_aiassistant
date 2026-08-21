<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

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
     * @return \block_aiassistant\local\provider\model_descriptor[]
     */
    public function list_models(stdClass $connection, string $apikey): array;

    /**
     * Verify credentials and connectivity without generating content.
     */
    public function health_check(stdClass $connection, string $apikey): health_result;
}
