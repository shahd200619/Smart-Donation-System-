/**
 * Smart Donation - Client-side Interactive Scripts
 */

if (!window.__smartDonationMainJsLoaded) {
  window.__smartDonationMainJsLoaded = true;

  document.addEventListener('DOMContentLoaded', function () {
    // 1. Role Selection Switcher (Register Page)
  const roleDonorCard = document.getElementById('role-donor-card');
  const roleOrgCard = document.getElementById('role-org-card');
  const roleInput = document.getElementById('role-input');
  const orgFieldsContainer = document.getElementById('org-fields-container');
  const donorFieldsContainer = document.getElementById('donor-fields-container');
  const authFormBox = document.getElementById('auth-form-box');
  const pageHeading = document.getElementById('page-heading');
  const pageSubheading = document.getElementById('page-subheading');
  const credentialsHeader = document.getElementById('credentials-header');
  const credentialsSection = document.getElementById('credentials-section');
  const submitRoleBtn = document.getElementById('submit-role-btn');
  const donorNameInput = document.getElementById('donor-name-input');

  if (roleDonorCard && roleOrgCard && roleInput) {
    function setRole(role) {
      roleInput.value = role;
      if (role === 'donor') {
        roleDonorCard.classList.add('active');
        roleOrgCard.classList.remove('active');
        if (orgFieldsContainer) orgFieldsContainer.classList.add('d-none');
        if (donorFieldsContainer) donorFieldsContainer.classList.remove('d-none');
        if (authFormBox) authFormBox.style.maxWidth = '520px';
        if (pageHeading) pageHeading.textContent = 'Create your account';
        if (pageSubheading) pageSubheading.textContent = 'Choose how you want to give.';
        if (credentialsHeader) credentialsHeader.classList.add('d-none');
        if (credentialsSection) credentialsSection.classList.remove('org-section-card');
        if (submitRoleBtn) submitRoleBtn.textContent = 'Create Donor Account';

        // Disable organization fields so they don't submit or block validation
        if (orgFieldsContainer) {
          orgFieldsContainer.querySelectorAll('input, select, textarea').forEach(el => {
            el.disabled = true;
            el.required = false;
          });
        }

        // Enable donor fields and enforce required
        if (donorFieldsContainer) {
          donorFieldsContainer.querySelectorAll('input, select, textarea').forEach(el => {
            el.disabled = false;
          });
          const dName = document.getElementById('donor-name-input');
          const dCity = document.getElementById('donor-city-input');
          if (dName) dName.required = true;
          if (dCity) dCity.required = true;
        }
      } else {
        roleOrgCard.classList.add('active');
        roleDonorCard.classList.remove('active');
        if (orgFieldsContainer) orgFieldsContainer.classList.remove('d-none');
        if (donorFieldsContainer) donorFieldsContainer.classList.add('d-none');
        if (authFormBox) authFormBox.style.maxWidth = '680px';
        if (pageHeading) pageHeading.textContent = 'Organization Registration';
        if (pageSubheading) pageSubheading.textContent = 'Register your charitable organization to receive donations and publish needs.';
        if (credentialsHeader) credentialsHeader.classList.remove('d-none');
        if (credentialsSection) credentialsSection.classList.add('org-section-card');
        if (submitRoleBtn) submitRoleBtn.textContent = 'Complete Organization Registration';

        // Disable donor fields so they don't submit or block validation
        if (donorFieldsContainer) {
          donorFieldsContainer.querySelectorAll('input, select, textarea').forEach(el => {
            el.disabled = true;
            el.required = false;
          });
        }

        // Enable organization fields and set required on genuinely required fields
        if (orgFieldsContainer) {
          orgFieldsContainer.querySelectorAll('input, select, textarea').forEach(el => {
            el.disabled = false;
          });
          const orgReqIds = ['org-name-input', 'org-phone-input', 'org-org-name-input', 'org-reg-number-input', 'org-causes-input', 'org-city-input'];
          orgReqIds.forEach(id => {
            const el = document.getElementById(id);
            if (el) el.required = true;
          });
          const orgOptionalIds = ['org-contact-title-input', 'org-since-year-input', 'org-address-input', 'org-website-input', 'org-description-input', 'org-verification-file'];
          orgOptionalIds.forEach(id => {
            const el = document.getElementById(id);
            if (el) el.required = false;
          });
        }
      }
    }

    roleDonorCard.addEventListener('click', function () { setRole('donor'); });
    roleOrgCard.addEventListener('click', function () { setRole('organization'); });

    // Sync state on load
    setRole(roleInput.value || 'donor');
  }

  // 2. Needs Board Urgency Filter Tabs
  const urgencyFilters = document.querySelectorAll('.urgency-filter-btn');
  const needCards = document.querySelectorAll('.need-item-card');

  if (urgencyFilters.length > 0 && needCards.length > 0) {
    urgencyFilters.forEach(btn => {
      btn.addEventListener('click', function () {
        urgencyFilters.forEach(b => {
          b.classList.remove('btn-navy');
          b.classList.add('btn-outline-custom');
        });
        this.classList.remove('btn-outline-custom');
        this.classList.add('btn-navy');

        const filterVal = this.getAttribute('data-urgency');
        needCards.forEach(card => {
          const cardUrgency = card.getAttribute('data-urgency');
          if (filterVal === 'all' || cardUrgency === filterVal) {
            card.style.display = 'block';
          } else {
            card.style.display = 'none';
          }
        });
      });
    });
  }

  // 3. Multi-image upload preview
  const imageUploadInput = document.getElementById('donation-images-input');
  const previewContainer = document.getElementById('image-previews-container');

  if (imageUploadInput && previewContainer) {
    imageUploadInput.addEventListener('change', function () {
      previewContainer.innerHTML = '';
      const files = Array.from(this.files);
      files.forEach((file, index) => {
        if (!file.type.startsWith('image/')) return;
        const reader = new FileReader();
        reader.onload = function (e) {
          const col = document.createElement('div');
          col.className = 'col-4 col-sm-3 position-relative mb-2';
          col.innerHTML = `
            <div class="ratio ratio-1x1 border rounded overflow-hidden">
              <img src="${e.target.result}" class="object-fit-cover" alt="Preview">
            </div>
            ${index === 0 ? '<span class="badge bg-gold text-navy-deep position-absolute top-0 start-0 m-1" style="font-size:0.65rem;">Primary</span>' : ''}
          `;
          previewContainer.appendChild(col);
        };
        reader.readAsDataURL(file);
      });
    });
  }

  // 4. Auto-dismiss alerts after 5 seconds
  const autoAlerts = document.querySelectorAll('.alert-dismissible');
  autoAlerts.forEach(alert => {
    setTimeout(() => {
      const bsAlert = bootstrap.Alert.getOrCreateInstance(alert);
      if (bsAlert) bsAlert.close();
    }, 5000);
  });

  // 5. Generic Confirmation Dialogs
  const confirmActions = document.querySelectorAll('[data-confirm]');
  confirmActions.forEach(element => {
    element.addEventListener('click', function (e) {
      const message = this.getAttribute('data-confirm') || 'Are you sure you want to proceed?';
      if (!confirm(message)) {
        e.preventDefault();
      }
    });
  });

  // 6. Duplicate Form Submission Prevention (Fixes accidental double-click errors)
  const allForms = document.querySelectorAll('form[method="POST"], form[method="post"]');
  allForms.forEach(form => {
    if (form.dataset.submitGuarded) return;
    form.dataset.submitGuarded = 'true';

    form.addEventListener('submit', function (e) {
      if (!this.checkValidity()) {
        return; // Allow native validation to run
      }

      if (this.dataset.submitting === 'true') {
        e.preventDefault();
        return false;
      }

      this.dataset.submitting = 'true';
      const submitBtn = this.querySelector('button[type="submit"], input[type="submit"]');
      if (submitBtn) {
        // Delay disabling slightly so browser registers form submission data
        setTimeout(() => {
          submitBtn.disabled = true;
          if (submitBtn.tagName === 'BUTTON') {
            submitBtn.classList.add('disabled');
            const originalHtml = submitBtn.innerHTML;
            submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Processing...';
            // Safety timeout in case of client-side validation cancellation
            setTimeout(() => {
              submitBtn.disabled = false;
              submitBtn.classList.remove('disabled');
              submitBtn.innerHTML = originalHtml;
              form.dataset.submitting = 'false';
            }, 6000);
          }
        }, 50);
      }
    });
  });

  // 7. Dynamic Search Input Live Clear Handler
  const searchInputs = document.querySelectorAll('.input-icon-group input[name="q"]');
  searchInputs.forEach(input => {
    input.addEventListener('input', function () {
      const container = this.closest('.input-icon-group');
      if (!container) return;
      let clearBtn = container.querySelector('.search-clear-btn');
      if (this.value.trim().length > 0) {
        if (!clearBtn) {
          clearBtn = document.createElement('a');
          clearBtn.href = '#';
          clearBtn.className = 'search-clear-btn';
          clearBtn.title = 'Clear search';
          clearBtn.innerHTML = '<i class="bi bi-x"></i>';
          clearBtn.addEventListener('click', function (ev) {
            ev.preventDefault();
            input.value = '';
            input.focus();
            clearBtn.remove();
            input.classList.remove('pe-5');
            const form = input.closest('form');
            if (form) form.submit();
          });
          container.appendChild(clearBtn);
          input.classList.add('pe-5');
        }
      } else {
        if (clearBtn) {
          clearBtn.remove();
          input.classList.remove('pe-5');
        }
      }
    });
  });
});
}
