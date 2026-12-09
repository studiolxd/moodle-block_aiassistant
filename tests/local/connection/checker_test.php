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

namespace block_aiassistant\local\connection;

use advanced_testcase;
use block_aiassistant\local\contract\provider_adapter_interface;
use block_aiassistant\local\provider\health_result;
use block_aiassistant\local\provider\model_descriptor;
use block_aiassistant\local\provider\provider_manager;
use stdClass;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\connection\checker::class)]
/**
 * Connection check orchestration tests.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\local\connection\checker
 */
final class checker_test extends advanced_testcase {
    public function test_disabled_connection_remains_disabled_without_remote_check(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $repository = new repository();
        $connectionid = $repository->create([
            'name' => 'Disabled OpenAI',
            'providercode' => 'openai',
            'enabled' => 0,
            'endpoint' => '',
            'organization' => '',
            'project' => '',
            'apikey' => 'not-a-real-key',
            'clearapikey' => 0,
        ]);

        $result = (new checker($repository))->check($connectionid);
        $connection = $repository->get($connectionid);

        $this->assertFalse($result->available);
        $this->assertSame('disabled', $result->errorcode);
        $this->assertSame('disabled', $connection->status);
        $this->assertNull($connection->lastchecked);
        $this->assertNull($connection->lastcheckerror);
    }

    public function test_success_refreshes_models_and_marks_connection_ready(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $repository = new repository();
        $connectionid = $repository->create([
            'name' => 'OpenAI test',
            'providercode' => 'openai',
            'enabled' => 1,
            'endpoint' => '',
            'organization' => '',
            'project' => '',
            'apikey' => 'not-a-real-key',
            'clearapikey' => 0,
        ]);
        $adapter = new class implements provider_adapter_interface {
            /**
             * Return this adapter's provider code.
             */
            public function get_provider_code(): string {
                return 'openai';
            }

            /**
             * List the provider's available chat models.
             * @param stdClass $connection
             * @param string $apikey
             */
            public function list_models(stdClass $connection, string $apikey): array {
                return [new model_descriptor('gpt-test', 'GPT Test', [
                    'chat' => ['available' => true],
                ])];
            }

            /**
             * Check whether the connection is reachable and its credentials are valid.
             * @param stdClass $connection
             * @param string $apikey
             */
            public function health_check(stdClass $connection, string $apikey): health_result {
                return new health_result(true, $this->list_models($connection, $apikey));
            }
        };
        $checker = new checker($repository, new provider_manager(['openai' => $adapter]));

        $result = $checker->check($connectionid);
        $connection = $repository->get($connectionid);
        $model = $DB->get_record('block_aiassistant_model', [
            'connectionid' => $connectionid,
            'modelcode' => 'gpt-test',
        ], '*', MUST_EXIST);

        $this->assertTrue($result->available);
        $this->assertSame('ready', $connection->status);
        $this->assertNotEmpty($connection->lastchecked);
        $this->assertNull($connection->lastcheckerror);
        $this->assertSame('remote', $model->source);
        $this->assertSame(1, $repository->count_enabled_models($connectionid));
    }

    public function test_failure_preserves_last_valid_catalogue(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $repository = new repository();
        $connectionid = $repository->create([
            'name' => 'Gemini test',
            'providercode' => 'gemini',
            'enabled' => 1,
            'endpoint' => '',
            'organization' => '',
            'project' => '',
            'apikey' => 'not-a-real-key',
            'clearapikey' => 0,
        ]);
        $repository->save_successful_check($connectionid, [
            new model_descriptor('gemini-test', 'Gemini Test'),
        ]);
        $adapter = new class implements provider_adapter_interface {
            /**
             * Return this adapter's provider code.
             */
            public function get_provider_code(): string {
                return 'gemini';
            }

            /**
             * List the provider's available chat models.
             * @param stdClass $connection
             * @param string $apikey
             */
            public function list_models(stdClass $connection, string $apikey): array {
                return [];
            }

            /**
             * Check whether the connection is reachable and its credentials are valid.
             * @param stdClass $connection
             * @param string $apikey
             */
            public function health_check(stdClass $connection, string $apikey): health_result {
                return new health_result(false, [], 'http_401');
            }
        };
        $checker = new checker($repository, new provider_manager(['gemini' => $adapter]));

        $checker->check($connectionid);
        $connection = $repository->get($connectionid);

        $this->assertSame('degraded', $connection->status);
        $this->assertSame('http_401', $connection->lastcheckerror);
        $this->assertTrue($DB->record_exists('block_aiassistant_model', [
            'connectionid' => $connectionid,
            'modelcode' => 'gemini-test',
            'enabled' => 1,
        ]));
    }
}
