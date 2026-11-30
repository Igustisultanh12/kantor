/**
 * Utilitas Rotasi Jadwal SP Jaga Siaga Sintel (mengikuti alur SP Jaga resmi Feb–Okt 2026)
 *
 * Perwira (7 orang atau lebih): satu siklus = 1 putaran penuh (semua perwira berurutan)
 * disusul N putaran yang masing-masing meng-off-kan satu perwira secara bergiliran
 * (perwira ke-1, ke-2, ... ke-N). Untuk 7 perwira = 7 + 7 x 6 = 49 hari, rata-rata jaga tiap 7 hari.
 * Perwira 6 orang atau kurang: giliran berurutan tanpa putaran off (seperti SP Feb/Mar 2026).
 *
 * Rotasi bersambung antar-bulan: posisi siklus dilanjutkan dari SP sebelumnya.
 * Divisi anggota: giliran berurutan Div 1..N, bersambung antar-bulan.
 */

export const mod = (n, m) => ((n % m) + m) % m;

/** Perwira nonaktif (aktif === false) tidak ikut rotasi; tanggal jaganya dikosongkan. */
export const isAktif = (p) => p?.aktif !== false;

/** Index baris perwira yang aktif. */
export const activeIndexes = (perwiras) => perwiras.map((p, i) => (isAktif(p) ? i : -1)).filter(i => i >= 0);

/** Sebar baris hasil rotasi (urutan perwira aktif) ke seluruh daftar; baris perwira nonaktif berisi '-'. */
export const expandRows = (count, aktif, rows) => {
    const full = Array.from({ length: count }, () => Array(7).fill('-'));
    aktif.forEach((fi, a) => { if (rows[a]) full[fi] = rows[a]; });
    return full;
};

// 5 Agustus 2026 = awal putaran penuh pada SP resmi; acuan bila belum ada SP sebelumnya
export const PATTERN_REF_DATE = '2026-08-05';

const toUtc = (dateStr) => {
    const [y, m, d] = String(dateStr).substring(0, 10).split('-').map(v => parseInt(v, 10));
    return Date.UTC(y, m - 1, d);
};

export const daysBetween = (fromDate, toDate) => Math.round((toUtc(toDate) - toUtc(fromDate)) / 86400000);

const normalize = (v) => String(v || '').toLowerCase().replace(/\s+/g, ' ').trim();

const findPerson = (perwiras, person) => {
    let idx = perwiras.findIndex(p => person?.nrp && normalize(p.nrp) === normalize(person.nrp));
    if (idx < 0) idx = perwiras.findIndex(p => person?.nama && normalize(p.nama) === normalize(person.nama));
    return idx;
};

/** Urutan index perwira dalam satu siklus penuh. */
export const perwiraPattern = (count) => {
    const all = [...Array(count).keys()];
    if (count < 7) return all;
    const seq = [...all];
    for (let k = 0; k < count; k++) seq.push(...all.filter(i => i !== k));
    return seq;
};

/**
 * Cari posisi siklus yang paling cocok dengan jadwal yang sudah ada
 * (days = [['YYYY-MM-DD', index], ...]), lalu kembalikan posisi siklus pada targetDate.
 * Hari-hari terakhir diberi bobot lebih besar agar sambungan ke bulan berikutnya tepat.
 */
const matchPhase = (pattern, startDate, days, targetDate) => {
    const L = pattern.length;
    let best = -1;
    let bestPhase = null;
    for (let p = 0; p < L; p++) {
        let score = 0;
        for (const [date, idx] of days) {
            const off = daysBetween(startDate, date);
            if (pattern[mod(p + off, L)] === idx) score += 1 + off;
        }
        if (score > best) {
            best = score;
            bestPhase = p;
        }
    }
    return bestPhase === null ? null : mod(bestPhase + daysBetween(startDate, targetDate), L);
};

/**
 * Lanjutan rotasi dari SP sebelumnya (apa pun isinya, termasuk jadwal yang sudah terbit walau tidak rapi):
 * giliran diteruskan menurut siapa yang paling lama belum jaga di SP sebelumnya,
 * sehingga tiap perwira lama jaga lagi tepat satu putaran setelah giliran terakhirnya. Perwira baru masuk
 * setelah semua perwira lama mendapat satu giliran. Selanjutnya giliran berurutan tetap (tiap N hari).
 *
 * @param shift  geser titik awal (pilihan manual "jaga hari pertama")
 * @returns {{ rows: string[][], columns: number, queue: number[], offset: number } | null}
 *          null = tidak ada SP sebelumnya, pakai resolvePerwiraPhase + buildPerwiraTable (pola resmi).
 */
export const planFromPrevious = (anchor, perwiras, startDate, startDay, endDay, shift = 0) => {
    const count = perwiras.length;
    const prev = anchor?.perwiras || [];
    if (!count || !anchor?.perwira_days?.length || !anchor.end_date || !startDate) return null;

    const map = prev.map(p => findPerson(perwiras, p));
    const days = anchor.perwira_days.map(([date, i]) => [date, map[i] ?? -1]).filter(([, i]) => i >= 0);

    // Urutan antre: jaga terakhir paling awal di depan; yang belum pernah jaga (perwira baru) di belakang.
    const last = new Map();
    for (const [date, i] of days) if (!last.has(i) || date > last.get(i)) last.set(i, date);
    const lama = [...last.keys()].sort((a, b) => (last.get(a) < last.get(b) ? -1 : last.get(a) > last.get(b) ? 1 : a - b));
    const queue = [...lama, ...perwiras.map((_, i) => i).filter(i => !last.has(i))];

    // Hari kosong antara akhir SP sebelumnya dan startDate tetap memutar giliran.
    const offset = mod(daysBetween(anchor.end_date, startDate) - 1, count);
    const rapat = Array.from({ length: count }, () => []);
    for (let d = startDay; d <= endDay; d++) {
        rapat[queue[mod(d - startDay + offset + shift, count)]].push(String(d).padStart(2, '0'));
    }
    return {
        rows: rapat.map(r => [...r, ...Array(7).fill('-')].slice(0, 7)),
        columns: Math.max(...rapat.map(r => r.length)),
        queue,
        offset,
    };
};

/**
 * Posisi siklus perwira pada startDate.
 * 1) Personel sama dengan SP sebelumnya: cocokkan seluruh jadwal SP sebelumnya lalu lanjutkan.
 * 2) Jumlah/susunan perwira berubah: mulai dari perwira setelah yang jaga di hari terakhir.
 * 3) Belum ada SP sebelumnya: hitung dari tanggal acuan siklus resmi.
 */
export const resolvePerwiraPhase = (anchor, perwiras, startDate) => {
    const count = perwiras.length;
    if (!count || !startDate) return 0;
    const pattern = perwiraPattern(count);
    const L = pattern.length;

    const prevList = anchor?.perwiras || [];
    if (anchor?.perwira_days?.length && anchor.start_date && prevList.length === count) {
        const map = prevList.map(p => findPerson(perwiras, p));
        if (map.every(i => i >= 0) && new Set(map).size === count) {
            const days = anchor.perwira_days.map(([date, i]) => [date, map[i]]);
            const phase = matchPhase(pattern, anchor.start_date, days, startDate);
            if (phase !== null) return phase;
        }
    }

    if (anchor?.perwira && anchor.end_date) {
        let base = findPerson(perwiras, anchor.perwira);
        if (base < 0) base = mod(anchor.perwira.index, count);
        // Posisi base pada putaran penuh (index awal pola) lalu maju sesuai selisih hari
        return mod(base + daysBetween(anchor.end_date, startDate) - 1, L);
    }

    return mod(daysBetween(PATTERN_REF_DATE, startDate), L);
};

/** Posisi siklus dari tabel yang sedang diedit (dipakai Edit bila tidak ada SP sebelumnya). */
export const phaseFromTable = (perwiras, year, month, startDate) => {
    const pattern = perwiraPattern(perwiras.length);
    const mm = String(month).padStart(2, '0');
    const days = [];
    perwiras.forEach((p, i) => {
        for (let k = 1; k <= 7; k++) {
            const d = parseInt(p[`tgl_${k}`], 10);
            if (d >= 1 && d <= 31) days.push([`${year}-${mm}-${String(d).padStart(2, '0')}`, i]);
        }
    });
    if (!days.length) return null;
    return matchPhase(pattern, `${year}-${mm}-01`, days, startDate);
};

/** Majukan posisi siklus ke giliran berikutnya milik perwira `idx` (pilihan manual "jaga hari pertama"). */
export const phaseForPerwira = (count, currentPhase, idx) => {
    const pattern = perwiraPattern(count);
    for (let t = 0; t < pattern.length; t++) {
        if (pattern[mod(currentPhase + t, pattern.length)] === idx) return mod(currentPhase + t, pattern.length);
    }
    return currentPhase;
};

export const perwiraAtPhase = (count, phase) => {
    const pattern = perwiraPattern(count);
    return pattern.length ? pattern[mod(phase, pattern.length)] : 0;
};

/**
 * Susun tabel tanggal perwira format lampiran resmi: kolom baru setiap giliran kembali ke atas daftar,
 * sehingga perwira yang off pada suatu putaran bernilai '-' di kolom tersebut.
 * @returns {{ rows: string[][], columns: number }} rows[i] berisi 7 nilai tgl_1..tgl_7
 */
export const buildPerwiraTable = (count, phase, startDay, endDay) => {
    const rows = Array.from({ length: count }, () => Array(7).fill('-'));
    if (!count) return { rows, columns: 0 };
    const pattern = perwiraPattern(count);
    let col = 0;
    let prev = -1;
    for (let d = startDay; d <= endDay; d++) {
        const idx = pattern[mod(phase + d - startDay, pattern.length)];
        if (prev >= 0 && idx <= prev) col++;
        if (col < 7) rows[idx][col] = String(d).padStart(2, '0');
        prev = idx;
    }
    return { rows, columns: col + 1 };
};

/**
 * Susun tabel lampiran dari daftar [hari, index perwira] (urut hari), dengan aturan kolom yang sama seperti
 * buildPerwiraTable (kolom baru tiap putaran). Jadwal campuran (tanggal lama + rotasi baru) bisa butuh lebih
 * dari 7 kolom; bila begitu, tanggal tiap perwira ditulis berurutan dari kiri agar tidak ada yang terbuang.
 */
export const buildPerwiraTableFromDays = (count, days) => {
    const rows = Array.from({ length: count }, () => Array(7).fill('-'));
    if (!count) return { rows, columns: 0 };
    let col = 0;
    let prev = -1;
    for (const [d, idx] of days) {
        if (prev >= 0 && idx <= prev) col++;
        if (col < 7) rows[idx][col] = String(d).padStart(2, '0');
        prev = idx;
    }
    if (col < 7) return { rows, columns: col + 1 };

    const rapat = Array.from({ length: count }, () => []);
    for (const [d, idx] of days) rapat[idx].push(String(d).padStart(2, '0'));
    const lebar = Math.max(...rapat.map(r => r.length));
    return {
        rows: rapat.map(r => [...r, ...Array(7).fill('-')].slice(0, 7)),
        columns: lebar,
    };
};

/** Cocokkan baris perwira lama ke daftar baru (user_id, lalu NRP, lalu nama). -1 = sudah dihapus. */
const matchRow = (rows, person) => {
    if (person?.user_id) {
        const i = rows.findIndex(p => p.user_id && String(p.user_id) === String(person.user_id));
        if (i >= 0) return i;
    }
    return findPerson(rows, person);
};

/**
 * Hitung ulang jadwal perwira untuk REVISI di tengah periode.
 * Hari sebelum effDay: tetap seperti SP yang sudah terbit (perwira yang dihapus tidak lagi tercantum).
 * Mulai effDay: rotasi resmi dilanjutkan dengan daftar perwira baru, mulai dari perwira berikutnya
 * (urutan lama) setelah yang jaga pada hari sebelumnya — aturan yang sama seperti saat susunan perwira berubah antar-bulan.
 *
 * @param oldRows  baris perwira SP terbit (punya tgl_1..tgl_7)
 * @param newRows  baris perwira setelah diubah
 * @returns {{ rows: string[][], columns: number }}
 */
export const recomputePerwiraFromDay = (oldRows, newRows, startDay, endDay, effDay) => {
    const count = newRows.length;
    const oldDays = [];
    oldRows.forEach((p, i) => {
        for (let k = 1; k <= 7; k++) {
            const d = parseInt(p[`tgl_${k}`], 10);
            if (d >= startDay && d <= endDay) oldDays.push([d, i]);
        }
    });
    const peta = oldRows.map(p => matchRow(newRows, p));
    // Rotasi mulai effDay hanya untuk perwira aktif (nonaktif = berhenti jaga, tanggal lampaunya tetap).
    const aktif = activeIndexes(newRows);

    // Hari yang sudah dijalani tetap.
    const days = oldDays
        .filter(([d]) => d < effDay)
        .map(([d, i]) => [d, peta[i]])
        .filter(([, i]) => i >= 0);

    // Perwira pertama mulai effDay: berikutnya (urutan lama) setelah yang jaga kemarin dan masih tercantum.
    let first = 0;
    const kemarin = oldDays.find(([d]) => d === effDay - 1);
    if (kemarin && oldRows.length) {
        for (let s = 1; s <= oldRows.length; s++) {
            const kandidat = peta[mod(kemarin[1] + s, oldRows.length)];
            if (kandidat >= 0 && aktif.includes(kandidat)) { first = aktif.indexOf(kandidat); break; }
        }
    }

    // Pola resmi dimulai dari putaran penuh pada perwira `first`.
    const pattern = perwiraPattern(aktif.length);
    for (let d = Math.max(effDay, startDay); d <= endDay && aktif.length; d++) {
        days.push([d, aktif[pattern[mod(first + d - effDay, pattern.length)]]]);
    }

    days.sort((a, b) => a[0] - b[0]);
    return buildPerwiraTableFromDays(count, days);
};

/** Index divisi yang jaga pada tanggal startDate, melanjutkan anchor dari SP sebelumnya. */
export const resolveDivisiStart = (anchor, divisiCount, startDate) => {
    if (!divisiCount || !anchor?.divisi || !anchor.end_date || !startDate) return null;
    return mod(anchor.divisi.index + daysBetween(anchor.end_date, startDate) - 1, divisiCount);
};

/** Acuan divisi bila belum ada SP sebelumnya: 1 Agustus 2026 dijaga Divisi 4 (SP resmi Agustus). */
export const defaultDivisiStart = (divisiCount, startDate) =>
    divisiCount ? mod(3 + daysBetween('2026-08-01', startDate), divisiCount) : 0;

/** Teks tanggal jaga tiap divisi, contoh "01, 06, 11, 16, 21, 26, 31 MARET 2026". */
export const buildDivisiTexts = (count, startIdx, startDay, endDay, monthNameUpper, year) => {
    const dates = Array.from({ length: count }, () => []);
    if (!count) return [];
    let idx = mod(startIdx, count);
    for (let d = startDay; d <= endDay; d++) {
        dates[idx].push(String(d).padStart(2, '0'));
        idx = (idx + 1) % count;
    }
    return dates.map(list => `${list.join(', ')} ${monthNameUpper} ${year}`);
};

/** Index divisi yang memegang tanggal `day` berdasarkan teks tanggal (fallback saat tidak ada anchor). */
export const findDivisiOnDay = (anggotas, day) => {
    const target = parseInt(day, 10);
    return anggotas.findIndex(a => (String(a.tanggal_list_text || '').match(/\b\d{1,2}\b/g) || [])
        .some(v => parseInt(v, 10) === target));
};
