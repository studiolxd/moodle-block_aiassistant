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

namespace block_aiassistant\form;

use advanced_testcase;
use context_system;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\form\chat_binding_form::class)]
/**
 * Render checks for the provider-neutral configuration form.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\form\chat_binding_form
 */
final class chat_binding_form_test extends advanced_testcase {
    /**
     * Every configurable parameter shows the value behind its default mode.
     */
    public function test_defaults_are_visible_and_temperature_is_absent(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $form = new chat_binding_form(null, [
            'assistantid' => 1,
            'returncontextid' => context_system::instance()->id,
            'assistantname' => 'Test assistant',
            'connections' => [1 => 'OpenAI'],
            'catalogues' => [],
            'defaultvalues' => [
                'chat' => 'No provider or model configured',
                'instructions' => 'Site-wide instructions',
                'maxoutputtokens' => 4096,
                'conversationstarters' => ['First question', 'Second question'],
                'tools' => ['course_progress'],
            ],
        ]);
        $html = $form->render();

        $this->assertStringContainsString('Default value', $html);
        $this->assertStringContainsString('Site-wide instructions', $html);
        $this->assertStringContainsString('4096', $html);
        $this->assertStringContainsString('First question', $html);
        $this->assertStringContainsString('Course progress', $html);
        $this->assertStringNotContainsString('temperature', strtolower($html));
    }

    /**
     * "Extend" is offered for list/text settings but not for the plain boolean toggles.
     */
    public function test_extend_mode_is_offered_only_where_it_is_meaningful(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $form = new chat_binding_form(null, [
            'assistantid' => 1,
            'returncontextid' => context_system::instance()->id,
            'assistantname' => 'Test assistant',
            'connections' => [1 => 'OpenAI'],
            'catalogues' => [],
            'defaultvalues' => [],
        ]);
        $html = $form->render();

        preg_match_all('/<select[^>]*name="([a-z]+mode)"[^>]*>(.*?)<\/select>/s', $html, $matches, PREG_SET_ORDER);
        $selects = [];
        foreach ($matches as $match) {
            $selects[$match[1]] = str_contains($match[2], 'Extend the default value');
        }

        $this->assertTrue($selects['instructionsmode'] ?? false);
        $this->assertTrue($selects['welcomemessagemode'] ?? false);
        $this->assertTrue($selects['conversationstartersmode'] ?? false);
        $this->assertTrue($selects['toolsmode'] ?? false);
        $this->assertFalse($selects['maxoutputtokensmode'] ?? true);
        $this->assertFalse($selects['websearchmode'] ?? true);
        $this->assertFalse($selects['autocontextmode'] ?? true);
        $this->assertFalse($selects['chatmode'] ?? true);
    }

    /**
     * Submitting the tools value mode without selecting any tool is rejected.
     */
    public function test_tools_value_mode_requires_a_selection(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $form = new chat_binding_form(null, [
            'assistantid' => 1,
            'returncontextid' => context_system::instance()->id,
            'assistantname' => 'Test assistant',
            'connections' => [1 => 'OpenAI'],
            'catalogues' => [],
            'defaultvalues' => [],
        ]);

        $errors = $form->validation([
            'chatmode' => 'inherit',
            'maxoutputtokensmode' => 'inherit',
            'instructionsmode' => 'inherit',
            'conversationstartersmode' => 'inherit',
            'toolsmode' => 'extend',
            'tools' => [],
        ], []);

        $this->assertArrayHasKey('tools', $errors);
    }

    /**
     * Submitted tool names keep their underscores and reach the form data.
     */
    public function test_submitted_tools_are_kept(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $customdata = [
            'assistantid' => 1,
            'returncontextid' => context_system::instance()->id,
            'assistantname' => 'Test assistant',
            'connections' => [1 => 'OpenAI'],
            'catalogues' => [],
            'defaultvalues' => [],
        ];
        chat_binding_form::mock_submit([
            'assistantid' => 1,
            'chatmode' => 'inherit',
            'instructionsmode' => 'inherit',
            'maxoutputtokensmode' => 'inherit',
            'welcomemessagemode' => 'inherit',
            'conversationstartersmode' => 'inherit',
            'websearchmode' => 'inherit',
            'autocontextmode' => 'inherit',
            'knowledgemode' => 'inherit',
            'toolsmode' => 'value',
            'tools' => ['course_info', 'course_grades'],
        ]);
        $form = new chat_binding_form(null, $customdata);
        $data = $form->get_data();

        $this->assertNotNull($data);
        $this->assertSame(['course_info', 'course_grades'], array_values($data->tools));
    }

    /**
     * Discovered provider models are offered without removing the manual escape hatch.
     */
    public function test_discovered_models_are_rendered_as_choices(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $form = new chat_binding_form(null, [
            'assistantid' => 1,
            'returncontextid' => context_system::instance()->id,
            'assistantname' => 'Test assistant',
            'connections' => [7 => 'OpenAI'],
            'catalogues' => [
                7 => ['gpt-test' => 'GPT Test — gpt-test'],
            ],
            'defaultmodelsource' => 'catalogue',
            'defaultvalues' => [],
        ]);
        $html = $form->render();

        $this->assertStringContainsString('Provider catalogue', $html);
        $this->assertStringContainsString('Manual model', $html);
        $this->assertStringContainsString('gpt-test', $html);
        $this->assertStringContainsString('GPT Test', $html);
    }
}
