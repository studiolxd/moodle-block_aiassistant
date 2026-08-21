<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\chat;

defined('MOODLE_INTERNAL') || die();

/** Completed normalised response. */
final class chat_response {
    public function __construct(
        public string $providerrequestid,
        public string $model,
        public string $text,
        public string $finishreason,
        public chat_usage $usage
    ) {
        if ($text === '') {
            throw new \InvalidArgumentException('empty_chat_response');
        }
    }
}
