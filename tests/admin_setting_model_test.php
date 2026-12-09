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

namespace block_aiassistant;

use advanced_testcase;

defined('MOODLE_INTERNAL') || die();

$CFG = $GLOBALS['CFG'];
require_once($CFG->libdir . '/adminlib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\admin_setting_model::class)]
/**
 * Global model selector rendering tests.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\admin_setting_model
 */
final class admin_setting_model_test extends advanced_testcase {
    public function test_catalogue_and_manual_controls_are_rendered(): void {
        global $PAGE;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('defaultchatconnection', 7, 'block_aiassistant');

        $setting = new admin_setting_model(
            'block_aiassistant/defaultchatmodel',
            'Default chat model',
            'Description',
            '',
            [7 => ['gpt-test' => 'GPT Test — gpt-test']]
        );
        $html = $setting->output_html('gpt-test');

        $this->assertStringContainsString('Provider catalogue', $html);
        $this->assertStringContainsString('Manual model', $html);
        $this->assertStringContainsString('GPT Test', $html);
        $this->assertStringContainsString('value="gpt-test"', $html);
        $this->assertStringContainsString('s_block_aiassistant_defaultchatmodel', $html);
        $this->assertStringContainsString(
            'block_aiassistant/default_model_selector',
            $PAGE->requires->get_end_code()
        );
    }
}
