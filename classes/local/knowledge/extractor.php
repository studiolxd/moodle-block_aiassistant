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

use stored_file;

/**
 * Extract plain text from the v1 set of knowledge document formats.
 *
 * Plain text, Markdown, HTML, and CSV are read directly. PDF is parsed with the
 * vendored smalot/pdfparser library (pure PHP, no system binaries). Modern Word
 * documents (.docx, a ZIP of XML parts) are parsed directly with ZipArchive and
 * DOMDocument. Legacy binary .doc, scanned/image-only PDFs (would require OCR),
 * and encrypted PDFs remain intentionally out of scope.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class extractor {
    /** @var string[] Mimetypes this extractor can process. */
    public const SUPPORTED_MIMETYPES = [
        'text/plain',
        'text/markdown',
        'text/html',
        'text/csv',
        'application/pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    /**
     * Whether this extractor supports the given mimetype.
     *
     * @param string $mimetype
     */
    public function supports(string $mimetype): bool {
        return in_array($mimetype, self::SUPPORTED_MIMETYPES, true);
    }

    /**
     * Extract plain text content from a stored knowledge document file.
     *
     * @param stored_file $file
     */
    public function extract(stored_file $file): string {
        $mimetype = (string) $file->get_mimetype();
        if (!$this->supports($mimetype)) {
            throw new \moodle_exception('error:unsupporteddocumentformat', 'block_aiassistant', '', $mimetype);
        }
        if ($mimetype === 'application/pdf') {
            return $this->extract_pdf($file);
        }
        if ($mimetype === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document') {
            return $this->extract_docx($file);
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

    /**
     * Parse PDF text with the vendored smalot/pdfparser library.
     *
     * @param stored_file $file
     */
    private function extract_pdf(stored_file $file): string {
        require_once(__DIR__ . '/../../../thirdpartylibs/smalot/pdfparser/autoload.php');

        try {
            $parser = new \Smalot\PdfParser\Parser();
            $document = $parser->parseContent($file->get_content());
            $text = trim((string) $document->getText());
        } catch (\Throwable $exception) {
            throw new \moodle_exception('error:documentextractionfailed', 'block_aiassistant', '', $exception->getMessage());
        }
        if ($text === '') {
            // Most commonly a scanned/image-only PDF with no embedded text layer;
            // OCR is out of scope, so this surfaces as an ordinary empty-extraction failure.
            throw new \moodle_exception('error:documentextractedempty', 'block_aiassistant');
        }
        return $text;
    }

    /**
     * Parse a modern Word (.docx) package: unzip and read word/document.xml.
     *
     * @param stored_file $file
     */
    private function extract_docx(stored_file $file): string {
        $tmppath = $file->copy_content_to_temp('block_aiassistant_docx');
        try {
            $zip = new \ZipArchive();
            if ($zip->open($tmppath) !== true) {
                throw new \moodle_exception('error:documentextractionfailed', 'block_aiassistant', '', 'zip_open_failed');
            }
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            if ($xml === false) {
                throw new \moodle_exception('error:documentextractionfailed', 'block_aiassistant', '', 'document_xml_missing');
            }

            $previous = libxml_use_internal_errors(true);
            $dom = new \DOMDocument();
            // Untrusted input: disable network/entity resolution to prevent XXE.
            $loaded = $dom->loadXML($xml, LIBXML_NONET);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            if (!$loaded) {
                throw new \moodle_exception('error:documentextractionfailed', 'block_aiassistant', '', 'invalid_xml');
            }

            $paragraphs = [];
            foreach ($dom->getElementsByTagName('p') as $paragraphnode) {
                $text = '';
                foreach ($paragraphnode->getElementsByTagName('t') as $textnode) {
                    $text .= $textnode->textContent;
                }
                $text = trim($text);
                if ($text !== '') {
                    $paragraphs[] = $text;
                }
            }
        } finally {
            @unlink($tmppath);
        }
        $result = trim(implode("\n\n", $paragraphs));
        if ($result === '') {
            throw new \moodle_exception('error:documentextractedempty', 'block_aiassistant');
        }
        return $result;
    }
}
