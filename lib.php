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
 * Extract an 11-character YouTube video id from a source URL or raw id.
 *
 * @param string $source
 * @return string Empty when not a YouTube URL/id.
 */
function stream_youtube_id_from_source($source) {
    $source = trim((string) $source);
    if ($source === '') {
        return '';
    }

    if (preg_match('/^[A-Za-z0-9_-]{11}$/', $source)) {
        return $source;
    }

    if (!preg_match(
            '/(?:youtube\.com\/(?:[^\/]+\/.+\/|(?:v|e(?:mbed)?)\/|.*[?&]v=|shorts\/)|youtu\.be\/)([^"&?\/\s]{11})/i',
            $source,
            $matches
    )) {
        return '';
    }

    return (string) $matches[1];
}

/**
 * Build a YouTube iframe embed URL.
 *
 * @param string $source YouTube watch/embed/share URL or raw id.
 * @param bool $autoplay
 * @return string Empty when source is not YouTube.
 */
function stream_youtube_embed_url($source, $autoplay = false) {
    $id = stream_youtube_id_from_source($source);
    if ($id === '') {
        return '';
    }

    $url = 'https://www.youtube.com/embed/' . rawurlencode($id) . '?rel=0&cc_load_policy=1';
    if ($autoplay) {
        $url .= '&autoplay=1';
    }
    return $url;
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
