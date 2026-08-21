<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\contract;

use block_aiassistant\local\chat\chat_request;
use block_aiassistant\local\chat\chat_response;
use stdClass;

defined('MOODLE_INTERNAL') || die();

/** Provider-neutral content generation contract. */
interface chat_provider_interface {
    public function get_provider_code(): string;

    public function create_response(stdClass $connection, string $apikey, chat_request $request): chat_response;

    /** @return \Traversable<\block_aiassistant\local\chat\response_event> */
    public function stream_response(
        stdClass $connection,
        string $apikey,
        chat_request $request,
        cancellation_interface $cancellation
    ): \Traversable;
}
