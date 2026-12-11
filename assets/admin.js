jQuery(document).ready(function($) {

    // --- Export Running State, Leave Warning & Background Keep-Alive ---
    let isExportRunning = false;
    let keepAliveWorker = null;
    let keepAliveLockResolver = null;

    function setExportRunning(running) {
        isExportRunning = running;
        if (running) {
            // 1. Inline Web Worker ping prevents browser tab throttling in background
            if (!keepAliveWorker && typeof Worker !== 'undefined' && typeof Blob !== 'undefined') {
                try {
                    const blob = new Blob(['setInterval(function(){ postMessage(1); }, 15000);'], { type: 'application/javascript' });
                    keepAliveWorker = new Worker(URL.createObjectURL(blob));
                } catch (e) {}
            }
            // 2. Web Locks API prevents Chrome/Edge Memory Saver from discarding the tab
            if (!keepAliveLockResolver && navigator.locks && navigator.locks.request) {
                try {
                    navigator.locks.request('w2m_export_keepalive', function() {
                        return new Promise(function(resolve) {
                            keepAliveLockResolver = resolve;
                        });
                    }).catch(function() {});
                } catch (e) {}
            }
        } else {
            if (keepAliveWorker) {
                keepAliveWorker.terminate();
                keepAliveWorker = null;
            }
            if (keepAliveLockResolver) {
                keepAliveLockResolver();
                keepAliveLockResolver = null;
            }
        }
    }

    $(window).on('beforeunload', function(e) {
        if (isExportRunning) {
            e.preventDefault();
            e.returnValue = '';
            return '';
        }
    });

    function getMediaProgressKey(batchId, filterType, filterVal) {
        return `${batchId || 'default'}::${filterType}::${String(filterVal)}`;
    }

    function saveMediaProgress(batchId, filterType, filterVal, offset, total) {
        try {
            let map = JSON.parse(localStorage.getItem('mukhlesur_media_progress') || '{}');
            map[getMediaProgressKey(batchId, filterType, filterVal)] = { offset: offset, total: total };
            localStorage.setItem('mukhlesur_media_progress', JSON.stringify(map));
        } catch (e) {}
    }

    function getMediaProgress(batchId, filterType, filterVal) {
        try {
            let map = JSON.parse(localStorage.getItem('mukhlesur_media_progress') || '{}');
            return map[getMediaProgressKey(batchId, filterType, filterVal)] || null;
        } catch (e) {
            return null;
        }
    }

    function clearMediaProgress(batchId, filterType, filterVal) {
        try {
            let map = JSON.parse(localStorage.getItem('mukhlesur_media_progress') || '{}');
            delete map[getMediaProgressKey(batchId, filterType, filterVal)];
            localStorage.setItem('mukhlesur_media_progress', JSON.stringify(map));
        } catch (e) {}
    }

    // --- State Persistence & Modal ---
    function loadState() {
        let state = localStorage.getItem('mukhlesur_export_state');
        if (state) {
            state = JSON.parse(state);
            $('#global_img_compression').val(state.compression || 'none');
            $('#global_max_size').val(state.maxSize || '200');
            $('#global_extensions').val(state.extensions || '');
            
            // Hide modal if already saved once
            if (state.saved) {
                $('#mukhlesur-global-modal').hide();
                $('#mukhlesur-dashboard').show();
            }
            
            if (state.activeTab) {
                switchTab(state.activeTab);
            } else {
                switchTab('media');
            }
            $('#current-batch-id-display').text(state.batch_id || 'Not Set');
            if (state.batch_id) {
                $('#btn-delete-entire-batch').show();
            } else {
                $('#btn-delete-entire-batch').hide();
            }
            loadBatchHistory();
        }
    }

    function generateBatchId(comp, maxS, ext) {
        let extStr = ext ? ext.replace(/,/g, '_').replace(/[^a-zA-Z0-9_]/g, '') : 'none';
        if (!extStr) extStr = 'none';
        let date = new Date();
        let yyyy = date.getFullYear();
        let mm = String(date.getMonth() + 1).padStart(2, '0');
        let dd = String(date.getDate()).padStart(2, '0');
        let hh = String(date.getHours()).padStart(2, '0');
        let min = String(date.getMinutes()).padStart(2, '0');
        let sec = String(date.getSeconds()).padStart(2, '0');
        let rand = Math.random().toString(36).slice(2, 6);
        
        return `${comp}-${maxS}-${extStr}-${yyyy}${mm}${dd}-${hh}${min}${sec}-${rand}`;
    }

    function saveState() {
        let state = JSON.parse(localStorage.getItem('mukhlesur_export_state') || '{}');
        
        let comp = $('#global_img_compression').val();
        let maxS = $('#global_max_size').val();
        let ext = $('#global_extensions').val();
        
        let batchIdChanged = false;
        
        if (window.mukhlesurForceNewBatch || !state.batch_id || state.compression !== comp || state.maxSize !== maxS || state.extensions !== ext) {
            state.batch_id = generateBatchId(comp || 'none', maxS || '200', ext || '');
            batchIdChanged = true;
            window.mukhlesurForceNewBatch = false;
        }
        
        state.compression = comp;
        state.maxSize = maxS;
        state.extensions = ext;
        state.saved = true;
        state.activeTab = $('.nav-tab-active').data('tab');
        
        localStorage.setItem('mukhlesur_export_state', JSON.stringify(state));
        $('#current-batch-id-display').text(state.batch_id);
        if (state.batch_id) {
            $('#btn-delete-entire-batch').show();
        }
        
        return batchIdChanged;
    }

    loadState();

    $('#btn-save-global-settings').on('click', function() {
        let isNewBatch = saveState();
        $('#mukhlesur-global-modal').fadeOut();
        $('#mukhlesur-dashboard').fadeIn();
        
        if (isNewBatch) {
            $('.status').text('Ready');
            $('.progress-bar').css('width', '0%');
            $('#count-posts').text('0 / 0');
            $('#progress-combined-container').hide();
            $('#download-area-combined').empty();
            $('[id^="download-area-media"]').remove();
            $('#btn-export-combined').show().prop('disabled', false).text('🚀 Start Export & Compress');
            loadBatchHistory();
        }
        
        checkExistingZips();
        loadMediaList(); // Initial load if media tab is active or default
        initManifest(); // Initialize manifest on server
    });
    
    function initManifest() {
        let state = JSON.parse(localStorage.getItem('mukhlesur_export_state') || '{}');
        if (!state.batch_id) return;
        $.post(mukhlesur_ajax.ajax_url, {
            action: 'mukhlesur_init_manifest',
            nonce: mukhlesur_ajax.nonce,
            batch_id: state.batch_id,
            config: JSON.stringify(state)
        });
    }

    function loadBatchHistory() {
        $.post(mukhlesur_ajax.ajax_url, {
            action: 'mukhlesur_get_batch_history',
            nonce: mukhlesur_ajax.nonce
        }, function(response) {
            if (response.success && response.data.length > 0) {
                let historySelect = $('#mukhlesur-batch-history');
                historySelect.empty();
                historySelect.append($('<option>').val('').text('-- Load Previous Batch --'));
                response.data.forEach(function(batch) {
                    let $opt = $('<option>').val(batch.id).text(`${batch.id} (${batch.date})`);
                    historySelect.append($opt);
                });
            }
        });
    }

    $('#btn-load-batch').on('click', function() {
        let batchId = $('#mukhlesur-batch-history').val();
        if (batchId) {
            let state = JSON.parse(localStorage.getItem('mukhlesur_export_state') || '{}');
            state.batch_id = batchId;
            // Parse config from batch ID roughly if needed, or fetch from manifest
            let parts = batchId.split('-');
            if (parts.length >= 3) {
                state.compression = parts[0];
                state.maxSize = parts[1];
                state.extensions = parts[2] !== 'none' ? parts[2].replace(/_/g, ',') : '';
                $('#global_img_compression').val(state.compression);
                $('#global_max_size').val(state.maxSize);
                $('#global_extensions').val(state.extensions);
            }
            localStorage.setItem('mukhlesur_export_state', JSON.stringify(state));
            $('#current-batch-id-display').text(batchId);
            $('#btn-delete-entire-batch').show();
            
            // Reset UI states
            $('.status').text('Ready');
            $('.progress-bar').css('width', '0%');
            $('#download-area-combined').empty();
            $('[id^="download-area-media"]').remove();
            
            checkExistingZips();
            if ($('.nav-tab-active').data('tab') === 'media') {
                loadMediaList();
            }
        }
    });

    $('#btn-create-new-batch').on('click', function() {
        window.mukhlesurForceNewBatch = true;
        $('#mukhlesur-dashboard').fadeOut(function() {
            $('#mukhlesur-global-modal').fadeIn();
        });
    });

    $('#btn-delete-entire-batch').on('click', function() {
        let state = JSON.parse(localStorage.getItem('mukhlesur_export_state') || '{}');
        if (!state.batch_id) return;
        
        if (!confirm("⚠️ Warning: You are about to permanently delete this ENTIRE batch and its history from the server.\n\nThis action cannot be undone.\n\nAre you absolutely sure?")) {
            return;
        }
        
        let btn = $(this);
        btn.prop('disabled', true).text('Deleting...');
        
        $.post(mukhlesur_ajax.ajax_url, {
            action: 'mukhlesur_delete_entire_batch',
            nonce: mukhlesur_ajax.nonce,
            batch_id: state.batch_id
        }, function(response) {
            if (response.success) {
                state.batch_id = null;
                localStorage.setItem('mukhlesur_export_state', JSON.stringify(state));
                $('#current-batch-id-display').text('Not Set');
                btn.hide().prop('disabled', false).text('Delete Entire Batch 🗑️');
                
                // Reset UI completely
                $('.status').text('Ready');
                $('.progress-bar').css('width', '0%');
                $('#count-posts').text('0 / 0');
                $('#progress-combined-container').hide();
                $('#download-area-combined').empty();
                $('[id^="download-area-media"]').remove();
                $('#btn-export-combined').show().prop('disabled', false).text('🚀 Start Export & Compress');
                
                loadBatchHistory();
                if ($('.nav-tab-active').data('tab') === 'media') {
                    loadMediaList();
                }
            } else {
                alert('Failed to delete batch: ' + response.data);
                btn.prop('disabled', false).text('Delete Entire Batch 🗑️');
            }
        });
    });
    
    function checkExistingZips() {
        let state = JSON.parse(localStorage.getItem('mukhlesur_export_state') || '{}');
        if (!state.batch_id) return;
        
        $.post(mukhlesur_ajax.ajax_url, {
            action: 'mukhlesur_check_existing_zips',
            nonce: mukhlesur_ajax.nonce,
            batch_id: state.batch_id
        }, function(response) {
            if (response.success) {
                let data = response.data;
                let html = '';
                
                // Update Combined UI
                let dbZipped = data.db && data.db.is_zipped;
                let postsZipped = data.posts && data.posts.is_zipped;
                
                if (dbZipped || postsZipped) {
                    $('#progress-combined-container').show();
                    
                    if (dbZipped && postsZipped) {
                        $('#btn-export-combined').hide();
                        $('#status-combined').text('Data Zipped ✅').css('color', '#00a32a');
                    } else {
                        $('#btn-export-combined').show().prop('disabled', false).text('🚀 Re-run Export & Compress');
                        $('#status-combined').text('Partially Zipped ⚠️').css('color', '#dba617');
                    }
                    
                    let $dlArea = $('#download-area-combined').empty();
                    if (data.posts && data.posts.is_zipped) {
                        $('#progress-posts').css('width', '100%');
                        $('#count-posts').text('Done');
                        
                        data.posts.zip_urls.forEach(function(zItem, index) {
                            let partText = data.posts.zip_urls.length > 1 ? ' Part ' + (index+1) : '';
                            $dlArea.append($('<a>', {
                                href: zItem.url,
                                'class': 'button button-primary btn-download-zip',
                                'data-folder': 'posts',
                                target: '_blank',
                                style: 'margin-right: 5px; background: #2271b1; color: white;'
                            }).text('Download Post JSON (R2)' + partText + ' 📦'));
                        });
                        $dlArea.append($('<button>', {
                            'class': 'button btn-delete-zip',
                            'data-folder': 'posts',
                            style: 'color: #d63638; border-color: #d63638; margin-right: 15px;'
                        }).text('Delete 🗑️'));
                    }
                    
                    if (data.db && data.db.is_zipped) {
                        data.db.zip_urls.forEach(function(zItem, index) {
                            let partText = data.db.zip_urls.length > 1 ? ' Part ' + (index+1) : '';
                            $dlArea.append($('<a>', {
                                href: zItem.url,
                                'class': 'button button-primary btn-download-zip',
                                'data-folder': 'db',
                                target: '_blank',
                                style: 'margin-right: 5px; background: #00a32a; border-color: #008a23; color: white;'
                            }).text('Download Database (D1)' + partText + ' 📦'));
                        });
                        $dlArea.append($('<button>', {
                            'class': 'button btn-delete-zip',
                            'data-folder': 'db',
                            style: 'color: #d63638; border-color: #d63638;'
                        }).text('Delete 🗑️'));
                    }
                } else {
                    // Reset UI if nothing is zipped
                    $('#download-area-combined').empty();
                    $('#progress-combined-container').hide();
                    $('#btn-export-combined').show().prop('disabled', false).text('🚀 Start Export & Compress');
                    $('#status-combined').text('Ready').css('color', 'black');
                    $('#progress-posts').css('width', '0%');
                    $('#count-posts').text('0 / 0');
                    $('#progress-title').text('Task Progress:');
                }
            }
        });
    }

    function renderDownloadButtons(containerId, parentElement, zipUrls, targetFolder) {
        let html = '<div id="' + containerId + '" style="display:flex; align-items:center;">';
        zipUrls.forEach(function(item, index) {
            let partText = zipUrls.length > 1 ? ' Part ' + (index+1) : '';
            html += '<a href="' + item.url + '" class="button button-primary" style="margin-right: 5px; background: #00a32a; border-color: #008a23; color: white; box-shadow: 0 2px 4px rgba(0,163,42,0.2);">Download' + partText + ' 📦</a>';
        });
        if(targetFolder) {
            html += `<button class="button btn-delete-zip" data-folder="${targetFolder}" style="color: #d63638; border-color: #d63638; margin-left:10px;">Delete 🗑️</button>`;
        }
        html += '</div>';
        
        if ($('#' + containerId).length === 0) {
            parentElement.append(html);
        } else {
            $('#' + containerId).replaceWith(html);
        }
    }

    // --- Tab Switching ---
    function switchTab(tabId) {
        $('.nav-tab').removeClass('nav-tab-active');
        $('[data-tab="' + tabId + '"]').addClass('nav-tab-active');
        
        $('.mukhlesur-tab-content').hide();
        $('#tab-' + tabId).show();
        saveState();

        if (tabId === 'media') {
            loadMediaList();
        } else {
            checkExistingZips();
        }
    }

    $('.nav-tab').on('click', function(e) {
        e.preventDefault();
        let tabId = $(this).data('tab');
        switchTab(tabId);
    });

    // --- UI Interactions (DB & Posts) ---
    $('#posts_export_mode').on('change', function() {
        if ($(this).val() === 'date_range') {
            $('#posts_date_range_row').show();
        } else {
            $('#posts_date_range_row').hide();
        }
    });

    $('#db_time_range').on('change', function() {
        if ($(this).val() === 'custom') {
            $('#db_date_picker_row').show();
        } else {
            $('#db_date_picker_row').hide();
        }
    });

    // --- DB Optimization ---
    $('#btn-optimize-db').on('click', function(e) {
        e.preventDefault();
        if (confirm("WARNING: Adding an index on large sites might lock the wp_posts table for a few minutes. It's recommended to do this during low-traffic hours.\n\nDo you want to proceed?")) {
            let btn = $(this);
            let status = $('#optimize-db-status');
            
            btn.prop('disabled', true).text('Optimizing...');
            status.text('Adding index, please wait...').css('color', '#f0b849');
            
            $.post(mukhlesur_ajax.ajax_url, {
                action: 'mukhlesur_optimize_db',
                nonce: mukhlesur_ajax.nonce
            }, function(response) {
                if (response.success) {
                    btn.text('Optimized ✅');
                    status.text('Index added successfully!').css('color', '#00a32a');
                } else {
                    btn.prop('disabled', false).text('Optimize Database (Add Index)');
                    status.text('Error: ' + response.data).css('color', 'red');
                }
            }).fail(function() {
                btn.prop('disabled', false).text('Optimize Database (Add Index)');
                status.text('Server Error or Timeout. Check phpMyAdmin.').css('color', 'red');
            });
        }
    });

    // --- Media Tab AJAX Logic ---
    $('#media_filter').on('change', function() {
        loadMediaList();
    });

    function loadMediaList() {
        let filter = $('#media_filter').val();
        $('#media-list-container').html('<p style="font-weight:bold; color:#2271b1;"><span class="spinner is-active" style="float:none; margin-right:5px;"></span> Scanning database... please wait (this might take a few seconds on large sites).</p>');
        
        let state = JSON.parse(localStorage.getItem('mukhlesur_export_state') || '{}');

        $.post(mukhlesur_ajax.ajax_url, {
            action: 'mukhlesur_get_media_stats',
            nonce: mukhlesur_ajax.nonce,
            filter: filter,
            extensions: state.extensions,
            batch_id: state.batch_id
        }, function(response) {
            if (response.success) {
                renderMediaList(response.data, filter);
            } else {
                $('#media-list-container').html('<p style="color:red;">Error loading media stats: ' + response.data + '</p>');
            }
        });
    }

    function renderMediaList(data, filter) {
        let html = '';
        if (data.length === 0) {
            $('#media-list-container').html('<p>No media found.</p>');
            return;
        }

        data.forEach(function(item) {
            let state = JSON.parse(localStorage.getItem('mukhlesur_export_state') || '{}');
            let savedProg = !item.is_zipped ? getMediaProgress(state.batch_id, filter, item.value) : null;
            let hasResume = savedProg && savedProg.offset > 0 && savedProg.offset < item.count;

            html += '<div class="media-list-item">';
            
            // Left Column
            html += '<div class="media-list-item-left">';
            html += '<div class="media-list-item-title">';
            if (filter === 'all') {
                html += '<span class="title">All Media</span>';
            } else if (filter === 'year') {
                html += '<span class="title">Year ' + item.label + '</span>';
            } else {
                html += '<span class="title">' + item.label + '</span> <span class="year-tag">' + item.year + '</span>';
            }
            html += '<span class="count">(' + item.count + ' files)</span>';
            html += '</div>';
            
            // Secondary Status Text
            if (item.is_zipped) {
                html += '<div class="media-status-text" id="media-prog-text-' + item.value + '" style="display:block; color:#00a32a;">' + item.count + ' / ' + item.count + ' | Media Zipped ✅</div>';
            } else if (hasResume) {
                html += '<div class="media-status-text" id="media-prog-text-' + item.value + '" style="display:block; color:#dba617;">' + savedProg.offset + ' / ' + item.count + ' | Paused (Ready to Resume)</div>';
            } else {
                html += '<div class="media-status-text" id="media-prog-text-' + item.value + '">0 / ' + item.count + ' | Processing...</div>';
            }
            html += '</div>';
            
            // Right Column
            html += '<div class="media-list-item-right">';
            html += '<div class="media-action-btn">';
            if (item.is_zipped) {
                let itemValStr = String(item.value);
                html += `<div id="download-area-media-${itemValStr.replace(/[^a-zA-Z0-9]/g, '-')}" style="display:flex; align-items:center;">`;
                let targetF = 'media/' + itemValStr.replace(/-/g, '/');
                if (filter === 'all') targetF = 'media';
                
                item.zip_urls.forEach(function(zItem, index) {
                    let partText = item.zip_urls.length > 1 ? ' Part ' + (index+1) : '';
                    html += '<a href="' + zItem.url + '" class="button button-primary btn-download-zip" data-folder="' + targetF + '" style="margin-right: 5px; background: #00a32a; border-color: #008a23; color: white; box-shadow: 0 2px 4px rgba(0,163,42,0.2);" target="_blank">Download' + partText + ' 📦</a>';
                });
                
                html += `<button class="button btn-delete-zip" data-folder="${targetF}" style="color: #d63638; border-color: #d63638; margin-left:10px;">Delete 🗑️</button>`;
                html += '</div>';
            } else if (hasResume) {
                html += '<button class="button button-primary btn-compress-download" data-filter="' + filter + '" data-val="' + item.value + '" data-resume-offset="' + savedProg.offset + '">Resume Media (' + savedProg.offset + '/' + item.count + ') ⟳</button>';
            } else {
                html += '<button class="button button-primary btn-compress-download" data-filter="' + filter + '" data-val="' + item.value + '">Compress Media</button>';
            }
            html += '</div>';
            html += '</div>';
            
            // Modern Bottom Progress Line
            let progWidth = item.is_zipped ? '100%' : (hasResume && item.count > 0 ? ((savedProg.offset / item.count) * 100) + '%' : '0%');
            html += '<div class="media-bottom-progress" id="media-prog-bar-' + item.value + '" style="width: ' + progWidth + ';"></div>';
            
            html += '</div>';
        });

        $('#media-list-container').html(html);

        // Bind click events
        $('.btn-compress-download').on('click', function() {
            let btn = $(this);
            let filterType = btn.data('filter');
            let filterVal = String(btn.attr('data-val') || '');
            let retryZipFolder = btn.attr('data-retry-zip');
            if (retryZipFolder) {
                setExportRunning(true);
                btn.prop('disabled', true).text('Zipping...');
                let progText = $('#media-prog-text-' + filterVal);
                progText.text(progText.text().split('|')[0] + '| Zipping...').css('color', '#f0b849');
                generateZipForSection(retryZipFolder, progText, btn, 'Media');
                return;
            }
            let resumeOffset = parseInt(btn.attr('data-resume-offset') || '0', 10) || 0;
            startMediaProcess(btn, filterType, filterVal, resumeOffset);
        });
    }

    function startMediaProcess(btn, filterType, filterVal, startOffset = 0) {
        btn.prop('disabled', true).text('Processing...');
        setExportRunning(true);
        
        let progText = $('#media-prog-text-' + filterVal);
        progText.show();
        
        let state = JSON.parse(localStorage.getItem('mukhlesur_export_state') || '{}');
        let config = {
            batch_id: state.batch_id,
            compression: state.compression || 'none',
            maxSize: parseInt(state.maxSize) || 200,
            extensions: state.extensions || '',
            filterType: filterType,
            filterVal: filterVal
        };

        doMediaChunk(startOffset, config, btn, filterVal);
    }

    function ajaxPostWithRetry(payload, onSuccess, onFinalFail, onRetry, maxRetries = 3, attempt = 0) {
        $.post(mukhlesur_ajax.ajax_url, payload, onSuccess).fail(function(jqXHR, textStatus, errorThrown) {
            let status = jqXHR ? (jqXHR.status || 0) : 0;
            let isTransient = (status === 0 || status === 429 || status >= 500);
            if (isTransient && attempt < maxRetries) {
                let nextAttempt = attempt + 1;
                if (typeof onRetry === 'function') {
                    onRetry(nextAttempt, maxRetries, status);
                }
                setTimeout(function() {
                    ajaxPostWithRetry(payload, onSuccess, onFinalFail, onRetry, maxRetries, nextAttempt);
                }, 3000);
            } else {
                onFinalFail(jqXHR, textStatus, errorThrown);
            }
        });
    }

    function doMediaChunk(offset, config, btn, progId) {
        let payload = {
            action: 'mukhlesur_process_media',
            nonce: mukhlesur_ajax.nonce,
            batch_id: config.batch_id,
            offset: offset,
            compression: config.compression,
            maxSize: config.maxSize,
            extensions: config.extensions,
            filterType: config.filterType,
            filterVal: config.filterVal
        };
        ajaxPostWithRetry(payload, function(response) {
            if (response.success) {
                let data = response.data;
                config.skipped = (config.skipped || 0) + (parseInt(data.skipped, 10) || 0);
                let skippedNote = config.skipped > 0 ? ' | ' + config.skipped + ' skipped' : '';
                
                $('#media-prog-text-' + progId).text(data.processed + ' / ' + data.total + skippedNote + ' | Processing...').css('color', '#2271b1');
                
                let percent = 0;
                if (data.total > 0) percent = (data.processed / data.total) * 100;
                $('#media-prog-bar-' + progId).css('width', percent + '%');

                if (!data.is_done) {
                    saveMediaProgress(config.batch_id, config.filterType, config.filterVal, data.processed, data.total);
                    doMediaChunk(data.processed, config, btn, progId);
                } else {
                    clearMediaProgress(config.batch_id, config.filterType, config.filterVal);
                    if (config.skipped > 0) {
                        alert('Note: ' + config.skipped + ' media file(s) were missing, unreadable or outside the uploads folder and were NOT exported.');
                    }
                    $('#media-prog-text-' + progId).text(data.total + ' / ' + data.total + ' | Zipping...').css('color', '#f0b849');
                    // Automatically generate zip for this specific media folder
                    let filterValStr = String(config.filterVal || '');
                    let targetFolder = 'media/' + filterValStr.replace(/-/g, '/');
                    if (config.filterType === 'all') targetFolder = 'media';
                    generateZipForSection(targetFolder, $('#media-prog-text-' + progId), btn, 'Media');
                }
            } else {
                setExportRunning(false);
                alert('Media Error: ' + response.data);
                btn.prop('disabled', false).text('Compress Media');
                reportFailure(config.batch_id, (config.filterType === 'all' ? 'media' : 'media/' + String(config.filterVal || '').replace(/-/g, '/')), response.data);
            }
        }, function(jqXHR, textStatus, errorThrown) {
            setExportRunning(false);
            alert('Media Server Error');
            btn.prop('disabled', false).text('Resume Media ⟳');
            reportFailure(config.batch_id, (config.filterType === 'all' ? 'media' : 'media/' + String(config.filterVal || '').replace(/-/g, '/')), textStatus + ': ' + errorThrown);
        }, function(attempt, maxRetries, status) {
            let prefix = $('#media-prog-text-' + progId).text().split('|')[0];
            $('#media-prog-text-' + progId).text(prefix + '| Temporary error (' + status + '), retrying (' + attempt + '/' + maxRetries + ')...').css('color', '#dba617');
        });
    }

    // --- Step 2: Combined Posts & Database Export ---
    $('#btn-export-combined').on('click', function() {
        let btn = $(this);
        let tables = [];
        $('input[name="export_tables[]"]:checked').each(function() {
            tables.push($(this).val());
        });
        
        if (tables.length === 0) {
            alert("Please select at least one item to export.");
            return;
        }
        
        let state = JSON.parse(localStorage.getItem('mukhlesur_export_state') || '{}');
        if (!state.batch_id) {
            alert("Please create or load a batch first.");
            $('#btn-create-new-batch').trigger('click');
            return;
        }

        btn.prop('disabled', true).text('Processing...');
        setExportRunning(true);
        $('#progress-combined-container').show();
        $('#status-combined').text('Starting...').css('color', 'black');

        let config = {
            batch_id: state.batch_id,
            mode: $('#db_time_range').val(), // 'all' or 'custom'
            startDate: $('#db_start_date').val(),
            endDate: $('#db_end_date').val(),
            tables: tables,
            extensions: state.extensions,
            batchSize: 25 // Safe batch size for posts on low-end shared hosting
        };

        let needsMediaMap = tables.includes('posts') || tables.includes('media');
        let runCombinedExport = function() {
            // Workflow: Posts -> DB -> Zips
            let processPosts = tables.includes('posts');
            
            if (processPosts) {
                $('#status-combined').text('Step 1/3: Converting Posts to TipTap JSON & Meta...');
                startPostsChunking(0, config, btn, function() {
                    // Done posts, now check DB
                    doDbExportAndZip(config, btn);
                });
            } else {
                $('#status-combined').text('Step 1/2: Preparing Database...');
                doDbExportAndZip(config, btn);
            }
        };

        if (needsMediaMap) {
            $.post(mukhlesur_ajax.ajax_url, {
                action: 'mukhlesur_check_media_map',
                nonce: mukhlesur_ajax.nonce,
                batch_id: state.batch_id
            }, function(res) {
                if (res.success && res.data && !res.data.has_media_map) {
                    if (!confirm("⚠️ Media Files have not been compressed/processed for this batch yet.\n\nIf you continue now, image URLs in Posts and Media Meta will remain as original WordPress URLs instead of WebP/AVIF paths.\n\nDo you want to continue anyway?")) {
                        setExportRunning(false);
                        btn.prop('disabled', false).text('🚀 Start Export & Compress');
                        $('#progress-combined-container').hide();
                        return;
                    }
                }
                runCombinedExport();
            }).fail(function() {
                runCombinedExport();
            });
        } else {
            runCombinedExport();
        }
    });

    function startPostsChunking(offset, config, btn, onComplete) {
        let payload = {
            action: 'mukhlesur_process_posts',
            nonce: mukhlesur_ajax.nonce,
            batch_id: config.batch_id,
            offset: offset,
            limit: config.batchSize,
            mode: config.mode,
            startDate: config.startDate,
            endDate: config.endDate
        };
        ajaxPostWithRetry(payload, function(response) {
            if(response.success) {
                let data = response.data;
                $('#progress-title').text('Posts Progress:');
                $('#count-posts').text(data.processed + ' / ' + data.total);
                
                let percent = 0;
                if(data.total > 0) percent = (data.processed / data.total) * 100;
                $('#progress-posts').css({'width': percent + '%', 'background': '#f0b849'}); // Yellow for Posts

                if (!data.is_done) {
                    startPostsChunking(data.processed, config, btn, onComplete);
                } else {
                    onComplete();
                }
            } else {
                setExportRunning(false);
                alert('Posts Error: ' + response.data);
                btn.prop('disabled', false).text('🚀 Start Export & Compress');
                reportFailure(config.batch_id, 'posts', response.data);
            }
        }, function(jqXHR, textStatus, errorThrown) {
            setExportRunning(false);
            alert('Posts Server Error');
            btn.prop('disabled', false).text('🚀 Start Export & Compress');
            reportFailure(config.batch_id, 'posts', textStatus + ': ' + errorThrown);
        }, function(attempt, maxRetries, status) {
            $('#status-combined').text('Temporary server error (' + status + '), retrying Posts (' + attempt + '/' + maxRetries + ')...').css('color', '#dba617');
        });
    }

    function doDbExportAndZip(config, btn) {
        let dbTables = config.tables.filter(t => t !== 'posts');
        
        if (dbTables.length > 0) {
            exportDbChunked(dbTables, config, btn, 0, 0);
        } else {
            zipCombinedFolders(config, btn);
        }
    }

    function exportDbChunked(dbTables, config, btn, currentTableIndex, offset) {
        if (currentTableIndex >= dbTables.length) {
            zipCombinedFolders(config, btn);
            return;
        }

        let currentTable = dbTables[currentTableIndex];
        
        let statusText = `Step 2/3: Exporting Core Database (${currentTable})`;
        $('#status-combined').text(statusText);

        let payload = {
            action: 'mukhlesur_export_db',
            nonce: mukhlesur_ajax.nonce,
            batch_id: config.batch_id,
            mode: config.mode,
            startDate: config.startDate,
            endDate: config.endDate,
            current_table: currentTable,
            offset: offset,
            extensions: config.extensions
        };
        ajaxPostWithRetry(payload, function(response) {
            if (response.success) {
                let data = response.data;
                
                // Progress feedback per table
                let percent = 0;
                let processed = data.processed || 0;
                let total = data.total || 0;
                if (total > 0) percent = (processed / total) * 100;
                
                $('#status-combined').text(`Step 2/3: Exporting Core Database...`);
                $('#progress-title').text(`Database Progress (${currentTable}):`);
                $('#count-posts').text(`${processed} / ${total}`);
                $('#progress-posts').css({'width': percent + '%', 'background': '#00a32a'}); // Green for DB
                
                if (!data.is_done) {
                    // Continue with next offset for the same table
                    exportDbChunked(dbTables, config, btn, currentTableIndex, data.next_offset);
                } else {
                    // Move to the next table
                    exportDbChunked(dbTables, config, btn, currentTableIndex + 1, 0);
                }
            } else {
                setExportRunning(false);
                alert('DB Error: ' + response.data);
                btn.prop('disabled', false).text('🚀 Start Export & Compress');
                reportFailure(config.batch_id, 'db', response.data);
            }
        }, function(jqXHR, textStatus, errorThrown) {
            setExportRunning(false);
            alert('DB Server Error');
            btn.prop('disabled', false).text('🚀 Start Export & Compress');
            reportFailure(config.batch_id, 'db', textStatus + ': ' + errorThrown);
        }, function(attempt, maxRetries, status) {
            $('#status-combined').text('Temporary server error (' + status + '), retrying DB (' + attempt + '/' + maxRetries + ')...').css('color', '#dba617');
        });
    }
    
    function generateZipChunked(targetFolder, config, state, deferred, htmlRef, offset = 0, partNum = 1, currentRawSize = 0) {
        let payload = {
            action: 'mukhlesur_generate_zip',
            nonce: mukhlesur_ajax.nonce,
            batch_id: config.batch_id,
            maxSize: parseInt(state.maxSize) || 200,
            target_folder: targetFolder,
            offset: offset,
            part_num: partNum,
            current_raw_size: currentRawSize
        };
        ajaxPostWithRetry(payload, function(res) {
            if (res.success) {
                if (!res.data.is_done) {
                    if (targetFolder === 'db' || targetFolder === 'posts') {
                        $('#status-combined').text(`Zipping ${targetFolder}... (Large exports may slow down slightly, this is normal)`).css('color', '#f0b849');
                        $('#progress-title').text(`Zipping Progress (${targetFolder}):`);
                        $('#count-posts').text(`${res.data.offset} files added`);
                        $('#progress-posts').css({'width': '100%', 'background': '#2271b1'}); // Blue for Zipping
                    }
                    
                    generateZipChunked(targetFolder, config, state, deferred, htmlRef, res.data.offset, res.data.part_num, res.data.current_raw_size);
                } else {
                    if (res.data.zip_urls && res.data.zip_urls.length > 0) {
                        res.data.zip_urls.forEach(function(zItem, index) {
                            let partText = res.data.zip_urls.length > 1 ? ' Part ' + (index+1) : '';
                            let color = targetFolder === 'posts' ? '#2271b1' : '#00a32a';
                            let label = 'Download';
                            if (targetFolder === 'posts') label = 'Post JSON (R2)';
                            else if (targetFolder === 'db') label = 'Database (D1)';
                            else label = 'Media 📦';
                            htmlRef.val += `<a href="${zItem.url}" class="button button-primary btn-download-zip" data-folder="${targetFolder}" style="margin-right: 5px; background: ${color}; color: white;" target="_blank">${label}${partText} 📦</a>`;
                        });
                        htmlRef.val += `<button class="button btn-delete-zip" data-folder="${targetFolder}" style="color: #d63638; border-color: #d63638; margin-right: 15px;">Delete 🗑️</button>`;
                    }
                    deferred.resolve();
                }
            } else {
                let errMsg = (res && res.data) ? res.data : 'ZIP Generation returned false';
                reportFailure(config.batch_id, targetFolder, errMsg);
                deferred.reject(errMsg);
            }
        }, function(jqXHR, textStatus, errorThrown) {
            let errMsg = 'HTTP ' + (jqXHR.status || 0) + ' (' + (errorThrown || textStatus || 'Server Timeout') + ')';
            reportFailure(config.batch_id, targetFolder, 'ZIP Gen Server Error: ' + errMsg);
            deferred.reject(errMsg);
        }, function(attempt, maxRetries, status) {
            if (targetFolder === 'db' || targetFolder === 'posts') {
                $('#status-combined').text('Temporary error (' + status + '), retrying ZIP (' + attempt + '/' + maxRetries + ')...').css('color', '#dba617');
            }
        });
        return deferred.promise();
    }
    
    function zipCombinedFolders(config, btn) {
        $('#status-combined').text('Final Step: Zipping everything...').css('color', '#f0b849');
        let state = JSON.parse(localStorage.getItem('mukhlesur_export_state') || '{}');
        let processPosts = config.tables.includes('posts');
        let dbTables = config.tables.filter(t => t !== 'posts');
        let htmlRef = { val: '' };
        
        let requests = [];
        
        // Process DB first, then Posts sequentially to prevent high I/O spikes
        let processSequence = $.Deferred().resolve();
        
        if (dbTables.length > 0) {
            processSequence = processSequence.then(function() {
                let def = $.Deferred();
                generateZipChunked('db', config, state, def, htmlRef);
                return def.promise();
            });
        }
        
        if (processPosts) {
            processSequence = processSequence.then(function() {
                let def = $.Deferred();
                generateZipChunked('posts', config, state, def, htmlRef);
                return def.promise();
            });
        }
        
        processSequence.done(function() {
            setExportRunning(false);
            if (!htmlRef.val) {
                btn.prop('disabled', false).text('🚀 Start Export & Compress');
                $('#status-combined').text('No matching records found to export ⚠️').css('color', '#dba617');
                $('#download-area-combined').empty();
                return;
            }
            btn.hide();
            $('#status-combined').text('Data Zipped ✅').css('color', '#00a32a');
            $('#download-area-combined').html(htmlRef.val);
        }).fail(function() {
            setExportRunning(false);
            alert('ZIP Error occurred');
            btn.prop('disabled', false).text('🚀 Start Export & Compress');
            $('#status-combined').text('Zipping Failed ❌').css('color', 'red');
        });
    }

    // --- Shared Function: Generate ZIP for a Specific Section ---
    function generateZipForSection(targetFolder, containerElement, btnElement, sectionName) {
        let state = JSON.parse(localStorage.getItem('mukhlesur_export_state') || '{}');
        let config = { batch_id: state.batch_id };
        let htmlRef = { val: '' };
        let def = $.Deferred();
        
        generateZipChunked(targetFolder, config, state, def, htmlRef).done(function() {
            setExportRunning(false);
            btnElement.text('Ready ✅').hide();
            
            let downloadAreaId = 'download-area-' + targetFolder.replace(/[^a-zA-Z0-9]/g, '-');
            if (containerElement && containerElement.length) {
                if (containerElement.hasClass('media-status-text')) {
                    let text = containerElement.text().split('|')[0] + '| ' + sectionName + ' Zipped ✅';
                    containerElement.text(text).css('color', '#00a32a');
                } else {
                    containerElement.find('.status').text(sectionName + ' Zipped ✅').css('color', '#00a32a');
                }
            }
            
            let html = '<div id="' + downloadAreaId + '" style="display:flex; align-items:center;">';
            html += htmlRef.val;
            html += '</div>';
            
            if (btnElement && btnElement.parent()) {
                btnElement.parent().html(html);
            } else {
                $('#' + downloadAreaId).remove();
                containerElement.append(html);
            }
        }).fail(function(errMsg) {
            setExportRunning(false);
            alert('ZIP Error for ' + sectionName + (errMsg ? ': ' + errMsg : ''));
            btnElement.attr('data-retry-zip', targetFolder).prop('disabled', false).text('Retry ' + sectionName);
            if (containerElement && containerElement.length) {
                if (containerElement.hasClass('media-status-text')) {
                    let prefixText = containerElement.text().split('|')[0];
                    containerElement.text(prefixText + '| Zipping Failed ❌').css('color', 'red');
                } else {
                    containerElement.find('.status').text('Zipping Failed ❌').css('color', 'red');
                }
            }
        });
    }
    
    // --- Delete Zip Handler ---
    $(document).on('click', '.btn-delete-zip', function(e) {
        e.preventDefault();
        let targetFolder = $(this).data('folder');
        
        if (!confirm("This will only delete the export staging copy — your WordPress media and database will remain unchanged.\n\nAre you sure?")) {
            return;
        }
        
        let state = JSON.parse(localStorage.getItem('mukhlesur_export_state') || '{}');
        let btn = $(this);
        btn.prop('disabled', true).text('Deleting...');
        
        $.post(mukhlesur_ajax.ajax_url, {
            action: 'mukhlesur_delete_zip',
            nonce: mukhlesur_ajax.nonce,
            batch_id: state.batch_id,
            target_folder: targetFolder
        }, function(response) {
            if (response.success) {
                // UI Refresh
                if (targetFolder === 'db' || targetFolder === 'posts') {
                    checkExistingZips();
                } else {
                    loadMediaList();
                }
            } else {
                alert('Delete Error: ' + response.data);
                btn.prop('disabled', false).text('Delete 🗑️');
            }
        });
    });

    // --- State Machine Helpers ---
    function reportFailure(batch_id, item_key, error_msg) {
        if (!batch_id || !item_key) return;
        $.post(mukhlesur_ajax.ajax_url, {
            action: 'mukhlesur_report_failure',
            nonce: mukhlesur_ajax.nonce,
            batch_id: batch_id,
            item_key: item_key,
            error_msg: error_msg
        });
    }

    $(document).on('click', '.btn-download-zip', function() {
        let targetFolder = $(this).data('folder');
        let state = JSON.parse(localStorage.getItem('mukhlesur_export_state') || '{}');
        if (state.batch_id && targetFolder) {
            $.post(mukhlesur_ajax.ajax_url, {
                action: 'mukhlesur_mark_downloaded',
                nonce: mukhlesur_ajax.nonce,
                batch_id: state.batch_id,
                item_key: targetFolder
            });
        }
    });

    // Manual Clean All Staging Files
    $('#btn-clean-staging').on('click', function() {
        if (!confirm('Are you sure you want to delete ALL staging export folders and ZIP archives on this server?')) return;
        let btn = $(this);
        btn.prop('disabled', true).text('Cleaning...');
        $.post(mukhlesur_ajax.ajax_url, {
            action: 'mukhlesur_clean_all_staging',
            nonce: mukhlesur_ajax.nonce
        }, function(res) {
            btn.prop('disabled', false).text('Clean Staging Files 🧹');
            if (res.success) {
                localStorage.removeItem('mukhlesur_export_state');
                localStorage.removeItem('mukhlesur_media_progress');
                alert('Staging files cleaned! (' + (res.data?.deleted_files || 0) + ' files removed)');
                location.reload();
            } else {
                alert('Cleanup failed.');
            }
        }).fail(function() {
            btn.prop('disabled', false).text('Clean Staging Files 🧹');
            alert('Server error while cleaning staging files.');
        });
    });

});
