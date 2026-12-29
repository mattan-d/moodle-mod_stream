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
 * Main.
 *
 * @package
 * @category    admin
 * @copyright  2024 mattandor <mattan@centricapp.co.il>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['jquery', 'jqueryui', 'core/ajax', 'core/notification', 'core/str', 'core/url', 'editor_tiny/editor'], (
    $,
    jqui,
    ajax,
    notification,
    str,
    url,
    Tiny,
) => ({
  normalizeId: function(id) {
    if (id === null || typeof id === 'undefined') {
      return '';
    }
    return String(id).trim();
  },

  normalizeIdList: function(ids) {
    var normalized = [];
    (ids || []).forEach((id) => {
      id = this.normalizeId(id);
      if (id && normalized.indexOf(id) === -1) {
        normalized.push(id);
      }
    });
    return normalized;
  },

  syncVideoOrderWithSelection: function() {
    this.selectedIds = this.normalizeIdList(this.selectedIds);
    this.videoOrder = this.normalizeIdList(this.videoOrder);

    var synced = [];
    this.videoOrder.forEach((id) => {
      if (this.selectedIds.indexOf(id) > -1 && synced.indexOf(id) === -1) {
        synced.push(id);
      }
    });
    this.selectedIds.forEach((id) => {
      if (synced.indexOf(id) === -1) {
        synced.push(id);
      }
    });

    this.videoOrder = synced;
    $('input[name=identifier]').val(this.selectedIds.join(','));
    $('input[name=video_order]').val(JSON.stringify(this.videoOrder));
  },

  cacheInitialVideos: function(videos) {
    var self = this;
    (videos || []).forEach((video) => {
      var id = self.normalizeId(video.id);
      if (!id) {
        return;
      }
      var existing = self.allVideos.find((v) => self.normalizeId(v.id) === id);
      if (!existing) {
        self.allVideos.push(video);
      }
      if (!self.selectedVideoCache.find((v) => self.normalizeId(v.id) === id)) {
        self.selectedVideoCache.push(video);
      }
    });
  },

  isPlaceholderVideoName: function(name, videoId) {
    if (!name) {
      return true;
    }
    name = String(name).trim();
    return name === '' || name === ('Video ' + videoId) || name === 'New Video';
  },

  normalizeVideoNames: function(names) {
    var normalized = {};
    Object.keys(names || {}).forEach((key) => {
      var id = this.normalizeId(key);
      if (id) {
        normalized[id] = names[key];
      }
    });
    return normalized;
  },

  getVideoMetadata: function(videoId) {
    var meta = {title: '', thumbnail: ''};

    var videoElement = $('#video_identifier_' + videoId);
    if (videoElement.length > 0) {
      meta.title = videoElement.find('.title').text().trim();
      meta.thumbnail = videoElement.find('img').attr('src') || '';
      return meta;
    }

    var cachedVideo = this.allVideos.find((v) => this.normalizeId(v.id) === videoId);
    if (!cachedVideo) {
      cachedVideo = this.selectedVideoCache.find((v) => this.normalizeId(v.id) === videoId);
    }
    if (cachedVideo) {
      meta.title = cachedVideo.title || '';
      meta.thumbnail = cachedVideo.thumbnail || '';
    }

    return meta;
  },

  getDisplayName: function(videoId) {
    var customName = this.videoNames[videoId];
    if (!this.isPlaceholderVideoName(customName, videoId)) {
      return customName;
    }

    var meta = this.getVideoMetadata(videoId);
    if (meta.title) {
      return meta.title;
    }

    return customName || ('Video ' + videoId);
  },

  mergeTitlesFromCache: function() {
    var self = this;
    var changed = false;

    this.selectedIds.forEach((videoId) => {
      if (!self.isPlaceholderVideoName(self.videoNames[videoId], videoId)) {
        return;
      }
      var meta = self.getVideoMetadata(videoId);
      if (meta.title) {
        self.videoNames[videoId] = meta.title;
        changed = true;
      }
    });

    if (changed) {
      $('input[name=video_names]').val(JSON.stringify(this.videoNames));
    }
  },

  init: function(config) {
    var self = this;
    config = config || {};

    this.elements = $('#stream-elements');
    this.loadingbars = url.imageUrl('icones/loading-bars', 'stream');
    this.selectedIds = this.normalizeIdList(($('input[name=identifier]').val() || '').split(','));
    this.videoOrder = [];
    this.videoNames = {};
    this.videoTexts = config.videotexts || {};
    this.editorContextId = config.contextid || 0;
    this.editorMaxBytes = config.maxbytes || 0;
    this.editorName = config.editor || 'tiny';
    this.editorFilepicker = config.filepicker || {};
    this.attoModules = (config.atto && config.atto.modules) ? config.atto.modules : ['moodle-editor_atto-editor'];
    this.attoConfigTemplate = (config.atto && config.atto.config) ? config.atto.config : null;
    this.videoTextEditors = {};
    this.videoTextContainerPending = false;
    this.allVideos = [];
    this.selectedVideoCache = (config.initialvideos || []).slice();
    this.cacheInitialVideos(config.initialvideos || []);

    // Initialize video order from existing data
    try {
      var orderData = $('input[name=video_order]').val();
      if (orderData) {
        this.videoOrder = this.normalizeIdList(JSON.parse(orderData));
      }
    } catch (e) {
      this.videoOrder = [];
    }

    this.syncVideoOrderWithSelection();

    try {
      var namesData = $('input[name=video_names]').val();
      if (namesData) {
        this.videoNames = this.normalizeVideoNames(JSON.parse(namesData));
      }
    } catch (e) {
      this.videoNames = {};
    }

    this.mergeTitlesFromCache();

    this.currentPage = 1;
    this.itemsPerPage = 12; // 3 rows of 4 items
    this.totalVideos = 0;

    // Initialize sortable playlist
    this.initSortablePlaylist();

    $('body').on('click', '#stream-elements .list-item-grid', function() {
      var itemid = self.normalizeId($(this).data('itemid'));
      var index = self.selectedIds.indexOf(itemid);

      if (index > -1) {
        self.selectedIds.splice(index, 1);
        $(this).find('.item').removeClass('selected');
        // Remove from video order
        var orderIndex = self.videoOrder.indexOf(itemid);
        if (orderIndex > -1) {
          self.videoOrder.splice(orderIndex, 1);
        }
        delete self.videoNames[itemid];
        self.removeVideoTextEditor(itemid);
      } else {
        self.selectedIds.push(itemid);
        $(this).find('.item').addClass('selected');
        // Add to video order if not already there
        if (self.videoOrder.indexOf(itemid) === -1) {
          self.videoOrder.push(itemid);
        }
        if (!self.videoNames[itemid]) {
          var originalTitle = $(this).find('.title').text().trim();
          self.videoNames[itemid] = originalTitle;
        }
      }
      $('input[name=identifier]').val(self.selectedIds.join(','));
      $('input[name=video_order]').val(JSON.stringify(self.videoOrder));
      $('input[name=video_names]').val(JSON.stringify(self.videoNames));
      self.syncVideoOrderWithSelection();
      self.updatePlaylistOrder();
      self.updateVideoTextEditors();
    });

    $('body').on('click', '#stream-load #stream-sort .btn', function(e) {
      e.preventDefault();
      $('#stream-load #stream-sort .btn').removeClass('active');
      $(this).toggleClass('active');
      self.load();
    });

    $('body').on('click', '.btn-upload', (e) => {
      e.preventDefault();
      $('#upload_stream').toggle();
    });

    $('#stream-title-search').keyup(() => {
      self.load();
    });

    $('form.mform').on('submit.streamvideotexts', function() {
      self.syncVideoTextsFromEditors();
    });

    this.load();

    window.addEventListener(
        'message',
        (event) => {
          if (event.data.iframeHeight) {
            var iframe = document.getElementById('upload_stream');
            if (iframe) {
              iframe.style.height = event.data.iframeHeight + 'px';
            }
          }
        },
        false,
    );

    // Add event listener to receive messages from iframes
    window.addEventListener(
        'message',
        function(event) {
          this.message(event, self);
        }.bind(this),
        false,
    );

    // Pagination click handler
    $('body').on('click', '#stream-pagination .page-link[data-page]', function(e) {
      e.preventDefault();
      var page = Number.parseInt($(this).data('page'));
      if (page && page !== self.currentPage) {
        self.currentPage = page;
        self.renderCurrentPage();
      }
    });
  },

  initSortablePlaylist: function() {
    var self = this;
    // Create playlist container if it doesn't exist
    if ($('#playlist-container').length === 0) {
      // Get localized strings first
      str.get_strings([
        {key: 'selectedvideos', component: 'mod_stream'},
        {key: 'dragtoorder', component: 'mod_stream'},
      ]).then((strings) => {
        var containerHtml =
            '<div id="playlist-container">' +
            '<h4>' +
            strings[0] +
            ' (' +
            strings[1] +
            '):</h4>' +
            '<ul id="sortable-playlist" class="list-group"></ul>' +
            '</div>';

        $('#stream-load').after(containerHtml);
        self.ensureVideoTextContainer();

        // Initialize sortable after container is created
        this.initializeSortable();
        this.updatePlaylistOrder();
        this.updateVideoTextEditors();
      }).catch(() => {
        // Fallback to English if string loading fails
        var containerHtml =
            '<div id="playlist-container">' +
            '<h4>Selected Videos (Drag to reorder):</h4>' +
            '<ul id="sortable-playlist" class="list-group"></ul>' +
            '</div>';

        $('#stream-load').after(containerHtml);
        self.ensureVideoTextContainer();

        // Initialize sortable after container is created
        this.initializeSortable();
        this.updatePlaylistOrder();
        this.updateVideoTextEditors();
      });
    } else {
      // Container already exists, just initialize sortable
      this.initializeSortable();
      this.updatePlaylistOrder();
      this.updateVideoTextEditors();
    }
  },

  initializeSortable: function() {
    // Initialize sortable with a delay to ensure DOM is ready
    setTimeout(() => {
      if ($('#sortable-playlist').length > 0) {
        try {
          $('#sortable-playlist').sortable({
            update: () => {
              this.updateVideoOrderFromPlaylist();
            },
            placeholder: 'ui-state-highlight list-group-item',
            cursor: 'move',
            tolerance: 'pointer',
            opacity: 0.8,
          });
        } catch (e) {
          this.initFallbackDragDrop();
        }
      }
    }, 100);
  },

  initFallbackDragDrop: function() {
    var self = this;
    var draggedElement = null;

    // Add drag and drop event listeners as fallback
    $(document).on('dragstart', '.playlist-item', function(e) {
      draggedElement = this;
      $(this).addClass('dragging');
      e.originalEvent.dataTransfer.effectAllowed = 'move';
      e.originalEvent.dataTransfer.setData('text/html', this.outerHTML);
    });

    $(document).on('dragend', '.playlist-item', function() {
      $(this).removeClass('dragging');
      draggedElement = null;
    });

    $(document).on('dragover', '.playlist-item', function(e) {
      e.preventDefault();
      e.originalEvent.dataTransfer.dropEffect = 'move';

      if (draggedElement !== this) {
        var rect = this.getBoundingClientRect();
        var midpoint = rect.top + rect.height / 2;

        if (e.originalEvent.clientY < midpoint) {
          $(this).before(draggedElement);
        } else {
          $(this).after(draggedElement);
        }

        self.updateVideoOrderFromPlaylist();
      }
    });

    // Make items draggable
    $(document).on('mouseenter', '.playlist-item', function() {
      $(this).attr('draggable', 'true');
    });
  },

  updatePlaylistOrder: function() {
    var playlist = $('#sortable-playlist');
    playlist.empty();

    var displayOrder = this.normalizeIdList(this.videoOrder);
    this.selectedIds.forEach((id) => {
      if (displayOrder.indexOf(id) === -1) {
        displayOrder.push(id);
      }
    });

    // Add selected videos to playlist in order, even if not on current page
    displayOrder.forEach((videoId) => {
      if (this.selectedIds.indexOf(videoId) === -1) {
        return;
      }

      var displayName = this.getDisplayName(videoId);
      var meta = this.getVideoMetadata(videoId);
      var thumbnail = meta.thumbnail;
      var title = meta.title || displayName;

      if ($('#video_identifier_' + videoId).length > 0 && this.isPlaceholderVideoName(this.videoNames[videoId], videoId)) {
        this.videoNames[videoId] = title;
      } else if (meta.title && this.isPlaceholderVideoName(this.videoNames[videoId], videoId)) {
        this.videoNames[videoId] = meta.title;
      }

      var playlistItem = $(
          '<li class="list-group-item playlist-item" data-video-id="' +
          videoId +
          '" draggable="true">' +
          '<div class="d-flex align-items-center">' +
          (thumbnail
              ? '<img src="' +
              thumbnail +
              '" class="playlist-thumbnail me-3" style="width: 60px; height: 34px; object-fit: cover;">'
              : '<div class="playlist-thumbnail me-3" style="width: 60px; height: 34px; background: #ccc;"></div>') +
          '<input type="text" class="form-control playlist-title-input flex-grow-1 me-2" value="' +
          displayName.replace(/"/g, '&quot;') +
          '" data-video-id="' +
          videoId +
          '" placeholder="' +
          title.replace(/"/g, '&quot;') +
          '">' +
          '<span class="drag-handle ms-2" style="cursor: move;">⋮⋮</span>' +
          '</div>' +
          '</li>',
      );

      playlist.append(playlistItem);
    });

    $('input[name=video_names]').val(JSON.stringify(this.videoNames));

    var self = this;
    $('.playlist-title-input').on('input', function() {
      var videoId = self.normalizeId($(this).data('video-id'));
      var newName = $(this).val().trim();
      if (newName) {
        self.videoNames[videoId] = newName;
      } else {
        // If empty, reset to original title
        var videoElement = $('#video_identifier_' + videoId);
        if (videoElement.length > 0) {
          var originalTitle = videoElement.find('.title').text().trim();
          self.videoNames[videoId] = originalTitle;
          $(this).val(originalTitle);
        } else {
          // Try cached data
          var cachedVideo = self.allVideos.find((v) => self.normalizeId(v.id) === videoId);
          if (!cachedVideo) {
            cachedVideo = self.selectedVideoCache.find((v) => self.normalizeId(v.id) === videoId);
          }
          if (cachedVideo && cachedVideo.title) {
            self.videoNames[videoId] = cachedVideo.title;
            $(this).val(cachedVideo.title);
          }
        }
      }
      $('input[name=video_names]').val(JSON.stringify(self.videoNames));
    });

    // Show/hide playlist based on selection
    if (this.selectedIds.length > 0) {
      $('#playlist-container').show();
    } else {
      $('#playlist-container').hide();
    }

    this.updateVideoTextEditors();
  },

  updateVideoOrderFromPlaylist: function() {
    var newOrder = [];
    $('#sortable-playlist .playlist-item').each(function() {
      newOrder.push($(this).data('video-id').toString().trim());
    });
    this.videoOrder = this.normalizeIdList(newOrder);
    $('input[name=video_order]').val(JSON.stringify(this.videoOrder));
  },

  message: (event, self) => {
    // Check if the message contains the streamid
    if (event.data && event.data.streamid) {
      var streamid = self.normalizeId(event.data.streamid);
      if (self.selectedIds.indexOf(streamid) === -1) {
        self.selectedIds.push(streamid);
        if (self.videoOrder.indexOf(streamid) === -1) {
          self.videoOrder.push(streamid);
        }
        if (!self.videoNames[streamid]) {
          self.videoNames[streamid] = 'New Video';
        }
      }
      $('input[name=identifier]').val(self.selectedIds.join(','));
      $('input[name=video_order]').val(JSON.stringify(self.videoOrder));
      $('input[name=video_names]').val(JSON.stringify(self.videoNames));
      self.syncVideoOrderWithSelection();
      $('#upload_stream').hide();
      self.updateVideoTextEditors();
      self.load();
    }
  },

  insertVideoTextContainer: function(title, description) {
    if ($('#stream-video-texts').length) {
      this.videoTextContainerPending = false;
      return;
    }
    var html =
        '<div id="stream-video-texts" class="stream-video-texts">' +
        '<h4>' + title + '</h4>' +
        (description ? '<p class="text-muted">' + description + '</p>' : '') +
        '<div id="stream-video-text-editors"></div>' +
        '</div>';
    if ($('#playlist-container').length) {
      $('#playlist-container').after(html);
    } else {
      $('#stream-load').after(html);
    }
    this.videoTextContainerPending = false;
    this.updateVideoTextEditors();
  },

  ensureVideoTextContainer: function() {
    if ($('#stream-video-texts').length || this.videoTextContainerPending) {
      return;
    }
    var self = this;
    this.videoTextContainerPending = true;
    str.get_strings([
      {key: 'videotexts', component: 'mod_stream'},
      {key: 'videotexts_desc', component: 'mod_stream'},
    ]).then(function(strings) {
      self.insertVideoTextContainer(strings[0], strings[1]);
    }).catch(function() {
      self.insertVideoTextContainer('Video texts', '');
    });
  },

  getVideoTextEntry: function(videoId) {
    var entry = this.videoTexts[videoId] || {};
    if (typeof entry === 'string') {
      return {text: entry, format: 1, itemid: 0};
    }
    return {
      text: entry.text || '',
      format: entry.format || 1,
      itemid: entry.itemid || 0,
    };
  },

  ensureDraftItemId: function(videoId) {
    var self = this;
    var entry = this.getVideoTextEntry(videoId);
    if (entry.itemid) {
      return $.Deferred().resolve(entry.itemid).promise();
    }
    return ajax.call([{
      methodname: 'core_files_get_unused_draft_itemid',
      args: {},
    }])[0].then(function(itemid) {
      entry.itemid = itemid;
      entry.text = entry.text || '';
      self.videoTexts[videoId] = entry;
      return itemid;
    });
  },

  cloneEditorConfig: function(config) {
    return JSON.parse(JSON.stringify(config || {}));
  },

  applyDraftItemId: function(value, itemid) {
    var self = this;
    if (!value || typeof value !== 'object') {
      return;
    }
    if (Object.prototype.hasOwnProperty.call(value, 'itemid')) {
      value.itemid = itemid;
    }
    Object.keys(value).forEach(function(key) {
      self.applyDraftItemId(value[key], itemid);
    });
  },

  initTinyVideoTextEditor: function(videoId, textarea, itemid) {
    var self = this;
    var filepicker = this.cloneEditorConfig(this.editorFilepicker);
    this.applyDraftItemId(filepicker, itemid);
    var options = {
      context: self.editorContextId,
      draftitemid: itemid,
      filepicker: filepicker,
    };
    return Tiny.setupForTarget(textarea, options).then(function(editor) {
      self.videoTextEditors[videoId] = editor;
      return editor;
    });
  },

  initAttoVideoTextEditor: function(videoId, textarea, itemid) {
    var self = this;
    return new Promise(function(resolve, reject) {
      if (!self.attoConfigTemplate) {
        reject(new Error('Atto editor configuration is missing'));
        return;
      }
      var config = self.cloneEditorConfig(self.attoConfigTemplate);
      config.elementid = textarea.id;
      self.applyDraftItemId(config, itemid);
      var startAtto = function() {
        if (!window.Y || !window.Y.M || !window.Y.M.editor_atto || !window.Y.M.editor_atto.Editor) {
          reject(new Error('Atto editor is unavailable'));
          return;
        }
        var editor = window.Y.M.editor_atto.Editor.init(config);
        $('#stream-video-text-' + videoId).addClass('stream-video-text-card');
        self.videoTextEditors[videoId] = editor;
        resolve(editor);
      };
      if (window.Y && typeof window.Y.use === 'function') {
        window.Y.use.apply(window.Y, self.attoModules.concat([startAtto]));
      } else {
        startAtto();
      }
    });
  },

  initVideoTextEditor: function(videoId, textarea) {
    var self = this;
    if (!textarea || this.videoTextEditors[videoId]) {
      return;
    }
    this.videoTextEditors[videoId] = true;
    this.ensureDraftItemId(videoId).then(function(itemid) {
      if (self.editorName === 'atto') {
        return self.initAttoVideoTextEditor(videoId, textarea, itemid);
      }
      if (self.editorName === 'tiny') {
        return self.initTinyVideoTextEditor(videoId, textarea, itemid);
      }
      return null;
    }).catch(function() {
      delete self.videoTextEditors[videoId];
    });
  },

  removeVideoTextEditor: function(videoId) {
    var editor = this.videoTextEditors[videoId];
    if (editor && typeof editor.remove === 'function') {
      editor.remove();
    } else if (editor && typeof editor.destroy === 'function') {
      editor.destroy();
    }
    delete this.videoTextEditors[videoId];
    delete this.videoTexts[videoId];
    $('#stream-video-text-' + videoId).remove();
  },

  updateVideoTextEditors: function() {
    var self = this;
    this.ensureVideoTextContainer();
    var container = $('#stream-video-text-editors');
    if (!container.length) {
      return;
    }

    var displayOrder = this.normalizeIdList(this.videoOrder);
    this.selectedIds.forEach(function(id) {
      if (displayOrder.indexOf(id) === -1) {
        displayOrder.push(id);
      }
    });

    Object.keys(this.videoTextEditors).forEach(function(videoId) {
      if (self.selectedIds.indexOf(videoId) === -1) {
        self.removeVideoTextEditor(videoId);
      }
    });
    container.children('[id^="stream-video-text-"]').each(function() {
      var videoId = self.normalizeId($(this).data('video-id'));
      if (self.selectedIds.indexOf(videoId) === -1) {
        self.removeVideoTextEditor(videoId);
      }
    });

    displayOrder.forEach(function(videoId) {
      if (self.selectedIds.indexOf(videoId) === -1) {
        return;
      }
      var card = $('#stream-video-text-' + videoId);
      var title = self.getDisplayName(videoId);
      if (!card.length) {
        var entry = self.getVideoTextEntry(videoId);
        var editorId = 'id_stream_videotext_' + videoId;
        card = $(
            '<div class="stream-video-text-card" id="stream-video-text-' + videoId + '" data-video-id="' + videoId + '">' +
            '<label class="stream-video-text-label" for="' + editorId + '"></label>' +
            '<textarea class="form-control stream-video-text-editor" id="' + editorId + '" rows="8"></textarea>' +
            '</div>'
        );
        card.find('textarea').val(entry.text || '');
        container.append(card);
        self.initVideoTextEditor(videoId, card.find('textarea').get(0));
      }
      card.find('.stream-video-text-label').text(title);
      container.append(card);
    });

    if (this.selectedIds.length > 0) {
      $('#stream-video-texts').show();
    } else {
      $('#stream-video-texts').hide();
    }
  },

  syncVideoTextsFromEditors: function() {
    var self = this;
    var payload = {};
    this.selectedIds.forEach(function(videoId) {
      var entry = self.getVideoTextEntry(videoId);
      var editor = self.videoTextEditors[videoId];
      var textarea = document.getElementById('id_stream_videotext_' + videoId);
      var card = document.getElementById('stream-video-text-' + videoId);
      var attoContent = card ? card.querySelector('.editor_atto_content') : null;
      if (editor && typeof editor.save === 'function') {
        editor.save();
      }
      if (editor && typeof editor.updateOriginal === 'function') {
        editor.updateOriginal();
      }
      if (editor && typeof editor.getContent === 'function') {
        entry.text = editor.getContent();
      } else if (editor && typeof editor.getCleanHTML === 'function') {
        entry.text = editor.getCleanHTML();
      } else if (attoContent) {
        entry.text = attoContent.innerHTML;
      } else if (textarea) {
        entry.text = textarea.value;
      }
      payload[videoId] = {
        text: entry.text || '',
        format: 1,
        itemid: entry.itemid || 0,
      };
    });
    this.videoTexts = payload;
    $('input[name=video_texts]').val(JSON.stringify(payload));
  },

  load: function() {
    var sort = $('#stream-load #stream-sort .btn.active').attr('data-name');

    // Reset pagination when loading new data
    this.currentPage = 1;
    this.selectedVideoCache = this.allVideos.filter((video) => {
      return this.selectedIds.indexOf(this.normalizeId(video.id)) > -1;
    });
    this.allVideos = this.selectedVideoCache.slice();
    this.totalVideos = 0;

    this.elements.html('<div style="text-align:center"><img height="80" src="' + this.loadingbars + '" ></div>');

    ajax.call([
      {
        methodname: 'mod_stream_video_list',
        args: {
          term: $('#stream-title-search').val(),
          courseid: $('input[name="course"]').val(),
          sort: sort,
        },
      },
    ])[0].then((response) => this.list(response, this)).catch((error) => this.failed(error, this));
  },

  failed: (error, self) => {
    self = self || this;
    str.get_string('servererror', 'moodle').then((connectionfailed) => {
      self.elements.html('<div class="alert alert-danger">' + connectionfailed + '</div>');
      self.renderVideosFromList(self.selectedVideoCache || []);
    }).catch(() => {
      self.elements.html('<div class="alert alert-danger">Error</div>');
    });
  },

  renderVideosFromList: function(videos) {
    var self = this;
    videos = videos || [];
    this.allVideos = videos.slice();
    this.totalVideos = this.allVideos.length;

    if (!this.allVideos.length) {
      str.get_string('noresults', 'mod_stream').then((noresults) => {
        this.elements.html('<div class="alert alert-info">' + noresults + '</div>');
      });
      this.updatePagination(0);
      this.updatePlaylistOrder();
      return;
    }

    this.allVideos.sort((a, b) => {
      const aSelected = this.selectedIds.indexOf(this.normalizeId(a.id)) > -1;
      const bSelected = this.selectedIds.indexOf(this.normalizeId(b.id)) > -1;
      if (aSelected && !bSelected) {
        return -1;
      }
      if (!aSelected && bSelected) {
        return 1;
      }
      return 0;
    });

    const totalPages = Math.ceil(this.totalVideos / this.itemsPerPage);
    const startIndex = (this.currentPage - 1) * this.itemsPerPage;
    const endIndex = startIndex + this.itemsPerPage;
    const videosToShow = this.allVideos.slice(startIndex, endIndex);

    this.elements.html('');

    str.get_strings([
      {key: 'views', component: 'mod_stream'},
      {key: 'before', component: 'mod_stream'},
    ]).then((string) => {
      videosToShow.forEach((video) => {
        var html =
            '<div class="col list-item-grid" data-itemid="' +
            video.id +
            '" id="video_identifier_' +
            video.id +
            '">' +
            '<span class="item"><div class="thumbnail">' +
            '<img src="' +
            (video.thumbnail || '') +
            '" class="img-fluid img-rounded">' +
            '<span class="datecreated">' +
            (video.datecreated || '') +
            '</span><span class="duration">' +
            (video.duration || '') +
            '</span></div><span class="title">' +
            (video.title || ('Video ' + video.id)) +
            '</span><span class="details">' +
            (video.views || 0) +
            ' ' +
            string[0] +
            ' <span class="bubble">●</span>' +
            ' ' +
            string[1] +
            ' ' +
            (video.elapsed || '') +
            '</span></span></div>';
        self.elements.append(html);

        if (self.selectedIds.indexOf(self.normalizeId(video.id)) > -1) {
          $('#video_identifier_' + video.id).find('.item').addClass('selected');
        }
      });

      self.mergeTitlesFromCache();
      self.updatePlaylistOrder();
      self.updatePagination(totalPages);
    }).catch((error) => self.failed(error, self));
  },

  list: (response, self) => {
    if (!response || response.status !== 'success') {
      var message = (response && response.status) ? response.status : 'error';
      self.elements.html('<div class="alert alert-danger">' + message + '</div>');
      self.renderVideosFromList(self.selectedVideoCache || []);
      return false;
    }

    var videos = Array.isArray(response.videos) ? response.videos.slice() : [];
    self.selectedVideoCache.forEach((video) => {
      if (!videos.find((v) => self.normalizeId(v.id) === self.normalizeId(video.id))) {
        videos.push(video);
      }
    });

    self.renderVideosFromList(videos);
    return true;
  },

  updatePagination: function(totalPages) {
    var paginationContainer = $('#stream-pagination');
    var self = this;

    if (totalPages <= 1) {
      paginationContainer.html('');
      return;
    }

    var startItem = (this.currentPage - 1) * this.itemsPerPage + 1;
    var endItem = Math.min(this.currentPage * this.itemsPerPage, this.totalVideos);

    str.get_strings([
      {key: 'paginationprevious', component: 'mod_stream'},
      {key: 'paginationnext', component: 'mod_stream'},
      {
        key: 'paginationsummary',
        component: 'mod_stream',
        param: {
          start: startItem,
          end: endItem,
          total: this.totalVideos,
        },
      },
      {key: 'paginationlabel', component: 'mod_stream'},
    ]).then((strings) => {
      var previousLabel = strings[0];
      var nextLabel = strings[1];
      var summaryLabel = strings[2];
      var ariaLabel = strings[3];
      var paginationHtml = '<nav aria-label="' + ariaLabel + '"><ul class="pagination justify-content-center">';

      if (self.currentPage > 1) {
        paginationHtml +=
            '<li class="page-item"><a class="page-link" href="#" data-page="' +
            (self.currentPage - 1) +
            '">' + previousLabel + '</a></li>';
      } else {
        paginationHtml += '<li class="page-item disabled"><span class="page-link">' + previousLabel + '</span></li>';
      }

      var startPage = Math.max(1, self.currentPage - 2);
      var endPage = Math.min(totalPages, self.currentPage + 2);

      if (startPage > 1) {
        paginationHtml += '<li class="page-item"><a class="page-link" href="#" data-page="1">1</a></li>';
        if (startPage > 2) {
          paginationHtml += '<li class="page-item disabled"><span class="page-link">...</span></li>';
        }
      }

      for (var i = startPage; i <= endPage; i++) {
        if (i === self.currentPage) {
          paginationHtml += '<li class="page-item active"><span class="page-link">' + i + '</span></li>';
        } else {
          paginationHtml += '<li class="page-item"><a class="page-link" href="#" data-page="' + i + '">' + i + '</a></li>';
        }
      }

      if (endPage < totalPages) {
        if (endPage < totalPages - 1) {
          paginationHtml += '<li class="page-item disabled"><span class="page-link">...</span></li>';
        }
        paginationHtml +=
            '<li class="page-item"><a class="page-link" href="#" data-page="' + totalPages + '">' + totalPages + '</a></li>';
      }

      if (self.currentPage < totalPages) {
        paginationHtml +=
            '<li class="page-item"><a class="page-link" href="#" data-page="' +
            (self.currentPage + 1) +
            '">' + nextLabel + '</a></li>';
      } else {
        paginationHtml += '<li class="page-item disabled"><span class="page-link">' + nextLabel + '</span></li>';
      }

      paginationHtml += '</ul></nav>';

      var infoHtml =
          '<div class="text-center mb-3"><small class="text-muted">' + summaryLabel + '</small></div>';

      paginationContainer.html(infoHtml + paginationHtml);
    }).catch(() => {
      paginationContainer.html('');
    });
  },

  renderCurrentPage: function() {
    this.renderVideosFromList(this.allVideos || []);
  },
}));
