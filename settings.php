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

/**
 * Global admin settings tree registration.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$categoryname = 'block_aiassistant_category';
$ADMIN->add('blocksettings', new admin_category(
    $categoryname,
    get_string('pluginname', 'block_aiassistant')
));

// Retain a hidden admin_settingpage as Moodle's setting registry and writer.
// The visible page is external so all plugin sections share navigation.
$settings->visiblename = get_string('settings:general', 'block_aiassistant');
$settings->hidden = true;
$ADMIN->add($categoryname, $settings);

$ADMIN->add($categoryname, new admin_externalpage(
    'block_aiassistant_general',
    get_string('settings:general', 'block_aiassistant'),
    new moodle_url('/blocks/aiassistant/general.php'),
    'moodle/site:config'
));

if (
    $hassiteconfig || has_capability(
        'block/aiassistant:managecredentials',
        context_system::instance()
    )
) {
    $ADMIN->add($categoryname, new admin_externalpage(
        'block_aiassistant_connections',
        get_string('connections', 'block_aiassistant'),
        new moodle_url('/blocks/aiassistant/connections.php'),
        'block/aiassistant:managecredentials'
    ));
}

if (
    $hassiteconfig || has_capability(
        'block/aiassistant:manageassistant',
        context_system::instance()
    )
) {
    $ADMIN->add($categoryname, new admin_externalpage(
        'block_aiassistant_assistants',
        get_string('assistants', 'block_aiassistant'),
        new moodle_url('/blocks/aiassistant/assistants.php'),
        'block/aiassistant:manageassistant'
    ));
}

if ($ADMIN->fulltree) {
    $settings->add(new admin_setting_heading(
        'block_aiassistant/defaultsheading',
        get_string('settings:defaults', 'block_aiassistant'),
        get_string('settings:defaults_desc', 'block_aiassistant')
    ));
    $defaultconnectionchoices = [
        0 => get_string('settings:defaultchatconnectionnone', 'block_aiassistant'),
    ];
    $defaultmodelcatalogues = [];
    if ($DB->get_manager()->table_exists('block_aiassistant_conn')) {
        $defaultconnections = $DB->get_records_select(
            'block_aiassistant_conn',
            'enabled = :enabled AND providercode IN (:openai, :anthropic, :gemini)',
            [
                'enabled' => 1,
                'openai' => 'openai',
                'anthropic' => 'anthropic',
                'gemini' => 'gemini',
            ],
            'name ASC, id ASC'
        );
        foreach ($defaultconnections as $defaultconnection) {
            $connectionid = (int) $defaultconnection->id;
            $defaultconnectionchoices[$connectionid] = format_string(
                $defaultconnection->name
            );
            $defaultmodelcatalogues[$connectionid] = [];
            $models = $DB->get_records('block_aiassistant_model', [
                'connectionid' => $connectionid,
                'enabled' => 1,
            ], 'displayname ASC, modelcode ASC');
            foreach ($models as $model) {
                $label = trim((string) $model->displayname);
                $defaultmodelcatalogues[$connectionid][(string) $model->modelcode] =
                    $label !== '' && $label !== $model->modelcode
                        ? $label . ' — ' . $model->modelcode
                        : (string) $model->modelcode;
            }
        }
    }
    $settings->add(new admin_setting_configselect(
        'block_aiassistant/defaultchatconnection',
        get_string('settings:defaultchatconnection', 'block_aiassistant'),
        get_string('settings:defaultchatconnection_desc', 'block_aiassistant'),
        0,
        $defaultconnectionchoices
    ));
    $settings->add(new \block_aiassistant\admin_setting_model(
        'block_aiassistant/defaultchatmodel',
        get_string('settings:defaultchatmodel', 'block_aiassistant'),
        get_string('settings:defaultchatmodel_desc', 'block_aiassistant'),
        '',
        $defaultmodelcatalogues
    ));
    $settings->add(new admin_setting_configtextarea(
        'block_aiassistant/defaultinstructions',
        get_string('settings:defaultinstructions', 'block_aiassistant'),
        get_string('settings:defaultinstructions_desc', 'block_aiassistant'),
        '',
        PARAM_TEXT,
        70,
        10
    ));
    $settings->add(new admin_setting_configtextarea(
        'block_aiassistant/defaultwelcomemessage',
        get_string('settings:defaultwelcomemessage', 'block_aiassistant'),
        get_string('settings:defaultwelcomemessage_desc', 'block_aiassistant'),
        '',
        PARAM_TEXT,
        70,
        4
    ));
    $settings->add(new admin_setting_configtextarea(
        'block_aiassistant/defaultconversationstarters',
        get_string('settings:defaultconversationstarters', 'block_aiassistant'),
        get_string('settings:defaultconversationstarters_desc', 'block_aiassistant'),
        '',
        PARAM_TEXT,
        70,
        6
    ));
    $defaulttoolchoices = [];
    foreach (\block_aiassistant\local\tools\registry::names() as $toolname) {
        $defaulttoolchoices[$toolname] = get_string('tool:' . $toolname, 'block_aiassistant');
    }
    $settings->add(new admin_setting_configmulticheckbox(
        'block_aiassistant/defaulttools',
        get_string('settings:defaulttools', 'block_aiassistant'),
        get_string('settings:defaulttools_desc', 'block_aiassistant'),
        [],
        $defaulttoolchoices
    ));
    $settings->add(new admin_setting_configcheckbox(
        'block_aiassistant/defaultwebsearch',
        get_string('settings:defaultwebsearch', 'block_aiassistant'),
        get_string('settings:defaultwebsearch_desc', 'block_aiassistant'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'block_aiassistant/defaultautocontext',
        get_string('settings:defaultautocontext', 'block_aiassistant'),
        get_string('settings:defaultautocontext_desc', 'block_aiassistant'),
        0
    ));
    $defaultpresentationchoices = [];
    foreach (['inline', 'modal', 'drawer', 'floating', 'fullpage'] as $presentation) {
        $defaultpresentationchoices[$presentation] = get_string(
            'placement:presentation:' . $presentation,
            'block_aiassistant'
        );
    }
    $settings->add(new admin_setting_configselect(
        'block_aiassistant/defaultpresentation',
        get_string('settings:defaultpresentation', 'block_aiassistant'),
        get_string('settings:defaultpresentation_desc', 'block_aiassistant'),
        'inline',
        $defaultpresentationchoices
    ));

    $settings->add(new admin_setting_heading(
        'block_aiassistant/retentionheading',
        get_string('settings:retention', 'block_aiassistant'),
        get_string('settings:retention_desc', 'block_aiassistant')
    ));

    $settings->add(new admin_setting_configtext(
        'block_aiassistant/conversationretentiondays',
        get_string('settings:conversationretentiondays', 'block_aiassistant'),
        get_string('settings:conversationretentiondays_desc', 'block_aiassistant'),
        90,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'block_aiassistant/usageretentiondays',
        get_string('settings:usageretentiondays', 'block_aiassistant'),
        get_string('settings:usageretentiondays_desc', 'block_aiassistant'),
        365,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'block_aiassistant/auditretentiondays',
        get_string('settings:auditretentiondays', 'block_aiassistant'),
        get_string('settings:auditretentiondays_desc', 'block_aiassistant'),
        365,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'block_aiassistant/errorretentiondays',
        get_string('settings:errorretentiondays', 'block_aiassistant'),
        get_string('settings:errorretentiondays_desc', 'block_aiassistant'),
        30,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'block_aiassistant/staleindexgracedays',
        get_string('settings:staleindexgracedays', 'block_aiassistant'),
        get_string('settings:staleindexgracedays_desc', 'block_aiassistant'),
        7,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configcheckbox(
        'block_aiassistant/allowguest',
        get_string('settings:allowguest', 'block_aiassistant'),
        get_string('settings:allowguest_desc', 'block_aiassistant'),
        0
    ));

    $settings->add(new admin_setting_heading(
        'block_aiassistant/filesheading',
        get_string('settings:files', 'block_aiassistant'),
        get_string('settings:files_desc', 'block_aiassistant')
    ));
    $settings->add(new admin_setting_configtext(
        'block_aiassistant/maxknowledgefilesize',
        get_string('settings:maxknowledgefilesize', 'block_aiassistant'),
        get_string('settings:maxknowledgefilesize_desc', 'block_aiassistant'),
        26214400,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'block_aiassistant/maxattachmentfilesize',
        get_string('settings:maxattachmentfilesize', 'block_aiassistant'),
        get_string('settings:maxattachmentfilesize_desc', 'block_aiassistant'),
        10485760,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'block_aiassistant/maxfilesperassistant',
        get_string('settings:maxfilesperassistant', 'block_aiassistant'),
        get_string('settings:maxfilesperassistant_desc', 'block_aiassistant'),
        50,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'block_aiassistant/maxbytesperassistant',
        get_string('settings:maxbytesperassistant', 'block_aiassistant'),
        get_string('settings:maxbytesperassistant_desc', 'block_aiassistant'),
        262144000,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'block_aiassistant/maxfilespermessage',
        get_string('settings:maxfilespermessage', 'block_aiassistant'),
        get_string('settings:maxfilespermessage_desc', 'block_aiassistant'),
        5,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'block_aiassistant/maxoverlayfiles',
        get_string('settings:maxoverlayfiles', 'block_aiassistant'),
        get_string('settings:maxoverlayfiles_desc', 'block_aiassistant'),
        20,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'block_aiassistant/maxoverlaybytes',
        get_string('settings:maxoverlaybytes', 'block_aiassistant'),
        get_string('settings:maxoverlaybytes_desc', 'block_aiassistant'),
        104857600,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'block_aiassistant/maxmoodlechunks',
        get_string('settings:maxmoodlechunks', 'block_aiassistant'),
        get_string('settings:maxmoodlechunks_desc', 'block_aiassistant'),
        2000,
        PARAM_INT
    ));

    $settings->add(new admin_setting_heading(
        'block_aiassistant/ragheading',
        get_string('settings:rag', 'block_aiassistant'),
        get_string('settings:rag_desc', 'block_aiassistant')
    ));
    $ragbackendchoices = [
        'moodle' => get_string('settings:ragvectorbackend:moodle', 'block_aiassistant'),
        'qdrant' => get_string('settings:ragvectorbackend:qdrant', 'block_aiassistant'),
    ];
    $settings->add(new admin_setting_configselect(
        'block_aiassistant/ragvectorbackend',
        get_string('settings:ragvectorbackend', 'block_aiassistant'),
        get_string('settings:ragvectorbackend_desc', 'block_aiassistant'),
        'moodle',
        $ragbackendchoices
    ));
    $qdrantconnectionchoices = [
        0 => get_string('settings:ragqdrantconnectionnone', 'block_aiassistant'),
    ];
    if ($DB->get_manager()->table_exists('block_aiassistant_conn')) {
        $qdrantconnections = $DB->get_records('block_aiassistant_conn', [
            'providercode' => 'qdrant',
            'enabled' => 1,
            'status' => 'ready',
        ], 'name ASC, id ASC');
        foreach ($qdrantconnections as $qdrantconnection) {
            $qdrantconnectionchoices[(int) $qdrantconnection->id] = format_string($qdrantconnection->name);
        }
    }
    $settings->add(new admin_setting_configselect(
        'block_aiassistant/ragqdrantconnection',
        get_string('settings:ragqdrantconnection', 'block_aiassistant'),
        get_string('settings:ragqdrantconnection_desc', 'block_aiassistant'),
        0,
        $qdrantconnectionchoices
    ));
    $settings->add(new admin_setting_configtext(
        'block_aiassistant/ragqdrantcollectionprefix',
        get_string('settings:ragqdrantcollectionprefix', 'block_aiassistant'),
        get_string('settings:ragqdrantcollectionprefix_desc', 'block_aiassistant'),
        'aiassistant',
        PARAM_ALPHANUMEXT
    ));

    $settings->add(new admin_setting_heading(
        'block_aiassistant/limitsheading',
        get_string('settings:limits', 'block_aiassistant'),
        get_string('settings:limits_desc', 'block_aiassistant')
    ));
    $limits = [
        'ratelimitwindow' => 600,
        'ratelimitrequests' => 20,
        'dailyrequests' => 200,
        'maxconcurrentuser' => 2,
        'maxconcurrentcourse' => 10,
        'maxoutputtokens' => 4096,
        'requesttimeout' => 120,
        'maxretries' => 3,
        'maxtooliterations' => 8,
        'maxparalleltools' => 3,
        'budgetwarnpercent' => 80,
    ];
    foreach ($limits as $name => $default) {
        $settings->add(new admin_setting_configtext(
            'block_aiassistant/' . $name,
            get_string('settings:' . $name, 'block_aiassistant'),
            get_string('settings:' . $name . '_desc', 'block_aiassistant'),
            $default,
            PARAM_INT
        ));
    }
}

// Signal to the plugin loader that this page has already been inserted in the
// dedicated category above.
$settings = null;
