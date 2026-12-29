<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Stream configuration settings.
 *
 * @package    mod_stream
 * @copyright  2024 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die;

require_once($CFG->libdir . '/resourcelib.php');
require_once(__DIR__ . '/lib.php');
require_once(__DIR__ . '/locallib.php');

$ADMIN->add('modsettings', new admin_externalpage(
        'modstreamdeletegradeitems',
        get_string('deletegradeitems', 'mod_stream'),
        new moodle_url('/mod/stream/admin/delete_grade_items.php'),
        'moodle/site:config'
));

$ADMIN->add('modsettings', new admin_externalpage(
        'modstreamdebuglisting',
        get_string('debuglisting', 'mod_stream'),
        new moodle_url('/mod/stream/admin/debug_listing.php'),
        'moodle/site:config'
));

if ($ADMIN->fulltree) {
    $conn = stream_get_connection_config();
    $fromlocal = ($conn->source === 'local_stream');

    // admin/search.php and other admin pages load every plugin settings file.
    // A live Stream HTTP call here deadlocks local MAMP (one PHP worker) and
    // makes /admin/search.php hang until FastCGI returns 500.
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    $onstreamsettings = (substr($script, -19) === '/admin/settings.php'
            && optional_param('section', '', PARAM_ALPHANUMEXT) === 'modsettingstream');

    if ($onstreamsettings && !empty($conn->accountid)) {
        $helper = new \mod_stream\stream_video();
        $check = json_decode($helper->call(['connection' => true]));
        if (isset($check->status) && $check->status == 'failed') {
            $notifyclass = 'notifyproblem';
            $status = 'connectionfailed';
            $errormessage = $check->description;
        } else {
            $status = 'connectionok';
            $notifyclass = 'notifysuccess';
            $errormessage = '';
        }

        $statusmessage = $OUTPUT->notification(get_string('connectionstatus', 'mod_stream') .
                ': ' . get_string($status, 'mod_stream') . $errormessage, $notifyclass);
        $connectionstatus = new admin_setting_heading('stream/connectionstatus', $statusmessage, '');
        $settings->add($connectionstatus);
    }

    if ($fromlocal) {
        $localsettingsurl = new moodle_url('/admin/settings.php', ['section' => 'local_stream_settings']);
        $masked = substr($conn->accountid, 0, 4) . '…' . substr($conn->accountid, -4);
        $inherited = get_string('connectionsettings_from_local_desc', 'mod_stream', (object) [
                'url' => $conn->apiendpoint,
                'key' => $masked,
                'link' => $localsettingsurl->out(false),
        ]);
        $settings->add(new admin_setting_heading('stream/connectionsettings',
                get_string('connectionsettings_from_local', 'mod_stream'),
                $inherited));
    } else {
        $settings->add(new admin_setting_heading('stream/connectionsettings',
                get_string('connectionsettings', 'mod_stream'),
                get_string('connectionsettings_desc', 'mod_stream')));

        $settings->add(new admin_setting_configtext('stream/apiendpoint',
                get_string('apiendpoint', 'mod_stream'),
                get_string('apiendpoint_desc', 'mod_stream'), 'https://demo.stream-platform.cloud'));

        $settings->add(new admin_setting_configpasswordunmask('stream/accountid',
                get_string('accountid', 'mod_stream'),
                get_string('accountid_desc', 'mod_stream'), ''));
    }

    $settings->add(new admin_setting_configtextarea('stream/audioplayer_idnumbers',
            get_string('audioplayer_idnumbers', 'mod_stream'),
            get_string('audioplayer_idnumbers_desc', 'mod_stream'), '', PARAM_TEXT));

    $settings->add(new admin_setting_configcheckbox('stream/defaultincludeaudio',
            get_string('defaultincludeaudio', 'mod_stream'),
            get_string('defaultincludeaudio_desc', 'mod_stream'), 0));

    $settings->add(new admin_setting_configcheckbox('stream/defaultautoplaynext',
            get_string('defaultautoplaynext', 'mod_stream'),
            get_string('defaultautoplaynext_desc', 'mod_stream'), 1));

    $toolurl = new moodle_url('/mod/stream/admin/delete_grade_items.php');
    $settings->add(new admin_setting_heading('stream/tools',
            get_string('tools', 'mod_stream'),
            get_string('tools_desc', 'mod_stream') . '<br>' .
            html_writer::link($toolurl, get_string('deletegradeitems_link', 'mod_stream'))));
}
