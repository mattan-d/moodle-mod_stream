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
* stream plugin main library file.
*
* @package    mod_stream
* @copyright  2024 mattandor <mattan@centricapp.co.il>
* @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
*/

/**
* Returns the information on whether the module supports a feature
*
* @param string $feature FEATURE_xx constant for requested feature
* @return mixed true if the feature is supported, null if unknown
*/
function stream_supports($feature) {

  switch ($feature) {
      case FEATURE_MOD_ARCHETYPE:
          return MOD_ARCHETYPE_RESOURCE;
      case FEATURE_MOD_INTRO:
          return true;
      case FEATURE_SHOW_DESCRIPTION:
          return true;
      case FEATURE_GRADE_HAS_GRADE:
          return true;
      case FEATURE_BACKUP_MOODLE2:
          return true;
      default:
          return null;
  }
}

/**
* Saves a new instance of the stream into the database
*
* @param stdClass $stream Submitted data from the form in mod_form.php
* @param mod_stream_mod_form $mform The form instance itself (if needed)
* @return int The id of the newly inserted stream record
*/
function stream_add_instance(stdClass $stream, $mform = null) {
    global $DB;

    $stream->timecreated = time();
    
    // Ensure video_order is properly handled
    if (empty($stream->video_order)) {
        $stream->video_order = '[]';
    }
    $stream->video_order = stream_sync_video_order($stream->identifier ?? '', $stream->video_order);
    
    // Ensure collection_mode is properly handled
    if (!isset($stream->collection_mode)) {
        $stream->collection_mode = 0;
    }

    if (!isset($stream->autoplaynext)) {
        $stream->autoplaynext = 1;
    }

    if (!isset($stream->audioonly)) {
        $stream->audioonly = 0;
    }
    if (!empty($stream->audioonly)) {
        $stream->includeaudio = 1;
    }
    
    // identifier is NOT NULL with no DB default. Always write a non-empty value so
    // NODDOWNLOAD / Teams embeds (no streamid) do not fail the INSERT.
    if (!isset($stream->identifier) || trim((string) $stream->identifier) === '') {
        $stream->identifier = !empty($stream->collection_mode) ? 'auto_collection' : 'external';
    }

    $stream->id = $DB->insert_record('stream', $stream);

    stream_save_video_texts($stream);
    $DB->set_field('stream', 'video_texts', $stream->video_texts, ['id' => $stream->id]);

    stream_grade_item_update($stream);

    return $stream->id;
}

/**
* Updates an instance of the stream in the database
*
* @param stdClass $stream An object from the form in mod_form.php
* @param mod_stream_mod_form $mform The form instance itself (if needed)
* @return boolean Success/Fail
*/
function stream_update_instance(stdClass $stream, $mform = null) {
    global $DB;

    $stream->timemodified = time();
    $stream->id = $stream->instance;

    // Ensure video_order is properly handled
    if (empty($stream->video_order)) {
        $stream->video_order = '[]';
    }
    $stream->video_order = stream_sync_video_order($stream->identifier ?? '', $stream->video_order);
    
    // Ensure collection_mode is properly handled
    if (!isset($stream->collection_mode)) {
        $stream->collection_mode = 0;
    }

    if (!isset($stream->autoplaynext)) {
        $stream->autoplaynext = 0;
    }

    if (!isset($stream->audioonly)) {
        $stream->audioonly = 0;
    }
    if (!empty($stream->audioonly)) {
        $stream->includeaudio = 1;
    }
    
    // identifier is NOT NULL with no DB default — never leave empty on update either.
    if (!isset($stream->identifier) || trim((string) $stream->identifier) === '') {
        $stream->identifier = !empty($stream->collection_mode) ? 'auto_collection' : 'external';
    }

    stream_save_video_texts($stream);

    $result = $DB->update_record('stream', $stream);

    stream_grade_item_update($stream);

    return $result;
}

/**
* Removes an instance of the stream from the database
*
* @param int $id Id of the module instance
* @return boolean Success/Failure
*/
function stream_delete_instance($id) {
  global $DB;

  if (!$stream = $DB->get_record('stream', ['id' => $id])) {
      return false;
  }

  $DB->delete_records('stream_viewed_videos', ['streamid' => $stream->id]);
  $DB->delete_records('stream', ['id' => $stream->id]);

  stream_grade_item_update($stream, null, true);

  return true;
}

/**
* Given a course_module object, this function returns any
* "extra" information that may be needed when printing
* a daily link to the activity.
*
* @param stdClass $cm
* @return \completion_info|null
* @throws \dml_exception
*/
function stream_get_coursemodule_info($cm) {
  global $DB;

  if (!$stream = $DB->get_record('stream', array('id' => $cm->instance), 'id, name, intro, introformat')) {
      return null;
  }
  $info = new \completion_info($cm);
  return $info;
}

/**
 * Resolve Stream API connection settings.
 *
 * Prefer local_stream (streamurl / streamkey) when available so admins configure
 * the endpoint once. Fall back to mod_stream settings when local_stream is absent
 * or those values are empty.
 *
 * @return stdClass {apiendpoint:string, accountid:string, source:string}
 */
function stream_get_connection_config() {
    $config = (object) [
        'apiendpoint' => '',
        'accountid' => '',
        'source' => 'none',
    ];

    $localurl = trim((string) get_config('local_stream', 'streamurl'));
    $localkey = trim((string) get_config('local_stream', 'streamkey'));
    if ($localurl !== '' && $localkey !== '') {
        $config->apiendpoint = rtrim($localurl, '/');
        $config->accountid = $localkey;
        $config->source = 'local_stream';
        return $config;
    }

    $modurl = trim((string) get_config('stream', 'apiendpoint'));
    $modkey = trim((string) get_config('stream', 'accountid'));
    if ($modurl !== '' || $modkey !== '') {
        $config->apiendpoint = rtrim($modurl, '/');
        $config->accountid = $modkey;
        $config->source = 'mod_stream';
    }

    return $config;
}

/**
 * Whether local_stream is configured for link-only mode (no Stream sync/upload).
 *
 * When local_stream/storage = STORAGE_NODOWNLOAD ("ללא סנכרון"), recordings are
 * exposed as external play URLs instead of Stream embeds.
 *
 * @return bool
 */
function stream_is_link_only_mode() {
    global $CFG;

    if (!class_exists('local_stream_help')) {
        $locallib = $CFG->dirroot . '/local/stream/locallib.php';
        if (!file_exists($locallib)) {
            return false;
        }
        require_once($locallib);
    }

    if (!class_exists('local_stream_help')) {
        return false;
    }

    return (int) get_config('local_stream', 'storage') === (int) local_stream_help::STORAGE_NODOWNLOAD;
}

/**
 * Stream video IDs that should play in the normal embed player.
 *
 * Includes activity picker selections and local_stream_rec rows that already have
 * a Stream catalog id (streamid). Used so link-only (no-sync) mode still embeds
 * list/YouTube videos instead of showing them as external links.
 *
 * @param stdClass $stream
 * @return string[]
 */
function stream_get_playable_video_ids(stdClass $stream) {
    global $DB;

    $ids = [];

    $identifier = trim((string) ($stream->identifier ?? ''));
    if ($identifier !== '' && $identifier !== 'auto_collection') {
        foreach (explode(',', $identifier) as $id) {
            $id = trim($id);
            if ($id === '' || $id === 'auto_collection' || $id === 'external') {
                continue;
            }
            $ids[$id] = $id;
        }
    }

    if ($DB->get_manager()->table_exists('local_stream_rec')) {
        $recs = $DB->get_records('local_stream_rec', ['moduleid' => (int) $stream->id], 'starttime DESC, id DESC',
                'id, streamid');
        foreach ($recs as $rec) {
            $streamid = trim((string) ($rec->streamid ?? ''));
            if ($streamid === '' || $streamid === '0') {
                continue;
            }
            $ids[$streamid] = $streamid;
        }
    }

    return array_values($ids);
}

/**
 * Whether a Stream activity has videos that belong in the normal player.
 *
 * @param stdClass $stream
 * @return bool
 */
function stream_activity_has_manual_videos(stdClass $stream) {
    return !empty(stream_get_playable_video_ids($stream));
}

/**
 * Resolve external recording play URLs for a Stream activity (link-only mode).
 *
 * Only returns recordings that are not available as Stream catalog embeds
 * (no streamid). Catalog videos are played via the normal player instead.
 *
 * @param stdClass $stream
 * @return array<int,stdClass> Objects with title + url.
 */
function stream_get_external_recording_links(stdClass $stream) {
    global $DB, $CFG;

    $links = [];
    if (!$DB->get_manager()->table_exists('local_stream_rec')) {
        return $links;
    }

    if (!class_exists('local_stream_help')) {
        $locallib = $CFG->dirroot . '/local/stream/locallib.php';
        if (file_exists($locallib)) {
            require_once($locallib);
        }
    }

    $recs = $DB->get_records('local_stream_rec', ['moduleid' => $stream->id], 'starttime DESC, id DESC');
    foreach ($recs as $rec) {
        // Already on Stream — play via embed, not as an external link.
        if (!empty($rec->streamid) && (string) $rec->streamid !== '0') {
            continue;
        }

        $url = '';
        $title = !empty($rec->topic) ? (string) $rec->topic : get_string('recordinglink', 'mod_stream');

        if (class_exists('local_stream_help')) {
            $help = new local_stream_help();
            $resolved = $help->get_meeting($rec);
            if ($resolved instanceof moodle_url) {
                $url = $resolved->out(false);
            } else if (is_string($resolved) && $resolved !== '') {
                $url = $resolved;
            }
        }

        if ($url === '' && !empty($rec->recordingdata)) {
            $data = json_decode($rec->recordingdata);
            if (is_object($data)) {
                if (!empty($data->play_url)) {
                    $url = (string) $data->play_url;
                } else if (!empty($data->playbackUrl)) {
                    $url = (string) $data->playbackUrl;
                } else if (!empty($data->webUrl)) {
                    $url = (string) $data->webUrl;
                }
            }
        }

        if ($url === '') {
            continue;
        }

        $item = new stdClass();
        $item->title = $title;
        $item->url = $url;
        $links[] = $item;
    }

    return $links;
}

/**
 * Parse comma-separated video identifiers from the activity identifier field.
 *
 * @param string|null $identifier
 * @return string[]
 */
function stream_parse_identifiers($identifier) {
    if ($identifier === null || $identifier === '') {
        return [];
    }

    $identifier = trim((string) $identifier);
    if ($identifier === '' || $identifier === 'auto_collection') {
        return [];
    }

    $ids = array_map('trim', explode(',', $identifier));
    $ids = array_filter($ids, static function($id) {
        return $id !== '' && $id !== 'auto_collection';
    });

    return array_values(array_map('strval', $ids));
}

/**
 * Keep video_order aligned with identifier: preserve existing order, append any missing IDs.
 *
 * @param string|null $identifier
 * @param string|null $videoorder JSON array of video IDs.
 * @return string JSON array
 */
function stream_sync_video_order($identifier, $videoorder) {
    $identifiers = stream_parse_identifiers($identifier);
    if (empty($identifiers)) {
        return '[]';
    }

    $order = [];
    if (!empty($videoorder)) {
        $decoded = json_decode($videoorder, true);
        if (is_array($decoded)) {
            foreach ($decoded as $id) {
                $id = trim((string) $id);
                if ($id !== '' && in_array($id, $identifiers, true) && !in_array($id, $order, true)) {
                    $order[] = $id;
                }
            }
        }
    }

    foreach ($identifiers as $id) {
        if (!in_array($id, $order, true)) {
            $order[] = $id;
        }
    }

    return json_encode(array_values($order));
}

/**
 * Convert a Stream duration value to seconds.
 *
 * Accepts seconds (int/numeric string) or clock formats like "05:30" / "1:05:30".
 *
 * @param mixed $duration
 * @return int
 */
function stream_duration_to_seconds($duration) {
    if ($duration === null || $duration === '') {
        return 0;
    }
    if (is_numeric($duration)) {
        return max(0, (int) round((float) $duration));
    }

    $duration = trim((string) $duration);
    // Accept "SS", "MM:SS", "HH:MM:SS" (hours may be > 99).
    if ($duration === '' || !preg_match('/^\d+(:\d{1,2}){0,2}$/', $duration)) {
        return 0;
    }

    $parts = array_map('intval', explode(':', $duration));
    $parts = array_reverse($parts);
    $seconds = $parts[0] ?? 0;
    $seconds += ($parts[1] ?? 0) * 60;
    $seconds += ($parts[2] ?? 0) * 3600;

    return max(0, $seconds);
}

/**
 * Mark a video as viewed for a user in a stream activity.
 *
 * @param object $stream The stream activity object.
 * @param int $userid The user ID.
 * @param string $videoid The video identifier.
 * @param bool $updategrades Whether to recalculate grades after marking.
 * @return bool True if a new view record was inserted.
 */
function stream_mark_video_as_viewed($stream, $userid, $videoid, $updategrades = true) {
    global $DB;

    if (empty($stream->id) || empty($userid) || $videoid === '' || $videoid === null) {
        return false;
    }

    $exists = $DB->record_exists('stream_viewed_videos', [
        'streamid' => $stream->id,
        'userid' => $userid,
        'videoid' => $videoid,
    ]);

    if ($exists) {
        return false;
    }

    $newrecord = new stdClass();
    $newrecord->streamid = $stream->id;
    $newrecord->userid = $userid;
    $newrecord->videoid = $videoid;
    $newrecord->timeviewed = time();
    $DB->insert_record('stream_viewed_videos', $newrecord);

    if ($updategrades) {
        stream_update_grades($stream, $userid);
    }

    return true;
}

/**
* Update the grade for a user in a stream activity.
*
* @param object $stream The stream activity object.
* @param int $userid The ID of the user to update the grade for.
* @param bool $batch If true, we are in batch update, so we don't need to fetch the grade item.
* @return void
* @throws dml_exception
*/
function stream_update_grades($stream, $userid, $batch = false) {
  if (empty($stream->grade)) {
      return; // No grading for this activity.
  }

  $totalvideos = count(array_filter(explode(',', $stream->identifier)));
  if ($totalvideos == 0) {
      return; // Avoid division by zero.
  }

  global $DB;
  $viewedcount = $DB->count_records('stream_viewed_videos', ['streamid' => $stream->id, 'userid' => $userid]);

  $fraction = $viewedcount / $totalvideos;
  $newgrade = $fraction * $stream->grade;

  $grades = new \stdClass();
  $grades->userid = $userid;
  $grades->rawgrade = $newgrade;

  stream_grade_item_update($stream, $grades);
}

/**
* Create, update or delete grade item for given stream
*
* @param object $stream object with extra cmidnumber
* @param mixed $grades optional array/object of grade(s); 'null' means grade item is being updated
* @param bool $delete if true, the grade item will be deleted
* @return int grade_item id
*/
function stream_grade_item_update($stream, $grades = null, $delete = false) {
  global $CFG;
  require_once($CFG->libdir.'/gradelib.php');

  $item = array();
  $item['itemname'] = $stream->name;
  $item['idnumber'] = $stream->id; // Fallback for $cm->idnumber.
  if (isset($stream->cmidnumber)) {
      $item['idnumber'] = $stream->cmidnumber;
  }

  if ($delete) {
      return grade_update('mod/stream', $stream->course, 'mod', 'stream', $stream->id, 0, null, $item, ['deleted' => 1]);
  }

  if (!empty($stream->grade)) {
      $item['gradetype'] = GRADE_TYPE_VALUE;
      $item['grademax']  = $stream->grade;
      $item['grademin']  = 0;
  } else {
      $item['gradetype'] = GRADE_TYPE_NONE;
  }

  return grade_update('mod/stream', $stream->course, 'mod', 'stream', $stream->id, 0, $grades, $item);
}

/**
 * Decode stored per-video texts.
 *
 * @param string|null $raw
 * @return array
 */
function stream_decode_video_texts($raw) {
    if ($raw === null || $raw === '') {
        return [];
    }
    $decoded = json_decode((string) $raw, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * Stable file item id for a Stream video identifier.
 *
 * @param string|int $videoid
 * @return int
 */
function stream_video_text_itemid($videoid) {
    return (int) (sprintf('%u', crc32((string) $videoid)) & 0x7fffffff);
}

/**
 * Resolve the module context for a Stream instance being saved.
 *
 * @param stdClass $stream
 * @return context_module|context_course
 */
function stream_get_save_context(stdClass $stream) {
    if (!empty($stream->coursemodule)) {
        return context_module::instance((int) $stream->coursemodule);
    }
    if (!empty($stream->id)) {
        $cm = get_coursemodule_from_instance('stream', $stream->id, $stream->course ?? 0, false, IGNORE_MISSING);
        if ($cm) {
            return context_module::instance($cm->id);
        }
    }
    return context_course::instance((int) $stream->course);
}

/**
 * Prepare draft editors for the currently selected videos.
 *
 * @param string|null $raw
 * @param context $context
 * @param string[] $videoids
 * @return array
 */
function stream_prepare_video_texts_for_form($raw, $context, array $videoids) {
    global $CFG;
    require_once($CFG->libdir . '/filelib.php');

    $stored = stream_decode_video_texts($raw);
    $prepared = [];
    foreach ($videoids as $videoid) {
        $videoid = (string) $videoid;
        $draftitemid = null;
        $text = '';
        if (!empty($stored[$videoid]['text'])) {
            $text = (string) $stored[$videoid]['text'];
        } else if (!empty($stored[$videoid]) && is_string($stored[$videoid])) {
            $text = $stored[$videoid];
        }
        if ($context) {
            $text = file_prepare_draft_area(
                $draftitemid,
                $context->id,
                'mod_stream',
                'videotext',
                stream_video_text_itemid($videoid),
                ['subdirs' => true],
                $text
            );
        }
        $prepared[$videoid] = [
            'text' => $text,
            'format' => FORMAT_HTML,
            'itemid' => $draftitemid,
        ];
    }
    return $prepared;
}

/**
 * Persist per-video editor content and embedded files.
 *
 * @param stdClass $stream
 * @return void
 */
function stream_save_video_texts(stdClass $stream) {
    global $CFG;
    require_once($CFG->libdir . '/filelib.php');

    $selected = stream_parse_identifiers($stream->identifier ?? '');
    $incoming = stream_decode_video_texts($stream->video_texts ?? '');
    $saved = [];

    if (empty($selected)) {
        $stream->video_texts = '{}';
        return;
    }

    $context = stream_get_save_context($stream);
    foreach ($selected as $videoid) {
        $entry = $incoming[$videoid] ?? [];
        if (is_string($entry)) {
            $entry = ['text' => $entry, 'itemid' => 0];
        }
        $text = (string) ($entry['text'] ?? '');
        $draftid = (int) ($entry['itemid'] ?? 0);
        if ($draftid > 0) {
            $text = file_save_draft_area_files(
                $draftid,
                $context->id,
                'mod_stream',
                'videotext',
                stream_video_text_itemid($videoid),
                ['subdirs' => true],
                $text
            );
        }
        if (trim(html_to_text($text, 0, false)) === '' && trim(strip_tags($text, '<img><video><audio><iframe>')) === '') {
            continue;
        }
        $saved[$videoid] = [
            'text' => $text,
            'format' => FORMAT_HTML,
        ];
    }

    $stream->video_texts = json_encode($saved, JSON_UNESCAPED_UNICODE);
}

/**
 * Format a saved video text for display.
 *
 * @param stdClass $stream
 * @param string|int $videoid
 * @param context $context
 * @return string
 */
function stream_format_video_text($stream, $videoid, $context) {
    global $CFG;
    require_once($CFG->libdir . '/filelib.php');

    $texts = stream_decode_video_texts($stream->video_texts ?? '');
    $videoid = (string) $videoid;
    if (empty($texts[$videoid])) {
        return '';
    }
    $entry = $texts[$videoid];
    $text = is_array($entry) ? (string) ($entry['text'] ?? '') : (string) $entry;
    if (trim($text) === '') {
        return '';
    }
    $format = is_array($entry) ? (int) ($entry['format'] ?? FORMAT_HTML) : FORMAT_HTML;
    $text = file_rewrite_pluginfile_urls(
        $text,
        'pluginfile.php',
        $context->id,
        'mod_stream',
        'videotext',
        stream_video_text_itemid($videoid)
    );
    return format_text($text, $format, ['context' => $context]);
}

/**
 * Serve embedded files from per-video texts.
 *
 * @param stdClass $course
 * @param stdClass $cm
 * @param context $context
 * @param string $filearea
 * @param array $args
 * @param bool $forcedownload
 * @param array $options
 * @return bool
 */
function stream_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    if ($context->contextlevel != CONTEXT_MODULE) {
        return false;
    }

    require_login($course, true, $cm);

    if ($filearea !== 'videotext' && $filearea !== 'intro') {
        return false;
    }

    $itemid = (int) array_shift($args);
    $filename = array_pop($args);
    $filepath = $args ? '/' . implode('/', $args) . '/' : '/';

    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'mod_stream', $filearea, $itemid, $filepath, $filename);
    if (!$file) {
        return false;
    }

    send_stored_file($file, 0, 0, $forcedownload, $options);
}

/**
 * Preferred HTML editor name for the current user.
 *
 * @return string
 */
function stream_get_preferred_editor_name() {
    global $CFG;
    require_once($CFG->libdir . '/editorlib.php');

    $preferred = editors_get_preferred_editor(FORMAT_HTML);
    foreach (editors_get_enabled() as $name => $editor) {
        if (get_class($editor) === get_class($preferred)) {
            return $name;
        }
    }
    return 'textarea';
}

/**
 * Filepicker options used by Moodle HTML editors.
 *
 * @param context $context
 * @param int $draftitemid
 * @param int $maxbytes
 * @return array
 */
function stream_get_editor_filepicker_options($context, $draftitemid, $maxbytes) {
    global $CFG;
    require_once($CFG->dirroot . '/repository/lib.php');
    require_once($CFG->libdir . '/filelib.php');

    $returntypes = FILE_INTERNAL | FILE_EXTERNAL | FILE_REFERENCE | FILE_CONTROLLED_LINK;
    $fpoptions = [];
    if (!isloggedin() || isguestuser()) {
        return $fpoptions;
    }

    $args = new stdClass();
    $args->return_types = $returntypes;
    $args->context = $context;
    $args->env = 'filepicker';

    $args->accepted_types = ['web_image'];
    $imageoptions = initialise_filepicker($args);
    $imageoptions->context = $context;
    $imageoptions->client_id = uniqid();
    $imageoptions->maxbytes = $maxbytes;
    $imageoptions->areamaxbytes = FILE_AREA_MAX_BYTES_UNLIMITED;
    $imageoptions->env = 'editor';
    $imageoptions->itemid = $draftitemid;

    $args->accepted_types = ['video', 'audio'];
    $mediaoptions = initialise_filepicker($args);
    $mediaoptions->context = $context;
    $mediaoptions->client_id = uniqid();
    $mediaoptions->maxbytes = $maxbytes;
    $mediaoptions->areamaxbytes = FILE_AREA_MAX_BYTES_UNLIMITED;
    $mediaoptions->env = 'editor';
    $mediaoptions->itemid = $draftitemid;

    $args->accepted_types = '*';
    $linkoptions = initialise_filepicker($args);
    $linkoptions->context = $context;
    $linkoptions->client_id = uniqid();
    $linkoptions->maxbytes = $maxbytes;
    $linkoptions->areamaxbytes = FILE_AREA_MAX_BYTES_UNLIMITED;
    $linkoptions->env = 'editor';
    $linkoptions->itemid = $draftitemid;

    $args->accepted_types = ['.vtt'];
    $subtitleoptions = initialise_filepicker($args);
    $subtitleoptions->context = $context;
    $subtitleoptions->client_id = uniqid();
    $subtitleoptions->maxbytes = $maxbytes;
    $subtitleoptions->areamaxbytes = FILE_AREA_MAX_BYTES_UNLIMITED;
    $subtitleoptions->env = 'editor';
    $subtitleoptions->itemid = $draftitemid;

    $fpoptions['image'] = $imageoptions;
    $fpoptions['media'] = $mediaoptions;
    $fpoptions['link'] = $linkoptions;
    $fpoptions['subtitle'] = $subtitleoptions;

    if (has_capability('moodle/h5p:deploy', $context)) {
        $args->accepted_types = ['.h5p'];
        $h5poptions = initialise_filepicker($args);
        $h5poptions->context = $context;
        $h5poptions->client_id = uniqid();
        $h5poptions->maxbytes = $maxbytes;
        $h5poptions->areamaxbytes = FILE_AREA_MAX_BYTES_UNLIMITED;
        $h5poptions->env = 'editor';
        $h5poptions->itemid = $draftitemid;
        $fpoptions['h5p'] = $h5poptions;
    }

    return $fpoptions;
}

/**
 * Queue Atto assets and return a reusable init template for per-video editors.
 *
 * @param context $context
 * @param int $maxbytes
 * @return array
 */
function stream_get_atto_video_editor_config($context, $maxbytes) {
    global $CFG, $PAGE;
    require_once($CFG->libdir . '/editorlib.php');
    require_once($CFG->dirroot . '/repository/lib.php');

    $elementid = 'id_stream_videotext_template';
    $draftitemid = 0;
    $fpoptions = stream_get_editor_filepicker_options($context, $draftitemid, $maxbytes);
    $options = [
        'context' => $context,
        'maxbytes' => $maxbytes,
        'areamaxbytes' => FILE_AREA_MAX_BYTES_UNLIMITED,
        'maxfiles' => -1,
        'subdirs' => 1,
        'itemid' => $draftitemid,
        'return_types' => FILE_INTERNAL | FILE_EXTERNAL | FILE_REFERENCE | FILE_CONTROLLED_LINK,
        'enable_filemanagement' => true,
        'autosave' => false,
    ];

    $configstr = get_config('editor_atto', 'toolbar');
    $grouplines = explode("\n", (string) $configstr);
    $groups = [];
    foreach ($grouplines as $groupline) {
        $line = explode('=', $groupline);
        if (count($line) > 1) {
            $group = trim(array_shift($line));
            $plugins = array_map('trim', explode(',', array_shift($line)));
            $groups[$group] = $plugins;
        }
    }

    $modules = ['moodle-editor_atto-editor'];
    $jsplugins = [];
    foreach ($groups as $group => $plugins) {
        $groupplugins = [];
        foreach ($plugins as $plugin) {
            if (!core_component::get_component_directory('atto_' . $plugin)) {
                continue;
            }
            $jsplugin = [
                'name' => $plugin,
                'params' => [],
            ];
            $modules[] = 'moodle-atto_' . $plugin . '-button';
            component_callback('atto_' . $plugin, 'strings_for_js');
            $extra = component_callback('atto_' . $plugin, 'params_for_js', [$elementid, $options, $fpoptions]);
            if ($extra) {
                $jsplugin = array_merge($jsplugin, $extra);
            }
            $PAGE->requires->string_for_js('pluginname', 'atto_' . $plugin);
            $groupplugins[] = $jsplugin;
        }
        $jsplugins[] = ['group' => $group, 'plugins' => $groupplugins];
    }

    $PAGE->requires->strings_for_js([
        'editor_command_keycode',
        'editor_control_keycode',
        'plugin_title_shortcut',
        'textrecovered',
        'autosavefailed',
        'autosavesucceeded',
        'errortextrecovery',
        'richtexteditor',
    ], 'editor_atto');
    $PAGE->requires->strings_for_js(['warning', 'info'], 'moodle');

    $params = [
        'elementid' => $elementid,
        'content_css' => $PAGE->theme->editor_css_url()->out(false),
        'contextid' => $context->id,
        'autosaveEnabled' => false,
        'autosaveFrequency' => get_config('editor_atto', 'autosavefrequency'),
        'language' => current_language(),
        'directionality' => get_string('thisdirection', 'langconfig'),
        'filepickeroptions' => $fpoptions,
        'plugins' => $jsplugins,
        'pageHash' => sha1($PAGE->url . '<>streamvideotext'),
    ];

    return [
        'modules' => array_values(array_unique($modules)),
        'config' => $params,
    ];
}
