@php
    $a = $absensi ?? [];
    $old = fn ($key, $default = '') => old($key, $a[$key] ?? $default);
@endphp

<div class="form-grid">
    <div class="form-group span-2">
        <label for="pegawai_id">Pegawai</label>
        <select id="pegawai_id" name="pegawai_id" required @if(isset($absensi)) disabled @endif>
            <option value="">-- Pilih Pegawai --</option>
            @foreach ($pegawaiList as $p)
                <option value="{{ $p['id'] }}" @selected((string) $old('pegawai_id') === (string) $p['id'])>{{ $p['nik'] }} - {{ $p['nama'] }} ({{ $p['jabatan'] }})</option>
            @endforeach
        </select>
        @if (isset($absensi))
            <input type="hidden" name="pegawai_id" value="{{ $absensi['pegawai_id'] }}">
        @endif
        @error('pegawai_id') <div class="form-error">{{ $message }}</div> @enderror
    </div>

    <div class="form-group">
        <label for="bulan">Bulan</label>
        <select id="bulan" name="bulan" required>
            @foreach ($bulanList as $val => $label)
                <option value="{{ $val }}" @selected((string) $old('bulan', $bulan ?? '') === (string) $val)>{{ $label }}</option>
            @endforeach
        </select>
        @error('bulan') <div class="form-error">{{ $message }}</div> @enderror
    </div>
    <div class="form-group">
        <label for="tahun">Tahun</label>
        <input type="number" id="tahun" name="tahun" value="{{ $old('tahun', $tahun ?? now()->year) }}" required>
        @error('tahun') <div class="form-error">{{ $message }}</div> @enderror
    </div>

    <div class="form-group">
        <label for="tgl_rekap_absen">Tgl. Rekap Absen</label>
        <input type="date" id="tgl_rekap_absen" name="tgl_rekap_absen" value="{{ $old('tgl_rekap_absen', now()->toDateString()) }}">
        @error('tgl_rekap_absen') <div class="form-error">{{ $message }}</div> @enderror
    </div>
    <div class="form-group">
        <label for="telat_a">07.30 - 08.00 (hr)</label>
        <input type="number" id="telat_a" name="telat_a" min="0" max="31" value="{{ $old('telat_a', 0) }}" required>
        @error('telat_a') <div class="form-error">{{ $message }}</div> @enderror
    </div>
    <div class="form-group">
        <label for="telat_b">08.01 - 08.30 (hr)</label>
        <input type="number" id="telat_b" name="telat_b" min="0" max="31" value="{{ $old('telat_b', 0) }}" required>
        @error('telat_b') <div class="form-error">{{ $message }}</div> @enderror
    </div>
    <div class="form-group">
        <label for="telat_c">08.31 - 09.00 (hr)</label>
        <input type="number" id="telat_c" name="telat_c" min="0" max="31" value="{{ $old('telat_c', 0) }}" required>
        @error('telat_c') <div class="form-error">{{ $message }}</div> @enderror
    </div>
    <div class="form-group">
        <label for="telat_d">&gt; 09.00 (hr)</label>
        <input type="number" id="telat_d" name="telat_d" min="0" max="31" value="{{ $old('telat_d', 0) }}" required>
        @error('telat_d') <div class="form-error">{{ $message }}</div> @enderror
    </div>
    <div class="form-group">
        <label for="pulang_cepat">Pulang Sblm 16.00 (hr)</label>
        <input type="number" id="pulang_cepat" name="pulang_cepat" min="0" max="31" value="{{ $old('pulang_cepat', 0) }}" required>
        @error('pulang_cepat') <div class="form-error">{{ $message }}</div> @enderror
    </div>
    <div class="form-group">
        <label for="no_in_out">No In - Out (hr)</label>
        <input type="number" id="no_in_out" name="no_in_out" min="0" max="31" value="{{ $old('no_in_out', 0) }}" required>
        @error('no_in_out') <div class="form-error">{{ $message }}</div> @enderror
    </div>
    <div class="form-group">
        <label for="apel_hari_besar">Apel Hari Besar (hr)</label>
        <input type="number" id="apel_hari_besar" name="apel_hari_besar" min="0" max="31" value="{{ $old('apel_hari_besar', 0) }}">
        @error('apel_hari_besar') <div class="form-error">{{ $message }}</div> @enderror
    </div>
</div>
<p style="font-size:12px; color:var(--text-muted); margin-top:12px;">
    Bobot potongan tunjangan prestasi sesuai regulasi SIMPEG: 07.30-08.00 (3%), 08.01-08.30 (5%), 08.31-09.00 (8%), &gt;09.00 (10%), Pulang Sblm 16.00 (2%), No In-Out (10%).
</p>
