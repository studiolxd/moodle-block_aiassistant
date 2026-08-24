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

namespace block_aiassistant\local\configuration;

use context;
use stdClass;

defined('MOODLE_INTERNAL') || die();

/**
 * Resolve immutable effective configuration across the three scope layers.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class resolver {
    /**
     * Describe how an assistant obtains its effective chat configuration.
     *
     * The database status records lifecycle state, while this value is derived
     * so changes to global defaults are reflected immediately for every assistant.
     * @param stdClass $assistant
     */
    public static function assistant_configuration_status(stdClass $assistant): string {
        global $DB;

        if (in_array($assistant->status, ['disabled', 'deleting'], true)) {
            return (string) $assistant->status;
        }

        $binding = $DB->get_record('block_aiassistant_binding', [
            'scopeid' => $assistant->configscopeid,
            'purpose' => 'chat',
        ]);
        if ($binding && $binding->valuemode === 'value') {
            $connectionusable = $DB->record_exists('block_aiassistant_conn', [
                'id' => $binding->connectionid,
                'enabled' => 1,
            ]);
            $modelusable = $DB->record_exists('block_aiassistant_model', [
                'id' => $binding->modelrecordid,
                'enabled' => 1,
            ]);
            return $connectionusable && $modelusable
                ? 'configured'
                : 'pending_configuration';
        }
        if ($binding && $binding->valuemode === 'disabled') {
            return 'pending_configuration';
        }

        return self::global_chat_default() !== null
            ? 'configured_default'
            : 'pending_configuration';
    }

    /**
     * Resolve global, assistant, and placement values for one run snapshot.
     * @param int $placementid
     */
    public function resolve(int $placementid): stdClass {
        global $DB;

        $placement = $DB->get_record('block_aiassistant_place', ['id' => $placementid], '*', MUST_EXIST);
        $context = context::instance_by_id((int) $placement->contextid, MUST_EXIST);
        require_capability('block/aiassistant:use', $context);
        $assistant = $DB->get_record('block_aiassistant_asst', [
            'id' => $placement->assistantid,
        ], '*', MUST_EXIST);
        $globalscope = $DB->get_record('block_aiassistant_cfgscope', [
            'scopekind' => 'global',
            'parentid' => null,
        ], '*', MUST_EXIST);
        $scopes = [
            $globalscope,
            $DB->get_record('block_aiassistant_cfgscope', [
                'id' => $assistant->configscopeid,
            ], '*', MUST_EXIST),
            $DB->get_record('block_aiassistant_cfgscope', [
                'id' => $placement->configscopeid,
            ], '*', MUST_EXIST),
        ];

        $chat = self::global_chat_default();
        $chatdisabled = false;
        $knowledgemode = 'inherit';
        $settings = self::global_defaults();
        foreach ($scopes as $scope) {
            $knowledgebinding = $DB->get_record('block_aiassistant_binding', [
                'scopeid' => $scope->id,
                'purpose' => 'knowledge',
            ]);
            if ($knowledgebinding && $knowledgebinding->valuemode !== 'inherit') {
                $knowledgemode = $knowledgebinding->valuemode;
            }
            $binding = $DB->get_record('block_aiassistant_binding', [
                'scopeid' => $scope->id,
                'purpose' => 'chat',
            ]);
            if ($binding && $binding->valuemode !== 'inherit') {
                if ($binding->valuemode === 'disabled') {
                    $chat = null;
                    $chatdisabled = true;
                } else {
                    $connection = $DB->get_record('block_aiassistant_conn', [
                        'id' => $binding->connectionid,
                    ], '*', MUST_EXIST);
                    $model = $DB->get_record('block_aiassistant_model', [
                        'id' => $binding->modelrecordid,
                    ], '*', MUST_EXIST);
                    $chat = $connection->enabled && $model->enabled
                        ? (object) [
                            'connectionid' => (int) $connection->id,
                            'providercode' => $connection->providercode,
                            'modelrecordid' => (int) $model->id,
                            'modelcode' => $model->modelcode,
                        ]
                        : null;
                    $chatdisabled = false;
                }
            }
            foreach ($DB->get_records('block_aiassistant_setting', ['scopeid' => $scope->id]) as $setting) {
                if (
                    !array_key_exists($setting->settingkey, $settings)
                        || $setting->valuemode === 'inherit'
                ) {
                    continue;
                }
                if ($setting->valuemode === 'disabled') {
                    $settings[$setting->settingkey] = match ($setting->settingkey) {
                        'conversationstarters', 'tools' => [],
                        'websearch', 'autocontext' => false,
                        default => null,
                    };
                    continue;
                }
                $value = json_decode($setting->valuejson, true, 512, JSON_THROW_ON_ERROR);
                $settings[$setting->settingkey] = $setting->valuemode === 'extend'
                    ? self::extend_value($setting->settingkey, $settings[$setting->settingkey], $value)
                    : $value;
            }
        }

        $globaltokenceiling = (int) get_config('block_aiassistant', 'maxoutputtokens');
        if ($globaltokenceiling < 1) {
            $globaltokenceiling = 4096;
        }
        if ($settings['maxoutputtokens'] !== null && $globaltokenceiling > 0) {
            $settings['maxoutputtokens'] = min((int) $settings['maxoutputtokens'], $globaltokenceiling);
        }
        if (!empty($settings['conversationstarters'])) {
            $settings['conversationstarters'] = array_slice($settings['conversationstarters'], 0, 20);
        }
        if ($assistant->status === 'disabled' || $placement->status === 'disabled') {
            $chat = null;
            $chatdisabled = true;
        }
        return (object) [
            'placementid' => (int) $placement->id,
            'assistantid' => (int) $assistant->id,
            'contextid' => (int) $placement->contextid,
            'chat' => $chat,
            'chatdisabled' => $chatdisabled,
            'knowledgemode' => $knowledgemode,
            'settings' => (object) $settings,
            'maxoutputtokensceiling' => $globaltokenceiling,
            'revisions' => array_map(static fn(stdClass $scope): int => (int) $scope->revision, $scopes),
        ];
    }

    /**
     * Append a scope's own contribution to whatever was inherited so far, instead
     * of replacing it. Text settings are joined with a blank line; list settings
     * are merged and de-duplicated, preserving inherited order.
     * @param string $settingkey
     * @param mixed $inherited
     * @param mixed $addition
     */
    private static function extend_value(string $settingkey, mixed $inherited, mixed $addition): mixed {
        if (is_array($inherited) || is_array($addition)) {
            return array_values(array_unique(array_merge((array) $inherited, (array) $addition)));
        }
        $inherited = trim((string) $inherited);
        $addition = trim((string) $addition);
        if ($inherited === '') {
            return $addition;
        }
        if ($addition === '') {
            return $inherited;
        }
        return $inherited . "\n\n" . $addition;
    }

    /**
     * Return the functional defaults configured by the site administrator.
     *
     * @return array{instructions: string, maxoutputtokens: int|null, conversationstarters: string[], tools: string[], welcomemessage: string, websearch: bool, autocontext: bool}
     */
    public static function global_defaults(): array {
        $starters = preg_split('/\R/u', (string) get_config(
            'block_aiassistant',
            'defaultconversationstarters'
        )) ?: [];
        $starters = array_values(array_filter(
            array_map('trim', $starters),
            static fn(string $line): bool => $line !== ''
        ));
        $tokens = (int) get_config('block_aiassistant', 'maxoutputtokens');
        if ($tokens < 1) {
            $tokens = 4096;
        }
        $tools = array_values(array_filter(
            explode(',', (string) get_config('block_aiassistant', 'defaulttools')),
            static fn(string $name): bool => $name !== ''
        ));

        return [
            'instructions' => (string) get_config('block_aiassistant', 'defaultinstructions'),
            'maxoutputtokens' => $tokens,
            'conversationstarters' => array_slice($starters, 0, 20),
            'tools' => array_values(array_intersect($tools, \block_aiassistant\local\tools\registry::names())),
            'welcomemessage' => (string) get_config('block_aiassistant', 'defaultwelcomemessage'),
            'websearch' => (bool) get_config('block_aiassistant', 'defaultwebsearch'),
            'autocontext' => (bool) get_config('block_aiassistant', 'defaultautocontext'),
        ];
    }

    /**
     * Return the configured site-wide provider and model, when usable.
     */
    public static function global_chat_default(): ?stdClass {
        global $DB;

        $connectionid = (int) get_config('block_aiassistant', 'defaultchatconnection');
        $modelcode = trim((string) get_config('block_aiassistant', 'defaultchatmodel'));
        if ($connectionid < 1 || $modelcode === '') {
            return null;
        }
        $connection = $DB->get_record('block_aiassistant_conn', [
            'id' => $connectionid,
            'enabled' => 1,
        ]);
        if (
            !$connection || !in_array(
                $connection->providercode,
                repository::CHAT_PROVIDERS,
                true
            )
        ) {
            return null;
        }
        $modelrecordid = $DB->get_field('block_aiassistant_model', 'id', [
            'connectionid' => $connectionid,
            'modelcode' => $modelcode,
            'enabled' => 1,
        ]);

        return (object) [
            'connectionid' => $connectionid,
            'connectionname' => $connection->name,
            'providercode' => $connection->providercode,
            'modelrecordid' => $modelrecordid ? (int) $modelrecordid : null,
            'modelcode' => $modelcode,
        ];
    }
}
