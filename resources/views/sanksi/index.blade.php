@extends('layouts.app')

@section('title', 'Sanksi Pegawai')

@section('content')
@php $myRole = session('simpeg_user.userlevel'); $bisaKelola = in_array($myRole, ['1', '2']); @endphp

<div class="page-head">
    <div class="breadcrumb">Home / Sanksi Pegawai</div>
    <h1>Sanksi Pegawai</h1>
</div>

<div class="toolbar" style="flex-wrap:wrap; gap:10px;">
    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; flex:1;">
        <div class="search-box">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
            <input type="text" class="table-search-input" placeholder="Cari NIK, nama pegawai, jenis sanksi...">
        </div>
        <div style="display:inline-flex; gap:6px; flex-wrap:wrap;">
            <a href="{{ route('sanksi.index', ['sumber' => 'all']) }}" class="btn btn-sm {{ ($sumber ?? 'all') === 'all' ? 'btn-primary' : 'btn-outline' }}">
                Semua ({{ $countAll ?? count($sanksi) }})
            </a>
            <a href="{{ route('sanksi.index', ['sumber' => 'pengaduan']) }}" class="btn btn-sm {{ ($sumber ?? 'all') === 'pengaduan' ? 'btn-primary' : 'btn-outline' }}">
                Dari Pengaduan ({{ $countPengaduan ?? 0 }})
            </a>
            <a href="{{ route('sanksi.index', ['sumber' => 'non_pengaduan']) }}" class="btn btn-sm {{ ($sumber ?? 'all') === 'non_pengaduan' ? 'btn-primary' : 'btn-outline' }}">
                Di Luar Pengaduan ({{ $countNonPengaduan ?? 0 }})
            </a>
        </div>
    </div>
    @if ($bisaKelola)
        <a href="{{ route('sanksi.create') }}" class="btn btn-primary">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 5v14M5 12h14"/></svg>
            Tambah Sanksi (Di Luar Pengaduan)
        </a>
    @endif
</div>

<div class="table-card">
    <table class="data-table">
        <thead>
            <tr>
                <th>No</th>
                <th>Tgl. Sanksi</th>
                <th>NIK</th>
                <th>Nama Pegawai</th>
                <th>Sumber Sanksi</th>
                <th>Jenis Sanksi</th>
                <th>Keterangan</th>
                <th>Potongan (%)</th>
                @if ($bisaKelola)
                    <th style="width:1%"></th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse ($sanksi as $s)
                @php $dariPengaduan = !empty($s['is_dari_pengaduan']); @endphp
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ formatTglIndo($s['tanggal'] ?? null) }}</td>
                    <td class="cell-nik">{{ $s['nik'] ?? '-' }}</td>
                    <td class="cell-name">{{ $s['nama'] ?? '-' }}</td>
                    <td>
                        @if ($dariPengaduan)
                            <span style="display:inline-flex; align-items:center; gap:4px; padding:3px 9px; border-radius:999px; font-size:11px; font-weight:700; background:#fef2f2; color:#b91c1c; border:1px solid #fecaca; white-space:nowrap;">
                                Dari Pengaduan
                            </span>
                            @if (!empty($s['nomor_pengaduan']))
                                <div style="font-size:11px; color:#64748b; margin-top:2px;">{{ $s['nomor_pengaduan'] }}</div>
                            @endif
                        @else
                            <span style="display:inline-flex; align-items:center; gap:4px; padding:3px 9px; border-radius:999px; font-size:11px; font-weight:700; background:#f1f5f9; color:#334155; border:1px solid #cbd5e1; white-space:nowrap;">
                                Di Luar Pengaduan
                            </span>
                        @endif
                    </td>
                    <td>{{ $s['jenis_sanksi'] ?? '-' }}</td>
                    <td>
                        @if (!empty($s['nomor_sk']) && $s['nomor_sk'] !== '-')
                            <div style="font-size:11.5px; font-weight:700; color:#0284c7;">No. SK: {{ $s['nomor_sk'] }}</div>
                        @endif
                        {{ ($s['keterangan'] ?? '') ?: '-' }}
                    </td>
                    <td>{{ $s['potongan_persen'] ?? ($s['pot_persen'] ?? 0) }}%</td>
                    @if ($bisaKelola)
                        <td>
                            <div class="row-actions">
                                @if ($dariPengaduan && !empty($s['pengaduan_id']))
                                    <a href="{{ route('pengaduan.detail', $s['pengaduan_id']) }}" class="btn btn-outline btn-sm">Lihat Pengaduan</a>
                                @endif
                                <a href="{{ route('sanksi.edit', $s['id']) }}" class="btn btn-outline btn-sm">Edit</a>
                                <form action="{{ route('sanksi.destroy', $s['id']) }}" method="POST" onsubmit="return confirmSubmit(event, 'Hapus data sanksi ini?', 'Konfirmasi Hapus', 'danger', 'Ya, Hapus');" style="margin:0;">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-danger btn-sm">Hapus</button>
                                </form>
                            </div>
                        </td>
                    @endif
                </tr>
            @empty
                <tr>
                    <td colspan="9">
                        <div class="table-empty">Belum ada data sanksi pegawai.</div>
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
