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

namespace block_aiassistant\local\output;

use block_aiassistant\local\configuration\resolver;
use context;
use moodle_url;
use stdClass;

/**
 * Build the shared Mustache context for every chat presentation mode.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class chat_view {
    /**
     * Build the Mustache context for one placement's chat surface, in its resolved presentation.
     *
     * @param stdClass $placement
     * @param context $usecontext
     * @param string $rootid
     * @param bool $hideblockshell
     * @return array<string, mixed>
     */
    public static function build(
        stdClass $placement,
        context $usecontext,
        string $rootid,
        bool $hideblockshell = false
    ): array {
        global $USER, $PAGE;

        $assistantcontext = context::instance_by_id((int) $placement->assistantcontextid, IGNORE_MISSING)
            ?: $usecontext;
        $name = format_string($placement->assistantname, true, ['context' => $assistantcontext]);
        $avatarurl = (new \block_aiassistant\local\assistant\repository())->get_avatar_url((object) [
            'id' => $placement->assistantid,
            'contextid' => $placement->assistantcontextid,
        ]);
        $userpicture = new \user_picture($USER);
        $userpicture->size = 24;
        $useravatarurl = $userpicture->get_url($PAGE)->out(false);
        $effective = (new resolver())->resolve((int) $placement->id);
        $isdisabled = $effective->chatdisabled;
        $ispending = !$isdisabled && $effective->chat === null;
        $isguest = isguestuser();
        $statuskey = $isdisabled ? 'disabled' : ($ispending ? 'pending_configuration' : 'active');

        return [
            'rootid' => $rootid,
            'name' => $name,
            'avatarurl' => $avatarurl ? $avatarurl->out(false) : null,
            'description' => format_text($placement->assistantdescription, FORMAT_PLAIN, [
                'context' => $assistantcontext,
            ]),
            'status' => get_string('assistant:status:' . $statuskey, 'block_aiassistant'),
            'isdisabled' => $isdisabled,
            'ispending' => $ispending,
            'isguest' => $isguest,
            'chatready' => !$isdisabled && !$ispending && !$isguest,
            'hasstarters' => !empty($effective->settings->conversationstarters),
            'starters' => array_map(static fn(string $starter): array => [
                'text' => $starter,
            ], (array) ($effective->settings->conversationstarters ?? [])),
            'fullpageurl' => (new moodle_url('/blocks/aiassistant/chat.php', [
                'placement' => $placement->publicid,
            ]))->out(false),
            'jsconfig' => json_encode([
                'rootId' => $rootid,
                'streamUrl' => (new moodle_url('/blocks/aiassistant/stream.php'))->out(false),
                'placement' => $placement->publicid,
                'sesskey' => sesskey(),
                'responseFailed' => get_string('chat:responsefailed', 'block_aiassistant'),
                'responseStopped' => get_string('chat:responsestopped', 'block_aiassistant'),
                'historyFailed' => get_string('chat:historyfailed', 'block_aiassistant'),
                'newConversation' => get_string('chat:newconversation', 'block_aiassistant'),
                'hideBlockShell' => $hideblockshell,
                'chatReady' => !$isdisabled && !$ispending && !$isguest,
                'welcomeMessage' => (string) ($effective->settings->welcomemessage ?? ''),
                'avatarUrl' => $avatarurl ? $avatarurl->out(false) : null,
                'userAvatarUrl' => $useravatarurl,
            ], JSON_THROW_ON_ERROR),
        ];
    }
}
