<?php
// Update Task modal partial. Included by user-dashboard.php.
?>
<div class="modal fade" id="updateModal" tabindex="-1"><div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
 <div class="modal-header"><div><h5 class="modal-title"><i class="bi bi-pencil-square me-2"></i>Update Task</h5><small id="modalReport" class="text-white-50"></small></div><button class="btn-close" data-bs-dismiss="modal"></button></div>
 <form id="updateForm"><div class="modal-body"><input type="hidden" name="action" value="update_task"><input type="hidden" name="task_id" id="taskId">
  <div class="row mb-3"><div class="col-md-7"><small class="text-secondary">TASK TITLE</small><div class="fw-bold" id="modalTitle"></div></div><div class="col-md-5"><small class="text-secondary">COMPANY</small><div class="fw-semibold" id="modalCompany"></div></div></div>
  <div class="border rounded-3 p-3 mb-4 bg-light">
   <div class="d-flex justify-content-between align-items-center mb-3"><h6 class="fw-bold mb-0"><i class="bi bi-card-text me-2 text-primary"></i>Complete Task Information</h6><span class="badge text-bg-light" id="updateDetailStatus">—</span></div>
   <div class="row g-3 small">
    <div class="col-sm-4"><span class="text-secondary d-block">Category</span><strong id="updateDetailCategory">—</strong></div>
    <div class="col-sm-4"><span class="text-secondary d-block">Priority</span><strong id="updateDetailPriority">—</strong></div>
    <div class="col-sm-4"><span class="text-secondary d-block">Assigned Technician</span><strong id="updateDetailAssigned">—</strong></div>
    <div class="col-sm-4"><span class="text-secondary d-block">Requested By</span><strong id="updateDetailRequester">—</strong></div>
    <div class="col-sm-4"><span class="text-secondary d-block">Requester Contact</span><strong id="updateDetailRequesterNo">—</strong></div>
    <div class="col-sm-4"><span class="text-secondary d-block">Date Requested</span><strong id="updateDetailCreated">—</strong></div>
    <div class="col-sm-6"><span class="text-secondary d-block">Current Due Date</span><strong id="updateDetailDue">—</strong></div>
   </div>
   <hr>
   <div class="small text-secondary mb-1">PROBLEM DESCRIPTION</div><div class="small" id="updateDetailDescription" style="white-space:pre-wrap">—</div>
   <div class="mt-3 small"><div class="text-secondary mb-1">PREVIOUS DIAGNOSIS</div><div id="updateDetailDiagnosis" style="white-space:pre-wrap">—</div></div>
   <div class="mt-3 small"><div class="text-secondary mb-1">PREVIOUS ACTION TAKEN</div><div id="updateDetailActionTaken" style="white-space:pre-wrap">—</div></div>
   <div class="mt-3 small"><div class="text-secondary mb-1">PREVIOUS RECOMMENDATION / REMARKS</div><div id="updateDetailRecommendation" style="white-space:pre-wrap">—</div></div>
   <div class="mt-3 small"><span class="text-secondary">ATTACHMENT: </span><strong id="updateDetailAttachment">—</strong><div class="text-secondary">Use the attachment preview in the task list to open the uploaded file.</div></div>
  </div>
  <div class="mb-3"><label class="form-label" for="modalStatus">Update Status <span class="text-danger">*</span></label><select class="form-select" name="status" id="modalStatus" required><option value="">Select status</option><option>In Progress</option><option>Complete</option><option>Incomplete</option><option>On Hold</option></select></div>
  <div class="row g-3">
   <div class="col-md-6" id="diagnosisGroup"><label class="form-label" for="modalDiagnosis">Diagnosis <span class="text-danger d-none" id="diagnosisRequired">*</span></label><textarea class="form-control" name="diagnosis" id="modalDiagnosis" rows="3"></textarea></div>
   <div class="col-md-6" id="actionGroup"><label class="form-label" for="modalAction">Action Taken <span class="text-danger d-none" id="actionRequired">*</span></label><textarea class="form-control" name="action_taken" id="modalAction" rows="3"></textarea></div>
   <div class="col-md-6 d-none" id="recommendationGroup"><label class="form-label" id="recommendationLabel" for="modalRecommendation">Reason for Incomplete <span class="text-danger">*</span></label><textarea class="form-control" name="recommendation" id="modalRecommendation" rows="3" placeholder="Explain why the task cannot be completed."></textarea><small class="text-secondary" id="recommendationHelp">Please explain the issue preventing completion and what is still needed.</small></div>
   <div class="col-md-6 d-none" id="remarksGroup"><label class="form-label" for="modalRemarks">Reason for On Hold <span class="text-danger">*</span></label><textarea class="form-control" name="remarks" id="modalRemarks" rows="3" placeholder="Explain why this task is on hold."></textarea></div>
  </div>
  <div class="alert alert-light border small mt-3 mb-0" id="updateHelp"><i class="bi bi-info-circle text-primary me-1"></i> Choose a status to see the information required for that update.</div>
 </div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit" id="submitUpdateTask">Update Task</button></div></form>
</div></div></div>
