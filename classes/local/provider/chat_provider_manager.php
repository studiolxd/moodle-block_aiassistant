<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\provider;

use block_aiassistant\local\contract\chat_provider_interface;

defined('MOODLE_INTERNAL') || die();

/** Resolve chat generation adapters by stable provider code. */
final class chat_provider_manager {
    /** @var array<string, chat_provider_interface> */
    private array $providers;

    /** @param array<string, chat_provider_interface>|null $providers */
    public function __construct(?array $providers = null) {
        $this->providers = $providers ?? [
            'openai' => new openai_chat_adapter(),
            'anthropic' => new anthropic_chat_adapter(),
            'gemini' => new gemini_chat_adapter(),
        ];
    }

    public function get(string $providercode): chat_provider_interface {
        if (!isset($this->providers[$providercode])) {
            throw new remote_exception('unsupported');
        }
        return $this->providers[$providercode];
    }
}
