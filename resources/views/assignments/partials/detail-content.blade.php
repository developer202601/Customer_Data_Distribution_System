@push('styles')
<style nonce="{{ $cspNonce ?? '' }}">
    .cc-details-panel { min-height: 320px; }
    .cc-interactions-scroll { max-height: 520px; overflow-y: auto; border: 1px solid rgba(0,0,0,.06); border-radius: .375rem; background: #fff; }
    .cc-interactions-table td { vertical-align: top; padding: .5rem .75rem; }
    .cc-interactions-table tbody tr + tr td { border-top: 1px solid rgba(0,0,0,.06); }
    #ccCallFormWrapperAssign.cc-disabled { opacity: .6; pointer-events: none; }
    .customer-workspace-panel {
        height: 100%;
        padding: clamp(1.25rem, 2.5vw, 2rem);
        border: 1px solid rgba(55, 110, 180, .14);
        border-radius: 1.25rem;
        background: linear-gradient(145deg, #f1f7ff 0%, #f8fbff 48%, #edf4ff 100%);
        box-shadow: 0 14px 36px rgba(32, 74, 128, .09);
    }
    .customer-workspace-heading {
        display: flex;
        align-items: flex-start;
        gap: .85rem;
        margin-bottom: 1.25rem;
    }
    .customer-workspace-icon {
        display: inline-flex;
        width: 2.75rem;
        height: 2.75rem;
        flex: 0 0 2.75rem;
        align-items: center;
        justify-content: center;
        border-radius: .9rem;
        color: #fff;
        background: linear-gradient(145deg, #2875d2, #5b8fe5);
        box-shadow: 0 6px 14px rgba(40, 117, 210, .22);
        font-size: 1.2rem;
    }
    .customer-workspace-eyebrow {
        margin: 0 0 .2rem;
        color: #54708f;
        font-size: .7rem;
        font-weight: 700;
        letter-spacing: .1em;
        text-transform: uppercase;
    }
    .customer-workspace-title {
        margin: 0;
        color: #17365b;
        font-size: 1.2rem;
        font-weight: 700;
        overflow-wrap: anywhere;
    }
    .customer-workspace-subtitle { margin: .2rem 0 0; color: #6b7f96; font-size: .82rem; }
    .customer-summary-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: .65rem;
        margin-bottom: 1.25rem;
    }
    .customer-metric {
        min-width: 0;
        min-height: 4.4rem;
        margin: 0;
        padding: .75rem .85rem;
        border: 1px solid rgba(55, 110, 180, .1);
        border-radius: .8rem;
        background: rgba(255, 255, 255, .76);
    }
    .customer-metric-label {
        display: block;
        margin-bottom: .25rem;
        color: #6b7f96;
        font-size: .68rem;
        font-weight: 700;
        letter-spacing: .045em;
        text-transform: uppercase;
    }
    .customer-metric-value {
        display: block;
        color: #203c5c;
        font-size: .95rem;
        font-weight: 700;
        overflow-wrap: anywhere;
    }
    .customer-call-card {
        padding: clamp(1rem, 2vw, 1.4rem);
        border: 1px solid rgba(55, 110, 180, .1);
        border-radius: 1rem;
        background: rgba(255, 255, 255, .88);
        box-shadow: 0 5px 16px rgba(32, 74, 128, .05);
    }
    .customer-call-card .form-label {
        color: #38536f;
        font-weight: 600;
    }
    .customer-call-card .form-select,
    .customer-call-card .form-control {
        min-height: 2.65rem;
        border-color: #d7e2ef;
        border-radius: .65rem;
        background-color: #fff;
    }
    .customer-call-card textarea.form-control { min-height: auto; }
    .customer-call-card .form-select:focus,
    .customer-call-card .form-control:focus {
        border-color: #78a8e8;
        box-shadow: 0 0 0 .2rem rgba(55, 125, 220, .13);
    }
    @media (max-width: 575.98px) {
        .customer-summary-grid { gap: .5rem; }
        .customer-metric { padding: .65rem; }
        .customer-metric-value { font-size: .85rem; }
    }
    .theme-dark #assignmentPage .customer-workspace-panel {
        border-color: rgba(160, 195, 230, .13);
        background: linear-gradient(145deg, #142d45 0%, #193851 52%, #152f48 100%);
        box-shadow: 0 14px 36px rgba(0, 0, 0, .18);
    }
    .theme-dark #assignmentPage .customer-workspace-title,
    .theme-dark #assignmentPage .customer-metric-value { color: #edf5ff; }
    .theme-dark #assignmentPage .customer-workspace-eyebrow,
    .theme-dark #assignmentPage .customer-workspace-subtitle,
    .theme-dark #assignmentPage .customer-metric-label { color: #adc2d8; }
    .theme-dark #assignmentPage .customer-metric {
        border-color: rgba(160, 195, 230, .12);
        background: rgba(255, 255, 255, .055);
    }
    .theme-dark #assignmentPage .customer-call-card {
        border-color: rgba(160, 195, 230, .12);
        background: rgba(7, 23, 38, .32);
    }
    .theme-dark #assignmentPage .customer-call-card .form-label { color: #d4e4f5; }
    .theme-dark #assignmentPage .customer-call-card .form-select,
    .theme-dark #assignmentPage .customer-call-card .form-control {
        border-color: #39556f;
        color: #eaf3fc;
        background-color: #173149;
    }
    .theme-dark #assignmentPage .customer-call-card .form-select:focus,
    .theme-dark #assignmentPage .customer-call-card .form-control:focus { border-color: #78a8e8; }
    #assignmentPage #ccPtpHistoryTabBtn,
    #assignmentPage #ccPtpHistoryTabBtn:hover,
    #assignmentPage #ccPtpHistoryTabBtn:focus,
    #assignmentPage #ccPtpHistoryTabBtn:active,
    #assignmentPage #ccPtpHistoryTabBtn.active {
        background: transparent !important;
    }
</style>
@endpush

<div class="row gy-4">
    <div class="col-lg-6">
        <div class="d-flex gap-2 mb-2 flex-wrap" role="tablist">
            <button type="button" class="btn btn-sm btn-outline-primary active" data-detail-tab="details" aria-selected="true">Details</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-detail-tab="interactions" aria-selected="false">Interactions</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-detail-tab="ptp" id="ccPtpHistoryTabBtn" aria-selected="false">
                Promise to Pay <span class="badge bg-secondary ms-1" id="ccPtpHistoryCount">0/5</span>
            </button>
        </div>
        <div class="cc-details-panel border rounded-3 p-3 bg-light small" id="ccAssignmentDetailFields">
            <div id="ccDetailsPanel" aria-live="polite">Loading details…</div>
            <div id="ccInteractionsPanel" class="d-none" aria-live="polite"></div>
            <div id="ccPtpPanel" class="d-none" aria-live="polite"></div>
        </div>
    </div>
    <div class="col-lg-6">
        <section class="customer-workspace-panel">
            <div class="customer-workspace-heading">
                <span class="customer-workspace-icon" aria-hidden="true">◎</span>
                <div class="min-w-0">
                    <p class="customer-workspace-eyebrow">Customer account</p>
                    <h2 id="ccSelectedName" class="customer-workspace-title">Loading customer…</h2>
                    <p class="customer-workspace-subtitle">Account summary and call outcome</p>
                </div>
            </div>
            <div id="ccSelectedAmounts" class="customer-summary-grid" aria-live="polite"></div>
            <div class="customer-call-card">
                <div class="d-flex align-items-center gap-2 mb-3">
                    <span class="badge rounded-pill text-bg-primary">Call log</span>
                    <span class="small text-muted">Record the customer interaction</span>
                </div>
                @unless($interactionEnabled)
                    <div class="alert alert-info py-2 small">This assignment is from an earlier report and is read-only.</div>
                @endunless
                <div id="ccCallFormWrapperAssign" class="{{ $interactionEnabled ? '' : 'cc-disabled' }}">
                    <form id="ccAssignmentCallForm" class="row g-3" data-loader-off="1">
                        @csrf
                        <input type="hidden" name="assignment_id" id="ccCallAssignmentId" value="{{ $assignment->id }}">
                        <div class="col-12">
                            <label class="form-label small" for="ccCallOutcome">Outcome</label>
                            <select name="outcome" id="ccCallOutcome" class="form-select form-select-sm" {{ $interactionEnabled ? '' : 'disabled' }}>
                                <option value="" selected>Select outcome category</option>
                                <option value="promise_to_pay">Promise to pay</option>
                                <option value="temporary_financial_difficulty">Temporary financial difficulty</option>
                                <option value="billing_dispute">Billing / Dispute issues</option>
                                <option value="service_quality">Service quality issues</option>
                                <option value="intention_to_disconnect">Intention to disconnect</option>
                                <option value="contact_issue">Contact issue</option>
                                <option value="payment_behavior">Payment behavior pattern</option>
                                <option value="escalation_risk">Dispute / Escalation risk</option>
                            </select>
                        </div>
                        <div class="col-12" id="ccDependentOutcomeWrap" style="display:none">
                            <label class="form-label small" for="ccOutcomeDetail" id="ccDependentOutcomeLabel">Outcome details</label>
                            <div id="ccDependentOutcomeContainer"></div>
                        </div>
                        <div class="col-12">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="ccNotRelevantPerson" name="not_relevant_person" value="1" {{ $interactionEnabled ? '' : 'disabled' }}>
                                <label class="form-check-label small" for="ccNotRelevantPerson">Not the relevant person contacted</label>
                            </div>
                        </div>
                        <div class="col-12" id="ccPaymentExpectedWrap" style="display:none">
                            <label class="form-label small" for="ccPaymentExpected">Promise to pay / Reminder date</label>
                            <input type="date" name="payment_expected_at" id="ccPaymentExpected" class="form-control form-control-sm" min="{{ now()->toDateString() }}" {{ $interactionEnabled ? '' : 'disabled' }}>
                        </div>
                        <div class="col-12">
                            <label class="form-label small" for="ccCallNote" id="ccCallNoteLabel">Note (optional)</label>
                            <textarea name="note" id="ccCallNote" class="form-control form-control-sm" rows="3" {{ $interactionEnabled ? '' : 'disabled' }}></textarea>
                        </div>
                        <div class="col-12 d-flex align-items-center gap-3">
                            <button type="submit" id="ccSaveCallBtn" class="btn btn-primary px-4" {{ $interactionEnabled ? '' : 'disabled' }}>Save interaction</button>
                            <div id="ccCallStatus" class="small text-muted" role="status" aria-live="polite"></div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
document.addEventListener('DOMContentLoaded', () => {
    const page = document.getElementById('assignmentPage');
    const system = page.dataset.system;
    const detailPanel = document.getElementById('ccDetailsPanel');
    const interactionsPanel = document.getElementById('ccInteractionsPanel');
    const ptpPanel = document.getElementById('ccPtpPanel');
    const ptpCountBadge = document.getElementById('ccPtpHistoryCount');
    const dependentLabel = document.getElementById('ccDependentOutcomeLabel');
    const callNoteLabel = document.getElementById('ccCallNoteLabel');
    const outcome = document.getElementById('ccCallOutcome');
    const notRelevant = document.getElementById('ccNotRelevantPerson');
    const expectedDate = document.getElementById('ccPaymentExpected');
    const paymentWrap = document.getElementById('ccPaymentExpectedWrap');
    const status = document.getElementById('ccCallStatus');
    const form = document.getElementById('ccAssignmentCallForm');
    const enabled = page.dataset.interactionEnabled === '1';
    const threshold = Number(page.dataset.outstandingThreshold);
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';

    document.querySelectorAll('[data-detail-tab]').forEach(button => {
        button.addEventListener('click', () => {
            const tabKey = button.dataset.detailTab;
            detailPanel.classList.toggle('d-none', tabKey !== 'details');
            interactionsPanel.classList.toggle('d-none', tabKey !== 'interactions');
            if (ptpPanel) {
                ptpPanel.classList.toggle('d-none', tabKey !== 'ptp');
            }
            document.querySelectorAll('[data-detail-tab]').forEach(tab => {
                const active = tab === button;
                tab.classList.toggle('active', active);
                tab.setAttribute('aria-selected', String(active));
            });
        });
    });

    const dependentOptions = {
        promise_to_pay: [['', 'Select...'], ['will_pay_today', 'Will pay today'], ['will_pay_within_3_days', 'Will pay within 3 days'], ['salary_not_yet_credited', 'Salary not yet credited'], ['bank_transfer_delay', 'Bank transfer delay']],
        temporary_financial_difficulty: [['', 'Select...'], ['salary_delay', 'Salary delay'], ['job_loss', 'Job loss'], ['medical_emergency', 'Medical emergency'], ['business_slowdown', 'Business slowdown'], ['seasonal_income_fluctuation', 'Seasonal income fluctuation']],
        billing_dispute: [['', 'Select...'], ['incorrect_bill_amount', 'Incorrect bill amount'], ['overcharging_complaint', 'Overcharging complaint'], ['double_billing', 'Double billing'], ['service_not_working_but_charged', 'Service not working but charged'], ['plan_mismatch', 'Plan mismatch'], ['previous_payment_not_updated', 'Previous payment not updated'], ['installation_issues', 'Installation issues']],
        service_quality: [['', 'Select...'], ['slow_internet', 'Slow internet'], ['frequent_disconnection', 'Frequent disconnection'], ['router_issue', 'Router issue'], ['fiber_damage', 'Fiber damage'], ['technical_complaint_pending', 'Technical complaint pending'], ['waiting_for_technician_visit', 'Waiting for technician visit']],
        intention_to_disconnect: [['', 'Select...'], ['wants_to_cancel_service', 'Wants to cancel service'], ['switching_to_competitor', 'Switching to a competitor'], ['moving_house', 'Moving house'], ['no_longer_needed', 'No longer needed'], ['temporary_relocator', 'Temporary relocator'], ['business_closed', 'Business closed']],
        contact_issue: [['', 'Select...'], ['no_answer', 'No answer'], ['switched_off', 'Switched off'], ['wrong_number', 'Wrong number'], ['number_unreachable', 'Number unreachable'], ['refused_to_talk', 'Refused to talk']],
        payment_behavior: [['', 'Select...'], ['always_pays_late', 'Always pays late'], ['habitual_suspend', 'Habitual suspend'], ['broken_ptp_multiple_times', 'Broken PTP multiple times'], ['demands_extensions_monthly', 'Demands extensions monthly']],
        escalation_risk: [['', 'Select...'], ['threatened_complaint_to_regulators', 'Threatened complaint to regulators'], ['angry_customer', 'Angry customer'], ['escalation_requested', 'Escalation requested'], ['legal_notice_mentioned', 'Legal notice mentioned']]
    };

    function renderDependentOptions(value) {
        const wrap = document.getElementById('ccDependentOutcomeWrap');
        const container = document.getElementById('ccDependentOutcomeContainer');
        container.replaceChildren();
        const isPtp = value === 'promise_to_pay';
        if (dependentLabel) {
            dependentLabel.textContent = isPtp ? 'Reason for Promise to Pay' : 'Outcome details';
        }
        if (callNoteLabel) {
            callNoteLabel.textContent = isPtp ? 'Additional notes (saved to Promise to Pay log)' : 'Note (optional)';
        }
        const options = dependentOptions[value];
        if (!options) {
            wrap.style.display = 'none';
            paymentWrap.style.display = 'none';
            expectedDate.value = '';
            expectedDate.required = false;
            return;
        }
        const select = document.createElement('select');
        select.name = 'outcome_detail';
        select.id = 'ccOutcomeDetail';
        select.className = 'form-select form-select-sm';
        select.disabled = !enabled || notRelevant.checked;
        options.forEach(([optionValue, label]) => {
            const option = document.createElement('option');
            option.value = optionValue;
            option.textContent = label;
            select.append(option);
        });
        container.append(select);
        wrap.style.display = '';
        if (isPtp) {
            paymentWrap.style.display = '';
            expectedDate.disabled = !enabled || notRelevant.checked;
            expectedDate.min = localDate();
            expectedDate.required = enabled && !notRelevant.checked;
        } else {
            paymentWrap.style.display = 'none';
            expectedDate.value = '';
            expectedDate.required = false;
        }
        select.addEventListener('change', () => {
            if (!isPtp) {
                paymentWrap.style.display = 'none';
                expectedDate.value = '';
                expectedDate.required = false;
                return;
            }
            paymentWrap.style.display = '';
            expectedDate.disabled = !enabled || notRelevant.checked;
            expectedDate.min = localDate();
            expectedDate.required = enabled && !notRelevant.checked;
            if (select.value === 'will_pay_today') {
                expectedDate.value = localDate();
            } else if (select.value === 'will_pay_within_3_days') {
                expectedDate.value = localDate(3);
            }
        });
    }

    function localDate(days = 0) {
        const date = new Date();
        date.setDate(date.getDate() + days);
        return [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');
    }

    function setField(container, label, value) {
        const line = document.createElement('div');
        line.className = container.id === 'ccSelectedAmounts' ? 'customer-metric' : 'mb-2';
        const strong = document.createElement('strong');
        strong.textContent = `${label}: `;
        if (container.id === 'ccSelectedAmounts') {
            strong.className = 'customer-metric-label';
            const content = document.createElement('span');
            content.className = 'customer-metric-value';
            content.textContent = value == null || value === '' ? '—' : String(value);
            line.append(strong, content);
        } else {
            line.append(strong, document.createTextNode(value == null || value === '' ? '—' : String(value)));
        }
        container.append(line);
    }

    function renderHistory(data) {
        interactionsPanel.replaceChildren();
        if (!Array.isArray(data.interactions) || data.interactions.length === 0) {
            interactionsPanel.textContent = 'No interactions recorded.';
            return;
        }
        const payments = new Map((data.payments || []).map(payment => [String(payment.interaction_id), payment]));
        const scroll = document.createElement('div');
        scroll.className = 'cc-interactions-scroll';
        const table = document.createElement('table');
        table.className = 'table table-sm mb-0 cc-interactions-table';
        const body = document.createElement('tbody');
        data.interactions.forEach(interaction => {
            const payment = payments.get(String(interaction.id));
            if (payment) {
                const row = body.insertRow();
                const cell = row.insertCell();
                cell.colSpan = 2;
                cell.className = 'text-success';
                const lastContact = payment.last_contact_before_payment
                    ? `; Last contact before payment: ${payment.last_contact_before_payment}${payment.last_contact_before_payment_at ? ` on ${payment.last_contact_before_payment_at}` : ''}`
                    : '';
                cell.textContent = `PAYMENT — Paid Rs. ${payment.paid_amount ?? '—'} on ${payment.payment_date ?? '—'}; Recorded by: ${payment.paid_by_agent ?? '—'}${lastContact}`;
            }
            const row = body.insertRow();
            const agent = row.insertCell();
            agent.style.width = '38%';
            const name = document.createElement('div');
            name.className = 'fw-semibold';
            name.textContent = interaction.agent_name || `Agent #${interaction.agent_id || '—'}`;
            const time = document.createElement('div');
            time.className = 'text-muted small';
            time.textContent = interaction.created_at || '';
            agent.append(name, time);
            const description = row.insertCell();
            description.textContent = [interaction.outcome, interaction.outcome_detail, interaction.account_number ? `Acc: ${interaction.account_number}` : '', interaction.note].filter(Boolean).join(' — ') || '—';
        });
        table.append(body);
        scroll.append(table);
        interactionsPanel.append(scroll);
    }

    function renderPtpHistory(ptp) {
        if (!ptpPanel) return;
        ptpPanel.replaceChildren();
        const rounds = ptp && Array.isArray(ptp.rounds) ? ptp.rounds : [];
        if (ptpCountBadge) {
            ptpCountBadge.textContent = `${rounds.length}/5`;
        }
        if (!ptp || rounds.length === 0) {
            ptpPanel.textContent = 'No Promise to Pay reminders recorded yet.';
            return;
        }
        const scroll = document.createElement('div');
        scroll.className = 'cc-interactions-scroll';
        const table = document.createElement('table');
        table.className = 'table table-sm mb-0 cc-interactions-table';
        const body = document.createElement('tbody');
        rounds.forEach(item => {
            const row = body.insertRow();
            const roundCell = row.insertCell();
            roundCell.style.width = '34%';
            const roundTitle = document.createElement('div');
            roundTitle.className = 'fw-semibold';
            roundTitle.textContent = `Round ${item.round}`;
            const dateBadge = document.createElement('div');
            dateBadge.className = 'text-primary small fw-semibold';
            dateBadge.textContent = `Due: ${item.date || '—'}`;
            const loggedAt = document.createElement('div');
            loggedAt.className = 'text-muted small';
            loggedAt.textContent = item.logged_at || '';
            roundCell.append(roundTitle, dateBadge, loggedAt);

            const detailCell = row.insertCell();
            const reasonDiv = document.createElement('div');
            reasonDiv.className = 'fw-semibold';
            reasonDiv.textContent = item.reason_label || 'Promise to pay';
            detailCell.append(reasonDiv);
            if (item.note) {
                const noteDiv = document.createElement('div');
                noteDiv.className = 'text-muted small mt-1';
                noteDiv.textContent = item.note;
                detailCell.append(noteDiv);
            }
        });
        table.append(body);
        scroll.append(table);
        ptpPanel.append(scroll);
    }

    function renderDetails(data) {
        detailPanel.replaceChildren();
        document.getElementById('assignmentCustomerName').textContent =
            data.address_name || data.account_num || data.customer_ref || 'Customer';
        setField(detailPanel, 'Contact no', data.phone);
        setField(detailPanel, 'Telephone no', data.product_label);
        setField(detailPanel, 'Address', data.address);
        setField(detailPanel, 'RTO', data.rtom);
        setField(detailPanel, 'Customer ref', data.customer_ref);
        setField(detailPanel, 'Account #', data.account_num);
        setField(detailPanel, 'Sales person', data.sales_person);
        setField(detailPanel, 'Sales channel', data.sales_channel);
        renderHistory(data);
        renderPtpHistory(data.ptp_record || null);

        document.getElementById('ccSelectedName').textContent = data.address_name || '';
        const amounts = document.getElementById('ccSelectedAmounts');
        amounts.replaceChildren();
        const outstanding = data.outstanding_balance == null ? null : Number(data.outstanding_balance);
        [
            ['Initial Outstanding', data.arrears],
            ['Bill', data.bill],
            ['Payment', data.payment_value],
            ['Current Outstanding', data.outstanding_balance],
            ['SMS Reminder 1', data.sms_1],
            ['SMS Reminder 2', data.sms_2]
        ].forEach(([label, value]) => setField(amounts, label, value == null ? null : `Rs. ${Number(value).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`));
        setField(amounts, 'Payment status', outstanding == null ? '—' : (outstanding < threshold ? 'Paid' : 'Unpaid'));
        if (data.call_count) setField(amounts, 'Calls since assignment', data.call_count);
    }

    async function fetchDetails() {
        const response = await fetch(page.dataset.detailsUrl, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } });
        if (!response.ok) throw new Error('Could not load assignment details.');
        return response.json();
    }

    fetchDetails().then(renderDetails).catch(error => {
        detailPanel.textContent = error.message || 'Failed to load assignment details.';
    });

    if (outcome) {
        outcome.addEventListener('change', () => {
            const value = outcome.value;
            renderDependentOptions(value);
        });
    }

    notRelevant.addEventListener('change', () => {
        if (notRelevant.checked) {
            outcome.value = '';
            outcome.disabled = true;
            paymentWrap.style.display = 'none';
            expectedDate.value = '';
            expectedDate.required = false;
            const dependent = document.getElementById('ccOutcomeDetail');
            if (dependent) dependent.disabled = true;
        } else if (enabled) {
            outcome.disabled = false;
            renderDependentOptions(outcome.value);
        }
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (!enabled) return;
        const formData = new FormData(form);
        if (notRelevant.checked) {
            formData.set('outcome', 'not relevant person contacted');
            ['payment_expected_at', 'payment_date', 'paid_amount', 'paid'].forEach(key => formData.delete(key));
        } else if (system === 'cc' && outcome.value === 'paid') {
            formData.set('paid', '1');
        }
        const submit = document.getElementById('ccSaveCallBtn');
        submit.disabled = true;
        status.textContent = 'Saving…';
        try {
            const response = await fetch(page.dataset.interactionsUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                body: formData
            });
            if (!response.ok) throw new Error('Save failed. Please check the entered values and try again.');
            const result = await response.json();
            const baseRedirect = result.redirect_url || '{{ route($system . ".assignments.manage") }}';
            const fromTab = new URLSearchParams(window.location.search).get('from');
            window.location.assign((fromTab === 'reminders' || fromTab === 'ptp') ? `${baseRedirect}?filter=reminders` : baseRedirect);
        } catch (error) {
            status.textContent = error.message || 'Save failed.';
        } finally {
            submit.disabled = false;
            if (!enabled) submit.disabled = true;
            if (notRelevant) notRelevant.checked = false;
            if (outcome) outcome.disabled = !enabled;
        }
    });
});
</script>
@endpush
