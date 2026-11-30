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

/** Urutan index perwira dalam satu siklus penuh (mulai dari baris 0). */
export const perwiraPattern = (count) => {
    const all = [...Array(count).keys()];
    if (count < 7) return all;
    const seq = [...all];
    for (let k = 0; k < count; k++) seq.push(...all.filter(i => i !== k));
    return seq;
};

/*
 * Posisi siklus ("phase") = awal * L + pos: siklus dimulai dari perwira `awal` (putaran penuh awal, awal+1, ...,
 * lalu putaran libur yang meliburkan awal, awal+1, ... bergiliran), dan `pos` = hari ke berapa dalam siklus itu.
 * Sesuai SP resmi April 2026: saat perwira ke-7 masuk, putaran penuh dimulai dari perwira yang sedang dapat giliran
 * (Indra), lalu putaran libur dimulai dari Indra juga.
 */
const cycleLen = (count) => perwiraPattern(count).length;

/**
 * Pola siklus relatif terhadap perwira awal `base`, dengan urutan libur yang ditukar (fitur "Tukar Libur").
 * tukar = [[i, j], ...] index perwira (daftar aktif): giliran libur i dan j saling bertukar.
 */
const patternFrom = (count, base, tukar) => {
    const all = [...Array(count).keys()];
    if (count < 7 || !tukar?.length) return perwiraPattern(count);
    const urut = [...all];
    for (const [a, b] of tukar) {
        const ia = urut.indexOf(mod(a - base, count));
        const ib = urut.indexOf(mod(b - base, count));
        if (ia >= 0 && ib >= 0) [urut[ia], urut[ib]] = [urut[ib], urut[ia]];
    }
    const seq = [...all];
    for (const k of urut) seq.push(...all.filter(i => i !== k));
    return seq;
};

/** Perwira yang jaga t hari setelah posisi siklus `phase`. */
const seqAt = (count, phase, t = 0, tukar = []) => {
    const L = cycleLen(count);
    const p = mod(phase, count * L);
    const base = Math.floor(p / L);
    return (patternFrom(count, base, tukar)[mod((p % L) + t, L)] + base) % count;
};

/** Pasangan "Tukar Libur" ([{a: {nama, nrp}, b: {nama, nrp}}]) menjadi pasangan index di daftar perwira. */
export const tukarIndex = (perwiras, tukarLibur) => (tukarLibur || [])
    .map(t => [findPerson(perwiras, t?.a), findPerson(perwiras, t?.b)])
    .filter(([a, b]) => a >= 0 && b >= 0 && a !== b);

/** Posisi siklus t hari setelah `phase`. */
const advance = (count, phase, t) => {
    const L = cycleLen(count);
    const p = mod(phase, count * L);
    return Math.floor(p / L) * L + mod((p % L) + t, L);
};

/** Posisi siklus awal putaran penuh yang dimulai dari perwira `idx`. */
const startAt = (count, idx) => mod(idx, count) * cycleLen(count);

/**
 * Cari posisi siklus yang paling cocok dengan jadwal yang sudah ada
 * (days = [['YYYY-MM-DD', index], ...]), lalu kembalikan posisi siklus pada targetDate.
 * Hari-hari terakhir diberi bobot lebih besar agar sambungan ke bulan berikutnya tepat.
 */
const matchPhase = (count, startDate, days, targetDate, tukar = []) => {
    const total = count * cycleLen(count);
    let best = -1;
    let bestPhase = null;
    for (let p = 0; p < total; p++) {
        let score = 0;
        for (const [date, idx] of days) {
            const off = daysBetween(startDate, date);
            if (seqAt(count, p, off, tukar) === idx) score += 1 + off;
        }
        if (score > best) {
            best = score;
            bestPhase = p;
        }
    }
    return bestPhase === null ? null : advance(count, bestPhase, daysBetween(startDate, targetDate));
};

/**
 * Perwira yang mendapat giliran pertama setelah hari jaga terakhir SP sebelumnya (index di daftar baru),
 * beserta jumlah hari sejak hari terakhir itu. Rotasi tidak diulang dari no. 1: bila perwira terakhir sudah
 * tidak ada, dicari perwira sebelumnya (urutan lama) yang masih ada, lalu giliran lanjut ke baris sesudahnya.
 */
const nextAfterPrevious = (anchor, perwiras, startDate) => {
    const prev = anchor?.perwiras || [];
    const days = anchor?.perwira_days || [];
    if (!prev.length || !days.length) return null;
    const [lastDate, lastIdx] = days.reduce((a, b) => (b[0] > a[0] ? b : a));
    const gap = daysBetween(lastDate, startDate) - 1;
    // Perwira baru (tidak ada di SP sebelumnya) tidak langsung mendapat giliran pertama: ia masuk setelah
    // semua perwira lama mendapat satu giliran (mis. Mukhriji di bawah Indra -> mulai 7 Des).
    const lama = (i) => prev.some(p => findPerson([perwiras[i]], p) === 0);
    const lewatiBaru = (base) => {
        for (let s = 0; s < perwiras.length; s++) {
            const i = mod(base + s, perwiras.length);
            if (lama(i)) return i;
        }
        return base;
    };
    for (let s = 0; s < prev.length; s++) {
        const i = findPerson(perwiras, prev[mod(lastIdx - s, prev.length)]);
        if (i >= 0) {
            // s > 0: perwira terakhir sudah tidak ada; lanjut setelah perwira lama yang masih ada.
            return { base: lewatiBaru(mod(i + 1, perwiras.length)), gap };
        }
    }
    return { base: 0, gap };
};

/**
 * Posisi siklus perwira pada startDate. Rotasi selalu bersambung dari SP sebelumnya (tidak diulang dari no. 1),
 * termasuk saat perwira bertambah/berkurang (alur SP resmi Feb–Jun 2026).
 * - 6 perwira atau kurang: tanpa libur, berurutan sesuai nomor baris.
 * - 7+ perwira: pola dengan libur. Personel sama dengan SP sebelumnya: posisi pola dilanjutkan;
 *   susunan berubah: putaran penuh dimulai dari perwira berikutnya, lalu putaran libur mulai dari dia juga.
 * - Belum ada SP sebelumnya: hitung dari tanggal acuan siklus resmi.
 */
export const resolvePerwiraPhase = (anchor, perwiras, startDate) => {
    const count = perwiras.length;
    if (!count || !startDate) return 0;

    const prevList = anchor?.perwiras || [];
    if (count >= 7 && anchor?.perwira_days?.length && anchor.start_date && prevList.length === count) {
        const map = prevList.map(p => findPerson(perwiras, p));
        if (map.every(i => i >= 0) && new Set(map).size === count) {
            const days = anchor.perwira_days.map(([date, i]) => [date, map[i]]);
            // Pola SP sebelumnya dicocokkan dengan tukar libur yang berlaku di SP itu.
            const phase = matchPhase(count, anchor.start_date, days, startDate, tukarIndex(perwiras, anchor.tukar_libur));
            if (phase !== null) return phase;
        }
    }

    const next = nextAfterPrevious(anchor, perwiras, startDate);
    if (next) return advance(count, startAt(count, next.base), next.gap);

    return advance(count, 0, daysBetween(PATTERN_REF_DATE, startDate));
};

/** Posisi siklus dari tabel yang sedang diedit (dipakai Edit bila tidak ada SP sebelumnya). */
export const phaseFromTable = (perwiras, year, month, startDate, tukar = []) => {
    const mm = String(month).padStart(2, '0');
    const days = [];
    perwiras.forEach((p, i) => {
        for (let k = 1; k <= 7; k++) {
            const d = parseInt(p[`tgl_${k}`], 10);
            if (d >= 1 && d <= 31) days.push([`${year}-${mm}-${String(d).padStart(2, '0')}`, i]);
        }
    });
    if (!days.length) return null;
    return matchPhase(perwiras.length, `${year}-${mm}-01`, days, startDate, tukar);
};

/** Pilihan manual "jaga hari pertama": putaran penuh dimulai dari perwira `idx`. */
export const phaseForPerwira = (count, currentPhase, idx) => (count ? startAt(count, idx) : currentPhase);

export const perwiraAtPhase = (count, phase) => (count ? seqAt(count, phase, 0) : 0);

/**
 * Susun tabel tanggal perwira format lampiran resmi: kolom baru setiap giliran kembali ke atas daftar,
 * sehingga perwira yang off pada suatu putaran bernilai '-' di kolom tersebut.
 * @returns {{ rows: string[][], columns: number }} rows[i] berisi 7 nilai tgl_1..tgl_7
 */
export const buildPerwiraTable = (count, phase, startDay, endDay, tukar = []) => {
    const rows = Array.from({ length: count }, () => Array(7).fill('-'));
    if (!count) return { rows, columns: 0 };
    let col = 0;
    let prev = -1;
    for (let d = startDay; d <= endDay; d++) {
        const idx = seqAt(count, phase, d - startDay, tukar);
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
export const recomputePerwiraFromDay = (oldRows, newRows, startDay, endDay, effDay, tukarLibur = []) => {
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

    // Putaran penuh dimulai dari perwira `first`, lalu putaran libur mulai dari dia juga.
    for (let d = Math.max(effDay, startDay); d <= endDay && aktif.length; d++) {
        days.push([d, aktif[seqAt(aktif.length, startAt(aktif.length, first), d - effDay, tukarIndex(aktif.map(i => newRows[i]), tukarLibur))]]);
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
