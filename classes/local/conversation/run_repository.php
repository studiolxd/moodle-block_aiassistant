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

namespace block_aiassistant\local\conversation;

use block_aiassistant\local\chat\response_event;
use context;
use core\lock\lock_config;
use core\uuid;
use core_text;
use moodle_exception;
use stdClass;

/**
 * Transactional lifecycle for one provider response execution.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class run_repository {
    /** @var string[] Statuses that will never receive another event. */
    private const TERMINAL_STATUSES = ['completed', 'cancelled', 'failed'];

    /** @var string[] Statuses counted as an active, in-progress generation. */
    public const ACTIVE_STATUSES = ['queued', 'running', 'waiting_tool', 'cancel_requested'];

    /**
     * Create the repository, optionally injecting a conversation repository.
     * @param ?repository $conversations
     */
    public function __construct(/** @var ?repository Conversation repository. */
        private ?repository $conversations = null
    ) {
        $this->conversations = $conversations ?? new repository();
    }

    /**
     * Return an authorised idempotent run when it already exists.
     *
     * @param int $conversationid
     * @param string $clientrequestid
     */
    public function get_by_client_request(int $conversationid, string $clientrequestid): ?stdClass {
        global $DB;

        $this->conversations->get_for_use($conversationid);
        $record = $DB->get_record('block_aiassistant_run', [
            'conversationid' => $conversationid,
            'clientrequestid' => $clientrequestid,
        ]);
        return $record ?: null;
    }

    /**
     * Persist the user request, assistant draft, and idempotent run atomically.
     *
     * @param int $conversationid
     * @param string $clientrequestid
     * @param string $text
     * @param int $connectionid
     * @param string $modelcode
     * @param array $configsnapshot (array<string, mixed>.) Resolved, secret-free effective configuration.
     */
    public function start(
        int $conversationid,
        string $clientrequestid,
        string $text,
        int $connectionid,
        string $modelcode,
        array $configsnapshot = []
    ): stdClass {
        global $DB, $USER;

        $this->validate_start_data($clientrequestid, $text, $modelcode);
        $conversation = $this->conversations->get_for_use($conversationid);
        $existing = $DB->get_record('block_aiassistant_run', [
            'conversationid' => $conversationid,
            'clientrequestid' => $clientrequestid,
        ]);
        if ($existing) {
            return $existing;
        }
        $this->require_connection_available($connectionid, (int) $conversation->contextid);

        $lock = lock_config::get_lock_factory('block_aiassistant_conversation')
            ->get_lock('conversation:' . $conversationid, 10);
        if (!$lock) {
            throw new moodle_exception('error:conversationlocktimeout', 'block_aiassistant');
        }
        try {
            $existing = $DB->get_record('block_aiassistant_run', [
                'conversationid' => $conversationid,
                'clientrequestid' => $clientrequestid,
            ]);
            if ($existing) {
                return $existing;
            }

            $transaction = $DB->start_delegated_transaction();
            $conversation = $this->conversations->get_for_use($conversationid);
            $placement = $DB->get_record('block_aiassistant_place', [
                'id' => $conversation->placementid,
                'status' => 'active',
            ], '*', MUST_EXIST);
            $now = time();
            $requestsequence = (int) $conversation->nextsequence;
            $requestid = $this->insert_message(
                $conversationid,
                $requestsequence,
                'user',
                'complete',
                $text,
                (int) $USER->id,
                null,
                $now
            );
            $responseid = $this->insert_message(
                $conversationid,
                $requestsequence + 1,
                'assistant',
                'draft',
                '',
                null,
                $requestid,
                $now
            );
            $run = (object) [
                'publicid' => uuid::generate(),
                'clientrequestid' => $clientrequestid,
                'conversationid' => $conversationid,
                'assistantid' => (int) $placement->assistantid,
                'placementid' => (int) $placement->id,
                'requestmessageid' => $requestid,
                'responsemessageid' => $responseid,
                'chatconnectionid' => $connectionid,
                'modelcode' => $modelcode,
                'status' => 'queued',
                'configsnapshot' => $this->encode_snapshot($configsnapshot),
                'providerrequestid' => null,
                'finishreason' => null,
                'errorcode' => null,
                'errormessage' => null,
                'startedat' => null,
                'firsttokenat' => null,
                'completedat' => null,
                'timecreated' => $now,
            ];
            $run->id = (int) $DB->insert_record('block_aiassistant_run', $run);
            $DB->update_record('block_aiassistant_conv', (object) [
                'id' => $conversationid,
                'title' => $conversation->title ?: core_text::substr(trim($text), 0, 80),
                'nextsequence' => $requestsequence + 2,
                'expiresat' => $this->conversations->expiry_from($now),
                'timemodified' => $now,
            ]);
            $transaction->allow_commit();
            return $run;
        } finally {
            $lock->release();
        }
    }

    /**
     * Apply one normalised provider event to its durable run.
     *
     * @param int $runid
     * @param response_event $event
     */
    public function apply_event(int $runid, response_event $event): stdClass {
        global $DB;

        $run = $DB->get_record('block_aiassistant_run', ['id' => $runid], '*', MUST_EXIST);
        $this->conversations->get_for_use((int) $run->conversationid);
        $lock = lock_config::get_lock_factory('block_aiassistant_run')
            ->get_lock('run:' . $runid, 10);
        if (!$lock) {
            throw new moodle_exception('error:runlocktimeout', 'block_aiassistant');
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            $run = $DB->get_record('block_aiassistant_run', ['id' => $runid], '*', MUST_EXIST);
            if (in_array($run->status, self::TERMINAL_STATUSES, true)) {
                if ($this->is_same_terminal_event($run->status, $event->type)) {
                    $transaction->allow_commit();
                    return $run;
                }
                throw new moodle_exception('error:runimmutable', 'block_aiassistant');
            }

            $now = time();
            switch ($event->type) {
                case 'response.started':
                    if (!in_array($run->status, ['queued', 'running'], true)) {
                        throw new moodle_exception('error:invalidruntransition', 'block_aiassistant');
                    }
                    $run->status = 'running';
                    $run->startedat = $run->startedat ?: $now;
                    $providerrequestid = $this->clean_identifier(
                        $event->payload['providerrequestid'] ?? null,
                        255
                    );
                    if ($providerrequestid !== null) {
                        $run->providerrequestid = $providerrequestid;
                    }
                    $DB->update_record('block_aiassistant_run', $run);
                    break;

                case 'text.delta':
                    if ($run->status !== 'running') {
                        throw new moodle_exception('error:invalidruntransition', 'block_aiassistant');
                    }
                    $delta = (string) ($event->payload['text'] ?? '');
                    if ($delta !== '') {
                        $message = $this->get_mutable_response($run);
                        $message->contentjson = message_content::append_text($message->contentjson, $delta);
                        $message->timemodified = $now;
                        $DB->update_record('block_aiassistant_msg', $message);
                        if (empty($run->firsttokenat)) {
                            $run->firsttokenat = $now;
                            $DB->update_record('block_aiassistant_run', $run);
                        }
                    }
                    break;

                case 'usage.updated':
                    if (!in_array($run->status, ['queued', 'running', 'waiting_tool', 'cancel_requested'], true)) {
                        throw new moodle_exception('error:invalidruntransition', 'block_aiassistant');
                    }
                    $this->save_usage($run, $event->payload, $now);
                    break;

                case 'tool_call.requested':
                    if (!in_array($run->status, ['queued', 'running'], true)) {
                        throw new moodle_exception('error:invalidruntransition', 'block_aiassistant');
                    }
                    $this->record_tool_calls($run, $event->payload['toolcalls'] ?? [], $now);
                    $run->status = 'waiting_tool';
                    $DB->update_record('block_aiassistant_run', $run);
                    break;

                case 'tool_result.received':
                    if ($run->status !== 'waiting_tool') {
                        throw new moodle_exception('error:invalidruntransition', 'block_aiassistant');
                    }
                    $stillpending = $this->record_tool_result($run, $event->payload, $now);
                    if (!$stillpending) {
                        $run->status = 'running';
                        $DB->update_record('block_aiassistant_run', $run);
                    }
                    break;

                case 'response.completed':
                    $this->finish($run, 'completed', 'complete', $event->payload, $now);
                    break;

                case 'response.cancelled':
                    $this->finish($run, 'cancelled', 'cancelled', $event->payload, $now);
                    break;

                case 'response.failed':
                    $this->finish($run, 'failed', 'failed', $event->payload, $now);
                    break;
            }
            $transaction->allow_commit();
            return $DB->get_record('block_aiassistant_run', ['id' => $runid], '*', MUST_EXIST);
        } finally {
            $lock->release();
        }
    }

    /**
     * Atomically claim a queued run before making an external request.
     *
     * A false result means another request already claimed or completed it.
     * @param int $runid
     */
    public function claim(int $runid): bool {
        global $DB;

        $run = $DB->get_record('block_aiassistant_run', ['id' => $runid], '*', MUST_EXIST);
        $this->conversations->get_for_use((int) $run->conversationid);
        $lock = lock_config::get_lock_factory('block_aiassistant_run')
            ->get_lock('run:' . $runid, 10);
        if (!$lock) {
            throw new moodle_exception('error:runlocktimeout', 'block_aiassistant');
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            $run = $DB->get_record('block_aiassistant_run', ['id' => $runid], '*', MUST_EXIST);
            if ($run->status !== 'queued') {
                $transaction->allow_commit();
                return false;
            }
            $DB->update_record('block_aiassistant_run', (object) [
                'id' => $runid,
                'status' => 'running',
                'startedat' => time(),
            ]);
            $transaction->allow_commit();
            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Close a run and its response message into their terminal states.
     * @param stdClass $run
     * @param string $runstatus
     * @param string $messagestatus
     * @param array $payload
     * @param int $now
     */
    private function finish(stdClass $run, string $runstatus, string $messagestatus, array $payload, int $now): void {
        global $DB;

        if (!in_array($run->status, ['queued', 'running', 'waiting_tool', 'cancel_requested'], true)) {
            throw new moodle_exception('error:invalidruntransition', 'block_aiassistant');
        }
        $message = $this->get_mutable_response($run);
        if ($runstatus === 'completed' && message_content::get_text($message->contentjson) === '') {
            $runstatus = 'failed';
            $messagestatus = 'failed';
            $payload['errorcode'] = 'empty_response';
        }
        $message->status = $messagestatus;
        $message->timemodified = $now;
        $DB->update_record('block_aiassistant_msg', $message);

        $run->status = $runstatus;
        $run->completedat = $now;
        $run->providerrequestid = $this->clean_identifier(
            $payload['providerrequestid'] ?? $run->providerrequestid,
            255
        );
        $run->finishreason = $this->clean_identifier($payload['finishreason'] ?? null, 64);
        $run->errorcode = $runstatus === 'failed'
            ? ($this->clean_identifier($payload['errorcode'] ?? 'provider_failed', 100) ?: 'provider_failed')
            : null;
        $run->errormessage = null;
        $DB->update_record('block_aiassistant_run', $run);
        $usage = $DB->get_record('block_aiassistant_usage', ['runid' => $run->id]);
        if ($usage) {
            $usage->latencyms = empty($run->startedat) ? null : max(0, ($now - (int) $run->startedat) * 1000);
            $usage->firsttokenms = empty($run->firsttokenat) || empty($run->startedat)
                ? null : max(0, ((int) $run->firsttokenat - (int) $run->startedat) * 1000);
            $DB->update_record('block_aiassistant_usage', $usage);
        }
        $DB->update_record('block_aiassistant_conv', (object) [
            'id' => $run->conversationid,
            'expiresat' => $this->conversations->expiry_from($now),
            'timemodified' => $now,
        ]);
    }

    /**
     * Persist normalised token usage for a run, from its terminal event payload.
     * @param stdClass $run
     * @param array $payload
     * @param int $now
     */
    private function save_usage(stdClass $run, array $payload, int $now): void {
        global $DB;

        $conversation = $DB->get_record('block_aiassistant_conv', ['id' => $run->conversationid], '*', MUST_EXIST);
        $current = $DB->get_record('block_aiassistant_usage', ['runid' => $run->id]);
        $providerusage = [];
        if ($current && !empty($current->providerusagejson)) {
            $decoded = json_decode($current->providerusagejson, true);
            $providerusage = is_array($decoded) ? $decoded : [];
        }
        if (isset($payload['providerusage']) && is_array($payload['providerusage'])) {
            $providerusage = array_replace_recursive(
                $providerusage,
                $this->redact_secrets($payload['providerusage'])
            );
        }
        $units = static function (string $key, string $field) use ($payload, $current): int {
            $previous = $current ? (int) $current->{$field} : 0;
            return array_key_exists($key, $payload) ? max($previous, max(0, (int) $payload[$key])) : $previous;
        };
        $reasoning = max(0, (int) ($payload['reasoningtokens'] ?? 0));
        if ($current && !empty($current->otherunitsjson)) {
            $other = json_decode($current->otherunitsjson, true);
            $reasoning = max($reasoning, max(0, (int) ($other['reasoningtokens'] ?? 0)));
        }
        $record = (object) [
            'runid' => $run->id,
            'connectionid' => $run->chatconnectionid,
            'contextid' => $conversation->contextid,
            'assistantid' => $run->assistantid,
            'placementid' => $run->placementid,
            'userid' => $conversation->userid,
            'operation' => 'chat',
            'modelcode' => $run->modelcode,
            'inputunits' => $units('inputtokens', 'inputunits'),
            'outputunits' => $units('outputtokens', 'outputunits'),
            'cachedunits' => $units('cachedtokens', 'cachedunits'),
            'otherunitsjson' => json_encode([
                'reasoningtokens' => $reasoning,
            ], JSON_THROW_ON_ERROR),
            'rateid' => null,
            'estimatedcost' => 0,
            'currency' => 'USD',
            'latencyms' => null,
            'firsttokenms' => empty($run->firsttokenat) || empty($run->startedat)
                ? null : max(0, ((int) $run->firsttokenat - (int) $run->startedat) * 1000),
            'providerusagejson' => $providerusage ? json_encode($providerusage, JSON_THROW_ON_ERROR) : null,
            'timecreated' => $current ? $current->timecreated : $now,
        ];
        if ($current) {
            $record->id = $current->id;
            $DB->update_record('block_aiassistant_usage', $record);
        } else {
            $DB->insert_record('block_aiassistant_usage', $record);
        }
    }

    /**
     * Fetch a run's draft response message, which is still safe to mutate.
     * @param stdClass $run
     */
    private function get_mutable_response(stdClass $run): stdClass {
        global $DB;

        $message = $DB->get_record('block_aiassistant_msg', [
            'id' => $run->responsemessageid,
            'conversationid' => $run->conversationid,
        ], '*', MUST_EXIST);
        if ($message->status !== 'draft') {
            throw new moodle_exception('error:messageimmutable', 'block_aiassistant');
        }
        return $message;
    }

    /**
     * Insert a new message row at the next sequence position.
     * @param int $conversationid
     * @param int $sequence
     * @param string $role
     * @param string $status
     * @param string $text
     * @param ?int $createdby
     * @param ?int $parentmessageid
     * @param int $now
     */
    private function insert_message(
        int $conversationid,
        int $sequence,
        string $role,
        string $status,
        string $text,
        ?int $createdby,
        ?int $parentmessageid,
        int $now
    ): int {
        return $this->insert_message_content(
            $conversationid,
            $sequence,
            $role,
            $status,
            message_content::encode_text($text),
            $createdby,
            $parentmessageid,
            $now
        );
    }

    /**
     * Insert a message and its versioned content block in one call.
     * @param int $conversationid
     * @param int $sequence
     * @param string $role
     * @param string $status
     * @param string $contentjson
     * @param ?int $createdby
     * @param ?int $parentmessageid
     * @param int $now
     */
    private function insert_message_content(
        int $conversationid,
        int $sequence,
        string $role,
        string $status,
        string $contentjson,
        ?int $createdby,
        ?int $parentmessageid,
        int $now
    ): int {
        global $DB;

        return (int) $DB->insert_record('block_aiassistant_msg', (object) [
            'publicid' => uuid::generate(),
            'conversationid' => $conversationid,
            'sequence' => $sequence,
            'role' => $role,
            'status' => $status,
            'contentjson' => $contentjson,
            'createdby' => $createdby,
            'parentmessageid' => $parentmessageid,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Persist an assistant tool-request turn as its own message and open toolcall rows.
     *
     * @param stdClass $run
     * @param array $toolcalls (array<int, array{id: string, name: string, arguments: array<string, mixed>}>.)
     * @param int $now
     */
    private function record_tool_calls(stdClass $run, array $toolcalls, int $now): void {
        global $DB;

        if (!$toolcalls) {
            return;
        }
        $conversation = $DB->get_record('block_aiassistant_conv', [
            'id' => $run->conversationid,
        ], '*', MUST_EXIST);
        $sequence = (int) $conversation->nextsequence;
        $this->insert_message_content(
            (int) $run->conversationid,
            $sequence,
            'assistant',
            'complete',
            message_content::encode_tool_calls($toolcalls),
            null,
            (int) $run->requestmessageid,
            $now
        );
        // Keep the run's final-answer draft message ordered after this tool round: it is
        // reassigned to always be the highest sequence, since its real content is not
        // known to be complete until every tool round has finished.
        $this->push_response_message_to_end($run, $sequence + 1, $now);
        foreach ($toolcalls as $toolcall) {
            $DB->insert_record('block_aiassistant_toolcall', (object) [
                'runid' => $run->id,
                'providercallid' => (string) $toolcall['id'],
                'toolname' => (string) $toolcall['name'],
                'status' => 'proposed',
                'argumentsjson' => json_encode($toolcall['arguments'] ?? [], JSON_THROW_ON_ERROR),
                'resultjson' => null,
                'authorisedby' => null,
                'errorcode' => null,
                'startedat' => $now,
                'completedat' => null,
            ]);
        }
        $DB->update_record('block_aiassistant_conv', (object) [
            'id' => $run->conversationid,
            'nextsequence' => $sequence + 2,
            'timemodified' => $now,
        ]);
    }

    /**
     * Persist one tool's result as a 'tool' role message and close its toolcall row.
     *
     * @param stdClass $run
     * @param array $payload (array<string, mixed>.)
     * @param int $now
     * @return bool Whether toolcall rows for this run are still awaiting a result.
     */
    private function record_tool_result(stdClass $run, array $payload, int $now): bool {
        global $DB;

        $toolcallid = (string) ($payload['toolcallid'] ?? '');
        $toolcall = $DB->get_record('block_aiassistant_toolcall', [
            'runid' => $run->id,
            'providercallid' => $toolcallid,
        ], '*', MUST_EXIST);
        $errorcode = $payload['errorcode'] ?? null;
        $result = is_array($payload['result'] ?? null) ? $payload['result'] : [];
        $DB->update_record('block_aiassistant_toolcall', (object) [
            'id' => $toolcall->id,
            'status' => $errorcode ? 'failed' : 'succeeded',
            'resultjson' => json_encode($result, JSON_THROW_ON_ERROR),
            'errorcode' => $errorcode !== null ? (string) $errorcode : null,
            'completedat' => $now,
        ]);

        $conversation = $DB->get_record('block_aiassistant_conv', [
            'id' => $run->conversationid,
        ], '*', MUST_EXIST);
        $sequence = (int) $conversation->nextsequence;
        $this->insert_message_content(
            (int) $run->conversationid,
            $sequence,
            'tool',
            'complete',
            message_content::encode_tool_result($toolcallid, (string) $toolcall->toolname, $result),
            null,
            null,
            $now
        );
        $this->push_response_message_to_end($run, $sequence + 1, $now);
        $DB->update_record('block_aiassistant_conv', (object) [
            'id' => $run->conversationid,
            'nextsequence' => $sequence + 2,
            'timemodified' => $now,
        ]);

        return $DB->record_exists('block_aiassistant_toolcall', [
            'runid' => $run->id,
            'status' => 'proposed',
        ]);
    }

    /**
     * Reassign the run's final-answer draft message to a later sequence so it always
     * sorts after the tool round messages that preceded it.
     * @param stdClass $run
     * @param int $sequence
     * @param int $now
     */
    private function push_response_message_to_end(stdClass $run, int $sequence, int $now): void {
        global $DB;

        $DB->update_record('block_aiassistant_msg', (object) [
            'id' => $run->responsemessageid,
            'sequence' => $sequence,
            'timemodified' => $now,
        ]);
    }

    /**
     * Throw if the given connection is missing, disabled, or outside the context's reach.
     * @param int $connectionid
     * @param int $contextid
     */
    private function require_connection_available(int $connectionid, int $contextid): void {
        global $DB;

        $connection = $DB->get_record('block_aiassistant_conn', ['id' => $connectionid], '*', MUST_EXIST);
        if (!$connection->enabled || !in_array($connection->providercode, ['openai', 'anthropic', 'gemini'], true)) {
            throw new moodle_exception('error:connectionnotavailable', 'block_aiassistant');
        }
        $allowed = array_map('intval', $DB->get_fieldset_select(
            'block_aiassistant_connctx',
            'contextid',
            'connectionid = :connectionid',
            ['connectionid' => $connectionid]
        ));
        if ($allowed) {
            $context = context::instance_by_id($contextid, MUST_EXIST);
            $path = array_map('intval', explode('/', trim($context->path, '/')));
            if (!array_intersect($allowed, $path)) {
                throw new moodle_exception('error:connectionnotavailable', 'block_aiassistant');
            }
        }
    }

    /**
     * Throw if the caller-supplied idempotency key, message text, or model code is malformed.
     * @param string $clientrequestid
     * @param string $text
     * @param string $modelcode
     */
    private function validate_start_data(string $clientrequestid, string $text, string $modelcode): void {
        if (!preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $clientrequestid)) {
            throw new moodle_exception('error:invalidclientrequestid', 'block_aiassistant');
        }
        if (trim($text) === '' || trim($modelcode) === '' || core_text::strlen($modelcode) > 255) {
            throw new moodle_exception('error:invalidchatrequest', 'block_aiassistant');
        }
    }

    /**
     * Encode a config snapshot as JSON, redacting anything credential-shaped first.
     * @param array $snapshot
     */
    private function encode_snapshot(array $snapshot): string {
        return json_encode(
            ['version' => 1, 'config' => $this->redact_secrets($snapshot)],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * Mask values keyed by anything that looks like a credential, before it is persisted.
     *
     * @param array $values
     * @return array<string|int, mixed>
     */
    private function redact_secrets(array $values): array {
        $clean = [];
        foreach ($values as $key => $value) {
            $sensitive = is_string($key) && preg_match('/(?:api.?key|secret|password|credential|token)$/i', $key);
            if ($sensitive) {
                $clean[$key] = '[redacted]';
            } else if (is_array($value)) {
                $clean[$key] = $this->redact_secrets($value);
            } else if (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    /**
     * Sanitise a caller-supplied identifier to a safe charset and length, or null if empty.
     * @param mixed $value
     * @param int $maxlength
     */
    private function clean_identifier(mixed $value, int $maxlength): ?string {
        if (!is_scalar($value) || trim((string) $value) === '') {
            return null;
        }
        return core_text::substr(preg_replace('/[^A-Za-z0-9._:\/-]/', '_', (string) $value) ?? '', 0, $maxlength);
    }

    /**
     * Whether a run's terminal status and an incoming event type describe the same outcome.
     * @param string $status
     * @param string $eventtype
     */
    private function is_same_terminal_event(string $status, string $eventtype): bool {
        return ($status === 'completed' && $eventtype === 'response.completed')
            || ($status === 'cancelled' && $eventtype === 'response.cancelled')
            || ($status === 'failed' && $eventtype === 'response.failed');
    }
}
