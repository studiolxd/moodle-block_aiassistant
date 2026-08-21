<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\contract;

defined('MOODLE_INTERNAL') || die();

/** Cooperative cancellation boundary for provider streams. */
interface cancellation_interface {
    public function is_cancelled(): bool;

    public function throw_if_cancelled(): void;
}
