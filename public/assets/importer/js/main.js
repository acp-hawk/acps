(function () {
    window.acpsUploadPercentById = window.acpsUploadPercentById || {};

    function freshHexToken() {
        var bytes = new Uint32Array(4);
        if (window.crypto && window.crypto.getRandomValues) {
            window.crypto.getRandomValues(bytes);
        } else {
            for (var i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 4294967296);
        }
        return Array.prototype.map.call(bytes, function (value) {
            return ('00000000' + value.toString(16)).slice(-8);
        }).join('');
    }

    window.acpsSetGlobalUpload = function (stage, detail, percent) {
        var safePercent = Math.max(0, Math.min(100, Math.round(percent || 0)));
        window.ACPSUploaderState.percent = safePercent;
        $('#global-upload-bar').show().css('display', 'flex');
        $('#gub-stage').text(stage);
        $('#gub-detail').text(detail);
        $('#gub-bar').css('width', safePercent + '%').attr('aria-valuenow', safePercent);
        if (safePercent < 100) $('#gub-dismiss').hide();
    };

    window.acpsUpdateUploadPercent = function (id, percent) {
        window.acpsUploadPercentById[id] = percent;
        var values = Object.keys(window.acpsUploadPercentById).map(function (key) {
            return window.acpsUploadPercentById[key] || 0;
        });
        var average = values.length ? values.reduce(function (sum, value) { return sum + value; }, 0) / values.length : 0;
        var state = window.ACPSUploaderState;
        acpsSetGlobalUpload(
            'Step 1/2: Uploading Photos',
            state.completed + ' / ' + state.queued + ' completed (' + Math.round(average) + '%)',
            average
        );
    };

    window.acpsUpdateUploadCompleted = function (id) {
        window.acpsUploadPercentById[id] = 100;
        var state = window.ACPSUploaderState;
        var percent = state.queued ? Math.round((state.completed / state.queued) * 100) : 100;
        acpsSetGlobalUpload(
            'Step 1/2: Uploading Photos',
            state.completed + ' / ' + state.queued + ' completed (' + percent + '%)',
            percent
        );
    };

    window.acpsMarkUploadError = function (message) {
        window.ACPSUploaderState.isTransferring = false;
        window.ACPSUploaderState.phase = 'error';
        $('#gub-dot').removeClass('complete').addClass('error');
        acpsSetGlobalUpload('Import Error', message, window.ACPSUploaderState.percent || 0);
        $('#gub-dismiss').show();
        ui_add_log(message, 'danger');
    };

    window.startProcessing = function () {
        var batchToken = $('#frmImport input[name="token"]').val();
        window.ACPSUploaderState.batchToken = batchToken;
        window.ACPSUploaderState.phase = 'processing';
        window.ACPSUploaderState.isTransferring = false;

        var formData = new FormData($('#frmImport')[0]);
        formData.set('token', batchToken);
        formData.append('action', 'start');

        $('#frmImport input[name="token"]').val(freshHexToken());
        window.acpsUploadPercentById = {};

        acpsSetGlobalUpload('Step 2/2: Numbering & Watermarking', 'Starting batch ' + batchToken + '...', 0);
        var processProgressPoll = pollProcessProgress(batchToken);

        $.ajax({
            url: '/admin/admin_import_proc.php',
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            success: function (response) {
                if (response && response.success) {
                    // Progress polling began when the request started so it
                    // remains live while Windows processes the batch inline.
                } else {
                    clearInterval(processProgressPoll);
                    acpsMarkUploadError((response && response.message) || 'Processing failed to start.');
                }
            },
            error: function (xhr, status, error) {
                clearInterval(processProgressPoll);
                acpsMarkUploadError('Error starting processing: ' + (error || status));
            }
        });
    };

    function pollProcessProgress(batchToken) {
        var startedAt = Date.now();
        var poll = setInterval(function () {
            $.getJSON('/admin/import_status.php?token=' + encodeURIComponent(batchToken))
                .done(function (data) {
                    var progress = data.import || {};
                    if (progress.status === 'error') {
                        clearInterval(poll);
                        acpsMarkUploadError(progress.error || 'The import worker stopped. Check the PHP import log.');
                        return;
                    }
                    if ((progress.status === 'starting' || progress.status === 'booting') && Date.now() - startedAt > 30000) {
                        clearInterval(poll);
                        acpsMarkUploadError('PHP CLI worker did not report startup for batch ' + batchToken + '. Check admin/logs/import_worker_' + batchToken + '.log.');
                        return;
                    }

                    var processed = parseInt(progress.processed || 0, 10);
                    var total = parseInt(progress.total || 0, 10);
                    var percent = total > 0 ? Math.round((processed / total) * 100) : 0;
                    var faces = data.faces || {};

                    var faceQueued = parseInt(faces.queued || 0, 10);
                    var faceProcessing = parseInt(faces.processing || 0, 10);
                    var detected = parseInt(faces.detected_today || 0, 10);
                    var faceDone = parseInt(faces.done_today || 0, 10);
                    $('#gub-faces').text('Faces: ' + (faceQueued + faceProcessing) + ' queued • ' + detected + ' found' + (faceDone ? ' • ' + faceDone + ' done' : ''));

                    if (parseInt(progress.percent || percent, 10) < 100) {
                        window.ACPSUploaderState.phase = 'processing';
                        acpsSetGlobalUpload('Step 2/2: Numbering & Watermarking', processed + ' / ' + total + ' (' + percent + '%)', percent);
                        return;
                    }

                    acpsSetGlobalUpload('Photos Ready! Indexing Faces', total + ' photos ready', 100);

                    if (faces.worker_online && (faceQueued + faceProcessing) > 0) {
                        window.ACPSUploaderState.phase = 'faces';
                        return;
                    }

                    clearInterval(poll);
                    window.ACPSUploaderState.phase = 'complete';
                    $('#gub-dot').removeClass('error').addClass('complete');
                    acpsSetGlobalUpload('Import & Face Scan Complete', processed + ' / ' + total + ' photos complete', 100);
                    $('#gub-faces').text('Faces: ' + detected + ' found • ' + faceDone + ' done');
                    $('#gub-dismiss').show();
                    ui_add_log('Finished batch ' + batchToken + ': ' + total + ' photos processed.', 'success');
                    $('#process-finished-text').text('Import complete.');
                    $('#files').html('<li class="text-muted text-center empty">No files uploaded.</li>');
                    window.ACPSUploaderState.queued = 0;
                    window.ACPSUploaderState.completed = 0;
                    window.acpsUploadPercentById = {};
                })
                .fail(function () {
                    acpsMarkUploadError('Unable to read batch status for ' + batchToken + '.');
                    clearInterval(poll);
                });
        }, 1200);
    }

    window.addEventListener('beforeunload', function (event) {
        if (window.ACPSUploaderState && window.ACPSUploaderState.isTransferring) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    $(function () {
        function refreshSantaWatchStatus() {
            $.getJSON('/admin/import_status.php?_=' + Date.now())
                .done(function (data) {
                    var faces = data.faces || {};
                    var santa = faces.santa_watch || {};
                    var active = data.worker_online === true && santa.active === true;
                    var count = parseInt(santa.imported_today || 0, 10);
                    $('#santa-watch-status')
                        .toggleClass('is-active', active)
                        .toggleClass('is-offline', !active);
                    $('#santa-watch-label').text(active
                        ? 'Santa Auto-Watch: Active' + (count > 0 ? ' · ' + count + ' today' : '')
                        : 'Santa Auto-Watch: Offline');
                })
                .fail(function () {
                    $('#santa-watch-status').removeClass('is-active').addClass('is-offline');
                    $('#santa-watch-label').text('Santa Auto-Watch: Offline');
                });
        }

        refreshSantaWatchStatus();
        window.setInterval(refreshSantaWatchStatus, 10000);

        function syncSwitchTab() {
            var active = $('#adminTabNav .nav-link.active').attr('id');
            $('#gub-switch-tab').text(active === 'orders-tab' ? 'View Uploader' : 'Go to Orders');
        }

        $('#gub-switch-tab').on('click', function () {
            var active = $('#adminTabNav .nav-link.active').attr('id');
            $('#' + (active === 'orders-tab' ? 'uploader-tab' : 'orders-tab')).tab('show');
        });

        $('#gub-dismiss').on('click', function () {
            $('#global-upload-bar').hide();
            $('#gub-dot').removeClass('complete error');
        });

        $('#adminTabNav a[data-toggle="tab"]').on('shown.bs.tab', syncSwitchTab);
        syncSwitchTab();
    });
})();