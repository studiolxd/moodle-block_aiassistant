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

use advanced_testcase;
use context_course;
use context_system;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\configuration\repository::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\configuration\resolver::class)]
/**
 * Inherited configuration repository tests.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\local\configuration\repository
 * @covers \block_aiassistant\local\configuration\resolver
 */
final class repository_test extends advanced_testcase {
    /**
     * The same binding workflow supports all three initial chat providers.
     */
    public function test_chat_bindings_are_provider_neutral(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $context = context_system::instance();
        $connectionrepository = new \block_aiassistant\local\connection\repository();
        $assistantrepository = new \block_aiassistant\local\assistant\repository();
        $repository = new repository();

        foreach (repository::CHAT_PROVIDERS as $providercode) {
            $connectionid = $connectionrepository->create([
                'name' => ucfirst($providercode),
                'providercode' => $providercode,
                'enabled' => 1,
                'endpoint' => '',
                'organization' => '',
                'project' => '',
                'apikey' => 'not-a-real-key',
                'clearapikey' => 0,
            ]);
            $assistantid = $assistantrepository->create($context, [
                'name' => ucfirst($providercode) . ' assistant',
                'description' => '',
                'enabled' => 1,
            ]);
            $modelcode = $providercode . '-test-model';

            $repository->save_chat_binding($assistantid, [
                'valuemode' => 'value',
                'connectionid' => $connectionid,
                'modelcode' => $modelcode,
            ]);
            $binding = $repository->get_chat_binding($assistantid);
            $model = $DB->get_record('block_aiassistant_model', [
                'id' => $binding->modelrecordid,
            ], '*', MUST_EXIST);
            $assistant = $assistantrepository->get_managed($assistantid);

            $this->assertSame('value', $binding->valuemode);
            $this->assertSame($connectionid, (int) $binding->connectionid);
            $this->assertSame($modelcode, $model->modelcode);
            $this->assertSame('manual', $model->source);
            $this->assertSame('active', $assistant->status);
        }
    }

    /**
     * Explicit inheritance removes local provider values and increments revision.
     */
    public function test_inherit_mode_clears_local_chat_value(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $context = context_system::instance();
        $connectionid = (new \block_aiassistant\local\connection\repository())->create([
            'name' => 'OpenAI',
            'providercode' => 'openai',
            'enabled' => 1,
            'endpoint' => '',
            'organization' => '',
            'project' => '',
            'apikey' => 'not-a-real-key',
            'clearapikey' => 0,
        ]);
        $assistantrepository = new \block_aiassistant\local\assistant\repository();
        $assistantid = $assistantrepository->create($context, [
            'name' => 'Assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $repository = new repository();
        $repository->save_chat_binding($assistantid, [
            'valuemode' => 'value',
            'connectionid' => $connectionid,
            'modelcode' => 'test-model',
        ]);
        $repository->save_chat_binding($assistantid, ['valuemode' => 'inherit']);

        $binding = $repository->get_chat_binding($assistantid);
        $assistant = $assistantrepository->get_managed($assistantid);
        $revision = $DB->get_field('block_aiassistant_cfgscope', 'revision', [
            'id' => $assistant->configscopeid,
        ], MUST_EXIST);
        $this->assertSame('inherit', $binding->valuemode);
        $this->assertNull($binding->connectionid);
        $this->assertNull($binding->modelrecordid);
        $this->assertSame('pending_configuration', $assistant->status);
        $this->assertSame(3, (int) $revision);
    }

    /**
     * Every functional parameter persists its own independent inheritance mode.
     */
    public function test_each_setting_has_an_independent_mode(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $assistantrepository = new \block_aiassistant\local\assistant\repository();
        $assistantid = $assistantrepository->create(context_system::instance(), [
            'name' => 'Configured assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $repository = new repository();

        $repository->save_assistant_configuration($assistantid, [
            'instructionsmode' => 'value',
            'instructions' => 'Answer using the course terminology.',
            'maxoutputtokensmode' => 'value',
            'maxoutputtokens' => 1024,
            'conversationstartersmode' => 'value',
            'conversationstarters' => "Summarise this course\nWhat is due this week?",
            'welcomemessagemode' => 'value',
            'welcomemessage' => 'Hi! Ask me anything about this course.',
            'websearchmode' => 'value',
            'autocontextmode' => 'value',
        ]);

        $settings = $repository->get_settings($assistantid);
        $this->assertSame('value', $settings['instructions']->valuemode);
        $this->assertSame(
            'Answer using the course terminology.',
            json_decode($settings['instructions']->valuejson, true)
        );
        $this->assertSame(1024, json_decode($settings['maxoutputtokens']->valuejson, true));
        $this->assertSame(
            ['Summarise this course', 'What is due this week?'],
            json_decode($settings['conversationstarters']->valuejson, true)
        );
        $this->assertSame(
            'Hi! Ask me anything about this course.',
            json_decode($settings['welcomemessage']->valuejson, true)
        );
        $this->assertTrue(json_decode($settings['websearch']->valuejson, true));
        $this->assertTrue(json_decode($settings['autocontext']->valuejson, true));
        $assistant = $assistantrepository->get_managed($assistantid);
        $this->assertSame(2, (int) $DB->get_field('block_aiassistant_cfgscope', 'revision', [
            'id' => $assistant->configscopeid,
        ], MUST_EXIST));
    }

    /**
     * Tools are validated against the registry, persisted, and resolvable per scope.
     */
    public function test_tools_setting_is_validated_and_resolved(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $context = context_course::instance($course->id);
        $block = $generator->create_block('aiassistant', ['parentcontextid' => $context->id]);
        $assistantid = (new \block_aiassistant\local\assistant\repository())->create($context, [
            'name' => 'Tools assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $placementid = (new \block_aiassistant\local\placement\repository())->save((int) $block->id, $assistantid);
        $repository = new repository();

        $repository->save_assistant_configuration($assistantid, [
            'toolsmode' => 'value',
            'tools' => ['course_progress', 'not_a_real_tool', 'course_grades'],
        ]);
        $settings = $repository->get_settings($assistantid);
        $this->assertSame(['course_progress', 'course_grades'], json_decode($settings['tools']->valuejson, true));

        $inherited = (new resolver())->resolve($placementid);
        $this->assertSame(['course_progress', 'course_grades'], $inherited->settings->tools);

        $repository->save_placement_configuration($placementid, ['toolsmode' => 'disabled']);
        $disabled = (new resolver())->resolve($placementid);
        $this->assertSame([], $disabled->settings->tools);

        $this->expectException(\moodle_exception::class);
        $repository->save_assistant_configuration($assistantid, [
            'toolsmode' => 'value',
            'tools' => [],
        ]);
    }

    /**
     * "Extend" appends each scope's own contribution instead of replacing the inherited value.
     */
    public function test_extend_mode_appends_to_the_inherited_value_per_scope(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('defaultinstructions', 'Global instructions.', 'block_aiassistant');
        set_config('defaultconversationstarters', "Global starter", 'block_aiassistant');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $context = context_course::instance($course->id);
        $block = $generator->create_block('aiassistant', ['parentcontextid' => $context->id]);
        $assistantid = (new \block_aiassistant\local\assistant\repository())->create($context, [
            'name' => 'Extend assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $placementid = (new \block_aiassistant\local\placement\repository())->save((int) $block->id, $assistantid);
        $repository = new repository();

        $repository->save_assistant_configuration($assistantid, [
            'instructionsmode' => 'extend',
            'instructions' => 'Assistant instructions.',
            'conversationstartersmode' => 'extend',
            'conversationstarters' => 'Assistant starter',
            'toolsmode' => 'extend',
            'tools' => ['course_progress'],
        ]);
        $repository->save_placement_configuration($placementid, [
            'instructionsmode' => 'extend',
            'instructions' => 'Placement instructions.',
            'toolsmode' => 'extend',
            'tools' => ['course_grades'],
        ]);

        $effective = (new resolver())->resolve($placementid);
        $this->assertSame(
            "Global instructions.\n\nAssistant instructions.\n\nPlacement instructions.",
            $effective->settings->instructions
        );
        $this->assertSame(['Global starter', 'Assistant starter'], $effective->settings->conversationstarters);
        $this->assertSame(['course_progress', 'course_grades'], $effective->settings->tools);
    }

    /**
     * Placement values override assistant values and the resolver snapshots revisions.
     */
    public function test_effective_configuration_resolves_all_three_scopes(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $context = context_course::instance($course->id);
        $block = $generator->create_block('aiassistant', ['parentcontextid' => $context->id]);
        $connectionid = (new \block_aiassistant\local\connection\repository())->create([
            'name' => 'Gemini',
            'providercode' => 'gemini',
            'enabled' => 1,
            'endpoint' => '',
            'organization' => '',
            'project' => '',
            'apikey' => 'not-a-real-key',
            'clearapikey' => 0,
        ]);
        $assistantid = (new \block_aiassistant\local\assistant\repository())->create($context, [
            'name' => 'Inherited assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $placementrepository = new \block_aiassistant\local\placement\repository();
        $placementid = $placementrepository->save((int) $block->id, $assistantid);
        $repository = new repository();
        $repository->save_assistant_configuration($assistantid, [
            'chatmode' => 'value',
            'connectionid' => $connectionid,
            'modelcode' => 'gemini-test-model',
            'instructionsmode' => 'value',
            'instructions' => 'Inherited instructions',
            'maxoutputtokensmode' => 'value',
            'maxoutputtokens' => 2048,
            'conversationstartersmode' => 'value',
            'conversationstarters' => 'Inherited starter',
        ]);
        $repository->save_placement_configuration($placementid, [
            'chatmode' => 'inherit',
            'instructionsmode' => 'disabled',
            'maxoutputtokensmode' => 'inherit',
            'conversationstartersmode' => 'value',
            'conversationstarters' => "Placement one\nPlacement two",
        ]);

        $effective = (new resolver())->resolve($placementid);
        $this->assertSame('gemini', $effective->chat->providercode);
        $this->assertSame('gemini-test-model', $effective->chat->modelcode);
        $this->assertNull($effective->settings->instructions);
        $this->assertSame(2048, $effective->settings->maxoutputtokens);
        $this->assertSame(
            ['Placement one', 'Placement two'],
            $effective->settings->conversationstarters
        );
        $this->assertSame([1, 2, 2], $effective->revisions);
    }

    /**
     * Site settings are the real base values of the inheritance chain.
     */
    public function test_global_defaults_are_resolved_when_scopes_inherit(): void {
        $this->resetAfterTest();
        set_config('defaultinstructions', 'Site-wide instructions', 'block_aiassistant');
        set_config('defaultconversationstarters', "First question\nSecond question", 'block_aiassistant');
        set_config('maxoutputtokens', 3072, 'block_aiassistant');
        set_config('defaulttools', 'course_progress,not_a_real_tool,course_grades', 'block_aiassistant');
        set_config('defaultwelcomemessage', 'Hi there!', 'block_aiassistant');
        set_config('defaultwebsearch', 1, 'block_aiassistant');
        set_config('defaultautocontext', 1, 'block_aiassistant');

        $this->assertSame([
            'instructions' => 'Site-wide instructions',
            'maxoutputtokens' => 3072,
            'conversationstarters' => ['First question', 'Second question'],
            'tools' => ['course_progress', 'course_grades'],
            'welcomemessage' => 'Hi there!',
            'websearch' => true,
            'autocontext' => true,
        ], resolver::global_defaults());
    }

    /**
     * A configured connection and model form the site-wide chat default.
     */
    public function test_global_chat_default_is_provider_neutral(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $connectionid = (new \block_aiassistant\local\connection\repository())->create([
            'name' => 'Default Anthropic',
            'providercode' => 'anthropic',
            'enabled' => 1,
            'endpoint' => '',
            'organization' => '',
            'project' => '',
            'apikey' => 'not-a-real-key',
            'clearapikey' => 0,
        ]);
        set_config('defaultchatconnection', $connectionid, 'block_aiassistant');
        set_config('defaultchatmodel', 'claude-test-model', 'block_aiassistant');

        $chat = resolver::global_chat_default();
        $this->assertNotNull($chat);
        $this->assertSame($connectionid, $chat->connectionid);
        $this->assertSame('anthropic', $chat->providercode);
        $this->assertSame('claude-test-model', $chat->modelcode);
    }

    /**
     * List status distinguishes inherited global chat from a local binding.
     */
    public function test_assistant_configuration_status_uses_effective_chat(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $context = context_system::instance();
        $connectionid = (new \block_aiassistant\local\connection\repository())->create([
            'name' => 'Default OpenAI',
            'providercode' => 'openai',
            'enabled' => 1,
            'endpoint' => '',
            'organization' => '',
            'project' => '',
            'apikey' => 'not-a-real-key',
            'clearapikey' => 0,
        ]);
        $assistantrepository = new \block_aiassistant\local\assistant\repository();
        $assistantid = $assistantrepository->create($context, [
            'name' => 'Inherited assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $assistant = $assistantrepository->get_managed($assistantid);

        $this->assertSame('pending_configuration', resolver::assistant_configuration_status($assistant));

        set_config('defaultchatconnection', $connectionid, 'block_aiassistant');
        set_config('defaultchatmodel', 'gpt-default', 'block_aiassistant');
        $this->assertSame('configured_default', resolver::assistant_configuration_status($assistant));

        (new repository())->save_chat_binding($assistantid, [
            'valuemode' => 'value',
            'connectionid' => $connectionid,
            'modelcode' => 'gpt-custom',
        ]);
        $assistant = $assistantrepository->get_managed($assistantid);
        $this->assertSame('configured', resolver::assistant_configuration_status($assistant));
    }
}
