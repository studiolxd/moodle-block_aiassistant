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

/**
 * Authenticated POST/SSE chat transport endpoint.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

define('AJAX_SCRIPT', true);

// Prefer the web root so development symlinks resolve correctly.
require_once(!empty($_SERVER['DOCUMENT_ROOT'])
    ? rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/config.php'
    : __DIR__ . '/../../config.php');

use block_aiassistant\local\chat\http_cancellation;
use block_aiassistant\local\chat\service;
use block_aiassistant\local\conversation\repository as conversation_repository;

require_login();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    throw new \moodle_exception('error:postrequired', 'block_aiassistant');
}
require_sesskey();

$conversationpublicid = optional_param('conversation', '', PARAM_ALPHANUMEXT);
$placementpublicid = optional_param('placement', '', PARAM_ALPHANUMEXT);
$clientrequestid = required_param('clientrequestid', PARAM_ALPHANUMEXT);
$message = required_param('message', PARAM_RAW_TRIMMED);
if (core_text::strlen($message) > 100000) {
    throw new \moodle_exception('error:messagetoolong', 'block_aiassistant');
}

$conversations = new conversation_repository();
if ($conversationpublicid !== '') {
    $conversation = $conversations->get_for_use_by_publicid($conversationpublicid);
} else {
    $placement = (new \block_aiassistant\local\placement\repository())->get_by_publicid($placementpublicid);
    if (!$placement) {
        throw new \moodle_exception('error:placementnotavailable', 'block_aiassistant');
    }
    $conversation = $conversations->create((int) $placement->id);
}
ignore_user_abort(true);
$execution = (new service())->stream(
    (int) $conversation->id,
    $clientrequestid,
    $message,
    new http_cancellation()
);

\core\session\manager::write_close();
header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('X-Accel-Buffering: no');

$emit = static function (string $event, array $data): void {
    echo 'event: ' . $event . "\n";
    echo 'data: ' . json_encode(
        $data,
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ) . "\n\n";
    flush();
};

$emit('run', [
    'publicid' => $execution->run->publicid,
    'conversationpublicid' => $conversation->publicid,
    'status' => $execution->run->status,
    'claimed' => $execution->claimed,
]);
foreach ($execution->events as $event) {
    $emit($event->type, [
        'sequence' => $event->sequence,
        'payload' => $event->payload,
    ]);
}
