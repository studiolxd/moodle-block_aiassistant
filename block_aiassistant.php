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

defined('MOODLE_INTERNAL') || die();

/**
 * AI assistant block.
 *
 * The block instance is a placement for a reusable assistant. Functional
 * configuration is stored in plugin tables rather than configdata.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class block_aiassistant extends block_base {
    /** @var string[] Presentation modes that can actually be rendered. */
    private const PRESENTATIONS = ['inline', 'modal', 'drawer', 'floating', 'fullpage'];

    /** @var string[] Values accepted in block configdata, including the inherit sentinel. */
    private const STORABLE_PRESENTATIONS = ['inherit', 'inline', 'modal', 'drawer', 'floating', 'fullpage'];

    /**
     * Resolve the raw configdata presentation value to a renderable mode.
     *
     * @param string $stored
     * @return string
     */
    private static function resolve_presentation(string $stored): string {
        if ($stored === 'inherit' || !in_array($stored, self::PRESENTATIONS, true)) {
            $default = get_config('block_aiassistant', 'defaultpresentation');
            return in_array($default, self::PRESENTATIONS, true) ? $default : 'inline';
        }
        return $stored;
    }

    /**
     * Initialise the block title.
     */
    public function init(): void {
        $this->title = get_string('pluginname', 'block_aiassistant');
    }

    /**
     * Allow the block wherever Moodle supports a block region.
     *
     * @return array<string, bool>
     */
    public function applicable_formats(): array {
        return ['all' => true];
    }

    /**
     * Allow several independent placements on the same page.
     *
     * @return bool
     */
    public function instance_allow_multiple(): bool {
        return true;
    }

    /**
     * This plugin has site-wide administration settings.
     *
     * @return bool
     */
    public function has_config(): bool {
        return true;
    }

    /**
     * Persist the placement graph and keep block config intentionally minimal.
     *
     * @param stdClass $data
     * @param bool $nolongerused
     */
    public function instance_config_save($data, $nolongerused = false): void {
        $placementrepository = new \block_aiassistant\local\placement\repository();
        if (($data->method ?? '') === 'new') {
            $ownercontext = $placementrepository->get_owner_context($this->context);
            $assistantrepository = new \block_aiassistant\local\assistant\repository();
            $assistantid = $assistantrepository->create($ownercontext, [
                'name' => $data->newassistantname ?? '',
                'description' => $data->newassistantdescription ?? '',
                'enabled' => $data->newassistantenabled ?? 0,
            ]);
        } else {
            $assistantid = (int) ($data->assistantid ?? 0);
        }

        $placementid = $placementrepository->save((int) $this->instance->id, $assistantid);
        $presentation = in_array(($data->presentation ?? ''), self::STORABLE_PRESENTATIONS, true)
            ? $data->presentation
            : 'inherit';
        parent::instance_config_save((object) [
            'placementid' => $placementid,
            'presentation' => $presentation,
        ], $nolongerused);
    }

    /**
     * Remove the placement graph while retaining the reusable assistant.
     */
    public function instance_delete(): bool {
        (new \block_aiassistant\local\placement\repository())
            ->delete_by_block_instance((int) $this->instance->id);
        return true;
    }

    /**
     * Copy a placement on the same inherited context while retaining the assistant.
     *
     * Course backup and restore will later provide explicit clone/reuse semantics.
     *
     * @param int $fromid
     */
    public function instance_copy($fromid): bool {
        global $DB;

        $repository = new \block_aiassistant\local\placement\repository();
        $source = $repository->get_by_block_instance((int) $fromid);
        if (!$source) {
            return true;
        }
        $placementid = $repository->save((int) $this->instance->id, (int) $source->assistantid);
        $sourceconfigdata = $DB->get_field('block_instances', 'configdata', ['id' => (int) $fromid]);
        $sourceconfig = $sourceconfigdata ? unserialize(base64_decode($sourceconfigdata)) : null;
        $presentation = in_array(($sourceconfig->presentation ?? ''), self::STORABLE_PRESENTATIONS, true)
            ? $sourceconfig->presentation
            : 'inherit';
        parent::instance_config_save((object) [
            'placementid' => $placementid,
            'presentation' => $presentation,
        ]);
        return true;
    }

    /** Render the selected assistant and its first Bootstrap chat surface. */
    public function get_content(): stdClass {
        global $OUTPUT;

        if ($this->content !== null) {
            return $this->content;
        }

        $this->content = new stdClass();
        $this->content->footer = '';

        if (empty($this->instance->id)) {
            $this->content->text = '';
            return $this->content;
        }
        $placement = (new \block_aiassistant\local\placement\repository())
            ->get_with_assistant((int) $this->instance->id);
        if (!$placement) {
            $this->content->text = get_string('notconfigured', 'block_aiassistant');
            return $this->content;
        }
        if (has_capability('block/aiassistant:selectprovider', $this->context)) {
            $this->content->footer = html_writer::link(
                new moodle_url('/blocks/aiassistant/placement_config.php', [
                    'blockinstanceid' => $this->instance->id,
                ]),
                get_string('configuration:placementaction', 'block_aiassistant')
            );
        }

        if (!has_capability('block/aiassistant:use', $this->context)) {
            $this->content->text = '';
            return $this->content;
        }
        $rootid = 'block-aiassistant-chat-' . (int) $this->instance->id;
        $presentation = self::resolve_presentation((string) ($this->config->presentation ?? 'inherit'));
        $view = \block_aiassistant\local\output\chat_view::build(
            $placement,
            $this->context,
            $rootid,
            $presentation === 'floating' && !$this->page->user_is_editing()
        );
        $this->title = $view['name'];
        foreach (self::PRESENTATIONS as $mode) {
            $view['is' . $mode] = $presentation === $mode;
        }
        $this->content->text = $OUTPUT->render_from_template(
            'block_aiassistant/block',
            $view
        );

        return $this->content;
    }
}
