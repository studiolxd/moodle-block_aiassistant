<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\knowledge;

use advanced_testcase;
use context_user;

defined('MOODLE_INTERNAL') || die();

/** Text extraction and chunking tests. */
final class extractor_chunker_test extends advanced_testcase {
    /** Plain text and HTML are extracted; unsupported formats are rejected. */
    public function test_extractor_supports_the_conservative_v1_format_set(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $extractor = new extractor();

        $this->assertTrue($extractor->supports('text/plain'));
        $this->assertTrue($extractor->supports('text/html'));
        $this->assertFalse($extractor->supports('application/pdf'));

        $textfile = $this->create_file('note.txt', 'text/plain', 'Plain text content.');
        $this->assertSame('Plain text content.', $extractor->extract($textfile));

        $htmlfile = $this->create_file('note.html', 'text/html', '<p>Hello there</p>');
        $this->assertSame('Hello there', $extractor->extract($htmlfile));

        $pdffile = $this->create_file('note.pdf', 'application/pdf', '%PDF-1.4 fake');
        $this->expectException(\moodle_exception::class);
        $extractor->extract($pdffile);
    }

    /** Chunking respects the size limit, preserves order, and carries overlap context. */
    public function test_chunker_splits_with_overlap_and_preserves_order(): void {
        $chunker = new chunker();
        $paragraphs = [];
        for ($i = 1; $i <= 5; $i++) {
            $paragraphs[] = "Paragraph {$i}: " . str_repeat('word ', 30);
        }
        $text = implode("\n\n", $paragraphs);

        $chunks = $chunker->chunk($text, 250, 30);

        $this->assertGreaterThan(1, count($chunks));
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(250, mb_strlen($chunk));
        }
        $this->assertStringStartsWith('Paragraph 1', $chunks[0]);
        $this->assertStringContainsString('Paragraph 5', $chunks[count($chunks) - 1]);
        // The tail of one chunk reappears at the start of the next.
        $tail = mb_substr($chunks[0], -15);
        $this->assertStringContainsString(trim($tail), $chunks[1]);
    }

    /** Empty input produces no chunks, and estimates scale with text length. */
    public function test_chunker_handles_empty_input_and_estimates_tokens(): void {
        $chunker = new chunker();

        $this->assertSame([], $chunker->chunk(''));
        $this->assertSame([], $chunker->chunk('   '));
        $this->assertGreaterThan(0, $chunker->estimate_tokens('some words here'));
        $this->assertSame(0, $chunker->estimate_tokens(''));
    }

    private function create_file(string $filename, string $mimetype, string $content): \stored_file {
        global $USER;

        return get_file_storage()->create_file_from_string([
            'contextid' => context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => file_get_unused_draft_itemid(),
            'filepath' => '/',
            'filename' => $filename,
            'mimetype' => $mimetype,
        ], $content);
    }
}
