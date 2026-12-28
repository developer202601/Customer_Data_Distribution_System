@extends('layouts.cc')

@section('title', 'Report Summary')

@section('navbar-right')
<form action="{{ route('logout') }}" method="post" class="d-inline">
    @csrf
    <button type="submit" class="btn btn-outline-secondary">Logout</button>
</form>
@endsection

@section('content')
<div class="process-upload py-4">
    <div class="container-fluid">
        <div class="card shadow-sm" style="border-radius: 1rem;">
            <div class="card-body p-4 p-lg-5">
                <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
                    <div>
                        <p class="text-uppercase text-muted small mb-1">Regional Billing</p>
                        <h1 class="h4 mb-0">Reports</h1>
                        <p class="text-muted small mb-0">Region: {{ $region ?? '—' }} | RTOM: {{ strtoupper($rtom ?? '—') }}</p>
                    </div>
                </div>
                <div class="mt-3 d-flex flex-wrap align-items-center gap-2" data-loader-off="1">
                    <a href="{{ route('rb.reports.history') }}" class="btn btn-outline-primary btn-sm">Browse past reports</a>
                    @if(!empty($report) && $report->id)
                    <a href="{{ route('rb.reports.download', $report->id) }}" class="btn btn-outline-success btn-sm">Download Excel</a>
                    <a href="{{ route('rb.reports.download_responses', $report->id) }}" class="btn btn-outline-success btn-sm">Download with responses</a>
                    @endif
                    <p class="small text-muted mb-0">See every report we ran with call center users, their interactions, and the payouts that followed.</p>
                </div>

                @if(($reports ?? collect())->isNotEmpty())
                <div class="row g-3 mt-3 align-items-center">
                    <div class="col-md-6">
                        <form method="get" class="d-flex gap-2 align-items-center flex-wrap">
                            <label for="report" class="mb-0 text-muted small me-2" style="min-width: 120px;">Select report</label>
                            <select id="report" name="report" class="form-select form-select-sm rounded" onchange="this.form.submit()">
                                @foreach(($reports ?? collect()) as $candidate)
                                    @php
                                        $dm = $candidate->dataset_month;
                                        $label = ($dm && strlen($dm) === 6)
                                            ? substr($dm, 0, 4) . '/' . substr($dm, 4, 2) . ' report'
                                            : ('Report #' . $candidate->id);
                                    @endphp
                                    <option value="{{ $candidate->id }}" {{ (int) $candidate->id === (int) $report->id ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </form>
                    </div>
                    <div class="col-md-6 text-md-end">
                        @if($anyAssigned ?? false)
                        <p class="small text-uppercase text-muted mb-0">Assigned rows ready</p>
                        @endif
                    </div>
                </div>
                @endif

                <div class="row g-3 mt-3">
                    <div class="col-md-6">
                        <div class="card bg-light border-0 h-100 rounded-4">
                            <div class="card-body">
                                <p class="text-uppercase text-muted small mb-1">Dataset month</p>
                                @php
                                    $s = $report->dataset_month ?? null;
                                    $sLabel = ($s && strlen($s) === 6) ? substr($s,0,4) . '/' . substr($s,4,2) . ' report' : ($s ?: '—');
                                @endphp
                                <h2 class="h4 mb-0">{{ $sLabel }}</h2>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="card bg-light border-0 h-100 rounded-4">
                            <div class="card-body">
                                <p class="text-uppercase text-muted small mb-1">Call Center rows captured</p>
                                <h2 class="h4 mb-0">{{ number_format($rows->total() ?? 0) }}</h2>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="mt-4">
                    @if(session('status'))
                        <div class="alert alert-success">{{ session('status') }}</div>
                    @endif
                    @if($errors->has('distribute'))
                        <div class="alert alert-warning">{{ $errors->first('distribute') }}</div>
                    @endif
                    @if($errors->has('reassign'))
                        <div class="alert alert-warning">{{ $errors->first('reassign') }}</div>
                    @endif

                    @if(($callers ?? collect())->isEmpty())
                        <div class="alert alert-info">No active callers found under your account. Create callers first, then distribute rows.</div>
                    @elseif(($unassigned ?? 0) > 0)
                        <div class="card border-0 rounded-4 bg-white shadow-sm">
                            <div class="card-body">
                                <p class="text-uppercase text-muted small mb-3">Distribute rows to call center users</p>
                                <form method="post" action="{{ route('rb.reports.distribute', $report->id) }}" class="row g-2 align-items-center">
                                    @csrf
                                    <div class="col-md-6">
                                        <label class="small text-muted">Select users</label>
                                        <div class="mb-2 d-flex align-items-center gap-2">
                                            <input type="checkbox" id="rb-select-all-callers" />
                                            <label for="rb-select-all-callers" class="small mb-0">Select all</label>
                                            <div class="small text-muted ms-2">Distributable rows: <strong id="rb-distributable-count">{{ $unassigned }}</strong> <span id="rb-distribute-hint" class="small ms-1"></span></div>
                                        </div>

                                        <style nonce="{{ $cspNonce ?? '' }}">
                                            .cc-user-scroll {
                                                border: 1px solid #e9ecef;
                                                border-radius: 0.375rem;
                                                overflow-y: auto;
                                                max-height: 260px;
                                            }

                                            .cc-user-row {
                                                padding: 0.5rem 0.75rem;
                                                display: flex;
                                                align-items: center;
                                                gap: 0.75rem;
                                                border-bottom: 1px solid rgba(0, 0, 0, 0.03);
                                            }

                                            .cc-user-row:last-child {
                                                border-bottom: none;
                                            }

                                            .cc-user-checkbox {
                                                flex: 0 0 28px;
                                            }

                                            .cc-user-meta {
                                                flex: 1 1 auto;
                                                min-width: 0;
                                            }

                                            .cc-user-share {
                                                flex: 0 0 140px;
                                                min-width: 140px;
                                                text-align: right;
                                            }

                                            .rb-user-count {
                                                flex: 0 0 120px;
                                                min-width: 120px;
                                            }

                                            .rb-user-count-input {
                                                width: 100%;
                                                max-width: 100px;
                                            }

                                            .cc-user-name {
                                                white-space: nowrap;
                                                overflow: hidden;
                                                text-overflow: ellipsis;
                                            }
                                        </style>

                                        <div class="mb-2">
                                            <input type="search" id="rb-user-search" class="form-control form-control-sm" placeholder="Search users (username or name)">
                                        </div>
                                        <div class="cc-user-scroll mt-1">
                                            @foreach($callers as $caller)
                                                @php
                                                    $pending = (int) ($pendingCounts[$caller->id] ?? 0);
                                                @endphp
                                                <div class="cc-user-row" data-user-id="{{ $caller->id }}">
                                                    <div class="cc-user-checkbox">
                                                        <input type="checkbox" class="form-check-input rb-caller-check" name="user_ids[]" id="rb-caller-{{ $caller->id }}" value="{{ $caller->id }}">
                                                    </div>
                                                    <div class="cc-user-meta">
                                                        <div class="cc-user-name">
                                                            <strong>{{ $caller->username }}</strong>
                                                            @if(!empty($caller->name))
                                                                &nbsp;&mdash;&nbsp;<span class="text-muted small">{{ $caller->name }}</span>
                                                            @endif
                                                        </div>
                                                        @if($pending > 0)
                                                        <div class="small text-muted">
                                                            <span>Pending (this report): <span class="badge bg-secondary text-white small">{{ $pending }}</span></span>
                                                        </div>
                                                        @endif
                                                    </div>
                                                    <div class="cc-user-share">
                                                        <span class="badge bg-light text-dark rb-share-badge">0</span>
                                                    </div>
                                                    <div class="rb-user-count">
                                                        <input type="number" class="form-control form-control-sm rb-user-count-input" name="user_counts[{{ $caller->id }}]" value="" min="0" step="1" placeholder="Auto" disabled>
                                                    </div>
                                                </div>
                                            @endforeach
                                        </div>
                                        <div class="mt-3">
                                            <button type="submit" id="rb-distribute-btn" class="btn btn-primary btn-sm w-100" disabled>Distribute</button>
                                        </div>
                                    </div>
                                </form>
                                <script nonce="{{ $cspNonce ?? '' }}">
                                    document.addEventListener('DOMContentLoaded', function() {
                                        const distributable = Number(@json((int) ($unassigned ?? 0)));
                                        const checkboxes = Array.from(document.querySelectorAll('.rb-caller-check'));
                                        const countInputs = Array.from(document.querySelectorAll('.rb-user-count-input'));
                                        const selectAll = document.getElementById('rb-select-all-callers');
                                        const searchInput = document.getElementById('rb-user-search');
                                        const distributableCountEl = document.getElementById('rb-distributable-count');
                                        const hintEl = document.getElementById('rb-distribute-hint');
                                        const submitBtn = document.getElementById('rb-distribute-btn');
                                        const form = submitBtn?.closest('form');

                                        function updateRowDisplay() {
                                            const selectedCbs = checkboxes.filter(cb => cb.checked);
                                            const selectedCount = selectedCbs.length;

                                            checkboxes.forEach(cb => {
                                                const row = cb.closest('.cc-user-row');
                                                const badge = row?.querySelector('.rb-share-badge');
                                                const input = row?.querySelector('.rb-user-count-input');
                                                if (!cb.checked) {
                                                    if (input) {
                                                        input.disabled = true;
                                                        input.value = '';
                                                    }
                                                    if (badge) badge.textContent = '0';
                                                } else {
                                                    if (input) input.disabled = false;
                                                }
                                            });

                                            if (selectedCount === 0 || distributable <= 0) {
                                                if (submitBtn) submitBtn.disabled = true;
                                                if (distributableCountEl) {
                                                    distributableCountEl.textContent = String(distributable);
                                                    distributableCountEl.classList.remove('text-danger', 'text-warning');
                                                }
                                                if (hintEl) {
                                                    hintEl.textContent = '';
                                                    hintEl.className = 'small ms-1';
                                                }
                                                return;
                                            }

                                            let manualSum = 0;
                                            const autoCbs = [];

                                            selectedCbs.forEach(cb => {
                                                const row = cb.closest('.cc-user-row');
                                                const input = row?.querySelector('.rb-user-count-input');
                                                const valStr = input ? input.value.trim() : '';
                                                const val = valStr === '' ? 0 : Math.max(0, parseInt(valStr, 10) || 0);

                                                if (valStr !== '' && val > 0) {
                                                    manualSum += val;
                                                } else {
                                                    autoCbs.push(cb);
                                                }
                                            });

                                            const autoCount = autoCbs.length;
                                            const remainingForAuto = distributable - manualSum;
                                            let totalAllocated = 0;

                                            selectedCbs.forEach(cb => {
                                                const row = cb.closest('.cc-user-row');
                                                const input = row?.querySelector('.rb-user-count-input');
                                                const badge = row?.querySelector('.rb-share-badge');
                                                const valStr = input ? input.value.trim() : '';
                                                const val = valStr === '' ? 0 : Math.max(0, parseInt(valStr, 10) || 0);

                                                if (valStr !== '' && val > 0) {
                                                    if (badge) badge.textContent = String(val);
                                                    totalAllocated += val;
                                                }
                                            });

                                            if (autoCount > 0) {
                                                if (remainingForAuto > 0) {
                                                    const base = Math.floor(remainingForAuto / autoCount);
                                                    let rem = remainingForAuto % autoCount;
                                                    autoCbs.forEach(cb => {
                                                        const row = cb.closest('.cc-user-row');
                                                        const badge = row?.querySelector('.rb-share-badge');
                                                        const add = rem > 0 ? 1 : 0;
                                                        const share = base + add;
                                                        if (badge) badge.textContent = String(share);
                                                        if (rem > 0) rem -= 1;
                                                        totalAllocated += share;
                                                    });
                                                } else {
                                                    autoCbs.forEach(cb => {
                                                        const row = cb.closest('.cc-user-row');
                                                        const badge = row?.querySelector('.rb-share-badge');
                                                        if (badge) badge.textContent = '0';
                                                    });
                                                }
                                            }

                                            const unallocated = distributable - totalAllocated;
                                            const allAllocated = (totalAllocated === distributable && selectedCount > 0);

                                            if (submitBtn) {
                                                submitBtn.disabled = !allAllocated;
                                            }

                                            if (distributableCountEl) {
                                                distributableCountEl.textContent = String(unallocated >= 0 ? unallocated : 0);
                                                distributableCountEl.classList.toggle('text-danger', unallocated < 0);
                                            }

                                            if (hintEl) {
                                                if (unallocated > 0) {
                                                    hintEl.textContent = `(${unallocated} unallocated - all ${distributable} rows must be selected to distribute)`;
                                                    hintEl.className = 'text-warning small ms-1';
                                                } else if (unallocated < 0) {
                                                    hintEl.textContent = `(exceeds distributable rows by ${Math.abs(unallocated)})`;
                                                    hintEl.className = 'text-danger small ms-1';
                                                } else {
                                                    hintEl.textContent = `(all ${distributable} rows selected)`;
                                                    hintEl.className = 'text-success small ms-1';
                                                }
                                            }
                                        }

                                        checkboxes.forEach(cb => {
                                            cb.addEventListener('change', updateRowDisplay);
                                        });

                                        countInputs.forEach(input => {
                                            input.addEventListener('input', updateRowDisplay);
                                        });

                                        selectAll?.addEventListener('change', function() {
                                            const checked = this.checked;
                                            checkboxes.forEach(cb => {
                                                const row = cb.closest('.cc-user-row');
                                                if (row && row.style.display === 'none') return;
                                                cb.checked = checked;
                                            });
                                            updateRowDisplay();
                                        });

                                        searchInput?.addEventListener('input', function() {
                                            const q = this.value.trim().toLowerCase();
                                            checkboxes.forEach(cb => {
                                                const row = cb.closest('.cc-user-row');
                                                const text = row?.querySelector('.cc-user-name')?.textContent.toLowerCase() || '';
                                                row.style.display = q === '' || text.includes(q) ? '' : 'none';
                                            });
                                        });

                                        form?.addEventListener('submit', function(e) {
                                            if (submitBtn?.disabled) {
                                                e.preventDefault();
                                                return false;
                                            }
                                        });

                                        updateRowDisplay();
                                    });
                                </script>
                            </div>
                        </div>
                    @endif

                    @if($anyAssigned ?? false)
                    @php
                        $acceptedUserIds = collect($acceptedCounts ?? [])->filter(fn($count) => (int) $count > 0)->keys()->map(fn($id) => (int) $id)->values()->all();
                    @endphp
                    <div class="row g-4 mt-4">
                        <div class="col-12 col-lg-4">
                            <div class="card border-0 rounded-4 bg-white shadow-sm h-100 d-flex flex-column">
                                <div class="card-body flex-grow-1">
                                    <h3 class="h6 text-uppercase text-muted small mb-3">Rejected assignments</h3>
                                    @php $hasRejected = false; @endphp
                                    <ul class="list-unstyled mb-2">
                                        @foreach($callers as $caller)
                                            @php $count = (int) ($rejectedCounts[$caller->id] ?? 0); @endphp
                                            @if($count > 0)
                                                @php $hasRejected = true; @endphp
                                                <li class="d-flex justify-content-between align-items-center py-1">
                                                    <div class="small">
                                                        <strong>{{ $caller->username }}</strong>
                                                        @if(!empty($caller->name))
                                                            &nbsp;&mdash;&nbsp;<span class="text-muted">{{ $caller->name }}</span>
                                                        @endif
                                                    </div>
                                                    <span class="badge bg-warning text-dark small">{{ $count }} rejected</span>
                                                </li>
                                            @endif
                                        @endforeach
                                    </ul>
                                    @if(!$hasRejected && ($rejectedAssignments ?? collect())->isEmpty())
                                        <p class="text-muted small mb-0">No rejected rows for this report.</p>
                                    @else
                                        <form method="post" action="{{ route('rb.reports.reassign', $report->id) }}" id="rb-reassign-form" class="mt-3">
                                            @csrf
                                            <div class="mb-3">
                                                <label class="small text-muted mb-1 fw-semibold">Select callers to redistribute to</label>
                                                <div style="max-height: 130px; overflow-y: auto; border: 1px solid #e9ecef; border-radius: 0.375rem; padding: 0.5rem;" class="bg-light bg-opacity-25 mb-2">
                                                    @php
                                                        $rejectedUserIds = ($rejectedAssignments ?? collect())->pluck('assigned_user_id')->filter()->unique()->all();
                                                    @endphp
                                                    @foreach($callers as $caller)
                                                        @php $wasRejecting = in_array($caller->id, $rejectedUserIds, true); @endphp
                                                        <div class="form-check small mb-1">
                                                            <input class="form-check-input rb-reassign-user" type="checkbox" name="user_ids[]" value="{{ $caller->id }}" id="rb-reassign-user-{{ $caller->id }}">
                                                            <label class="form-check-label" for="rb-reassign-user-{{ $caller->id }}">
                                                                <strong>{{ $caller->username }}</strong>
                                                                @if(!empty($caller->name))
                                                                    <span class="text-muted">&mdash; {{ $caller->name }}</span>
                                                                @endif
                                                                @if($wasRejecting)
                                                                    <span class="badge bg-light text-muted border ms-1" style="font-size: 0.7rem;">declined</span>
                                                                @endif
                                                            </label>
                                                        </div>
                                                    @endforeach
                                                </div>
                                                <div class="d-flex gap-2">
                                                    <button type="submit" id="rb-reassign-submit-btn" class="btn btn-sm btn-primary flex-grow-1" disabled>Redistribute</button>
                                                    <button type="submit" name="action" value="pool" id="rb-pool-submit-btn" class="btn btn-sm btn-outline-secondary" title="Return declined rows back to unassigned pool">Return to pool</button>
                                                </div>
                                            </div>

                                            <label class="small text-muted mb-1 fw-semibold">Declined records <span id="rb-reject-hint" class="small ms-1"></span></label>
                                            <div class="table-responsive border rounded" style="max-height: 200px; overflow-y: auto;">
                                                <table class="table table-sm table-hover mb-0 align-middle" style="font-size: 0.8rem;">
                                                    <thead class="table-light sticky-top">
                                                        <tr>
                                                            <th scope="col" style="width: 28px;">
                                                                <input type="checkbox" id="rb-reject-select-all" checked>
                                                            </th>
                                                            <th scope="col">Row / Acc</th>
                                                            <th scope="col">Declined by</th>
                                                            <th scope="col">Reason</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        @foreach(($rejectedAssignments ?? collect()) as $assignment)
                                                        <tr>
                                                            <td>
                                                                <input type="checkbox" class="form-check-input rb-reject-check" name="assignment_ids[]" value="{{ $assignment->id }}" checked>
                                                            </td>
                                                            <td class="text-nowrap">
                                                                <strong>#{{ $assignment->master_dataset_row_id }}</strong>
                                                                @if(!empty($assignment->row?->account_num))
                                                                    <div class="text-muted" style="font-size: 0.75rem;">{{ $assignment->row->account_num }}</div>
                                                                @endif
                                                            </td>
                                                            <td class="text-nowrap">
                                                                {{ optional($assignment->agent)->username ?? optional($assignment->rejectedBy)->username ?? '—' }}
                                                            </td>
                                                            <td class="small text-muted" title="{{ $assignment->rejection_note }}">
                                                                {{ \Illuminate\Support\Str::limit($assignment->rejection_note ?? 'No reason', 20) }}
                                                            </td>
                                                        </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                        </form>
                                        <script nonce="{{ $cspNonce ?? '' }}">
                                            document.addEventListener('DOMContentLoaded', function() {
                                                const rejectSelectAll = document.getElementById('rb-reject-select-all');
                                                const rejectCheckboxes = Array.from(document.querySelectorAll('.rb-reject-check'));
                                                const reassignUserCheckboxes = Array.from(document.querySelectorAll('.rb-reassign-user'));
                                                const reassignSubmitBtn = document.getElementById('rb-reassign-submit-btn');
                                                const poolSubmitBtn = document.getElementById('rb-pool-submit-btn');
                                                const rejectHintEl = document.getElementById('rb-reject-hint');
                                                const reassignForm = document.getElementById('rb-reassign-form');

                                                function updateReassignButtons() {
                                                    const totalRows = rejectCheckboxes.length;
                                                    const checkedRows = rejectCheckboxes.filter(cb => cb.checked).length;
                                                    const checkedUsers = reassignUserCheckboxes.filter(cb => cb.checked).length;
                                                    const allRowsSelected = (totalRows > 0 && checkedRows === totalRows);

                                                    if (reassignSubmitBtn) {
                                                        reassignSubmitBtn.disabled = (!allRowsSelected || checkedUsers === 0);
                                                    }
                                                    if (poolSubmitBtn) {
                                                        poolSubmitBtn.disabled = !allRowsSelected;
                                                    }

                                                    if (rejectHintEl) {
                                                        if (totalRows === 0) {
                                                            rejectHintEl.textContent = '';
                                                        } else if (checkedRows < totalRows) {
                                                            const unselected = totalRows - checkedRows;
                                                            rejectHintEl.textContent = `(${unselected} unselected - all ${totalRows} must be selected)`;
                                                            rejectHintEl.className = 'text-warning small ms-1';
                                                        } else {
                                                            rejectHintEl.textContent = `(all ${totalRows} selected)`;
                                                            rejectHintEl.className = 'text-success small ms-1';
                                                        }
                                                    }
                                                }

                                                rejectSelectAll?.addEventListener('change', function() {
                                                    const checked = this.checked;
                                                    rejectCheckboxes.forEach(cb => { cb.checked = checked; });
                                                    updateReassignButtons();
                                                });

                                                rejectCheckboxes.forEach(cb => {
                                                    cb.addEventListener('change', function() {
                                                        if (rejectSelectAll) {
                                                            rejectSelectAll.checked = rejectCheckboxes.length > 0 && rejectCheckboxes.every(c => c.checked);
                                                        }
                                                        updateReassignButtons();
                                                    });
                                                });

                                                reassignUserCheckboxes.forEach(cb => {
                                                    cb.addEventListener('change', updateReassignButtons);
                                                });

                                                reassignForm?.addEventListener('submit', function(e) {
                                                    const totalRows = rejectCheckboxes.length;
                                                    const checkedRows = rejectCheckboxes.filter(cb => cb.checked).length;
                                                    if (totalRows > 0 && checkedRows < totalRows) {
                                                        e.preventDefault();
                                                        alert('All remaining rejected records must be selected to redistribute.');
                                                    }
                                                });

                                                updateReassignButtons();
                                            });
                                        </script>
                                    @endif
                                </div>
                            </div>
                        </div>

                        <div class="col-12 col-lg-4">
                            <div class="card border-0 rounded-4 bg-white shadow-sm h-100 d-flex flex-column">
                                <div class="card-body flex-grow-1">
                                    <h6 class="small text-uppercase text-muted mb-2">Pending approvals</h6>
                                    <ul class="list-unstyled mb-0">
                                        @php $hasPending = false; @endphp
                                        @foreach($callers as $caller)
                                            @php $pending = (int) ($pendingCounts[$caller->id] ?? 0); @endphp
                                            @if($pending > 0 && ! in_array((int) $caller->id, $acceptedUserIds, true))
                                                @php $hasPending = true; @endphp
                                                <li class="d-flex justify-content-between align-items-center py-1">
                                                    <div class="small">
                                                        <strong>{{ $caller->username }}</strong>
                                                        @if(!empty($caller->name))
                                                            &nbsp;&mdash;&nbsp;<span class="text-muted">{{ $caller->name }}</span>
                                                        @endif
                                                    </div>
                                                    <span class="badge bg-secondary text-white small">{{ $pending }}</span>
                                                </li>
                                            @endif
                                        @endforeach
                                    </ul>
                                    @if(!$hasPending)
                                    <p class="text-muted small mb-0">No pending rows for this report.</p>
                                    @endif
                                    <p class="small text-muted mt-2">Each pending user receives one bundled notice for all rows they have been given; if those rows stay untouched for three days you will see them return to this widget for another redistribution round.</p>
                                </div>
                            </div>
                        </div>

                        <div class="col-12 col-lg-4">
                            <div class="card border-0 rounded-4 bg-white shadow-sm h-100 d-flex flex-column">
                                <div class="card-body flex-grow-1">
                                    <h3 class="h6 text-uppercase text-muted small mb-3">Approved assignments</h3>
                                    <ul class="list-unstyled mb-0">
                                        @php $hasApproved = false; @endphp
                                        @foreach($callers as $caller)
                                            @php $approved = (int) ($acceptedCounts[$caller->id] ?? 0); @endphp
                                            @if($approved > 0)
                                                @php $hasApproved = true; @endphp
                                                <li class="d-flex justify-content-between align-items-center py-1">
                                                    <div class="small">
                                                        <strong>{{ $caller->username }}</strong>
                                                        @if(!empty($caller->name))
                                                            &nbsp;&mdash;&nbsp;<span class="text-muted">{{ $caller->name }}</span>
                                                        @endif
                                                    </div>
                                                    <span class="badge bg-secondary text-white small">{{ $approved }}</span>
                                                </li>
                                            @endif
                                        @endforeach
                                    </ul>
                                    @if(!$hasApproved)
                                    <p class="text-muted small mb-0">No approved rows for this report yet.</p>
                                    @endif
                                    <p class="small text-muted mt-2">Accepted users see these counts plus any newly assigned rows that land on their desk; they may accept immediately or reject without a reason, and each rejection simply raises the pending/accepted counts again for the remaining teams.</p>
                                </div>
                            </div>
                        </div>
                    </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>

@endsection