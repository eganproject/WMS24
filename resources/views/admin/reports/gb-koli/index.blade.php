@extends('layouts.admin')

@section('title', 'Rincian Koli Gudang Besar')
@section('page_title', 'Rincian Koli Gudang Besar')

@section('content')
<div class="card mb-6">
    <div class="card-header border-0 pt-6">
        <div class="card-title">
            <div>
                <div class="fw-bolder fs-4">Rincian Koli {{ $warehouseLabel }}</div>
                <div class="text-muted fs-7">Koli ber-QR dari penerimaan yang masih ada di {{ $warehouseLabel }}, dikelompokkan per isi/koli. "Tanpa rincian" = stok pcs yang tidak punya QR koli (stok lama, dus dibuka, retur). "Tidak cocok" = total isi QR koli lebih besar dari stok pcs; cek fisik atau riwayat QR. Laporan ini hanya membaca data.</div>
            </div>
        </div>
    </div>
    <div class="card-body pt-0">
        <div class="row g-4">
            <div class="col-6 col-md-3"><div class="card bg-light h-100"><div class="card-body"><div class="text-muted fs-7">SKU dengan QR koli</div><div class="fs-2 fw-bolder" id="summary_with_koli">0</div></div></div></div>
            <div class="col-6 col-md-3"><div class="card bg-light h-100"><div class="card-body"><div class="text-muted fs-7">Total koli ber-QR</div><div class="fs-2 fw-bolder text-primary" id="summary_total_koli">0</div></div></div></div>
            <div class="col-6 col-md-3"><div class="card bg-light h-100"><div class="card-body"><div class="text-muted fs-7">SKU isi campur</div><div class="fs-2 fw-bolder text-info" id="summary_mixed">0</div></div></div></div>
            <div class="col-6 col-md-3"><div class="card bg-light-danger h-100"><div class="card-body"><div class="text-muted fs-7">SKU tidak cocok</div><div class="fs-2 fw-bolder text-danger" id="summary_mismatch">0</div></div></div></div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header border-0 pt-6">
        <div class="card-title"><h3 class="card-label fw-bolder">Per SKU</h3></div>
        <div class="card-toolbar w-100 justify-content-end">
            <div class="d-flex flex-wrap gap-3 justify-content-end">
                <input id="filter_search" class="form-control form-control-solid w-250px" placeholder="Cari SKU / nama" />
                <select id="filter_type" class="form-select form-select-solid w-200px">
                    <option value="">Semua SKU</option>
                    <option value="mismatch">Tidak cocok</option>
                    <option value="mixed">Isi campur</option>
                    <option value="with_koli">Punya QR koli</option>
                    <option value="untracked">Ada stok tanpa rincian</option>
                </select>
                <button id="filter_reset" type="button" class="btn btn-light">Reset</button>
            </div>
        </div>
    </div>
    <div class="card-body py-6">
        <div class="table-responsive">
            <table class="table align-middle table-row-dashed fs-6 gy-5" id="gb_koli_table">
                <thead><tr class="text-start text-gray-400 fw-bolder fs-7 text-uppercase gs-0">
                    <th>SKU</th><th>Nama Item</th><th class="text-end">Stok (pcs)</th><th>Koli ber-QR</th><th class="text-end">Isi QR (pcs)</th><th class="text-end">Tanpa Rincian (pcs)</th><th>Cek</th><th class="text-end">Aksi</th>
                </tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>

<div class="modal fade" id="gb_koli_units_modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content">
            <div class="modal-header">
                <h3 class="modal-title fw-bolder" id="gb_koli_units_title">Riwayat QR Koli</h3>
                <button type="button" class="btn btn-sm btn-icon btn-active-color-primary" data-bs-dismiss="modal"><span class="svg-icon svg-icon-1">&times;</span></button>
            </div>
            <div class="modal-body">
                @if($canUpdate)
                    <div class="alert alert-light-warning fs-7 mb-4">
                        Cek fisik dulu. Bila dus dengan QR tertentu sudah tidak ada di gudang, centang QR-nya lalu tandai "tidak ada". Bila dusnya ternyata masih ada, perbaiki stok pcs lewat opname/penyesuaian stok. Tindakan di sini hanya mengubah status QR, stok pcs tidak berubah.
                    </div>
                    <div class="d-flex flex-wrap gap-2 mb-4">
                        <input type="text" class="form-control form-control-solid flex-grow-1" id="gb_koli_reason" maxlength="500" placeholder="Alasan (wajib untuk tandai tidak ada), contoh: cek fisik 4 Des, dus sudah dipindah tanpa scan" />
                        <button type="button" class="btn btn-warning" id="btn_mark_missing">Tandai tidak ada</button>
                        <button type="button" class="btn btn-light" id="btn_restore">Kembalikan tersedia</button>
                    </div>
                @endif
                <div class="table-responsive" style="max-height:60vh;">
                    <table class="table table-row-dashed align-middle fs-7 gy-3">
                        <thead><tr class="text-gray-400 fw-bolder text-uppercase">@if($canUpdate)<th></th>@endif<th>QR Koli</th><th>Inbound</th><th class="text-end">Koli</th><th class="text-end">Isi</th><th>Status</th><th>Referensi</th></tr></thead>
                        <tbody id="gb_koli_units_body"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const tableEl = $('#gb_koli_table');
    const searchEl = document.getElementById('filter_search');
    const typeEl = document.getElementById('filter_type');
    const resetEl = document.getElementById('filter_reset');
    const unitsUrl = @json($unitsUrl);
    const updateUrl = @json($updateUrl);
    const canUpdate = @json($canUpdate);
    const csrfToken = '{{ csrf_token() }}';
    let currentItemId = null;
    const modalEl = document.getElementById('gb_koli_units_modal');
    const modal = modalEl && window.bootstrap ? new bootstrap.Modal(modalEl) : null;
    if (!tableEl.length || !$.fn.DataTable) return;

    const text = (value) => $('<div>').text(value ?? '').html();
    const num = (value) => Number(value || 0).toLocaleString('id-ID');
    const statusBadge = {
        available: 'badge-light-success', reserved: 'badge-light-primary', completed: 'badge-light-info',
        shipped: 'badge-light-dark', opened: 'badge-light-warning', not_received: 'badge-light-danger', missing: 'badge-light-danger',
    };

    const table = tableEl.DataTable({
        processing: true, serverSide: true, dom: 'rtip', order: [], ordering: false, pageLength: 25,
        ajax: { url: @json($dataUrl), dataSrc: (json) => {
            const summary = json.summary || {};
            document.getElementById('summary_with_koli').textContent = num(summary.sku_with_koli);
            document.getElementById('summary_total_koli').textContent = num(summary.total_koli);
            document.getElementById('summary_mixed').textContent = num(summary.sku_mixed);
            document.getElementById('summary_mismatch').textContent = num(summary.sku_mismatch);
            return json.data || [];
        }, data: (params) => { params.q = searchEl.value; params.filter = typeEl.value; } },
        columns: [
            { data: 'sku', render: (data) => `<span class="fw-bolder">${text(data)}</span>` },
            { data: 'name', render: (data, type, row) => `${text(data)}${row.standard_qty_per_koli ? `<div class="text-muted fs-8">Isi standar ${num(row.standard_qty_per_koli)}/koli</div>` : ''}` },
            { data: 'stock', className: 'text-end fw-bolder', render: num },
            { data: 'koli_breakdown', render: (groups) => (groups || []).length
                ? groups.map((g) => `<span class="badge badge-light-info me-1">${num(g.koli)} koli × ${num(g.qty_per_koli)}</span>`).join('')
                : '<span class="text-muted">-</span>' },
            { data: 'koli_qty', className: 'text-end', render: num },
            { data: 'untracked_qty', className: 'text-end', render: num },
            { data: 'mismatch', render: (mismatch) => mismatch
                ? '<span class="badge badge-light-danger">Tidak cocok</span>'
                : '<span class="badge badge-light-success">OK</span>' },
            { data: 'item_id', className: 'text-end', render: (id) => `<button type="button" class="btn btn-sm btn-light-primary btn-units" data-id="${id}">Riwayat QR</button>` },
        ],
    });

    const colspan = canUpdate ? 7 : 6;
    const loadUnits = async (id) => {
        currentItemId = id;
        const body = document.getElementById('gb_koli_units_body');
        body.innerHTML = `<tr><td colspan="${colspan}" class="text-center text-muted">Loading...</td></tr>`;
        try {
            const res = await fetch(unitsUrl.replace(':id', id), { headers: { 'Accept': 'application/json' } });
            const json = await res.json();
            document.getElementById('gb_koli_units_title').textContent = `Riwayat QR Koli ${json.sku || ''} - ${json.name || ''}`;
            const units = json.units || [];
            body.innerHTML = units.length ? units.map((u) => `
                <tr>
                    ${canUpdate ? `<td>${['available', 'missing'].includes(u.status) ? `<input type="checkbox" class="form-check-input unit-check" value="${u.id}" data-status="${u.status}" />` : ''}</td>` : ''}
                    <td class="fw-semibold">${text(u.code)}</td>
                    <td>${text(u.inbound_code)}<div class="text-muted fs-8">${text(u.inbound_at)}</div></td>
                    <td class="text-end">${num(u.koli_no)}</td>
                    <td class="text-end">${num(u.qty)}</td>
                    <td><span class="badge ${statusBadge[u.status] || 'badge-light'}">${text(u.status_label)}</span></td>
                    <td>${text(u.reference)}${u.missing_reason ? `<div class="text-muted fs-8">${text(u.missing_at || '')} ${text(u.missing_reason)}</div>` : ''}</td>
                </tr>`).join('') : `<tr><td colspan="${colspan}" class="text-center text-muted">Belum ada QR koli penerimaan untuk SKU ini.</td></tr>`;
        } catch (err) {
            body.innerHTML = `<tr><td colspan="${colspan}" class="text-center text-danger">Gagal memuat riwayat QR.</td></tr>`;
        }
    };

    tableEl.on('click', '.btn-units', (e) => {
        modal?.show();
        loadUnits(e.currentTarget.getAttribute('data-id'));
    });

    const updateUnits = async (action) => {
        const checked = Array.from(document.querySelectorAll('#gb_koli_units_body .unit-check:checked'));
        const wantStatus = action === 'missing' ? 'available' : 'missing';
        const ids = checked.filter((el) => el.dataset.status === wantStatus).map((el) => Number(el.value));
        if (!ids.length) {
            Swal.fire('Info', action === 'missing' ? 'Centang QR berstatus tersedia yang dusnya sudah tidak ada.' : 'Centang QR berstatus dinyatakan tidak ada.', 'info');
            return;
        }
        const reason = (document.getElementById('gb_koli_reason')?.value || '').trim();
        if (action === 'missing' && !reason) {
            Swal.fire('Info', 'Alasan wajib diisi.', 'info');
            return;
        }
        const confirm = await Swal.fire({
            icon: 'warning', showCancelButton: true, cancelButtonText: 'Batal',
            text: action === 'missing' ? `Tandai ${ids.length} QR koli sudah tidak ada di gudang? Stok pcs tidak berubah.` : `Kembalikan ${ids.length} QR koli menjadi tersedia?`,
            confirmButtonText: 'Ya, lanjutkan',
        });
        if (!confirm.isConfirmed) return;
        const res = await fetch(updateUrl, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
            body: JSON.stringify({ action, unit_ids: ids, reason }),
        });
        const json = await res.json().catch(() => ({}));
        Swal.fire(res.ok ? 'Berhasil' : 'Error', json.message || (res.ok ? 'Berhasil' : 'Gagal menyimpan'), res.ok ? 'success' : 'error');
        if (res.ok) {
            loadUnits(currentItemId);
            table.ajax.reload(null, false);
        }
    };
    document.getElementById('btn_mark_missing')?.addEventListener('click', () => updateUnits('missing'));
    document.getElementById('btn_restore')?.addEventListener('click', () => updateUnits('restore'));

    let timer;
    searchEl.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(() => table.ajax.reload(), 350); });
    typeEl.addEventListener('change', () => table.ajax.reload());
    resetEl.addEventListener('click', () => { searchEl.value = ''; typeEl.value = ''; table.ajax.reload(); });
});
</script>
@endpush
