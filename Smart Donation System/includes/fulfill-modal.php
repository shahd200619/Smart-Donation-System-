<?php
/**
 * Smart Donation - Fulfill Need Modals & Client-Side Handler
 * Included in needs.php and organization-details.php
 */
?>

<!-- Step 1: Confirmation Modal Before Proceeding -->
<div class="modal fade text-start" id="fulfillNeedModal" tabindex="-1" aria-labelledby="fulfillNeedModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <div class="modal-header border-bottom bg-parchment py-3 px-4">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-heart-fill text-danger"></i>
                    <h5 class="modal-title font-display fw-semibold mb-0" id="fulfillNeedModalLabel">Fulfill Organization Need</h5>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <form id="fulfillNeedForm" onsubmit="return false;">
                <?= csrfField() ?>
                <input type="hidden" name="need_id" id="fulfillModalNeedId" value="0">
                <input type="hidden" name="ajax" value="1">

                <div class="modal-body p-4">
                    <!-- Organization & Need Title Header -->
                    <div class="mb-3">
                        <div class="small text-muted mb-1">
                            <i class="bi bi-building text-gold me-1"></i>
                            <strong id="fulfillModalOrgName" class="text-dark">Organization Name</strong>
                        </div>
                        <h4 class="h5 fw-bold text-dark mb-0" id="fulfillModalNeedTitle">Need Title</h4>
                    </div>

                    <!-- Quantity Metrics Grid -->
                    <div class="row g-2 p-3 bg-light rounded-3 mb-3 border text-center">
                        <div class="col-4 border-end">
                            <div class="small text-muted" style="font-size:0.75rem;">Required</div>
                            <div class="fw-bold text-dark fs-6" id="fulfillModalRequiredQty">0</div>
                        </div>
                        <div class="col-4 border-end">
                            <div class="small text-muted" style="font-size:0.75rem;">Fulfilled</div>
                            <div class="fw-bold text-success fs-6" id="fulfillModalFulfilledQty">0</div>
                        </div>
                        <div class="col-4">
                            <div class="small text-muted" style="font-size:0.75rem;">Remaining</div>
                            <div class="fw-bold text-navy fs-6" id="fulfillModalRemainingQty">0</div>
                        </div>
                    </div>

                    <!-- Offered Quantity Input -->
                    <div class="mb-3">
                        <label for="fulfillModalOfferedQty" class="form-label small fw-semibold text-muted">
                            Offered Quantity to Fulfill <span class="text-danger">*</span>
                        </label>
                        <input type="number" class="form-control form-control-custom" id="fulfillModalOfferedQty" name="offered_quantity" min="1" value="1" required>
                        <div class="form-text small text-muted">
                            You can offer between 1 and <span id="fulfillModalMaxNotice">1</span> item(s).
                        </div>
                    </div>

                    <!-- Delivery Information Section (Required) -->
                    <div class="p-3 bg-light rounded-3 mb-3 border">
                        <div class="small fw-bold text-dark mb-2">
                            <i class="bi bi-geo-alt text-gold me-1"></i> Delivery & Contact Information <span class="text-danger">*</span>
                        </div>

                        <!-- Delivery Address -->
                        <div class="mb-2.5">
                            <label for="fulfillModalDeliveryAddress" class="form-label small fw-semibold text-muted mb-1">
                                Delivery Location / Address <span class="text-danger">*</span>
                            </label>
                            <input type="text" class="form-control form-control-custom form-control-sm" id="fulfillModalDeliveryAddress" name="delivery_address" placeholder="e.g. 15 Tahrir Square, Cairo, or community drop-off point" required>
                            <div class="form-text small text-muted" style="font-size:0.75rem;">Where you will deliver the items.</div>
                        </div>

                        <!-- Contact Phone -->
                        <div class="mb-2.5">
                            <label for="fulfillModalContactPhone" class="form-label small fw-semibold text-muted mb-1">
                                Contact Phone Number <span class="text-danger">*</span>
                            </label>
                            <input type="tel" class="form-control form-control-custom form-control-sm" id="fulfillModalContactPhone" name="contact_phone" placeholder="e.g. +20 100 123 4567" required>
                            <div class="form-text small text-muted" style="font-size:0.75rem;">Phone number the organization can reach you at.</div>
                        </div>

                        <!-- Expected Delivery Date & Time (Requirement 3) -->
                        <div class="mb-2.5">
                            <label for="fulfillModalDeliveryDateTime" class="form-label small fw-semibold text-muted mb-1">
                                Expected Delivery Date & Time <span class="text-danger">*</span>
                            </label>
                            <input type="datetime-local" class="form-control form-control-custom form-control-sm" id="fulfillModalDeliveryDateTime" name="scheduled_delivery_date" required min="<?= date('Y-m-d\TH:i') ?>">
                            <div class="form-text small text-muted" style="font-size:0.75rem;">When you plan to deliver or hand over the items (must be in the future).</div>
                        </div>

                        <!-- Delivery Details / Notes -->
                        <div>
                            <label for="fulfillModalDeliveryNotes" class="form-label small fw-semibold text-muted mb-1">
                                Delivery Details & Instructions <span class="text-danger">*</span>
                            </label>
                            <textarea class="form-control form-control-custom form-control-sm" id="fulfillModalDeliveryNotes" name="delivery_notes" rows="2" placeholder="e.g. Delivery schedule, preferred drop-off hours, vehicle arrangements, or packaging info..." required></textarea>
                            <div class="form-text small text-muted" style="font-size:0.75rem;">Important arrangements or notes regarding delivery handover.</div>
                        </div>
                    </div>

                    <!-- Additional Message (Optional) -->
                    <div class="mb-3">
                        <label for="fulfillModalMessage" class="form-label small fw-semibold text-muted">
                            Additional Note for Organization (Optional)
                        </label>
                        <textarea class="form-control form-control-custom" id="fulfillModalMessage" name="message" rows="2" placeholder="Any additional comments for the organization..."></textarea>
                    </div>

                    <!-- Clear Confirmation Message Alert -->
                    <div class="alert alert-info border-0 rounded-3 p-3 mb-0 d-flex align-items-center gap-2.5 small" style="background-color: rgba(21, 37, 62, 0.06); color: var(--navy);">
                        <i class="bi bi-question-circle-fill fs-5 text-primary flex-shrink-0"></i>
                        <span class="fw-medium">Are you sure you want to submit a fulfillment request for this organization's need?</span>
                    </div>

                    <!-- Error Alert Container (Hidden by default) -->
                    <div id="fulfillModalError" class="alert alert-danger rounded-3 mt-3 py-2.5 px-3 small d-none" role="alert">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        <span id="fulfillModalErrorText">Error message</span>
                    </div>
                </div>

                <div class="modal-footer border-top p-3 bg-light d-flex justify-content-between">
                    <button type="button" class="btn btn-outline-custom btn-sm px-3" data-bs-dismiss="modal">
                        Cancel
                    </button>
                    <button type="button" id="fulfillModalSubmitBtn" class="btn btn-gold btn-sm px-4">
                        <i class="bi bi-send me-1"></i> Confirm / Submit
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Step 3: Success Confirmation Modal (Shown strictly AFTER successful DB insertion) -->
<div class="modal fade text-center" id="fulfillSuccessModal" tabindex="-1" aria-labelledby="fulfillSuccessModalLabel" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 440px;">
        <div class="modal-content border-0 shadow-lg rounded-4 p-4 p-md-5">
            <div class="modal-body p-0">
                <!-- Clear Success Icon -->
                <div class="mb-3">
                    <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-success bg-opacity-10 text-success" style="width: 80px; height: 80px;">
                        <i class="bi bi-check-circle-fill" style="font-size: 2.75rem;"></i>
                    </div>
                </div>

                <h3 class="h4 font-display fw-bold text-dark mb-2" id="fulfillSuccessModalLabel">Request Submitted</h3>

                <!-- Exact Required Success Message -->
                <p class="text-muted small mb-4 px-2" style="font-size: 0.95rem; line-height: 1.5;">
                    Your fulfillment request has been submitted successfully! The organization will review your request.
                </p>

                <!-- OK Button to close and refresh -->
                <div>
                    <button type="button" class="btn btn-navy px-5 py-2 fw-semibold" data-bs-dismiss="modal" onclick="window.location.reload();">
                        OK
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const fulfillModalEl = document.getElementById('fulfillNeedModal');
    const successModalEl = document.getElementById('fulfillSuccessModal');
    if (!fulfillModalEl || !successModalEl) return;

    const fulfillModal = new bootstrap.Modal(fulfillModalEl);
    const successModal = new bootstrap.Modal(successModalEl);

    const needIdInput = document.getElementById('fulfillModalNeedId');
    const orgNameEl = document.getElementById('fulfillModalOrgName');
    const needTitleEl = document.getElementById('fulfillModalNeedTitle');
    const requiredQtyEl = document.getElementById('fulfillModalRequiredQty');
    const fulfilledQtyEl = document.getElementById('fulfillModalFulfilledQty');
    const remainingQtyEl = document.getElementById('fulfillModalRemainingQty');
    const offeredQtyInput = document.getElementById('fulfillModalOfferedQty');
    const maxNoticeEl = document.getElementById('fulfillModalMaxNotice');
    const deliveryAddressInput = document.getElementById('fulfillModalDeliveryAddress');
    const contactPhoneInput = document.getElementById('fulfillModalContactPhone');
    const deliveryDateTimeInput = document.getElementById('fulfillModalDeliveryDateTime');
    const deliveryNotesInput = document.getElementById('fulfillModalDeliveryNotes');
    const messageInput = document.getElementById('fulfillModalMessage');
    const submitBtn = document.getElementById('fulfillModalSubmitBtn');
    const errorBox = document.getElementById('fulfillModalError');
    const errorText = document.getElementById('fulfillModalErrorText');

    let currentRemaining = 1;

    // Attach click listener to all Fulfill Need trigger buttons
    document.querySelectorAll('.btn-open-fulfill-modal').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const needId = this.getAttribute('data-need-id');
            const orgName = this.getAttribute('data-org-name') || 'Organization';
            const needTitle = this.getAttribute('data-need-title') || 'Need';
            const requiredQty = parseInt(this.getAttribute('data-required-qty') || '1', 10);
            const fulfilledQty = parseInt(this.getAttribute('data-fulfilled-qty') || '0', 10);
            currentRemaining = Math.max(1, parseInt(this.getAttribute('data-remaining-qty') || '1', 10));

            // Populate modal fields
            needIdInput.value = needId;
            orgNameEl.textContent = orgName;
            needTitleEl.textContent = needTitle;
            requiredQtyEl.textContent = requiredQty;
            fulfilledQtyEl.textContent = fulfilledQty;
            remainingQtyEl.textContent = currentRemaining;
            maxNoticeEl.textContent = currentRemaining;

            offeredQtyInput.max = currentRemaining;
            offeredQtyInput.value = currentRemaining;

            // Prefill donor contact info if available on trigger button
            const defaultPhone = this.getAttribute('data-donor-phone') || '';
            const defaultAddr = this.getAttribute('data-donor-address') || '';
            if (contactPhoneInput) contactPhoneInput.value = defaultPhone;
            if (deliveryAddressInput) deliveryAddressInput.value = defaultAddr;
            if (deliveryDateTimeInput) deliveryDateTimeInput.value = '';
            if (deliveryNotesInput) deliveryNotesInput.value = '';
            if (messageInput) messageInput.value = '';

            // Hide previous errors
            errorBox.classList.add('d-none');
            errorText.textContent = '';

            // Reset submit button state
            submitBtn.disabled = false;
            submitBtn.innerHTML = '<i class="bi bi-send me-1"></i> Confirm / Submit';

            fulfillModal.show();
        });
    });

    // Handle Confirm / Submit Click
    submitBtn.addEventListener('click', function () {
        const needId = parseInt(needIdInput.value, 10);
        const offeredQty = parseInt(offeredQtyInput.value, 10);
        const deliveryAddress = deliveryAddressInput ? deliveryAddressInput.value.trim() : '';
        const contactPhone = contactPhoneInput ? contactPhoneInput.value.trim() : '';
        const deliveryNotes = deliveryNotesInput ? deliveryNotesInput.value.trim() : '';
        const message = messageInput ? messageInput.value.trim() : '';

        // Client-side validations
        if (!needId || needId <= 0) {
            showError('Invalid need selected. Please try again.');
            return;
        }

        if (isNaN(offeredQty) || offeredQty < 1) {
            showError('Please enter a valid offered quantity of at least 1.');
            offeredQtyInput.focus();
            return;
        }

        if (offeredQty > currentRemaining) {
            showError('Offered quantity cannot exceed the remaining required quantity (' + currentRemaining + ').');
            offeredQtyInput.focus();
            return;
        }

        // Validate required delivery location
        if (!deliveryAddress) {
            showError('Please provide a delivery location or address.');
            if (deliveryAddressInput) deliveryAddressInput.focus();
            return;
        }

        // Validate required contact phone number
        if (!contactPhone) {
            showError('Please provide a valid contact phone number.');
            if (contactPhoneInput) contactPhoneInput.focus();
            return;
        }
        const phoneRegex = /^[0-9+\-\s()]{7,25}$/;
        if (!phoneRegex.test(contactPhone)) {
            showError('Please enter a valid contact phone number (at least 7 digits).');
            if (contactPhoneInput) contactPhoneInput.focus();
            return;
        }

        const deliveryDateTime = deliveryDateTimeInput ? deliveryDateTimeInput.value.trim() : '';

        // Validate required delivery date & time (Requirement 3)
        if (!deliveryDateTime) {
            showError('Please provide an expected delivery date and time.');
            if (deliveryDateTimeInput) deliveryDateTimeInput.focus();
            return;
        }

        const selectedDate = new Date(deliveryDateTime);
        if (isNaN(selectedDate.getTime())) {
            showError('Please select a valid delivery date and time.');
            if (deliveryDateTimeInput) deliveryDateTimeInput.focus();
            return;
        }

        const currentNow = new Date(Date.now() - 60000); // 1-minute buffer for clock skew
        if (selectedDate < currentNow) {
            showError('Delivery date and time cannot be in the past. Please select a future date and time.');
            if (deliveryDateTimeInput) deliveryDateTimeInput.focus();
            return;
        }

        // Validate required delivery details / notes
        if (!deliveryNotes) {
            showError('Please provide delivery details or instructions.');
            if (deliveryNotesInput) deliveryNotesInput.focus();
            return;
        }

        // Disable button immediately to prevent duplicate requests from multiple clicks
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span> Submitting...';
        errorBox.classList.add('d-none');

        // Prepare FormData
        const formData = new FormData();
        const csrfTokenEl = document.querySelector('#fulfillNeedForm input[name="csrf_token"]');
        if (csrfTokenEl) {
            formData.append('csrf_token', csrfTokenEl.value);
        }
        formData.append('need_id', needId);
        formData.append('offered_quantity', offeredQty);
        formData.append('delivery_address', deliveryAddress);
        formData.append('contact_phone', contactPhone);
        formData.append('scheduled_delivery_date', deliveryDateTime);
        formData.append('delivery_notes', deliveryNotes);
        formData.append('message', message);
        formData.append('ajax', '1');

        const targetUrl = '<?= getBaseUrl() ?>donor/fulfill-need.php';

        fetch(targetUrl, {
            method: 'POST',
            body: formData,
            headers: {
                'X-Requested-With': 'XMLHttpRequest'
            }
        })
        .then(function (response) {
            return response.json();
        })
        .then(function (data) {
            if (data.success) {
                // Request successfully saved in database!
                // Step 3: Close confirmation modal and show exact success confirmation dialog
                fulfillModal.hide();

                // Small delay to allow Bootstrap fade transition
                setTimeout(function () {
                    successModal.show();
                }, 300);
            } else {
                // Database operation or validation failed: display clear error message
                showError(data.message || 'Could not submit fulfillment request. Please try again.');
                submitBtn.disabled = false;
                submitBtn.innerHTML = '<i class="bi bi-send me-1"></i> Confirm / Submit';
            }
        })
        .catch(function (err) {
            showError('A network or server error occurred. Please check your connection and try again.');
            submitBtn.disabled = false;
            submitBtn.innerHTML = '<i class="bi bi-send me-1"></i> Confirm / Submit';
        });
    });

    function showError(msg) {
        errorText.textContent = msg;
        errorBox.classList.remove('d-none');
    }
});
</script>
