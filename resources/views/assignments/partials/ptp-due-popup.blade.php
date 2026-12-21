@php
    $ptpDueUrl = route($system . '.assignments.ptp.dueToday');
    $ptpManageUrl = route($system . '.assignments.manage', ['filter' => 'reminders']);
    $ptpSessionKey = substr(md5(session()->getId() ?: 'default'), 0, 12);
@endphp

@push('styles')
<style nonce="{{ $cspNonce ?? '' }}">
    #ptpBannerViewBtn,
    #ptpBannerViewBtn:hover,
    #ptpBannerViewBtn:focus,
    #ptpBannerViewBtn:active {
        background: transparent !important;
    }
</style>
@endpush

<div id="ptpDueTodayBanner"
     class="alert alert-warning alert-dismissible fade show d-none mb-3 py-2 px-3 small"
     role="alert"
     data-ptp-due-url="{{ $ptpDueUrl }}"
     data-ptp-manage-url="{{ $ptpManageUrl }}"
     data-ptp-session="{{ $ptpSessionKey }}">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
        <div>
            <span class="me-1">🔔</span>
            <strong>Promise to Pay Reminders Today:</strong>
            <span id="ptpBannerSummary">You have follow-up calls due today.</span>
            <button type="button" class="btn btn-sm btn-link text-secondary fw-semibold text-decoration-underline p-0 ms-2" id="ptpBannerViewBtn">
                View Reminders
            </button>
        </div>
        <button type="button" class="btn-close btn-sm p-2" id="ptpBannerDismissBtn" aria-label="Close"></button>
    </div>
</div>

<div class="modal fade" id="ptpDueTodayModal" tabindex="-1" aria-labelledby="ptpDueTodayModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content card shadow">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title mb-0" id="ptpDueTodayModalLabel">
                        <span class="me-1">🔔</span> Today's Promise to Pay Reminders
                    </h5>
                    <div class="small text-muted" id="ptpModalSubtitle">Customers scheduled for payment / follow-up today.</div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" id="ptpModalCloseX"></button>
            </div>
            <div class="modal-body">
                <div id="ptpModalOverdueNotice" class="alert alert-danger py-2 px-3 small d-none mb-3"></div>
                <div id="ptpModalList" class="d-flex flex-column gap-2"></div>
            </div>
            <div class="modal-footer justify-content-between">
                <span class="small text-muted">Click "Open Customer" to call and record the next update.</span>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal" id="ptpModalDismissBtn">Dismiss for now</button>
                    <button type="button" class="btn btn-warning btn-sm fw-semibold" id="ptpModalViewAllBtn">Go to Reminders Tab</button>
                </div>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
document.addEventListener('DOMContentLoaded', function () {
    const banner = document.getElementById('ptpDueTodayBanner');
    const modalEl = document.getElementById('ptpDueTodayModal');
    if (!banner || !modalEl) return;

    const dueUrl = banner.dataset.ptpDueUrl;
    const managePtpUrl = banner.dataset.ptpManageUrl;
    const sessionTag = banner.dataset.ptpSession || 's';
    const summaryEl = document.getElementById('ptpBannerSummary');
    const modalSubtitle = document.getElementById('ptpModalSubtitle');
    const overdueNotice = document.getElementById('ptpModalOverdueNotice');
    const modalList = document.getElementById('ptpModalList');
    const bannerViewBtn = document.getElementById('ptpBannerViewBtn');
    const bannerDismissBtn = document.getElementById('ptpBannerDismissBtn');
    const modalViewAllBtn = document.getElementById('ptpModalViewAllBtn');
    const modalDismissBtn = document.getElementById('ptpModalDismissBtn');
    const modalCloseX = document.getElementById('ptpModalCloseX');

    let modalInstance = null;
    let currentStorageKey = null;

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatMoney(value) {
        if (value === null || value === undefined || Number.isNaN(Number(value))) return '—';
        return 'Rs. ' + Number(value).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function openModal() {
        if (window.bootstrap && typeof bootstrap.Modal === 'function') {
            if (!modalInstance) {
                modalInstance = new bootstrap.Modal(modalEl, { keyboard: true });
            }
            modalInstance.show();
            return;
        }
        modalEl.style.display = 'block';
        modalEl.classList.add('show');
    }

    function closeModal() {
        if (modalInstance) {
            modalInstance.hide();
        } else {
            modalEl.style.display = 'none';
            modalEl.classList.remove('show');
        }
        if (currentStorageKey) {
            try { sessionStorage.setItem(currentStorageKey, '1'); } catch (e) {}
        }
    }

    function navigateToPtpTab() {
        closeModal();
        const remindersBtn = document.querySelector('[data-cc-filter="reminders"]');
        if (remindersBtn) {
            remindersBtn.click();
            remindersBtn.scrollIntoView({ behavior: 'smooth', block: 'center' });
        } else if (managePtpUrl) {
            window.location.assign(managePtpUrl);
        }
    }

    function renderDueToday(data) {
        const records = Array.isArray(data.records) ? data.records : [];
        const dueCount = Number(data.count || records.length || 0);
        const overdueCount = Number(data.overdue_count || 0);

        if (dueCount === 0 && overdueCount === 0) {
            banner.classList.add('d-none');
            return;
        }

        const parts = [];
        if (dueCount > 0) parts.push(`${dueCount} customer(s) promised to pay today`);
        if (overdueCount > 0) parts.push(`${overdueCount} overdue promise(s)`);
        if (summaryEl) summaryEl.textContent = parts.join(' and ') + '.';
        banner.classList.remove('d-none');

        if (dueCount === 0) {
            return;
        }

        if (modalSubtitle) {
            modalSubtitle.textContent = `${dueCount} customer(s) promised to pay today (${escapeHtml(data.date || '')}).`;
        }
        if (overdueNotice) {
            if (overdueCount > 0) {
                overdueNotice.textContent = `You also have ${overdueCount} overdue Promise to Pay reminder(s) pending in your Promise to Pay tab.`;
                overdueNotice.classList.remove('d-none');
            } else {
                overdueNotice.classList.add('d-none');
            }
        }
        if (modalList) {
            modalList.innerHTML = records.map(r => {
                const showUrl = `${r.show_url}${r.show_url.includes('?') ? '&' : '?'}from=reminders`;
                return `
                    <div class="border rounded-3 p-3 bg-light">
                        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                            <div>
                                <div class="d-flex align-items-center gap-2 flex-wrap">
                                    <strong>${escapeHtml(r.address_name || 'Customer')}</strong>
                                    <span class="badge bg-info-subtle text-dark">Round ${r.current_round}/${r.max_rounds}</span>
                                </div>
                                <div class="small text-muted mt-1">
                                    Acc: <strong>${escapeHtml(r.account_number || '—')}</strong>
                                    ${r.phone ? ` • Tel: <strong>${escapeHtml(r.phone)}</strong>` : ''}
                                    • Outstanding: <strong>${formatMoney(r.outstanding_balance)}</strong>
                                </div>
                                <div class="small mt-1">
                                    <span class="fw-semibold">Reason:</span> ${escapeHtml(r.latest_reason_label || 'Promise to pay')}
                                    ${r.latest_note ? `<div class="text-muted mt-1"><span class="fw-semibold">Note:</span> ${escapeHtml(r.latest_note)}</div>` : ''}
                                </div>
                            </div>
                            <a href="${escapeHtml(showUrl)}" class="btn btn-primary btn-sm">Open Customer</a>
                        </div>
                    </div>
                `;
            }).join('');
        }

        const idsSig = records.map(r => `${r.id}:${r.current_round}`).join(',');
        currentStorageKey = `ptp_popup_${sessionTag}_${data.date || ''}_${idsSig}`;

        let alreadyDismissed = false;
        try {
            alreadyDismissed = sessionStorage.getItem(currentStorageKey) === '1';
        } catch (e) {}

        if (!alreadyDismissed) {
            openModal();
        }
    }

    async function checkDueTodayReminders() {
        if (!dueUrl) return;
        try {
            const res = await fetch(dueUrl, {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            });
            if (!res.ok) return;
            const data = await res.json();
            renderDueToday(data);
        } catch (err) {
            console.error('Failed to check PTP due-today reminders', err);
        }
    }

    modalEl.addEventListener('hidden.bs.modal', () => {
        if (currentStorageKey) {
            try { sessionStorage.setItem(currentStorageKey, '1'); } catch (e) {}
        }
    });

    modalDismissBtn?.addEventListener('click', closeModal);
    modalCloseX?.addEventListener('click', closeModal);
    bannerDismissBtn?.addEventListener('click', () => banner.classList.add('d-none'));
    bannerViewBtn?.addEventListener('click', () => navigateToPtpTab());
    modalViewAllBtn?.addEventListener('click', () => navigateToPtpTab());

    window.addEventListener('ptp:updated', checkDueTodayReminders);

    checkDueTodayReminders();
});
</script>
@endpush
