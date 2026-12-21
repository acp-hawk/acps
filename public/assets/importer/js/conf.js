$(function(){
  window.ACPSUploaderState = window.ACPSUploaderState || {
    queued: 0,
    completed: 0,
    isTransferring: false,
    phase: 'idle',
    batchToken: null,
    percent: 0,
    failed: 0
  };

  $('#drag-and-drop-zone').dmUploader({ //
    url: '/admin/importer/upload.php',
    queue: true,
    extraData: function() {
      return { token: $('#frmImport input[name="token"]').val() };
    },
    maxFileSize: 0, // Unlimited 
    onDragEnter: function(){
      // Happens when dragging something over the DnD area
      this.addClass('active');
    },
    onDragLeave: function(){
      // Happens when dragging something OUT of the DnD area
      this.removeClass('active');
    },
    onInit: function(){
      // Plugin is ready to use
      ui_add_log('Alley Cat Uploader Ready', 'info');
    },
    onComplete: function(){
      window.ACPSUploaderState.isTransferring = false;
      window.ACPSUploaderState.phase = 'starting-import';
      ui_add_log('All files uploaded. Starting processing...');
      if (typeof acpsSetGlobalUpload === 'function') {
        acpsSetGlobalUpload('Step 2/2: Starting Import', 'Preparing batch...', 100);
      }
      startProcessing();
    },
    onNewFile: function(id, file){
      window.ACPSUploaderState.queued++;
      window.ACPSUploaderState.isTransferring = true;
      window.ACPSUploaderState.phase = 'uploading';
      ui_multi_add_file(id, file);
      if (typeof acpsSetGlobalUpload === 'function') {
        acpsSetGlobalUpload('Step 1/2: Uploading Photos', '0 / ' + window.ACPSUploaderState.queued + ' (0%)', 0);
      }
    },
    onBeforeUpload: function(id){
      // about tho start uploading a file
      //ui_add_log('Starting the upload of #' + id);
      ui_multi_update_file_status(id, 'uploading', 'Uploading...');
      ui_multi_update_file_progress(id, 0, '', true);
    },
    onUploadCanceled: function(id) {
      // Happens when a file is directly canceled by the user.
      ui_multi_update_file_status(id, 'warning', 'Canceled by User');
      ui_multi_update_file_progress(id, 0, 'warning', false);
    },
    onUploadProgress: function(id, percent){
      ui_multi_update_file_progress(id, percent);
      if (typeof acpsUpdateUploadPercent === 'function') {
        acpsUpdateUploadPercent(id, percent);
      }
    },
    onUploadSuccess: function(id, data){
      window.ACPSUploaderState.completed++;
      ui_multi_update_file_status(id, 'success', 'Upload Complete');
      ui_multi_update_file_progress(id, 100, 'success', false);
      if (typeof acpsUpdateUploadCompleted === 'function') {
        acpsUpdateUploadCompleted(id);
      }
    },
    onUploadError: function(id, xhr, status, message){
      window.ACPSUploaderState.failed++;
      ui_multi_update_file_status(id, 'danger', message);
      ui_multi_update_file_progress(id, 0, 'danger', false);
      ui_add_log('Upload failed: ' + message, 'danger');
    },
    onFallbackMode: function(){
      // When the browser doesn't support this plugin :(
      ui_add_log(message, 'danger');
    },
    onFileSizeError: function(file){
      ui_add_log('File \'' + file.name + '\' cannot be added: size excess limit', 'danger');
    }
  });
});