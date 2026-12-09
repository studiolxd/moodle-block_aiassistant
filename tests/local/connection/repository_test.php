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

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\connection\repository::class)]
/**
 * Connection repository tests.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\local\connection\repository
 */
final class repository_test extends advanced_testcase {
    /**
     * Secrets are encrypted, retained on blank edit, and deleted with their connection.
     */
    public function test_connection_and_secret_lifecycle(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $repository = new repository();
        $plaintext = 'unit-test-key-not-real';

        $connectionid = $repository->create($this->connection_data([
            'apikey' => $plaintext,
        ]));
        $connection = $repository->get($connectionid);
        $secret = $DB->get_record(
            'block_aiassistant_connsec',
            ['connectionid' => $connectionid, 'secretname' => 'apikey'],
            '*',
            MUST_EXIST
        );

        $this->assertSame('unchecked', $connection->status);
        $this->assertNotSame($plaintext, $secret->ciphertext);
        $this->assertSame(64, strlen($secret->fingerprint));
        $this->assertSame($plaintext, $repository->get_api_key($connection));

        $repository->update($connectionid, $this->connection_data([
            'name' => 'Updated connection',
            'enabled' => 0,
            'endpoint' => 'https://example.invalid/v1',
            'apikey' => '',
        ]));
        $updated = $repository->get($connectionid);
        $this->assertSame('Updated connection', $updated->name);
        $this->assertSame('disabled', $updated->status);
        $this->assertTrue($repository->has_api_key($connectionid));

        $repository->delete($connectionid);
        $this->assertFalse($DB->record_exists('block_aiassistant_conn', ['id' => $connectionid]));
        $this->assertFalse($DB->record_exists('block_aiassistant_connsec', ['connectionid' => $connectionid]));
    }

    /**
     * A user-facing clear operation removes the existing API key.
     */
    public function test_update_can_clear_secret(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $repository = new repository();
        $connectionid = $repository->create($this->connection_data([
            'providercode' => 'qdrant',
            'endpoint' => 'https://qdrant.example.invalid',
            'apikey' => 'unit-test-key-not-real',
        ]));

        $repository->update($connectionid, $this->connection_data([
            'providercode' => 'qdrant',
            'endpoint' => 'https://qdrant.example.invalid',
            'apikey' => '',
            'clearapikey' => 1,
        ]));

        $this->assertFalse($repository->has_api_key($connectionid));
    }

    /**
     * Provider codes and their credential requirements remain explicit.
     */
    public function test_provider_registry(): void {
        $this->assertSame(
            ['openai', 'anthropic', 'gemini', 'voyage', 'qdrant'],
            array_keys(provider_registry::choices())
        );
        $this->assertTrue(provider_registry::requires_api_key('openai'));
        $this->assertFalse(provider_registry::requires_api_key('qdrant'));
        $this->assertTrue(provider_registry::requires_endpoint('qdrant'));
        $this->assertFalse(provider_registry::is_supported('unknown'));
    }

    /**
     * Persistence rejects unsupported provider types even without a form.
     */
    public function test_repository_rejects_unsupported_provider(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $repository = new repository();

        $this->expectException(\moodle_exception::class);
        $repository->create($this->connection_data([
            'providercode' => 'unknown',
            'apikey' => 'unit-test-key-not-real',
        ]));
    }

    /**
     * OpenAI-only options are not persisted for other providers.
     */
    public function test_provider_specific_options_are_allowlisted(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $repository = new repository();
        $connectionid = $repository->create($this->connection_data([
            'providercode' => 'anthropic',
            'apikey' => 'unit-test-key-not-real',
            'endpoint' => 'https://api.anthropic.example.invalid',
            'organization' => 'must-not-be-stored',
            'project' => 'must-not-be-stored',
            'region' => 'must-not-be-stored',
        ]));

        $options = json_decode($repository->get($connectionid)->nonsecretjson, true);
        $this->assertSame([], $options);
    }

    /**
     * Construct valid repository input with selected overrides.
     *
     * @param array $overrides (array<string, mixed>.)
     * @return array<string, mixed>
     */
    private function connection_data(array $overrides = []): array {
        return array_replace([
            'name' => 'Test connection',
            'providercode' => 'openai',
            'enabled' => 1,
            'endpoint' => '',
            'organization' => '',
            'project' => '',
            'region' => '',
            'apikey' => '',
            'clearapikey' => 0,
        ], $overrides);
    }
}
