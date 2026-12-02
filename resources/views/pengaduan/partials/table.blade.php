<table class="data-table">
    <thead>
        <tr>
            <th>No. Pengaduan</th>
            <th>Pelapor</th>
            <th>Kategori & Terlapor</th>
            <th>Judul Pengaduan</th>
            <th>Status Alur</th>
            <th style="text-align:center;">Aksi</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($items as $item)
            @php
                $statusName = $item->status ?? 'menungguKadiv';
                $statusLabels = [
                    'menungguKadiv' => 'Menunggu Kadiv',
                    'menungguVerifikasiKadiv' => 'Menunggu Verifikasi Kadiv',
                    'reviewKspi' => 'Review KSPI',
                    'menungguReviewKspi' => 'Menunggu Review KSPI',
                    'menungguDirutTahap1' => 'Menunggu Dirut (Tahap 1)',
                    'menungguPilihEksekutor' => 'Menunggu Pilih Eksekutor',
                    'investigasiBerjalan' => 'Investigasi Berjalan',
                    'revisiInvestigasi' => 'Revisi Investigasi',
                    'menungguDirutTahap2' => !empty($item->catatan_peninjauan_kembali) ? 'Menunggu Dirut (Tahap 3)' : 'Menunggu Dirut (Tahap 2)',
                    'menungguDirutTahap3' => 'Menunggu Dirut (Tahap 3)',
                    'tindakLanjutBerjalan' => 'Tindak Lanjut Berjalan',
                    'menungguSdm' => 'Menunggu SDM',
                    'selesai' => 'Selesai',
                    'arsip' => 'Diarsipkan',
                    'ditolakDirektur' => 'Ditolak Direktur',
                ];
                $statusBadges = [
                    'menungguKadiv' => 'background:#f1f5f9; color:#475569; border:1px solid #cbd5e1;',
                    'menungguVerifikasiKadiv' => 'background:#f1f5f9; color:#475569; border:1px solid #cbd5e1;',
                    'reviewKspi' => 'background:#e0f2fe; color:#0369a1; border:1px solid #bae6fd;',
                    'menungguReviewKspi' => 'background:#e0f2fe; color:#0369a1; border:1px solid #bae6fd;',
                    'menungguDirutTahap1' => 'background:#ffedd5; color:#c2410c; border:1px solid #fed7aa;',
                    'menungguDirutTahap2' => 'background:#ffedd5; color:#c2410c; border:1px solid #fed7aa;',
                    'menungguDirutTahap3' => 'background:#fef3c7; color:#b45309; border:1px solid #fde68a;',
                    'menungguPilihEksekutor' => 'background:#e0f2fe; color:#0369a1; border:1px solid #bae6fd;',
                    'investigasiBerjalan' => 'background:#e0f2fe; color:#0369a1; border:1px solid #bae6fd;',
                    'revisiInvestigasi' => 'background:#fef3c7; color:#b45309; border:1px solid #fde68a;',
                    'tindakLanjutBerjalan' => 'background:#e0f2fe; color:#0369a1; border:1px solid #bae6fd;',
                    'menungguSdm' => 'background:#ffedd5; color:#c2410c; border:1px solid #fed7aa;',
                    'selesai' => 'background:#dcfce7; color:#15803d; border:1px solid #bbf7d0;',
                    'arsip' => 'background:#f1f5f9; color:#64748b; border:1px solid #cbd5e1;',
                    'ditolakDirektur' => 'background:#fee2e2; color:#b91c1c; border:1px solid #fecaca;',
                ];
                $badgeStyle = $statusBadges[$statusName] ?? 'background:#f1f5f9; color:#475569;';
                $badgeLabel = $statusLabels[$statusName] ?? $statusName;

                // Pembatasan visibilitas pelapor (sinkron dengan mobile):
                // Hanya KSPI dan Kadiv yang boleh melihat identitas pelapor di tabel daftar.
                $bolehLihatPelaporTabel = in_array($myRole ?? 'pegawai', ['kspi', 'kadiv']);
            @endphp
            <tr>
                <td>
                    <strong style="color:#0d2c6e;">{{ $item->nomor_pengaduan ?? ('PGD-' . $item->id) }}</strong><br>
                    <small style="color:var(--text-muted);">{{ date('d M Y H:i', strtotime($item->created_at ?? now())) }}</small>
                </td>
                <td>
                    @if (!empty($item->anonim))
                        <span style="background:#fee2e2; color:#991b1b; padding:2px 8px; border-radius:12px; font-size:11px; font-weight:700;">Anonim</span>
                    @elseif ($bolehLihatPelaporTabel)
                        <strong>{{ $item->nama_pegawai ?? '-' }}</strong><br>
                        <small style="color:var(--text-muted);">NIK: {{ $item->nik ?? '-' }}</small>
                    @else
                        <span style="color:#64748b; font-size:12px; font-style:italic;">🔒 Dilindungi</span>
                    @endif
                </td>
                <td>
                    <span style="font-size:11.5px; font-weight:600; color:#0369a1; background:#f0f9ff; padding:2px 6px; border-radius:4px;">{{ $item->kategori ?? 'Umum' }}</span><br>
                    <small style="color:#334155;">Terlapor: <strong>{{ $item->pihak_terlapor ?? '-' }}</strong></small>
                </td>
                <td style="max-width:240px;">
                    <div style="font-weight:600; color:#1e293b; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">{{ $item->judul }}</div>
                    <small style="color:var(--text-muted); display:block; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">{{ $item->deskripsi }}</small>
                </td>
                <td>
                    @php
                        // Hitung tahapan 1..4 sama seperti di Flutter
                        $stage = match($statusName) {
                            'menungguKadiv', 'menungguVerifikasiKadiv' => 1,
                            'reviewKspi', 'menungguReviewKspi', 'menungguDirutTahap1', 'menungguPilihEksekutor' => 2,
                            'investigasiBerjalan', 'revisiInvestigasi', 'menungguDirutTahap2', 'tindakLanjutBerjalan', 'menungguSdm' => 3,
                            default => 4,
                        };
                        $isArsip = ($statusName === 'arsip');
                    @endphp

                    <div style="margin-bottom:6px; display:flex; align-items:center; flex-wrap:wrap; gap:4px;">
                        <span style="{{ $badgeStyle }} font-size:11.5px; font-weight:700; padding:3px 8px; border-radius:12px; display:inline-block;">
                            {{ $badgeLabel }}
                        </span>
                        @if (!empty($item->kesimpulan_investigasi))
                            @if ($item->kesimpulan_investigasi === 'terbukti')
                                <span style="background:#dcfce7; color:#15803d; border:1px solid #bbf7d0; font-size:10.5px; font-weight:800; padding:2px 6px; border-radius:10px; display:inline-block;">Terbukti</span>
                            @else
                                <span style="background:#fee2e2; color:#b91c1c; border:1px solid #fecaca; font-size:10.5px; font-weight:800; padding:2px 6px; border-radius:10px; display:inline-block;">Tidak Terbukti</span>
                            @endif
                        @endif
                    </div>

                    <!-- Mini Stepper 4 Tahap -->
                    <div style="display:flex; align-items:center; gap:3px; max-width:180px;">
                        @for ($s = 1; $s <= 4; $s++)
                            @php
                                $dotColor = ($s < $stage || ($s === 4 && $stage === 4)) 
                                    ? ($isArsip && $s === 4 ? '#64748b' : '#22c55e') 
                                    : ($s === $stage ? '#0284c7' : '#cbd5e1');
                            @endphp
                            <div style="flex:1; height:4px; border-radius:2px; background:{{ $dotColor }};" title="Tahap {{ $s }}: {{ ['1' => 'Diajukan', '2' => 'Diverifikasi', '3' => 'Diproses', '4' => 'Selesai'][$s] }}"></div>
                        @endfor
                    </div>
                    <div style="font-size:10px; color:#64748b; margin-top:2px;">
                        Tahap {{ $stage }}/4: {{ ['1' => 'Diajukan', '2' => 'Diverifikasi', '3' => 'Diproses', '4' => ($isArsip ? 'Diarsipkan' : 'Selesai')][$stage] }}
                    </div>

                    @if (!empty($item->keterangan_terakhir))
                        <div style="margin-top:6px; background:#eff6ff; border:1px solid #bfdbfe; border-radius:6px; padding:4px 8px; font-size:11px; color:#1e40af; line-height:1.3; max-width:230px;">
                            <strong>Catatan:</strong> {{ Str::limit(trim(str_replace(['•', '·'], '-', $item->keterangan_terakhir)), 70) }}
                        </div>
                    @endif
                </td>
                <td style="text-align:center;">
                    <div style="display:inline-flex; align-items:center; gap:6px; justify-content:center;">
                        <a href="{{ route('pengaduan.surat', $item->id) }}" target="_blank" 
                           style="background:#f1f5f9; color:#0d2c6e; border:1px solid #cbd5e1; padding:6px 10px; border-radius:6px; font-size:12px; font-weight:600; text-decoration:none; display:inline-flex; align-items:center; gap:4px;"
                           title="Format Lembar Surat & Ekspor PDF">
                            Surat
                        </a>
                        <a href="{{ route('pengaduan.detail', $item->id) }}" 
                           style="background:#0d2c6e; color:#fff; padding:6px 12px; border-radius:6px; font-size:12px; font-weight:600; text-decoration:none; display:inline-flex; align-items:center; gap:4px;">
                            Lihat & Proses ➔
                        </a>
                    </div>
                </td>
            </tr>
        @empty
            <tr>
                <td colspan="6">
                    <div class="table-empty" style="text-align:center; padding:30px 10px; color:var(--text-muted);">
                        Belum ada data pengaduan pada daftar ini.
                    </div>
                </td>
            </tr>
        @endforelse
    </tbody>
</table>
