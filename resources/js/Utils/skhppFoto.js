/**
 * Alamat pas foto SKHPP (nomor 1 / 2) lewat rute wajib login; null bila belum ada foto.
 * Nama berkas dipakai sebagai versi supaya gambar langsung berganti setelah foto diganti.
 */
export const fotoSkhppUrl = (skhpp, nomor) => {
    const berkas = skhpp?.[`foto_${nomor}`];
    return berkas ? `/skhpp/${skhpp.id}/foto/${nomor}?v=${encodeURIComponent(berkas.split('/').pop())}` : null;
};
