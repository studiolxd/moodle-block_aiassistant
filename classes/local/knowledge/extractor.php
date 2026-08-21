<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\knowledge;

use stored_file;

defined('MOODLE_INTERNAL') || die();

/**
 * Extract plain text from the conservative v1 set of knowledge document formats.
 *
 * PDF, Word, and other binary document formats are intentionally out of scope
 * until a text-extraction library is available to the plugin; only formats whose
 * text can be read directly or derived safely from markup are supported.
 */
final class extractor {
    /** @var string[] Mimetypes this extractor can process. */
    public const SUPPORTED_MIMETYPES = ['text/plain', 'text/markdown', 'text/html', 'text/csv'];

    /** Whether this extractor supports the given mimetype. */
    public function supports(string $mimetype): bool {
        return in_array($mimetype, self::SUPPORTED_MIMETYPES, true);
    }

    /** Extract plain text content from a stored knowledge document file. */
    public function extract(stored_file $file): string {
        $mimetype = (string) $file->get_mimetype();
        if (!$this->supports($mimetype)) {
            throw new \moodle_exception('error:unsupporteddocumentformat', 'block_aiassistant', '', $mimetype);
        }
        $content = $file->get_content();
        if ($mimetype === 'text/html') {
            return trim(html_to_text($content, 0, false));
        }
        // Normalise to UTF-8 so downstream chunking and embedding never choke on
        // an unexpected source encoding.
        if (!mb_check_encoding($content, 'UTF-8')) {
            $converted = @mb_convert_encoding($content, 'UTF-8', mb_detect_encoding($content) ?: 'Windows-1252');
            $content = $converted !== false ? $converted : $content;
        }
        return trim($content);
    }
}
