<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\provider;

defined('MOODLE_INTERNAL') || die();

/**
 * Sanitised result of one provider health check.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class health_result {
    /**
     * @param model_descriptor[] $models
     */
    public function __construct(
        public bool $available,
        public array $models = [],
        public ?string $errorcode = null
    ) {
    }
}
