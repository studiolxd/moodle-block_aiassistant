<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace block_aiassistant\local\knowledge;

use advanced_testcase;
use context_user;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\knowledge\extractor::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\knowledge\chunker::class)]
/**
 * Text extraction and chunking tests.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\local\knowledge\extractor
 * @covers \block_aiassistant\local\knowledge\chunker
 */
final class extractor_chunker_test extends advanced_testcase {
    /**
     * Plain text and HTML are extracted; unsupported formats are rejected.
     */
    public function test_extractor_supports_the_v1_format_set(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $extractor = new extractor();

        $this->assertTrue($extractor->supports('text/plain'));
        $this->assertTrue($extractor->supports('text/html'));
        $this->assertTrue($extractor->supports('application/pdf'));
        $this->assertTrue($extractor->supports(
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
        ));
        // Legacy binary Word (.doc) remains out of scope.
        $this->assertFalse($extractor->supports('application/msword'));

        $textfile = $this->create_file('note.txt', 'text/plain', 'Plain text content.');
        $this->assertSame('Plain text content.', $extractor->extract($textfile));

        $htmlfile = $this->create_file('note.html', 'text/html', '<p>Hello there</p>');
        $this->assertSame('Hello there', $extractor->extract($htmlfile));
    }

    /**
     * A malformed/corrupt PDF fails cleanly with a sanitised moodle_exception.
     */
    public function test_corrupt_pdf_fails_cleanly(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $extractor = new extractor();

        $pdffile = $this->create_file('note.pdf', 'application/pdf', '%PDF-1.4 not a real pdf');
        $this->expectException(\moodle_exception::class);
        $extractor->extract($pdffile);
    }

    /**
     * A real PDF (generated with Moodle's bundled TCPDF) is parsed back to its text.
     */
    public function test_pdf_text_is_extracted(): void {
        global $CFG;

        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->libdir . '/pdflib.php');

        $pdf = new \pdf();
        $pdf->SetCreator('block_aiassistant tests');
        $pdf->SetPrintHeader(false);
        $pdf->SetPrintFooter(false);
        $pdf->AddPage();
        $pdf->SetFont('helvetica', '', 12);
        $pdf->Write(0, 'Photosynthesis converts sunlight into chemical energy.');
        $content = $pdf->Output('note.pdf', 'S');

        $pdffile = $this->create_file('note.pdf', 'application/pdf', $content);
        $extractor = new extractor();
        $text = $extractor->extract($pdffile);

        $this->assertStringContainsString('Photosynthesis converts sunlight', $text);
    }

    /**
     * A .docx package is parsed back to its paragraph text.
     */
    public function test_docx_text_is_extracted(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $docx = $this->build_docx(['First paragraph.', 'Second paragraph with more detail.']);
        $docxfile = $this->create_file(
            'note.docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            $docx
        );
        $extractor = new extractor();
        $text = $extractor->extract($docxfile);

        $this->assertStringContainsString('First paragraph.', $text);
        $this->assertStringContainsString('Second paragraph with more detail.', $text);
    }

    /**
     * A .docx package with no extractable text fails cleanly.
     */
    public function test_empty_docx_fails_cleanly(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $docx = $this->build_docx([]);
        $docxfile = $this->create_file(
            'empty.docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            $docx
        );
        $extractor = new extractor();
        $this->expectException(\moodle_exception::class);
        $extractor->extract($docxfile);
    }

    /**
     * Build a minimal valid .docx package containing the given paragraphs.
     *
     * @param array $paragraphs
     */
    private function build_docx(array $paragraphs): string {
        $tmpfile = tempnam(sys_get_temp_dir(), 'aiassistant_docx');
        $zip = new \ZipArchive();
        $zip->open($tmpfile, \ZipArchive::OVERWRITE);
        $zip->addFromString(
            '[Content_Types].xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Override PartName="/word/document.xml"'
            . ' ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>'
        );
        $zip->addFromString(
            '_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1"'
            . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument"'
            . ' Target="word/document.xml"/></Relationships>'
        );
        $body = '';
        foreach ($paragraphs as $paragraph) {
            $body .= '<w:p><w:r><w:t>' . htmlspecialchars($paragraph, ENT_XML1) . '</w:t></w:r></w:p>';
        }
        $zip->addFromString(
            'word/document.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body>' . $body . '</w:body></w:document>'
        );
        $zip->close();
        $content = file_get_contents($tmpfile);
        unlink($tmpfile);
        return $content;
    }

    /**
     * Chunking respects the size limit, preserves order, and carries overlap context.
     */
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

    /**
     * Empty input produces no chunks, and estimates scale with text length.
     */
    public function test_chunker_handles_empty_input_and_estimates_tokens(): void {
        $chunker = new chunker();

        $this->assertSame([], $chunker->chunk(''));
        $this->assertSame([], $chunker->chunk('   '));
        $this->assertGreaterThan(0, $chunker->estimate_tokens('some words here'));
        $this->assertSame(0, $chunker->estimate_tokens(''));
    }

    /**
     * Store a fixture file with the given name, mimetype, and content.
     * @param string $filename
     * @param string $mimetype
     * @param string $content
     */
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
