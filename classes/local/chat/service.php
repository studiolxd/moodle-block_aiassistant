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

namespace block_aiassistant\local\chat;

use block_aiassistant\local\configuration\resolver;
use block_aiassistant\local\connection\repository as connection_repository;
use block_aiassistant\local\contract\cancellation_interface;
use block_aiassistant\local\contract\chat_provider_interface;
use block_aiassistant\local\conversation\message_content;
use block_aiassistant\local\conversation\repository as conversation_repository;
use block_aiassistant\local\conversation\run_repository;
use block_aiassistant\local\limits\rate_limiter;
use block_aiassistant\local\provider\chat_provider_manager;
use block_aiassistant\local\provider\remote_exception;
use block_aiassistant\local\tools\registry as tool_registry;
use block_aiassistant\local\tools\tool_interface;
use context;
use moodle_exception;
use stdClass;

/**
 * Orchestrates effective config, durable runs, credentials, and providers.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class service {
    /**
     * Synthetic tool name for the portable RAG knowledge base search, outside the tools registry.
     */
    private const KNOWLEDGE_TOOL_NAME = 'search_knowledge_base';

    /**
     * Chunks returned per knowledge base search.
     */
    private const KNOWLEDGE_TOP_K = 5;

    /**
     * Create the chat orchestration service, optionally injecting its collaborators for tests.
     * @param ?resolver $resolver
     * @param ?conversation_repository $conversations
     * @param ?run_repository $runs
     * @param ?connection_repository $connections
     * @param ?chat_provider_manager $providers
     * @param ?rate_limiter $limiter
     * @param ?\block_aiassistant\local\knowledge\retriever $retriever
     */
    public function __construct(
        /** @var ?resolver Effective configuration resolver. */
        private ?resolver $resolver = null,
        /** @var ?conversation_repository Conversation repository. */
        private ?conversation_repository $conversations = null,
        /** @var ?run_repository Run repository. */
        private ?run_repository $runs = null,
        /** @var ?connection_repository Connection repository. */
        private ?connection_repository $connections = null,
        /** @var ?chat_provider_manager Chat provider manager. */
        private ?chat_provider_manager $providers = null,
        /** @var ?rate_limiter Rate, quota, and concurrency limiter. */
        private ?rate_limiter $limiter = null,
        /** @var ?\block_aiassistant\local\knowledge\retriever Knowledge base retriever. */
        private ?\block_aiassistant\local\knowledge\retriever $retriever = null
    ) {
        $this->resolver = $resolver ?? new resolver();
        $this->conversations = $conversations ?? new conversation_repository();
        $this->runs = $runs ?? new run_repository($this->conversations);
        $this->connections = $connections ?? new connection_repository();
        $this->providers = $providers ?? new chat_provider_manager();
        $this->limiter = $limiter ?? new rate_limiter();
        $this->retriever = $retriever ?? new \block_aiassistant\local\knowledge\retriever();
    }

    /**
     * Execute a buffered provider response, running any tool rounds, and persist the outcome.
     *
     * @param int $conversationid
     * @param string $clientrequestid
     * @param string $text
     */
    public function execute(int $conversationid, string $clientrequestid, string $text): stdClass {
        $run = $this->prepare($conversationid, $clientrequestid, $text);
        if (!$this->runs->claim((int) $run->id)) {
            return $this->reload_run((int) $run->id);
        }

        try {
            [$provider, $connection, $apikey] = $this->provider_request($run);
            $sequence = 0;
            $this->runs->apply_event((int) $run->id, new response_event('response.started', $sequence++));
            $iterations = 0;
            $maxiterations = $this->max_tool_iterations();
            while (true) {
                $request = $this->build_request($run);
                $response = $provider->create_response($connection, $apikey, $request);
                if ($response->toolcalls) {
                    if (++$iterations > $maxiterations) {
                        return $this->runs->apply_event((int) $run->id, new response_event('response.failed', $sequence, [
                            'errorcode' => 'tool_iteration_limit',
                        ]));
                    }
                    $this->execute_tool_round((int) $run->id, $response->toolcalls);
                    continue;
                }
                $this->runs->apply_event((int) $run->id, new response_event('text.delta', $sequence++, [
                    'text' => $response->text,
                ]));
                $this->runs->apply_event((int) $run->id, new response_event('usage.updated', $sequence++, [
                    'inputtokens' => $response->usage->inputtokens,
                    'outputtokens' => $response->usage->outputtokens,
                    'cachedtokens' => $response->usage->cachedtokens,
                    'reasoningtokens' => $response->usage->reasoningtokens,
                    'providerusage' => $response->usage->providerusage,
                ]));
                return $this->runs->apply_event((int) $run->id, new response_event('response.completed', $sequence, [
                    'providerrequestid' => $response->providerrequestid,
                    'finishreason' => $response->finishreason,
                ]));
            }
        } catch (remote_exception $exception) {
            return $this->runs->apply_event((int) $run->id, new response_event('response.failed', 0, [
                'errorcode' => $exception->errorcategory,
            ]));
        } catch (\Throwable $exception) {
            $this->runs->apply_event((int) $run->id, new response_event('response.failed', 0, [
                'errorcode' => 'internal_error',
            ]));
            throw $exception;
        }
    }

    /**
     * Start a durable streaming response. Iterating events performs the remote call(s).
     *
     * @param int $conversationid
     * @param string $clientrequestid
     * @param string $text
     * @param ?cancellation_interface $cancellation
     */
    public function stream(
        int $conversationid,
        string $clientrequestid,
        string $text,
        ?cancellation_interface $cancellation = null
    ): stream_execution {
        $run = $this->prepare($conversationid, $clientrequestid, $text);
        if (!$this->runs->claim((int) $run->id)) {
            return new stream_execution($this->reload_run((int) $run->id), new \ArrayIterator(), false);
        }
        $cancellation = $cancellation ?? new null_cancellation();
        try {
            [$provider, $connection, $apikey] = $this->provider_request($run);
        } catch (\Throwable $exception) {
            $failure = new response_event('response.failed', 0, [
                'errorcode' => $exception instanceof remote_exception
                    ? $exception->errorcategory
                    : 'internal_error',
            ]);
            $this->runs->apply_event((int) $run->id, $failure);
            return new stream_execution(
                $this->reload_run((int) $run->id),
                new \ArrayIterator([$failure]),
                true
            );
        }
        $events = $this->persisted_stream((int) $run->id, $provider, $connection, $apikey, $cancellation);
        return new stream_execution($this->reload_run((int) $run->id), $events, true);
    }

    /**
     * Resolve config, claim idempotency, and start a new run for a user's message.
     * @param int $conversationid
     * @param string $clientrequestid
     * @param string $text
     */
    private function prepare(int $conversationid, string $clientrequestid, string $text): stdClass {
        $conversation = $this->conversations->get_for_use($conversationid);
        $existing = $this->runs->get_by_client_request($conversationid, $clientrequestid);
        if ($existing) {
            return $existing;
        }
        $configuration = $this->resolver->resolve((int) $conversation->placementid);
        if ($configuration->chat === null || $configuration->chatdisabled) {
            throw new moodle_exception('error:chatnotconfigured', 'block_aiassistant');
        }
        $this->limiter->enforce(
            context::instance_by_id((int) $conversation->contextid, MUST_EXIST),
            (int) $conversation->userid
        );
        $snapshot = [
            'provider' => $configuration->chat->providercode,
            'connectionid' => $configuration->chat->connectionid,
            'model' => $configuration->chat->modelcode,
            'settings' => (array) $configuration->settings,
            'knowledgemode' => $configuration->knowledgemode,
            'revisions' => $configuration->revisions,
        ];
        $run = $this->runs->start(
            $conversationid,
            $clientrequestid,
            $text,
            (int) $configuration->chat->connectionid,
            (string) $configuration->chat->modelcode,
            $snapshot
        );
        return $run;
    }

    /**
     * Resolve the provider adapter, connection, and API key frozen into a run's config snapshot.
     *
     * @param stdClass $run
     * @return array{0: chat_provider_interface, 1: stdClass, 2: string}
     */
    private function provider_request(stdClass $run): array {
        $snapshot = json_decode($run->configsnapshot, true, 32, JSON_THROW_ON_ERROR);
        if (($snapshot['version'] ?? null) !== 1 || !is_array($snapshot['config'] ?? null)) {
            throw new \coding_exception('Invalid chat run configuration snapshot');
        }
        $config = $snapshot['config'];
        $providercode = (string) ($config['provider'] ?? '');
        $connection = $this->connections->get((int) $run->chatconnectionid);
        if (!$connection->enabled || $connection->providercode !== $providercode) {
            throw new remote_exception('connection_unavailable');
        }
        $provider = $this->providers->get((string) $connection->providercode);
        $apikey = $this->connections->get_api_key($connection);
        return [$provider, $connection, $apikey];
    }

    /**
     * Build the request for the next provider call from durable conversation state.
     *
     * Re-reads the full persisted history on every call (including any earlier tool
     * rounds of this run) so each turn is built from the single source of truth.
     * @param stdClass $run
     */
    private function build_request(stdClass $run): chat_request {
        $snapshot = json_decode($run->configsnapshot, true, 32, JSON_THROW_ON_ERROR);
        $config = $snapshot['config'];
        $settings = is_array($config['settings'] ?? null) ? $config['settings'] : [];
        $messages = [];
        foreach ($this->conversations->get_messages_for_use((int) $run->conversationid) as $message) {
            if ($message->status !== 'complete') {
                continue;
            }
            $blocktype = message_content::block_type($message->contentjson);
            if ($blocktype === 'text' && in_array($message->role, ['user', 'assistant'], true)) {
                $messages[] = new chat_message($message->role, message_content::get_text($message->contentjson));
            } else if ($blocktype === 'tool_calls' && $message->role === 'assistant') {
                $toolcalls = array_map(static fn(array $call): chat_tool_call => new chat_tool_call(
                    (string) $call['id'],
                    (string) $call['name'],
                    is_array($call['arguments'] ?? null) ? $call['arguments'] : []
                ), message_content::get_tool_calls($message->contentjson));
                $messages[] = new chat_message('assistant', '', $toolcalls);
            } else if ($blocktype === 'tool_result' && $message->role === 'tool') {
                $toolresult = message_content::get_tool_result($message->contentjson);
                $messages[] = new chat_message(
                    'tool',
                    json_encode($toolresult['result'], JSON_THROW_ON_ERROR),
                    [],
                    $toolresult['toolcallid'],
                    $toolresult['name']
                );
            }
        }
        $instructions = (string) ($settings['instructions'] ?? '');
        $autocontext = $this->resolve_auto_context($run, $settings);
        if ($autocontext !== '') {
            $instructions = trim($instructions . "\n\n" . $autocontext);
        }
        return new chat_request(
            (string) $run->modelcode,
            $messages,
            $instructions,
            isset($settings['maxoutputtokens']) ? (int) $settings['maxoutputtokens'] : null,
            ['runid' => (string) $run->publicid],
            $this->resolve_tools_for_run($run, $config),
            (bool) ($settings['websearch'] ?? false)
        );
    }

    /**
     * When enabled, render the current course's general information as extra
     * system instructions, refreshed on every turn rather than persisted.
     *
     * @param stdClass $run
     * @param array $settings (array<string, mixed>.)
     */
    private function resolve_auto_context(stdClass $run, array $settings): string {
        if (empty($settings['autocontext'])) {
            return '';
        }
        $conversation = $this->conversations->get_for_use((int) $run->conversationid);
        $context = context::instance_by_id((int) $conversation->contextid, MUST_EXIST);
        $info = (new \block_aiassistant\local\tools\course_info_tool())->execute(
            $context,
            (int) $conversation->userid,
            []
        );
        if (empty($info['available'])) {
            return '';
        }
        $lines = ['Current Moodle course context:', 'Course: ' . $info['fullname']];
        if (!empty($info['summary'])) {
            $lines[] = 'Summary: ' . html_to_text((string) $info['summary'], 0, false);
        }
        $sectionnames = array_filter(array_map(
            static fn(array $section): string => trim((string) ($section['name'] ?? '')),
            $info['sections'] ?? []
        ));
        if ($sectionnames) {
            $lines[] = 'Sections: ' . implode(', ', $sectionnames);
        }
        return implode("\n", $lines);
    }

    /**
     * Build the tool definitions offered to the provider for this run's config and knowledge state.
     *
     * @param stdClass $run
     * @param array $config (array<string, mixed>.)
     * @return chat_tool[]
     */
    private function resolve_tools_for_run(stdClass $run, array $config): array {
        $settings = is_array($config['settings'] ?? null) ? $config['settings'] : [];
        $enablednames = is_array($settings['tools'] ?? null) ? $settings['tools'] : [];
        $knowledgemode = (string) ($config['knowledgemode'] ?? 'inherit');
        $knowledgebaseids = $this->knowledge_base_ids_for_run($run, $knowledgemode);
        if (!$enablednames && !$knowledgebaseids) {
            return [];
        }
        $conversation = $this->conversations->get_for_use((int) $run->conversationid);
        $context = context::instance_by_id((int) $conversation->contextid, MUST_EXIST);
        if (!has_capability('block/aiassistant:executereadtools', $context)) {
            return [];
        }
        $tools = array_map(static fn(tool_interface $tool): chat_tool => new chat_tool(
            $tool->get_name(),
            $tool->get_description(),
            $tool->get_parameters_schema()
        ), tool_registry::resolve($enablednames));
        if ($knowledgebaseids && $this->knowledge_base_has_ready_documents($knowledgebaseids)) {
            $tools[] = new chat_tool(
                self::KNOWLEDGE_TOOL_NAME,
                'Search this assistant\'s uploaded knowledge base documents for information relevant to '
                    . 'the user\'s question. Always mention which document an answer came from.',
                [
                    'type' => 'object',
                    'properties' => ['query' => [
                        'type' => 'string',
                        'description' => 'The search query, in the same language as the conversation.',
                    ]],
                    'required' => ['query'],
                ]
            );
        }
        return $tools;
    }

    /**
     * Resolve which knowledge bases apply to this run: the site-wide global
     * knowledge base and/or the assistant's own, per its knowledge base mode
     * (inherit = global only, extend = both, value = assistant's own only,
     * disabled = neither), plus the placement's overlay knowledge base, which
     * is always additive regardless of that mode.
     *
     * @param stdClass $run
     * @param string $knowledgemode
     * @return int[]
     */
    private function knowledge_base_ids_for_run(stdClass $run, string $knowledgemode): array {
        global $DB;

        $globalkbaseid = $this->knowledge_base_id_for_scope_kind('global');
        $assistantscopeid = $DB->get_field('block_aiassistant_asst', 'configscopeid', ['id' => $run->assistantid]);
        $assistantkbaseid = $assistantscopeid
            ? $DB->get_field('block_aiassistant_kbase', 'id', ['scopeid' => $assistantscopeid])
            : false;
        $placementscopeid = $DB->get_field('block_aiassistant_place', 'configscopeid', ['id' => $run->placementid]);
        $placementkbaseid = $placementscopeid
            ? $DB->get_field('block_aiassistant_kbase', 'id', ['scopeid' => $placementscopeid])
            : false;

        $ids = match ($knowledgemode) {
            'value' => array_filter([$assistantkbaseid]),
            'extend' => array_filter([$globalkbaseid, $assistantkbaseid]),
            'disabled' => [],
            default => array_filter([$globalkbaseid]),
        };
        if ($placementkbaseid) {
            $ids[] = $placementkbaseid;
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Look up the knowledge base id for a single configuration scope kind (e.g. 'global').
     * @param string $scopekind
     */
    private function knowledge_base_id_for_scope_kind(string $scopekind): int|false {
        global $DB;

        $scopeid = $DB->get_field('block_aiassistant_cfgscope', 'id', [
            'scopekind' => $scopekind,
            'parentid' => null,
        ]);
        if (!$scopeid) {
            return false;
        }
        $kbaseid = $DB->get_field('block_aiassistant_kbase', 'id', ['scopeid' => $scopeid]);
        return $kbaseid ? (int) $kbaseid : false;
    }

    /**
     * Whether any of the given knowledge bases has at least one ready, indexed document.
     *
     * @param int[] $knowledgebaseids
     */
    private function knowledge_base_has_ready_documents(array $knowledgebaseids): bool {
        global $DB;

        [$insql, $inparams] = $DB->get_in_or_equal($knowledgebaseids, SQL_PARAMS_NAMED);
        return $DB->record_exists_select(
            'block_aiassistant_doc',
            "knowledgebaseid $insql AND status = 'ready'",
            $inparams
        );
    }

    /**
     * Apply the tool-call request event, then execute and persist each result.
     *
     * @param int $runid
     * @param array $toolcalls
     */
    private function execute_tool_round(int $runid, array $toolcalls): void {
        $this->runs->apply_event($runid, new response_event('tool_call.requested', 0, [
            'toolcalls' => array_map(static fn(chat_tool_call $call): array => [
                'id' => $call->id,
                'name' => $call->name,
                'arguments' => $call->arguments,
            ], $toolcalls),
        ]));
        $this->execute_tool_round_from_payload($runid, array_map(static fn(chat_tool_call $call): array => [
            'id' => $call->id,
            'name' => $call->name,
            'arguments' => $call->arguments,
        ], $toolcalls));
    }

    /**
     * Return the configured maximum number of tool-calling rounds per turn.
     */
    private function max_tool_iterations(): int {
        return max(1, (int) get_config('block_aiassistant', 'maxtooliterations'));
    }

    /**
     * Drive one or more provider turns, executing tool rounds between them, yielding
     * every event as it is persisted.
     *
     * @param int $runid
     * @param chat_provider_interface $provider
     * @param stdClass $connection
     * @param string $apikey
     * @param cancellation_interface $cancellation
     * @return \Generator<response_event>
     */
    private function persisted_stream(
        int $runid,
        chat_provider_interface $provider,
        stdClass $connection,
        string $apikey,
        cancellation_interface $cancellation
    ): \Generator {
        try {
            $iterations = 0;
            while (true) {
                $request = $this->build_request($this->reload_run($runid));
                $toolcalls = null;
                $terminal = false;
                foreach ($provider->stream_response($connection, $apikey, $request, $cancellation) as $event) {
                    if (!$event instanceof response_event) {
                        throw new \coding_exception('Provider emitted an invalid chat event');
                    }
                    if ($event->type === 'tool_call.requested') {
                        $toolcalls = $event->payload['toolcalls'] ?? [];
                    }
                    $this->runs->apply_event($runid, $event);
                    yield $event;
                    if (in_array($event->type, ['response.completed', 'response.cancelled', 'response.failed'], true)) {
                        $terminal = true;
                        return;
                    }
                }
                if ($terminal || $toolcalls === null) {
                    break;
                }
                if (++$iterations > $this->max_tool_iterations()) {
                    $failure = new response_event('response.failed', PHP_INT_MAX, [
                        'errorcode' => 'tool_iteration_limit',
                    ]);
                    $this->runs->apply_event($runid, $failure);
                    yield $failure;
                    return;
                }
                $this->execute_tool_round_from_payload($runid, $toolcalls);
            }
            $run = $this->reload_run($runid);
            if (!in_array($run->status, ['completed', 'cancelled', 'failed'], true)) {
                $failure = new response_event('response.failed', PHP_INT_MAX, [
                    'errorcode' => 'unexpected_end',
                ]);
                $this->runs->apply_event($runid, $failure);
                yield $failure;
            }
        } catch (\Throwable $exception) {
            $run = $this->reload_run($runid);
            if (!in_array($run->status, ['completed', 'cancelled', 'failed'], true)) {
                $failure = new response_event('response.failed', PHP_INT_MAX, [
                    'errorcode' => $exception instanceof remote_exception
                        ? $exception->errorcategory
                        : 'internal_error',
                ]);
                $this->runs->apply_event($runid, $failure);
                yield $failure;
            }
        }
    }

    /**
     * Execute one tool round's calls and persist each result. The 'tool_call.requested'
     * event for this round must already be applied before calling this.
     *
     * @param int $runid
     * @param array $rawtoolcalls (array<int, array{id: string, name: string, arguments: array<string, mixed>}>.)
     */
    private function execute_tool_round_from_payload(int $runid, array $rawtoolcalls): void {
        $run = $this->reload_run($runid);
        $conversation = $this->conversations->get_for_use((int) $run->conversationid);
        $context = context::instance_by_id((int) $conversation->contextid, MUST_EXIST);
        $snapshot = json_decode($run->configsnapshot, true, 32, JSON_THROW_ON_ERROR);
        $settings = is_array($snapshot['config']['settings'] ?? null) ? $snapshot['config']['settings'] : [];
        $enablednames = is_array($settings['tools'] ?? null) ? $settings['tools'] : [];
        $cancallexecute = has_capability('block/aiassistant:executereadtools', $context);
        $maxparallel = max(1, (int) get_config('block_aiassistant', 'maxparalleltools'));

        foreach ($rawtoolcalls as $index => $call) {
            $toolcallid = (string) ($call['id'] ?? '');
            $name = (string) ($call['name'] ?? '');
            $arguments = is_array($call['arguments'] ?? null) ? $call['arguments'] : [];
            if ($index >= $maxparallel) {
                $this->runs->apply_event($runid, new response_event('tool_result.received', $index + 1, [
                    'toolcallid' => $toolcallid,
                    'result' => [],
                    'errorcode' => 'tool_call_limit_exceeded',
                ]));
                continue;
            }
            $isknowledgetool = $name === self::KNOWLEDGE_TOOL_NAME;
            if (!$cancallexecute || (!$isknowledgetool && !in_array($name, $enablednames, true))) {
                $this->runs->apply_event($runid, new response_event('tool_result.received', $index + 1, [
                    'toolcallid' => $toolcallid,
                    'result' => [],
                    'errorcode' => 'tool_not_available',
                ]));
                continue;
            }
            try {
                if ($isknowledgetool) {
                    $knowledgemode = (string) ($snapshot['config']['knowledgemode'] ?? 'inherit');
                    $knowledgebaseids = $this->knowledge_base_ids_for_run($run, $knowledgemode);
                    $matches = $this->retriever->search(
                        $knowledgebaseids,
                        (string) ($arguments['query'] ?? ''),
                        self::KNOWLEDGE_TOP_K
                    );
                    $result = ['matches' => $matches];
                } else {
                    $tool = tool_registry::get($name);
                    $result = $tool->execute($context, (int) $conversation->userid, $arguments);
                }
                $errorcode = null;
            } catch (\Throwable $exception) {
                $result = [];
                $errorcode = 'tool_execution_failed';
            }
            $this->runs->apply_event($runid, new response_event('tool_result.received', $index + 1, [
                'toolcallid' => $toolcallid,
                'result' => $result,
                'errorcode' => $errorcode,
            ]));
        }
    }

    /**
     * Re-fetch a run record by id, for use after a tool round may have changed it.
     * @param int $runid
     */
    private function reload_run(int $runid): stdClass {
        global $DB;

        return $DB->get_record('block_aiassistant_run', ['id' => $runid], '*', MUST_EXIST);
    }
}
