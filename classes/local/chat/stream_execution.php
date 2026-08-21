<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\chat;

use stdClass;

defined('MOODLE_INTERNAL') || die();

/** A durable run and its provider-neutral stream. */
final class stream_execution {
    /** @param \Traversable<response_event> $events */
    public function __construct(public stdClass $run, public \Traversable $events, public bool $claimed) {
    }
}
