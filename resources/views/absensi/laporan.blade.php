@extends('layouts.app')

@section('title', 'Laporan Absensi')

@section('content')
<div class="page-head">
    <div class="breadcrumb">Home / Laporan Penggajian / Laporan Absensi</div>
    <h1>Laporan Absensi</h1>
</div>

<div class="toolbar">
    <form method="GET" action="{{ route('absensi.laporan') }}" style="display:flex; gap:10px;">
        <select name="bulan" onchange="this.form.submit()" style="padding:9px 12px; border-radius:9px; border:1px solid var(--border); font-size:13px;">
            @foreach ($bulanList as $val => $label)
                <option value="{{ $val }}" @selected($bulan === $val)>{{ $label }}</option>
            @endforeach
        </select>
        <select name="tahun" onchange="this.form.submit()" style="padding:9px 12px; border-radius:9px; border:1px solid var(--border); font-size:13px;">
            @for ($y = now()->year; $y >= now()->year - 3; $y--)
                <option value="{{ $y }}" @selected($tahun === $y)>{{ $y }}</option>
            @endfor
        </select>
    </form>

    <div style="display:flex; gap:10px; align-items:center;">
        <div class="search-box">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
            <input type="text" class="table-search-input" placeholder="Cari NIK, nama, unit kerja...">
        </div>
        <button type="button" class="btn btn-outline" onclick="window.print()">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M6 9V3h12v6"/><path d="M6 18h12v4H6z"/><rect x="4" y="9" width="16" height="9" rx="1"/></svg>
            Cetak
        </button>
    </div>
</div>

<div class="stat-grid" style="grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));">
    <div class="stat-card">
        <div class="label">Total Pegawai</div>
        <div class="value">{{ $rekap['total_pegawai'] }}</div>
    </div>
    <div class="stat-card">
        <div class="label">07.30 - 08.00</div>
        <div class="value">{{ $rekap['total_telat_a'] ?? 0 }}</div>
    </div>
    <div class="stat-card">
        <div class="label">08.01 - 08.30</div>
        <div class="value">{{ $rekap['total_telat_b'] ?? 0 }}</div>
    </div>
    <div class="stat-card">
        <div class="label">08.31 - 09.00</div>
        <div class="value">{{ $rekap['total_telat_c'] ?? 0 }}</div>
    </div>
    <div class="stat-card">
        <div class="label">&gt; 09.00</div>
        <div class="value">{{ $rekap['total_telat_d'] ?? 0 }}</div>
    </div>
    <div class="stat-card">
        <div class="label">No In - Out</div>
        <div class="value">{{ $rekap['total_no_in_out'] ?? 0 }}</div>
    </div>
</div>

<div class="table-card" style="overflow-x:auto;">
    <table class="data-table">
        <thead>
            <tr>
                <th>No</th>
                <th>NIK</th>
                <th>Nama</th>
                <th>Unit Kerja</th>
                <th style="text-align:center;">07.30 - 08.00</th>
                <th style="text-align:center;">08.01 - 08.30</th>
                <th style="text-align:center;">08.31 - 09.00</th>
                <th style="text-align:center;">&gt; 09.00</th>
                <th style="text-align:center;" title="Pulang Sebelum 16.00">Pulang Sblm 16.00</th>
                <th style="text-align:center;" title="No In - Out">No In - Out</th>
                <th style="text-align:center;" title="Apel Hari Besar">AHB</th>
                <th style="text-align:center;" title="Alpha">A</th>
                <th style="text-align:center;" title="Izin Keterangan">I</th>
                <th style="text-align:center;" title="Izin Tanpa Keterangan">ItK</th>
                <th style="text-align:center;" title="Sakit Keterangan">S</th>
                <th style="text-align:center;" title="Sakit Tanpa Keterangan">StD</th>
                <th style="text-align:center;" title="Dinas Luar">DL</th>
                <th style="text-align:center;">Cuti</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($absensi as $a)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td class="cell-nik">{{ $a['nik'] }}</td>
                    <td class="cell-name">{{ $a['nama'] }}</td>
                    <td>{{ $a['unit_kerja'] }}</td>
                    <td style="text-align:center;">{{ $a['telat_a'] ?? 0 }}</td>
                    <td style="text-align:center;">{{ $a['telat_b'] ?? 0 }}</td>
                    <td style="text-align:center;">{{ $a['telat_c'] ?? 0 }}</td>
                    <td style="text-align:center;">{{ $a['telat_d'] ?? 0 }}</td>
                    <td style="text-align:center;">{{ $a['pulang_cepat'] ?? 0 }}</td>
                    <td style="text-align:center;">{{ $a['no_in_out'] ?? 0 }}</td>
                    <td style="text-align:center;">{{ $a['apel_hari_besar'] ?? 0 }}</td>
                    <td style="text-align:center;">{{ $a['alpha_pres'] ?? 0 }}</td>
                    <td style="text-align:center;">{{ $a['izin_ket'] ?? 0 }}</td>
                    <td style="text-align:center;">{{ $a['izin_non_ket'] ?? 0 }}</td>
                    <td style="text-align:center;">{{ $a['sakit_ket'] ?? 0 }}</td>
                    <td style="text-align:center;">{{ $a['sakit_non_ket'] ?? 0 }}</td>
                    <td style="text-align:center;">{{ $a['dinas_luar'] ?? 0 }}</td>
                    <td style="text-align:center;">{{ $a['cuti'] ?? 0 }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="18">
                        <div class="table-empty">Belum ada data absensi untuk {{ $bulanList[$bulan] }} {{ $tahun }}.</div>
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
