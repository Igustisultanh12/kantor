@php
    $bulanBaku = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
    ];

    $bulanRomawiList = [
        1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI',
        7 => 'VII', 8 => 'VIII', 9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII'
    ];

    $formatTglBaku = function($date) use ($bulanBaku) {
        if (!$date) return '-';
        $c = \Carbon\Carbon::parse($date);
        $m = (int)$c->format('n');
        $bln = $bulanBaku[$m] ?? $c->format('F');
        return $c->format('j') . ' ' . $bln . ' ' . $c->format('Y');
    };

    // Bulan & tahun dari data spJaga
    $blnAngka = (int)($spJaga->bulan ?: ($spJaga->tmt_mulai ? \Carbon\Carbon::parse($spJaga->tmt_mulai)->format('n') : 1));
    $tahunAngka = (int)($spJaga->tahun ?: ($spJaga->tmt_mulai ? \Carbon\Carbon::parse($spJaga->tmt_mulai)->format('Y') : 2026));

    $namaBulanBaku = $bulanBaku[$blnAngka] ?? 'Januari';
    $namaBulanTahun = strtoupper($namaBulanBaku . ' ' . $tahunAngka);
    $romawiBaku = $spJaga->bulan_romawi ?: ($bulanRomawiList[$blnAngka] ?? 'IX');

    $nomorUrutVal = $spJaga->nomor_urut ?: '29';
    if (!empty($spJaga->nomor_sprin)) {
        $nomorSprinBaku = $spJaga->nomor_sprin;
    } else {
        $nomorSprinBaku = "Sprin/ {$nomorUrutVal} /{$romawiBaku}/{$tahunAngka}";
    }

    $tmtMulai = $spJaga->tmt_mulai ? \Carbon\Carbon::parse($spJaga->tmt_mulai)->format('d') : '01';
    $tmtSelesai = $spJaga->tmt_selesai ? $formatTglBaku($spJaga->tmt_selesai) : ('30 ' . $namaBulanBaku . ' ' . $tahunAngka);
    $tglSuratBaku = $spJaga->tanggal_surat ? $formatTglBaku($spJaga->tanggal_surat) : ('30 ' . $namaBulanBaku . ' ' . $tahunAngka);
@endphp
@php
    $namaPasiops = $pasiopsNama ?? ($spJaga->penandatangan_nama ?: 'Roni Sumantri');
    $pangkatPasiops = $pasiopsPangkatNrp ?? ($spJaga->penandatangan_pangkat_nrp ?: 'Mayor Laut (P) NRP 17456/P');
    $adaQr = $spJaga->ttd_type === 'tte' && $spJaga->status === 'published' && !empty($qr_base64);

    // Tanggal surat dipisah: angka hari di tengah ruang kosong, bulan & tahun di ujung kanan garis
    [$tglHari, $tglBulanTahun] = array_pad(explode(' ', $tglSuratBaku, 2), 2, '');

    // Perwira nonaktif tidak dicetak, kecuali sudah punya tanggal jaga (dinonaktifkan di tengah bulan)
    $perwiraLampiran = collect($spJaga->perwiras ?? [])->filter(fn ($p) => $p->aktif !== false || $p->punyaTanggal())->values();
    $hasTgl7 = $perwiraLampiran->contains(fn ($p) => !in_array(trim((string) $p->tgl_7), ['', '-'], true));
    $jumlahKolomTgl = $hasTgl7 ? 7 : 6;
    $lebarKolomTgl = round(33.5 / $jumlahKolomTgl, 2);

    // Logo hitam-putih dari SP resmi (Word Juni 2026), proporsi hampir persegi 186x181 px
    $logoSrc = collect(['images/logo_sp_jaga.png', 'images/logo_tni_al_bw.png', 'images/logo_tni_al.png'])
        ->map(fn ($f) => public_path($f))->first(fn ($f) => file_exists($f)) ?? '';
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Surat Perintah Jaga - {{ $nomorSprinBaku }}</title>
    {{--
        Format mengikuti SP Jaga resmi (dokumen Word "7. Juni 2026"), dicetak di kertas A4:
        margin atas 2 cm, kanan 1,5 cm, bawah 1,3 cm, kiri 2,5 cm (lebar isi 17 cm);
        Arial 12 pt (kop, judul SP, DIPERINTAHKAN & judul lampiran 1: 11 pt; tabel lampiran 2: 10 pt);
        spasi tunggal; satu baris kosong (~0,49 cm) antar-bagian seperti di dokumen.
    --}}
    <style>
        @page { size: A4 portrait; margin: 2cm 1.5cm 1.3cm 2.5cm; }

        body { font-family: Arial, Helvetica, sans-serif; font-size: 12pt; line-height: 1.15; color: #000; margin: 0; padding: 0; }
        table { border-collapse: collapse; }
        td, th { padding: 0; vertical-align: top; }
        .page-break { page-break-before: always; }
        .center { text-align: center; }
        .justify { text-align: justify; }
        .baris { height: 0.49cm; }          /* satu baris kosong Arial 12 pt spasi tunggal */

        /* Kop kiri: 11 pt, teks di tengah, garis bawah selebar kop */
        .kop { width: 8.1cm; font-size: 11pt; text-align: center; white-space: nowrap; }
        .kop .garis { border-bottom: 0.75pt solid #000; margin-top: 1pt; }

        /* Konsideran / diktum: label 3,85 cm + titik dua 0,4 cm, isi mulai 4,25 cm */
        .diktum { width: 100%; }
        .diktum td.label { width: 3.85cm; }
        .diktum td.titik { width: 0.4cm; }
        .diktum td.isi { text-align: justify; }
        
        /* Blok tanda tangan kanan (kotak teks di sisi kanan, teks di tengah) */
        .ttd { margin-left: 8cm; width: 9cm; text-align: center; white-space: nowrap; }
        .ttd-ruang { height: 1.47cm; }      /* 3 baris kosong (TTD basah) */
        .ttd-qr { padding: 2pt 0; text-align: center; }   /* QR TTE: tinggi mengikuti QR, tidak menimpa nama */
        .qr { width: 1.9cm; height: 1.9cm; }

        /* Tabel lampiran: garis 0,5 pt */
        .grid { width: 100%; table-layout: fixed; }
        .grid th, .grid td { border: 0.5pt solid #000; padding: 1pt 4pt; vertical-align: middle; }
        .grid th { font-weight: normal; text-align: center; }

        .catatan { width: 100%; }
        .catatan td { text-align: justify; }
        .garis-bawah { border-bottom: 0.75pt solid #000; }
    </style>
</head>
<body>

    {{-- ===================================================================== --}}
    {{-- HALAMAN 1: SURAT PERINTAH                                              --}}
    {{-- ===================================================================== --}}
    <div class="kop">
        <div>KOMANDO DAERAH TNI ANGKATAN LAUT V</div>
        <div>DETASEMEN INTELIJEN</div>
        <div class="garis"></div>
    </div>

    {{-- Logo 2,43 cm; ruang sampai judul dipadatkan agar satu halaman A4 --}}
    <div class="center" style="margin-top: 0.15cm; height: 3cm;">
        @if($logoSrc)
            <img src="{{ $logoSrc }}" style="width: 2.43cm; height: auto;" alt="Logo TNI AL" />
        @endif
    </div>

    <div class="center" style="font-size: 11pt;">SURAT PERINTAH</div>
    <div class="center">Nomor: {{ $nomorSprinBaku }}</div>
    <div class="baris"></div>

    <table class="diktum">
        <tr>
            <td class="label">Menimbang</td>
            <td class="titik">:</td>
            <td class="isi">bahwa dalam rangka melaksanakan tugas jaga Siaga Sintel Kepada Perwira Sintel/Den Intel/Pam Denma Kodaeral V, maka perlu dikeluarkan surat perintah.</td>
        </tr>
        <tr><td colspan="3" class="baris"></td></tr>
        <tr>
            <td class="label">Dasar</td>
            <td class="titik">:</td>
            <td class="isi">Prosedur Tetap Dankodaeral V Nomor Protap/01/II/2015 tanggal 18 Maret 2015 tentang Pengamanan Basis TNI AL dan Obyek Vital di Ujung Surabaya.</td>
        </tr>
    </table>

    <div class="baris"></div>
    <div class="center" style="font-size: 11pt;">DIPERINTAHKAN</div>
    <div class="baris"></div>

    <table class="diktum">
        <tr>
            <td class="label">Kepada</td>
            <td class="titik">:</td>
            <td class="isi">{{ $penerimaDiktumKepada ?? (($spJaga->perwira_tertua_pangkat_nrp ?: 'Kapten Laut (P)') . ' ' . ($spJaga->perwira_tertua_nama ?: 'Indra Gunawan')) }}, {{ $perwiraTertuaJabatan ?? ($spJaga->perwira_tertua_jabatan ?: 'Dan Unit 1 Lid Den Intel Kodaeral V') }}, beserta {{ $totalPengikut ?? ($spJaga->total_personel_count > 1 ? $spJaga->total_personel_count - 1 : 26) }} ({{ $totalPengikutTerbilang ?? ($spJaga->total_personel_terbilang ?: 'Dua puluh enam') }}) orang sesuai lampiran.</td>
        </tr>
        <tr><td colspan="3" class="baris"></td></tr>
        <tr>
            <td class="label">Untuk</td>
            <td class="titik">:</td>
            <td class="isi">
                <div>1.&nbsp;&nbsp;&nbsp;Seterimanya surat perintah ini disamping tugas dan tanggungjawab yang ada, ditunjuk menjabat sebagai Perwira Siaga dan Anggota Siaga Sintel Kodaeral V sesuai dengan Jadwal terlampir.</div>
                <div class="baris"></div>
                <div>2.&nbsp;&nbsp;&nbsp;Pelaksanaan TMT {{ $tmtMulai }} s.d. {{ $tmtSelesai }}</div>
                <div class="baris"></div>
                <div>3.&nbsp;&nbsp;&nbsp;Melaksanakan perintah ini dengan penuh rasa tanggung jawab, serta melaporkan hasil pelaksanaannya kepada Asintel Dankodaeral V dan Danden Intel Kodaeral V.</div>
            </td>
        </tr>
    </table>

    <div class="baris"></div>
    <div>Selesai.</div>
    <div class="baris"></div>

    {{-- Dikeluarkan di / pada tanggal, bergaris bawah --}}
    <table style="margin-left: 8.1cm; width: 8.9cm;">
        <tr><td style="width: 3cm;">Dikeluarkan di</td><td>Surabaya</td></tr>
        <tr><td class="garis-bawah">pada tanggal</td><td class="garis-bawah"><table style="width: 100%;"><tr><td class="center">{{ $tglHari }}</td><td style="text-align: right; white-space: nowrap; width: 1%;">{{ $tglBulanTahun }}</td></tr></table></td></tr>
    </table>

    <table style="width: 100%; margin-top: 0.1cm;">
        <tr>
            {{-- Tembusan: sejajar baris pangkat penandatangan --}}
            <td style="width: 8cm; vertical-align: bottom;">Tembusan:</td>
            <td class="center" style="white-space: nowrap;">
                <div>a.n. Komandan Detasemen Intelijen Kodaeral V,</div>
                <div>Pasiops,</div>
                @if($adaQr)
                    <div class="ttd-qr"><img src="{{ $qr_base64 }}" class="qr" alt="QR TTE" /></div>
                @else
                    <div class="ttd-ruang"></div>
                @endif
                <div>{{ $namaPasiops }}</div>
                <div>{{ $pangkatPasiops }}</div>
            </td>
        </tr>
    </table>
    <div class="baris"></div>
    <table style="width: 5.2cm;">
        <tr><td style="width: 0.7cm;">1.</td><td>Asintel Dankodaeral V</td></tr>
        <tr><td class="garis-bawah">2.</td><td class="garis-bawah">Dandenma Kodaeral V</td></tr>
    </table>
    @if($adaQr)
        <div style="font-size: 7pt; margin-top: 0.2cm; text-align: right;">TTE VALID: {{ $spJaga->verification_code }}</div>
    @endif

    {{-- ===================================================================== --}}
    {{-- HALAMAN 2: LAMPIRAN 1 - DAFTAR NAMA PERWIRA JAGA                       --}}
    {{-- ===================================================================== --}}
    <div class="page-break"></div>
    <table style="width: 100%;">
        <tr>
            <td style="width: 9.3cm;">
                <div class="kop" style="width: 8.25cm;">
                    <div>KOMANDO DAERAH TNI ANGKATAN LAUT V</div>
                    <div>DETASEMEN INTELIJEN</div>
                    <div class="garis"></div>
                </div>
            </td>
            <td>
                <table style="width: 100%;">
                    <tr><td colspan="2" style="white-space: nowrap;">Lampiran Sprin Danden Intel Kodaeral V</td></tr>
                    <tr><td style="width: 1.9cm;">Nomor</td><td>{{ $nomorSprinBaku }}</td></tr>
                    <tr><td class="garis-bawah">Tanggal</td><td class="garis-bawah"><table style="width: 100%;"><tr><td class="center">{{ $tglHari }}</td><td style="text-align: right; white-space: nowrap; width: 1%;">{{ $tglBulanTahun }}</td></tr></table></td></tr>
                </table>
            </td>
        </tr>
    </table>
    <div class="baris"></div>
    <div class="baris"></div>

    <div class="center" style="font-size: 11pt;">DAFTAR NAMA PERWIRA JAGA SINTEL KODAERAL V</div>
    <div class="center" style="font-size: 11pt;">JL. STASIUN BENTENG UJUNG SURABAYA BULAN {{ $namaBulanTahun }}</div>
    <div class="baris"></div>

    {{-- Perbandingan lebar kolom sesuai dokumen: NO 6,1% / NAMA 22,7% / PANGKAT 23,5% / NRP 14,2% / TANGGAL 33,5% --}}
    <table class="grid">
        <thead>
            <tr style="font-size: 11pt;">
                <th style="width: 6.1%;">NO.</th>
                <th style="width: 22.7%;">N A M A</th>
                <th style="width: 23.5%;">PANGKAT, KORPS</th>
                <th style="width: 14.2%;">NRP</th>
                <th colspan="{{ $jumlahKolomTgl }}" style="width: 33.5%;">{{ $namaBulanTahun }}<br>TANGGAL</th>
            </tr>
        </thead>
        <tbody>
            @forelse($perwiraLampiran as $idx => $perwira)
            <tr style="line-height: 2;">
                <td>{{ $idx + 1 }}.</td>
                <td>{{ $perwira->nama }}</td>
                <td>{{ $perwira->pangkat_korps }}</td>
                <td class="center">{{ $perwira->nrp }}</td>
                @for($k = 1; $k <= $jumlahKolomTgl; $k++)
                    <td style="width: {{ $lebarKolomTgl }}%;">{{ $perwira->{"tgl_{$k}"} ?: '-' }}</td>
                @endfor
            </tr>
            @empty
            <tr><td colspan="{{ 4 + $jumlahKolomTgl }}" class="center">Belum ada daftar perwira jaga.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="baris"></div>
    <div class="baris"></div>
    <div class="justify">Catatan:</div>
    <table class="catatan">
        <tr><td style="width: 0.635cm;"></td><td style="width: 0.635cm;">1.</td><td>Perwira Siaga Intel bertanggung jawab atas keamanan dan kebersihan kantor Sintel dan Kantor Tim Intel.</td></tr>
        <tr><td></td><td>2.</td><td>Apabila anggota Jaga yang melaksanakan ijin/cuti, sehari sebelumnya laporan kepada Wadantim/Pasops.</td></tr>
        <tr><td></td><td>3.</td><td>Apabila ada pertukaran/ganti jaga harap melaporkan ke Wadantim/Pasops.</td></tr>
    </table>

    <div class="baris"></div>
    <div class="baris"></div>
    <div class="ttd" style="margin-left: 7.8cm; width: 9.2cm;">
        <div>a.n. Komandan Detasemen Intelijen Kodaeral V,</div>
        <div>Pasiops,</div>
        @if($adaQr)
            <div class="ttd-qr"><img src="{{ $qr_base64 }}" class="qr" alt="QR TTE" /></div>
        @else
            <div class="ttd-ruang"></div>
        @endif
        <div>{{ $namaPasiops }}</div>
        <div>{{ $pangkatPasiops }}</div>
    </div>

    {{-- ===================================================================== --}}
    {{-- HALAMAN 3: LAMPIRAN 2 - DAFTAR NAMA ANGGOTA JAGA                       --}}
    {{-- ===================================================================== --}}
    <div class="page-break"></div>
    <div class="kop" style="width: 8.23cm;">
        <div>KOMANDO DAERAH TNI ANGKATAN LAUT V</div>
        <div>DETASEMEN INTELIJEN</div>
        <div class="garis"></div>
    </div>
    <div class="baris"></div>

    <div class="center" style="font-weight: bold;">DAFTAR NAMA ANGGOTA JAGA SINTEL KODAERAL V</div>
    <div class="center" style="font-weight: bold;">JL. STASIUN BENTENG UJUNG SURABAYA BULAN {{ $namaBulanTahun }}</div>
    <div class="baris"></div>

    {{-- Perbandingan lebar kolom mengikuti dokumen (5,1 / 25,6 / 18,2 / 17,2 / 20,5 / 13,4 %), kolom NRP/NIP sedikit dilebarkan agar NIP 18 digit muat di A4; Arial 10 pt --}}
    <table class="grid" style="font-size: 10pt;">
        <thead>
            <tr style="line-height: 1.5;">
                <th style="width: 5.1%; font-weight: bold;">NO</th>
                <th style="width: 23.4%; font-weight: bold;">TANGGAL</th>
                <th style="width: 18.2%; font-weight: bold;">NAMA</th>
                <th style="width: 17.2%; font-weight: bold;">PANGKAT/<br>KORPS</th>
                <th style="width: 22.7%; font-weight: bold;">NRP/NIP</th>
                <th style="width: 13.4%; font-weight: bold;">KET</th>
            </tr>
            <tr style="line-height: 1.5;">
                @foreach([1, 2, 3, 4, 5, 6] as $n)
                    <th style="font-weight: bold;">{{ $n }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($spJaga->anggotas as $idx => $divisi)
                @php
                    $items = is_array($divisi->anggota_items) ? $divisi->anggota_items : json_decode($divisi->anggota_items, true) ?? [];
                    $tglClean = preg_replace('/[A-Za-z]+\s+[0-9]{4}/i', $namaBulanTahun, (string) $divisi->tanggal_list_text);
                    if (!str_contains($tglClean, $namaBulanTahun)) {
                        $tglClean .= ' ' . $namaBulanTahun;
                    }
                @endphp
                <tr>
                    <td class="center">{{ $idx + 1 }}.</td>
                    <td style="font-weight: bold;">{{ $tglClean }}</td>
                    <td>@foreach($items as $item)<div>{{ $item['nama'] ?? '-' }}</div>@endforeach</td>
                    <td>@foreach($items as $item)<div>{{ $item['pangkat_korps'] ?? '-' }}</div>@endforeach</td>
                    <td>@foreach($items as $item)<div>{{ $item['nrp_nip'] ?? '-' }}</div>@endforeach</td>
                    <td>@foreach($items as $item)<div>{{ $item['role_jaga'] ?? 'ANGGOTA' }}</div>@endforeach</td>
                </tr>
            @empty
                <tr><td colspan="6" class="center">Belum ada data regu anggota jaga.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="baris"></div>
    <div>Catatan:</div>
    <table class="catatan">
        <tr><td style="width: 1.27cm;"></td><td style="width: 0.635cm;">1.</td><td>Anggota Siaga Sintel bertanggung jawab atas keamanan dan kebersihan kantor Sintel dan kantor Tim intel.</td></tr>
        <tr><td></td><td>2.</td><td>Apabila anggota Divisi Jaga yang melaksanakan ijin / cuti, sehari sebelumnya laporan kepada Wadantim / Pasops.</td></tr>
        <tr><td></td><td>3.</td><td>Apabila ada pertukaran/ganti jaga harap melaporkan ke Wadantim/Pasops.</td></tr>
    </table>

    <div class="baris"></div>
    <table style="margin-left: 8cm; width: 9cm;">
        <tr><td style="width: 3cm;">Dikeluarkan di</td><td>Surabaya</td></tr>
        <tr><td class="garis-bawah">pada tanggal</td><td class="garis-bawah"><table style="width: 100%;"><tr><td class="center">{{ $tglHari }}</td><td style="text-align: right; white-space: nowrap; width: 1%;">{{ $tglBulanTahun }}</td></tr></table></td></tr>
    </table>
    <div class="ttd" style="margin-top: 0.1cm;">
        <div>a.n. Komandan Detasemen Intelijen Kodaeral V,</div>
        <div>Pasiops,</div>
        @if($adaQr)
            <div class="ttd-qr"><img src="{{ $qr_base64 }}" class="qr" alt="QR TTE" /></div>
        @else
            <div class="ttd-ruang"></div>
        @endif
        <div>{{ $namaPasiops }}</div>
        <div>{{ $pangkatPasiops }}</div>
    </div>

</body>
</html>
