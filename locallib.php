<?php
// This file is part of the Zoom plugin for Moodle - http://moodle.org/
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
 * Internal library of functions for module stream
 *
 * All the zoom specific functions, needed to implement the module
 * logic, should go here. Never include this file from your lib.php!
 *
 * @package    mod_stream
 * @copyright  2024 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_stream;

require_once(__DIR__ . '/lib.php');

use mod_stream\local\jwt_helper;

/**
 * Class stream_video.
 *
 * @copyright  2024 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class stream_video {

    /**
     * Call for list videos in stream.
     *
     * Always returns a Moodle external-API safe structure.
     *
     * @param string $term
     * @param string $sort
     *
     * @return array
     * @throws \dml_exception
     */
    public static function listing($term, $sort) {
        global $USER;

        $empty = [
                'status' => 'error',
                'videos' => [],
        ];

        $json = self::call([
                'term' => (string) ($term ?? ''),
                'email' => (string) ($USER->email ?? ''),
                'sort' => (string) (($sort !== null && $sort !== '') ? $sort : 'timecreated'),
        ]);

        if ($json === false || $json === null || $json === '') {
            return $empty;
        }

        // Stream titles may contain invalid UTF-8; without IGNORE the whole decode becomes null.
        $flags = defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0;
        $decoded = json_decode((string) $json, true, 512, $flags);
        if (!is_array($decoded)) {
            // Last resort: strip non-UTF8 bytes and retry.
            $cleaned = iconv('UTF-8', 'UTF-8//IGNORE', (string) $json);
            $decoded = json_decode((string) $cleaned, true, 512, $flags);
        }
        if (!is_array($decoded)) {
            return $empty;
        }

        $videos = [];
        if (!empty($decoded['videos']) && is_array($decoded['videos'])) {
            foreach ($decoded['videos'] as $video) {
                if (is_object($video)) {
                    $video = (array) $video;
                }
                if (!is_array($video)) {
                    continue;
                }
                $videos[] = self::normalize_listing_video($video);
            }
        }

        $apistatus = isset($decoded['status']) ? strtolower(trim((string) $decoded['status'])) : '';
        // Prefer "success" whenever we have rows, even if Stream returned a soft failure.
        if (!empty($videos)) {
            $status = 'success';
        } else if ($apistatus === 'success' || $apistatus === 'ok') {
            $status = 'success';
        } else if ($apistatus !== '') {
            $status = $apistatus;
        } else {
            $status = 'error';
        }

        return [
                'status' => $status,
                'videos' => $videos,
        ];
    }

    /**
     * Normalize a Stream API video row for Moodle external return validation.
     *
     * @param array $video
     * @return array
     */
    public static function normalize_listing_video(array $video) {
        $normalized = [
                'id' => isset($video['id']) ? (string) $video['id'] : '',
                'title' => isset($video['title']) ? (string) $video['title'] : '',
                'thumbnail' => isset($video['thumbnail']) ? (string) $video['thumbnail'] : '',
                'size' => isset($video['size']) ? (int) $video['size'] : 0,
                'date' => isset($video['date']) ? (int) $video['date'] : 0,
                'duration' => isset($video['duration']) ? (string) $video['duration'] : '',
                'source' => isset($video['source']) ? (string) $video['source'] : '',
                'author' => isset($video['author']) ? (int) $video['author'] : 0,
                'datecreated' => isset($video['datecreated']) ? (string) $video['datecreated'] : '',
                'views' => isset($video['views']) ? (int) $video['views'] : 0,
                'elapsed' => isset($video['elapsed']) ? (string) $video['elapsed'] : '',
        ];
        return self::ensure_video_thumbnail($normalized);
    }

    /**
     * Best-effort Stream thumbnail URL when API metadata has no thumbnail.
     *
     * Uses VideoTube's dynamic thumbnail route: /assets/thumbnail/{id}
     *
     * @param string|int $videoid
     * @return string
     */
    public static function fallback_thumbnail_url($videoid) {
        $conn = \stream_get_connection_config();
        $endpoint = rtrim((string) ($conn->apiendpoint ?: ''), '/');
        if ($endpoint === '' || $videoid === '' || $videoid === null) {
            return '';
        }
        return $endpoint . '/assets/thumbnail/' . rawurlencode((string) $videoid);
    }

    /**
     * Ensure a video object has a usable thumbnail URL.
     *
     * @param \stdClass|array $video
     * @return \stdClass|array
     */
    public static function ensure_video_thumbnail($video) {
        $isarray = is_array($video);
        $id = $isarray ? ($video['id'] ?? '') : ($video->id ?? '');
        $thumb = $isarray ? ($video['thumbnail'] ?? '') : ($video->thumbnail ?? '');
        if ($thumb === null || $thumb === false || trim((string) $thumb) === '') {
            $thumb = self::fallback_thumbnail_url($id);
            if ($isarray) {
                $video['thumbnail'] = $thumb;
            } else {
                $video->thumbnail = $thumb;
            }
        }
        return $video;
    }

    /**
     * Build a minimal video object so the player can still render when metadata is missing.
     *
     * @param string $id
     * @return \stdClass
     */
    public static function make_stub_video($id) {
        $video = new \stdClass();
        $video->id = (string) $id;
        $video->title = 'Video ' . $id;
        $video->thumbnail = self::fallback_thumbnail_url($id);
        $video->size = 0;
        $video->date = 0;
        $video->duration = '';
        $video->source = '';
        $video->author = 0;
        $video->datecreated = '';
        $video->views = 0;
        $video->elapsed = '';
        return $video;
    }

    /**
     * Get video details by a list of identifiers.
     *
     * Always returns one entry per requested id (API metadata when available,
     * otherwise a stub) so the activity view can still embed the player.
     *
     * @param array $identifiers
     * @return array
     * @throws \dml_exception
     */
    public static function get_videos_by_id(array $identifiers) {
        global $USER;

        $identifiers = array_values(array_filter(array_map(static function($id) {
            return trim((string) $id);
        }, $identifiers), static function($id) {
            return $id !== '' && $id !== 'auto_collection';
        }));

        if (empty($identifiers)) {
            return [];
        }

        $json = self::call([
            'ids' => json_encode(array_values($identifiers)),
            'email' => $USER->email,
        ]);
        $response = json_decode($json);

        $videosbyid = [];
        if (is_object($response) && !empty($response->videos) && is_array($response->videos)) {
            foreach ($response->videos as $video) {
                if (!isset($video->id)) {
                    continue;
                }
                $videosbyid[(string) $video->id] = $video;
            }
        }

        $orderedvideos = [];
        foreach ($identifiers as $id) {
            if (isset($videosbyid[$id])) {
                $video = $videosbyid[$id];
                $video->id = (string) $video->id;
                $orderedvideos[] = self::ensure_video_thumbnail($video);
            } else {
                // Keep the activity playable even if Stream metadata lookup failed
                // (privacy filters, API outage, older VideoTube, etc.).
                $orderedvideos[] = self::make_stub_video($id);
            }
        }

        return $orderedvideos;
    }

    /**
     * Call for get player code.
     *
     * @param int $cmid
     * @param string $identifier
     * @param boolean $includeaudio
     * @param boolean $autoplay Whether the player should start automatically.
     * @param boolean $audioonly Whether to show only the audio player (no video).
     * @param stdClass|null $video Metadata row, including has_topic_summary and has_ai_chat when known.
     *
     * @return string
     * @throws \dml_exception
     */
    public static function player($cmid, $identifier, $includeaudio = false, $autoplay = false, $audioonly = false,
            $video = null) {
        global $USER;

        $config = \stream_get_connection_config();
        $endpoint = rtrim((string) $config->apiendpoint, '/');
        $payload = [
                'identifier' => $identifier,
                'matricula' => $cmid,
                'fullname' => fullname($USER),
                'email' => $USER->email,
        ];

        $token = jwt_helper::encode($config->accountid, $payload, HOURSECS);

        if (is_array($video)) {
            $video = (object) $video;
        }
        $source = '';
        if (is_object($video) && !empty($video->source)) {
            $source = (string) $video->source;
        } else {
            $rows = self::get_videos_by_id([(string) $identifier]);
            if (!empty($rows[0])) {
                $video = $rows[0];
                $source = (string) ($video->source ?? '');
            }
        }

        $html = '';
        $videoallow = "allow='autoplay; fullscreen; encrypted-media; picture-in-picture'";

        // YouTube catalog items: Stream /embed often redirects to /error/ (privacy/status).
        // Embed YouTube directly so the activity stays playable without Stream sync.
        $youtubeurl = \stream_youtube_embed_url($source, !empty($autoplay));
        if ($youtubeurl !== '' && empty($audioonly)) {
            $safeurl = htmlspecialchars($youtubeurl, ENT_QUOTES, 'UTF-8');
            $html .= "<div class='stream-background'><iframe class='stream-video-iframe' width='960px' height='540px' frameborder='0' " .
                    "allowfullscreen {$videoallow} src='{$safeurl}'></iframe></div>";
            return $html;
        }

        $query = 'token=' . urlencode($token);
        if ($autoplay) {
            // Compatible with Stream/VideoTube embeds that read autoplay from the URL.
            $query .= '&autoplay=1';
        }

        $showaudio = !empty($includeaudio) || !empty($audioonly);
        if ($showaudio) {
            $html .= "<div class='stream-background stream-audio-player'><iframe class='stream-audio-iframe' width='960px' style='height: 150px !important;' height='100px' frameborder='0' " .
                    "allowfullscreen allow='autoplay; fullscreen; encrypted-media' " .
                    "src='{$endpoint}/embed-audio/{$identifier}?token=" . urlencode($token) . "'></iframe></div>";
        }

        if (empty($audioonly)) {
            $html .= "<div class='stream-background'><iframe class='stream-video-iframe' width='960px' height='540px' frameborder='0' " .
                    "allowfullscreen {$videoallow} src='{$endpoint}/embed/{$identifier}?{$query}'></iframe></div>";
        }

        $html .= self::ai_tools_html($endpoint, (string) $identifier, $token, $video);

        return $html;
    }

    /**
     * Summary button and page-level AI chat for one video.
     *
     * Shown only when Stream reports that the feature exists for this recording.
     *
     * @param string $endpoint
     * @param string $identifier
     * @param string $token
     * @param stdClass|null $video
     * @return string
     */
    private static function ai_tools_html(string $endpoint, string $identifier, string $token, $video): string {
        if (is_array($video)) {
            $video = (object) $video;
        }
        if ($video === null || (!isset($video->has_topic_summary) && !isset($video->has_ai_chat))) {
            $rows = self::get_videos_by_id([$identifier]);
            $video = $rows[0] ?? $video;
        }
        if (!is_object($video)) {
            return '';
        }

        $hasSummary = !empty($video->has_topic_summary);
        $hasChat = !empty($video->has_ai_chat);
        if (!$hasSummary && !$hasChat) {
            return '';
        }

        $safeid = preg_replace('/[^A-Za-z0-9_-]/', '', $identifier);
        $base = $endpoint . '/embed/' . rawurlencode($identifier) . '?token=' . urlencode($token);
        $html = '<div class="stream-ai-tools">';

        if ($hasSummary) {
            $panelid = 'stream-summary-' . $safeid;
            $summaryurl = $base . '&companion=summary';
            $html .= '<button type="button" class="stream-summary-button" aria-expanded="false" aria-controls="' .
                    $panelid . '">' .
                    '<span class="stream-summary-button-icon" aria-hidden="true">AI</span>' .
                    '<span class="stream-summary-button-label">' .
                    htmlspecialchars(get_string('topicsummarybutton', 'mod_stream'), ENT_QUOTES, 'UTF-8') .
                    '</span></button>';
            $html .= '<div id="' . $panelid . '" class="stream-summary-panel" hidden>' .
                    '<iframe class="stream-summary-frame" title="' .
                    htmlspecialchars(get_string('summaryframetitle', 'mod_stream'), ENT_QUOTES, 'UTF-8') .
                    '" data-src="' . htmlspecialchars($summaryurl, ENT_QUOTES, 'UTF-8') . '"></iframe></div>';
        }

        if ($hasChat) {
            $chaturl = $base . '&companion=chat';
            $html .= '<section class="stream-ai-chat" aria-label="' .
                    htmlspecialchars(get_string('aichatheading', 'mod_stream'), ENT_QUOTES, 'UTF-8') . '">' .
                    '<h3 class="stream-ai-chat-heading">' .
                    htmlspecialchars(get_string('aichatheading', 'mod_stream'), ENT_QUOTES, 'UTF-8') .
                    '</h3>' .
                    '<iframe class="stream-ai-chat-frame" title="' .
                    htmlspecialchars(get_string('aichatframetitle', 'mod_stream'), ENT_QUOTES, 'UTF-8') .
                    '" src="' . htmlspecialchars($chaturl, ENT_QUOTES, 'UTF-8') . '"></iframe></section>';
        }

        $html .= '<script>
(function () {
    if (window.streamAiToolsBound) {
        return;
    }
    window.streamAiToolsBound = true;
    window.addEventListener("message", function (event) {
        var data = event.data || {};
        if (data.context !== "stream" || data.action !== "seek") {
            return;
        }
        var frame = document.querySelector(".stream-main-video iframe.stream-video-iframe, iframe.stream-video-iframe");
        if (frame && frame.contentWindow) {
            frame.contentWindow.postMessage(data, "*");
        }
    });
    document.addEventListener("click", function (event) {
        var button = event.target && event.target.closest ? event.target.closest(".stream-summary-button") : null;
        if (!button) {
            return;
        }
        var panel = document.getElementById(button.getAttribute("aria-controls"));
        if (!panel) {
            return;
        }
        var open = panel.hasAttribute("hidden");
        if (open) {
            panel.removeAttribute("hidden");
            var frame = panel.querySelector("iframe");
            if (frame && !frame.getAttribute("src")) {
                frame.setAttribute("src", frame.getAttribute("data-src"));
            }
            panel.setAttribute("tabindex", "-1");
            panel.focus();
        } else {
            panel.setAttribute("hidden", "hidden");
        }
        button.setAttribute("aria-expanded", open ? "true" : "false");
    });
})();
</script>';
        $html .= '</div>';
        return $html;
    }

    /**
     * Last Stream API call diagnostics (for admin debug page only).
     *
     * @var array|null
     */
    public static $lastdebug = null;

    /**
     * call execution.
     *
     * @param array $data
     * @param bool $withdebug Capture diagnostics into stream_video::$lastdebug.
     * @return string|false
     */
    public static function call($data = [], $withdebug = false) {
        self::$lastdebug = null;
        $config = \stream_get_connection_config();
        if (empty($config->apiendpoint) || empty($config->accountid)) {
            if ($withdebug) {
                self::$lastdebug = [
                        'ok' => false,
                        'error' => 'apiendpoint/accountid is not configured (local_stream or mod_stream)',
                        'source' => $config->source,
                        'url' => '',
                        'post' => $data,
                        'raw' => '',
                        'raw_length' => 0,
                        'http_code' => 0,
                        'curl_errno' => 0,
                        'curl_error' => '',
                ];
            }
            return false;
        }

        $base = rtrim((string) $config->apiendpoint, '/');
        $url = $base . '/webservice/api/v2';

        $headers = [
                'Authorization: Bearer ' . $config->accountid,
                'Accept: application/json',
        ];

        $options = [
                'CURLOPT_POST' => true,
                'CURLOPT_RETURNTRANSFER' => true,
                'CURLOPT_HTTP_VERSION' => CURL_HTTP_VERSION_1_1,
                'CURLOPT_HTTPHEADER' => $headers,
                'CURLOPT_CONNECTTIMEOUT' => 10,
                'CURLOPT_TIMEOUT' => 30,
        ];

        $curl = new \curl();
        $output = $curl->post($url, $data, $options);

        if ($withdebug) {
            $info = method_exists($curl, 'get_info') ? $curl->get_info() : [];
            $errno = method_exists($curl, 'get_errno') ? $curl->get_errno() : 0;
            $error = '';
            if (method_exists($curl, 'error')) {
                $error = (string) $curl->error;
            } else if (method_exists($curl, 'get_error')) {
                $error = (string) $curl->get_error();
            }
            self::$lastdebug = [
                    'ok' => !($output === false || $output === null || $output === ''),
                    'url' => $url,
                    'post' => $data,
                    'raw' => is_string($output) ? $output : '',
                    'raw_length' => is_string($output) ? strlen($output) : 0,
                    'raw_type' => gettype($output),
                    'http_code' => (int) ($info['http_code'] ?? 0),
                    'content_type' => (string) ($info['content_type'] ?? ''),
                    'total_time' => $info['total_time'] ?? null,
                    'curl_errno' => (int) $errno,
                    'curl_error' => $error,
                    'json_error_plain' => null,
                    'json_error_substitute' => null,
            ];

            if (is_string($output) && $output !== '') {
                json_decode($output, true);
                self::$lastdebug['json_error_plain'] = json_last_error_msg();
                $flags = defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0;
                json_decode($output, true, 512, $flags);
                self::$lastdebug['json_error_substitute'] = json_last_error_msg();
            }
        }

        if ($output === false || $output === null || $output === '') {
            return false;
        }

        return $output;
    }
}
