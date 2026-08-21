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
    /** @param chat_tool_call[] $toolcalls Present when the provider wants to call tools. */
    public function __construct(
        public string $providerrequestid,
        public string $model,
        public string $text,
        public string $finishreason,
        public chat_usage $usage,
        public array $toolcalls = []
    ) {
        if ($text === '' && !$toolcalls) {
            throw new \InvalidArgumentException('empty_chat_response');
        }
        foreach ($toolcalls as $toolcall) {
            if (!$toolcall instanceof chat_tool_call) {
                throw new \InvalidArgumentException('invalid_chat_tool_call');
            }
        }
    }
}
