/* ============================================================================================ */
/*  RAB dari file Excel -- versi bersama untuk halaman PO layanan (Sertifikasi, Pengujian, dst.) */
/*  Disalin dari alur Excel PO OPTI (form.html). Logika baca/ tinjau/ terapkan SAMA; yang beda   */
/*  hanya "penyambung" (window.RabXlAdapter) milik tiap halaman, yang tahu bentuk RAB-nya.       */
/*                                                                                              */
/*  Penyambung wajib punya:                                                                     */
/*    adaIsi()          -> true bila RAB sudah berisi kategori manual                           */
/*    kosongkan()       -> hapus semua kategori RAB                                             */
/*    tambah(form)      -> tambah satu kategori dari format form OPTI (RabExcel::keFormKategori)*/
/*    selesai()         -> dipanggil setelah semua kategori ditambah (render ulang)             */
/*    kategoriLive()    -> [{nama, form}] total tiap kategori sekarang                          */
/*    total()           -> {penerimaan, pengeluaran}                                            */
/*    segarkan()        -> hitung ulang + gambar ulang form dan pratinjau dokumen               */
/*    tampilManual(on)  -> tampilkan/ sembunyikan kotak isian RAB manual                        */
/*    sumber(info|null) -> simpan/ hapus sumber Excel di data PO (dipanggil tiap berubah)        */
/*  Opsional: pratinjau(), toast(pesan).                                                        */
/* ============================================================================================ */
function rabXlAdapter() { return window.RabXlAdapter || null; }
function rabXlCsrf() {
    if (typeof window.PO_CSRF === 'string' && window.PO_CSRF) return window.PO_CSRF;
    var t = document.querySelector('[name="csrf_token"]'); return t ? t.value : '';
}
if (typeof window.escHtmlRab !== 'function') { window.escHtmlRab = function (x) { return String(x).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }; }
if (typeof window.rupiah !== 'function') { window.rupiah = function (n) { return 'Rp ' + (Math.round(n) || 0).toLocaleString('id-ID'); }; }
// Halaman PO selain OPTI tidak punya Nilai Kontrak: RAB murni dari Excel, tanpa pembanding ke kontrak / penerimaan.
// Judul angka total: layanan tertentu (mis. Pendampingan) hanya memuat biaya operasional di tabel Excelnya, jadi labelnya disesuaikan lewat adapter.
function rabXlLabelTotal() { var A = rabXlAdapter(); return (A && A.labelTotal) ? String(A.labelTotal) : 'Total RAB'; }
// PO Pengujian (adapter.totalDariBarisTotal): Total RAB = baris "Total Pengeluaran" paling bawah di Excel (dicari server),
// bukan jumlah semua baris yang terbaca (RAB pengujian bertingkat, jadi kalau dijumlah semua hasilnya dobel).
// Tampilan tinjau Excel sama persis dengan PO OPTI (langkah di kepala slide, tabel memenuhi layar, tab sheet + status di bar bawah).
// Hanya untuk halaman yang adapter-nya menyalakan `reviewGayaOpti` (saat ini: PO Pengujian). Layanan lain tetap tampilan lama.
function rabXlGayaOpti() { var A = rabXlAdapter(); return !!(A && A.reviewGayaOpti); }
function rabXlSusunBar() {
    var g = rabXl.xg, L = document.getElementById('rabXlFtL'); if (!g || !L) return;
    L.querySelectorAll('.xl-tabs,.xl-stat').forEach(function (n) { n.parentNode.removeChild(n); });
    var ref = document.getElementById('rabXlStatus');
    var stat = g.root.querySelector('.xl-stat');
    if (g.el && g.el.tabs) { L.insertBefore(g.el.tabs, L.firstChild); g.el.tabs.style.display = ''; }
    if (stat) { L.insertBefore(stat, ref); }
    var lg = document.getElementById('rabXlLegend'), bar = g.root.querySelector('.xl-bar');
    if (lg && bar) { bar.appendChild(lg); }
}
function rabXlPakaiBarisTotal() { var A = rabXlAdapter(); return !!(A && A.totalDariBarisTotal); }
function rabXlNormHasil(h) {
    if (!h || !rabXlPakaiBarisTotal()) return h;
    var tp = h.total_pengeluaran_excel, nilai = tp ? Number(tp.nilai) : 0;
    if (!tp || !isFinite(nilai) || nilai <= 0) { h.total_dari_baris = null; return h; }
    if (h.total_baca === undefined) { h.total_baca = h.total; }
    h.total = nilai; h.total_dari_baris = tp;
    var ks = h.kategori || [];
    if (ks.length === 1) { ks[0].total = nilai; ks[0].cocok = null; }
    return h;
}
function rabXlTanpaKontrak() { var A = rabXlAdapter(); return !!(A && A.tanpaKontrak); }
// Halaman tanpa pembanding kontrak yang tetap mencocokkan SATU angka: Nilai Kontrak di Excel vs Nilai Kontrak di bagian A form (adapter.nilaiKontrak). Dipakai PO Kalibrasi.
function rabXlCekNilaiKontrak() { var A = rabXlAdapter(); return !!(A && A.nilaiKontrak); }
// Halaman yang HANYA mencocokkan Nilai Kontrak / penerimaan (mis. Uji Profisiensi): tanpa cek total, kategori vs Rekap, maupun catatan baris. adapter.hanyaKontrak = true
function rabXlHanyaKontrak() { var A = rabXlAdapter(); return !!(A && A.hanyaKontrak); }
// Nama pembanding Nilai Kontrak di pesan (default 'Nilai Kontrak di bagian A'); PO Pengujian memakai 'biaya order di sistem'. adapter.labelKontrak
function rabXlLabelKontrak() { var A = rabXlAdapter(); return (A && A.labelKontrak) ? String(A.labelKontrak) : 'Nilai Kontrak di bagian A'; }
// Catatan tambahan di bawah pembanding (HTML, boleh kosong), mis. order yang biayanya belum terisi. adapter.catatanKontrak()
function rabXlCatatanKontrakTambahan() { var A = rabXlAdapter(), t = ''; try { t = (A && typeof A.catatanKontrak === 'function') ? String(A.catatanKontrak() || '') : ''; } catch (e) { t = ''; } return t; }
function rabXlNilaiKontrakForm() { var A = rabXlAdapter(); return (A && A.nilaiKontrak) ? (Number(A.nilaiKontrak()) || 0) : 0; }
function rabXlTileKontrak(hs) {
    if (!rabXlCekNilaiKontrak() || !hs) return '';
    var nk = (hs.nilai_kontrak === null || hs.nilai_kontrak === undefined) ? null : Number(hs.nilai_kontrak), pf = rabXlNilaiKontrakForm();
    if (nk === null || !isFinite(nk)) { return '<div class="rabxl-tile warn"><div class="l">Nilai Kontrak di Excel</div><div class="v">-</div><div class="s">tidak ditemukan di Excel</div></div>'; }
    var cocok = pf > 0 && Math.abs(nk - pf) < 1, lk = rabXlLabelKontrak();
    var sub = pf <= 0 ? lk + ' belum terisi' : (cocok ? 'Sama dengan ' + lk : 'Beda ' + rupiah(Math.abs(nk - pf)) + ' dengan ' + lk + ' (' + rupiah(pf) + ')');
    return '<div class="rabxl-tile ' + (cocok ? 'ok' : 'warn') + '"><div class="l">Nilai Kontrak di Excel</div><div class="v">' + rupiah(nk) + '</div><div class="s">' + sub + '</div></div>';
}
// Dipanggil halaman saat Nilai Kontrak di bagian A diubah: segarkan catatan & kartu bila Excel sedang ditinjau.
function rabXlSegarkanKontrak() { try { if (typeof rabXl !== 'undefined' && rabXl && rabXl.hasil) { rabXlSegar(); } } catch (e) { if (window.console) console.error('[RabXl] segarkan kontrak', e); } }
function rabXlHitungUlang() {
    var A = rabXlAdapter();
    if (A) {
        try { if (A.segarkan) A.segarkan(); } catch (e) { if (window.console) console.error('[RabXl] segarkan', e); }
        var tt = A.total ? A.total() : { penerimaan: 0, pengeluaran: 0 };
        window.rabPenerimaanTerakhir = tt.penerimaan || 0; window.rabPengeluaranTerakhir = tt.pengeluaran || 0;
        rabExcelRekam();
        return;
    }
    if (typeof hitungRabLive === 'function') hitungRabLive();
}
/* Pilihan "Isi manual" / "Upload file Excel" di bagian B RAB. Berkas dibaca server (/po-rab-excel/baca), hasilnya   */
/* dipetakan ke kategori RAB yang sama persis dengan isian manual (tambahKategori), jadi tetap bisa diedit.          */
/* ============================================================ */
var RAB_XL_BASE = (typeof window.RAB_XL_BASE === 'string') ? window.RAB_XL_BASE : '';
var rabXl = { mode: '', tahap: 'kosong', busy: false, galat: '', token: '', nama: '', ukuran: 0, waktu: '', hasil: null, pilih: {}, dipakai: [], koreksi: [], masalah: [],
              payload: null, wb: null, xg: null, laci: null, edited: {}, sheetNama: '', pustaka: null, manual: false, tab: 'ring', memuat: false, simpanBusy: false, ulang: false, berubah: false, kembali: false, ver: 0, timer: null, hitungBusy: false, status: '', statusGalat: false, terapBusy: false, edit: false, fs: false, fsPrev: false, snap: null };

function rabXlNorm(s) { return String(s || '').toLowerCase().replace(/\s+/g, ' ').trim(); }
function rabXlUkuran(b) { return b >= 1048576 ? (b / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; }
function rabXlSekarang() { var d = new Date(), p = function (n) { return ('0' + n).slice(-2); }; return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds()); }
function rabXlAdaIsiKategori() {
    var A = rabXlAdapter(); if (A) { return !!A.adaIsi(); }
    var ada = false;
    document.querySelectorAll('#bodyKategori > div').forEach(function (b) { var n = b.querySelector('input[name^="kat_nama["]'); if (n && n.value.trim() !== '') ada = true; });
    return ada;
}
function rabXlSetHidden() {
    var t = document.getElementById('rabExcelToken'), n = document.getElementById('rabExcelNama');
    if (t) t.value = (rabXl.tahap === 'terapkan') ? rabXl.token : '';
    if (n) n.value = (rabXl.tahap === 'terapkan') ? rabXl.nama : '';
    rabXlSegarkanPratinjau();
}
function rabXlInit(sumber) {
    var box = document.getElementById('rabExcelBox'); if (!box) return;
    var aktifRab = rabXlAdapter() ? true : (typeof pakaiRabBaru !== 'undefined' && pakaiRabBaru);
    box.hidden = !aktifRab; if (!aktifRab) return;
    if (sumber && sumber.token) {
        rabXl.mode = 'excel'; rabXl.tahap = 'terapkan'; rabXl.token = sumber.token; rabXl.nama = sumber.nama || 'RAB.xlsx'; rabXl.waktu = sumber.waktu || '';
        rabXl.koreksi = sumber.koreksi || []; rabXl.masalah = sumber.masalah || []; rabXl.sheetsPakai = sumber.sheets || [];
        rabXl.dipakai = (sumber.kategori || []).map(function (k) { return { nama: k.nama, rekap: (k.rekap === null || k.rekap === undefined) ? null : k.rekap }; });
    } else if (rabXlAdaIsiKategori()) {
        rabXl.mode = 'manual'; // PO lama yang sudah berisi kategori manual langsung tampil seperti biasa
    }
    box.querySelectorAll('[data-xl-mode]').forEach(function (b) { b.addEventListener('click', function () { rabXlPilihMode(b.dataset.xlMode); }); });
    var fi = document.getElementById('rabXlFile');
    if (fi) fi.addEventListener('change', function () { if (fi.files && fi.files[0]) { rabXlUnggah(fi.files[0]); } fi.value = ''; });
    rabXlSetHidden(); rabXlGambar();
}
// Pindah antara "Isi manual" dan "Upload file Excel": bila sudah ada isinya, tanya dulu (tidak langsung berpindah dan mengubah RAB / dokumen).
function rabXlPilihMode(m) {
    if (rabXl.mode === m) return;
    var A = rabXlAdapter();
    var adaIsi = (rabXl.mode === 'excel') ? ((rabXl.tahap === 'terapkan' || rabXl.tahap === 'dibaca') && !!rabXl.token) : rabXlAdaIsiKategori();
    if (!adaIsi) { rabXlPilihMode0(m); return; }
    var bisaPulih = !!(A && ((A.salinKel && A.pulihkanKel && A.sumberSekarang && A.setSumber) || (A.simpanKat && A.pulihKat)));
    var judul = 'Pindah ke ' + (m === 'manual' ? 'Isi manual' : 'Upload file Excel') + '?', teks;
    if (m === 'manual') { teks = 'File Excel dilepas dari RAB di PO ini.' + (bisaPulih ? ' Kalau kamu kembali ke Upload file Excel, file ini dipulihkan lagi.' : ''); }
    else { teks = (A && A.simpanKat && A.pulihKat) ? 'Isi manual yang sudah ada disimpan sementara dan form dikosongkan untuk isi dari Excel.' : 'Isi manual yang sudah ada akan diganti kalau file Excel diterapkan.'; }
    if (window.Swal && Swal.fire) {
        Swal.fire({ title: judul, text: teks, icon: 'question', showCancelButton: true, confirmButtonText: 'Ya, pindah', cancelButtonText: 'Batal', reverseButtons: true, confirmButtonColor: '#111827' })
            .then(function (r) { if (r && r.isConfirmed) { rabXlPilihMode0(m); } });
    } else if (window.confirm(judul + '\n\n' + teks)) { rabXlPilihMode0(m); }
}
function rabXlPilihMode0(m) {
    if (rabXl.mode === m) return;
    var A0 = rabXlAdapter();
    // Halaman yang punya adapter lengkap (PO Kalibrasi): file Excel yang sudah diterapkan diingat saat pindah ke Isi manual, lalu dipulihkan waktu kembali ke Excel.
    var bisaIngat = !!(A0 && A0.salinKel && A0.pulihkanKel && A0.sumberSekarang && A0.setSumber);
    // Halaman yang isi kategorinya hidup di DOM (PO Pengujian): isi manual dan isi dari Excel masing-masing disimpan saat berpindah mode, lalu dipulihkan
    // waktu kembali. Jadi pindah ke Isi manual tidak membawa kategori hasil impor Excel, dan kembali ke Excel tidak menghilangkan file yang sudah diterapkan.
    var ingatKat = !!(A0 && A0.simpanKat && A0.pulihKat);
    if (ingatKat) {
        if (m === 'manual' && rabXl.mode === 'excel') {
            rabXl.stashEx = (rabXl.mode === 'excel' && rabXl.tahap === 'terapkan' && rabXl.token) ? {
                token: rabXl.token, nama: rabXl.nama, waktu: rabXl.waktu, koreksi: rabXl.koreksi || [], masalah: rabXl.masalah || [], sheetsPakai: rabXl.sheetsPakai || [],
                dipakai: rabXl.dipakai || [], ukuran: rabXl.ukuran || 0, kat: A0.simpanKat()
            } : null;
            A0.pulihKat(rabXl.stashManual || null); rabXl.stashManual = null;
        } else if (m === 'excel' && rabXl.mode !== 'excel') {
            rabXl.stashManual = A0.simpanKat();   // isi manual disimpan, form dikosongkan untuk isi dari Excel
            var ex = rabXl.stashEx; rabXl.stashEx = null;
            if (ex && ex.token) {
                rabXl.mode = m; rabXl.galat = '';
                rabXl.tahap = 'terapkan'; rabXl.token = ex.token; rabXl.nama = ex.nama || 'RAB.xlsx'; rabXl.waktu = ex.waktu || ''; rabXl.ukuran = ex.ukuran || 0;
                rabXl.koreksi = ex.koreksi; rabXl.masalah = ex.masalah; rabXl.sheetsPakai = ex.sheetsPakai; rabXl.dipakai = ex.dipakai;
                A0.pulihKat(ex.kat);
                rabXlSetHidden(); rabXlGambar(); rabXlHitungUlang();
                return;
            }
        }
    }
    if (m === 'manual' && bisaIngat && rabXl.tahap === 'terapkan' && rabXl.token) { rabXl.stash = { sumber: A0.sumberSekarang(), kel: A0.salinKel() }; }
    rabXl.mode = m; rabXl.galat = '';
    if (m === 'excel' && bisaIngat && rabXl.stash && rabXl.stash.sumber && rabXl.stash.sumber.token) {
        var sm0 = rabXl.stash.sumber, kel0 = rabXl.stash.kel; rabXl.stash = null;
        rabXl.tahap = 'terapkan'; rabXl.token = sm0.token; rabXl.nama = sm0.nama || 'RAB.xlsx'; rabXl.waktu = sm0.waktu || '';
        rabXl.koreksi = sm0.koreksi || []; rabXl.masalah = sm0.masalah || []; rabXl.sheetsPakai = sm0.sheets || [];
        rabXl.dipakai = (sm0.kategori || []).map(function (k) { return { nama: k.nama, rekap: (k.rekap === null || k.rekap === undefined) ? null : k.rekap }; });
        A0.pulihkanKel(kel0); A0.setSumber(sm0);
    }
    if (m === 'manual') {
        // lepas dari Excel: isi kategori di bawah tetap ada dan bisa dilanjutkan manual
        rabXl.tahap = 'kosong'; rabXl.hasil = null; rabXl.token = ''; rabXl.nama = ''; rabXl.dipakai = []; rabXl.koreksi = []; rabXl.masalah = [];
        rabXl.payload = null; rabXl.wb = null; rabXl.xg = null; rabXl.laci = null; rabXl.berubah = false; rabXl.kembali = false; rabXl.manual = false; rabXl.tab = 'ring'; clearTimeout(rabXl.timer); rabXl.edit = false; rabXl.snap = null;
    }
    rabXlSetHidden(); rabXlGambar(); rabXlHitungUlang();
}
function rabXlUnggah(file) {
    rabXl.galat = '';
    if (/\.xls$/i.test(file.name)) { rabXl.galat = 'Format .xls lama belum didukung. Buka di Excel, pilih Simpan Sebagai, lalu pilih format .xlsx.'; rabXlGambar(); return; }
    if (!/\.xlsx$/i.test(file.name)) { rabXl.galat = 'Hanya file Excel .xlsx yang bisa dibaca.'; rabXlGambar(); return; }
    if (file.size > 5 * 1024 * 1024) { rabXl.galat = 'Ukuran file terlalu besar (maksimal 5 MB).'; rabXlGambar(); return; }
    rabXl.drawer = false; rabXl.busy = true; rabXlGambar();
    var fd = new FormData();
    fd.append('berkas', file);
    fd.append('csrf_token', rabXlCsrf());
    fetch(RAB_XL_BASE + '/po-rab-excel/baca', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
        .then(function (r) { return r.text(); })
        .then(function (t) {
            var j; try { j = JSON.parse(t); } catch (e) { throw new Error('Server tidak membalas dengan benar. Muat ulang halaman lalu coba lagi.'); }
            if (!j.ok) { throw new Error(j.pesan || 'File gagal dibaca.'); }
            rabXl.busy = false; rabXl.tahap = 'dibaca'; rabXl.token = j.token; rabXl.nama = j.nama || file.name; rabXl.ukuran = j.ukuran || file.size; rabXl.hasil = rabXlNormHasil(j.hasil);
            rabXlMuatGrid(j.grid);
            rabXl.kembali = false; rabXl.drawer = true; rabXl.langkah = 1;
            rabXlSetHidden(); rabXlGambar();
        })
        .catch(function (e) { rabXl.busy = false; rabXl.galat = e.message || 'File gagal dibaca.'; rabXlGambar(); });
}
// Isi ulang kategori RAB di form dari hasil bacaan Excel (kategori dari sheet yang dicentang saja)
function rabXlIsiKategori() {
    var h = rabXl.hasil; if (!h) return;
    var dipakai = [], sheetPakai = {};
    var AD = rabXlAdapter();
    if (AD) { AD.kosongkan(); } else { document.querySelectorAll('#bodyKategori > div').forEach(function (b) { b.remove(); }); }
    h.kategori.forEach(function (k) {
        if (!rabXl.pilih[k.sheet]) return;
        if (AD) { AD.tambah(k.form, k); } else { tambahKategori(k.form); }
        dipakai.push({ nama: k.nama, rekap: (k.rekap === null || k.rekap === undefined) ? null : k.rekap }); sheetPakai[k.sheet] = true;
    });
    if (AD && AD.selesai) { AD.selesai(); }
    rabXl.dipakai = dipakai;
    rabXl.koreksi = (h.koreksi || []).filter(function (x) { return sheetPakai[x.sheet]; });
    rabXl.masalah = (h.masalah || []).filter(function (x) { return sheetPakai[x.sheet]; });
    rabXlSegarkanPratinjau();
}
// Isi RAB diubah lewat kode (bukan ketikan), jadi pratinjau dokumen di kanan perlu disegarkan sendiri.
function rabXlSegarkanPratinjau() { var A = rabXlAdapter(); if (A && A.pratinjau) { A.pratinjau(); return; } if (typeof window.triggerLivePreviewRefresh === 'function') { window.triggerLivePreviewRefresh(); } }
// Sorot sel Excel yang diubah (rabXl.edited: "Sheet!A1") pada tabel RAB di pratinjau dokumen. Hanya kelas di layar, HTML asli untuk cetak tidak disentuh.
function rabXlSorotPratinjau() {
    var c = document.getElementById('poLiveSheetContainer'); if (!c) return;
    var peta = {}, n = 0, k, p, sh, a;
    for (k in (rabXl.edited || {})) {
        if (!rabXl.edited[k]) continue;
        p = k.lastIndexOf('!'); if (p < 1) continue;
        sh = k.slice(0, p); a = k.slice(p + 1); (peta[sh] = peta[sh] || {})[a] = true;
    }
    Array.prototype.forEach.call(c.querySelectorAll('td.po-xl-chg'), function (td) { td.classList.remove('po-xl-chg'); td.removeAttribute('title'); });
    Array.prototype.forEach.call(c.querySelectorAll('table[data-sh]'), function (t) {
        var m = peta[t.getAttribute('data-sh')]; if (!m) return;
        Array.prototype.forEach.call(t.querySelectorAll('td[data-a]'), function (td) {
            if (m[td.getAttribute('data-a')]) { td.classList.add('po-xl-chg'); td.title = 'Diubah di Excel (' + td.getAttribute('data-a') + ')'; n++; }
        });
    });
    return n;
}
(function () {
    var c = document.getElementById('poLiveSheetContainer'), t = 0;
    if (!c || !window.MutationObserver) return;
    new MutationObserver(function () { clearTimeout(t); t = setTimeout(function () { try { rabXlSorotPratinjau(); } catch (e) { /* sorotan hanya pelengkap */ } }, 30); }).observe(c, { childList: true, subtree: true });
})();
function rabXlTerapkan() {
    if (!rabXl.hasil) return;
    rabXlIsiKategori();
    rabXl.tahap = 'terapkan'; rabXl.waktu = rabXlSekarang(); rabXl.manual = false; rabXl.tab = 'ring'; rabXl.drawer = false; rabXl.edit = false; rabXl.snap = null;
    rabXlSetHidden(); rabXlHitungUlang(); rabXlGambar();
    var pn = document.getElementById('rabXlPanel'); if (pn && pn.scrollIntoView) { pn.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
}
// Hasil pengecekan otomatis (live): total vs penerimaan, tiap kategori vs sheet Rekap. Dipanggil dari hitungRabLive.
function rabExcelRekam() {
    var inp = document.getElementById('rabExcelInfo'); if (!inp || typeof rabXl === 'undefined' || !rabXl) return;
    var AD = rabXlAdapter();
    if (rabXl.tahap !== 'terapkan' || !rabXl.token) { inp.value = ''; if (AD && AD.sumberBerubah) { AD.sumberBerubah(); } return; }
    var kat = [];
    if (AD) {
        (AD.kategoriLive() || []).forEach(function (kl) {
            var nama = String(kl.nama || '').trim(); if (nama === '') return;
            var rk = null; (rabXl.dipakai || []).forEach(function (d) { if (rabXlNorm(d.nama) === rabXlNorm(nama)) rk = d.rekap; });
            kat.push({ nama: nama, form: parseFloat(kl.form) || 0, rekap: rk });
        });
    } else {
    document.querySelectorAll('#bodyKategori > div').forEach(function (box) {
        var n = box.querySelector('input[name^="kat_nama["]'); var nama = n ? n.value.trim() : ''; if (nama === '') return;
        var rk = null; (rabXl.dipakai || []).forEach(function (d) { if (rabXlNorm(d.nama) === rabXlNorm(nama)) rk = d.rekap; });
        kat.push({ nama: nama, form: parseFloat(box.dataset.rabSub) || 0, rekap: rk });
    });
    }
    rabXl.kategoriLive = kat;
    // sheet yang dipakai: dokumen PO menampilkan isi sheet ini apa adanya
    var shDipakai = [];
    // semua sheet yang dicentang di langkah 1 ikut tampil di dokumen (urutan sesuai file), bukan hanya yang berisi tabel biaya
    if (typeof rabXlDipilih === 'function') { rabXlDipilih().forEach(function (n) { if (shDipakai.indexOf(n) < 0) shDipakai.push(n); }); }
    if (!shDipakai.length) {
        ((rabXl.hasil && rabXl.hasil.kategori) || []).forEach(function (k) { if (rabXl.pilih && rabXl.pilih[k.sheet] && shDipakai.indexOf(k.sheet) < 0) shDipakai.push(k.sheet); });
    }
    if (shDipakai.length) { rabXl.sheetsPakai = shDipakai; }
    inp.value = JSON.stringify({ sheets: rabXl.sheetsPakai || [], waktu: rabXl.waktu, total_pengeluaran: window.rabPengeluaranTerakhir || 0, total_penerimaan: window.rabPenerimaanTerakhir || 0, kategori: kat, koreksi: rabXl.koreksi || [], masalah: rabXl.masalah || [] });
    var cek = document.getElementById('rabXlCek'); if (cek) cek.innerHTML = rabXlCekHtml();
    if (AD && AD.sumberBerubah) { AD.sumberBerubah(); }
}
function rabXlCekHtml() {
    var pen = rabXlTanpaKontrak() ? 0 : (window.rabPenerimaanTerakhir || 0), tot = window.rabPengeluaranTerakhir || 0, sel = pen - tot, h = '';
    function baris(kelas, teks) { return '<div class="rabxl-cek ' + kelas + '"><span>' + teks + '</span></div>'; }
    if (rabXlHanyaKontrak()) { var Ck = rabXlCatatan(); return Ck.perlu.concat(Ck.oke).map(function (x) { return baris(x.t === 'ok' ? 'ok' : 'warn', x.h); }).join(''); }
    if (pen > 0) { h += (Math.abs(sel) < 1) ? baris('ok', 'Total RAB <b>' + rupiah(tot) + '</b> seimbang dengan Nilai Kontrak.') : baris('warn', 'Total RAB <b>' + rupiah(tot) + '</b> ' + (sel > 0 ? 'kurang ' : 'lebih ') + rupiah(Math.abs(sel)) + ' dari Nilai Kontrak (' + rupiah(pen) + ').'); }
    (rabXl.kategoriLive || []).forEach(function (k) {
        if (k.rekap === null || k.rekap === undefined) return;
        var cocok = Math.abs(k.form - k.rekap) <= Math.max(1, 0.001 * k.rekap);
        h += baris(cocok ? 'ok' : 'warn', escHtmlRab(k.nama) + ': ' + (cocok ? 'cocok dengan sheet Rekap (' + rupiah(k.rekap) + ').' : 'di form ' + rupiah(k.form) + ', di sheet Rekap ' + rupiah(k.rekap) + '.'));
    });
    if ((rabXl.masalah || []).length || (rabXl.koreksi || []).length) {
        var li = '';
        (rabXl.koreksi || []).forEach(function (x) { li += '<li>' + escHtmlRab(x.sheet) + ', baris ' + x.baris + ': ' + escHtmlRab(x.catatan) + '</li>'; });
        (rabXl.masalah || []).forEach(function (x) { li += '<li>' + escHtmlRab(x.sheet) + ', baris ' + x.baris + ': ' + escHtmlRab(x.pesan) + '</li>'; });
        h += '<details class="rabxl-detail"><summary>Catatan dari pembacaan Excel (' + ((rabXl.koreksi || []).length + (rabXl.masalah || []).length) + ')</summary><ul>' + li + '</ul></details>';
    }
    return h;
}
function rabXlFileKartu(statusHtml, tombolHtml) {
    return '<div class="rabxl-file"><span class="xl">XLS</span><div><div class="nm">' + escHtmlRab(rabXl.nama) + '</div><div class="ds">' + (rabXl.ukuran ? rabXlUkuran(rabXl.ukuran) : '') + '</div></div><span class="sp"></span>' + statusHtml + tombolHtml + '</div>';
}
/* ---------- Tampilan Excel di form: pilih sheet -> tabel lebar dengan rumus hidup; catatan lewat tombol ringkas + laci ---------- */
var RAB_XL_JS = RAB_XL_BASE + '/public/js/rab-sheet.js?v=7';
function rabXlPustaka(cb) {
    if (window.XL) { cb(); return; }
    if (rabXl.pustaka) { rabXl.pustaka.push(cb); return; }
    rabXl.pustaka = [cb];
    var sc = document.createElement('script'); sc.src = RAB_XL_JS;
    sc.onload = function () { var q = rabXl.pustaka || []; rabXl.pustaka = null; q.forEach(function (f) { f(); }); };
    sc.onerror = function () { rabXl.pustaka = null; rabXl.galat = 'Tampilan Excel gagal dimuat. Muat ulang halaman, lalu coba lagi.'; rabXlGambar(); };
    document.head.appendChild(sc);
}
function rabXlMuatGrid(g) {
    rabXl.payload = (g && g.sheets && g.sheets.length) ? g : null; rabXl.wb = null; rabXl.xg = null; rabXl.laci = null; rabXl.edited = {}; rabXl.sheetNama = '';
    rabXl.berubah = false; rabXl.ver = 0; rabXl.status = ''; rabXl.statusGalat = false; clearTimeout(rabXl.timer); rabXl.edit = false; rabXl.snap = null;
    rabXl.pilih = {};
    if (rabXl.payload && rabXl.hasil) { (rabXl.hasil.sheets || []).forEach(function (s) { if (s.jenis === 'rab' || s.jenis === 'rekap') rabXl.pilih[s.nama] = true; }); }
}
function rabXlDipilih() { return rabXl.wb ? rabXl.wb.order.filter(function (n) { return rabXl.pilih[n] === true; }) : []; }
function rabXlInfoSheet(nama) { var r = null; ((rabXl.hasil && rabXl.hasil.sheets) || []).forEach(function (s) { if (s.nama === nama) r = s; }); return r; }
function rabXlCatatUbah(ev) {
    if (ev && ev.reset) return;
    rabXl.berubah = true; rabXl.ver++; rabXl.edited = (rabXl.xg && rabXl.xg.edited) || {}; rabXl.status = 'Mengubah...'; rabXl.statusGalat = false; rabXlStatusGambar();
    clearTimeout(rabXl.timer); rabXl.timer = setTimeout(function () { if (rabXl.tahap === 'terapkan' && !rabXl.edit) { rabXlSimpanTerap(); } else { rabXlHitung(false); } }, 600);
}
function rabXlStatusGambar() {
    var teks = rabXl.status || (rabXl.berubah ? (rabXl.edit ? 'Belum disimpan' : 'Sudah diubah') : '');
    var kls = 'rabxl-st' + (rabXl.statusGalat ? ' err' : (rabXl.edit && rabXl.berubah ? ' busy' : ''));
    ['rabXlStatus', 'rabXlStatus2', 'rabXlStatus3'].forEach(function (id) { var e = document.getElementById(id); if (e) { e.textContent = teks; e.className = kls; } });
}
// Kirim isi tabel ke server: dianalisis ulang (simpan=false) atau ditulis ke berkas Excel (simpan=true).
function rabXlHitung(simpan) {
    if (!rabXl.wb || !rabXl.token) return Promise.resolve(true);
    clearTimeout(rabXl.timer);
    var ver = rabXl.ver;
    rabXl.status = simpan ? 'Menyimpan...' : 'Memeriksa...'; rabXl.statusGalat = false; rabXlStatusGambar();
    var fd = new FormData();
    fd.append('token', rabXl.token); fd.append('data', JSON.stringify(XL.toGrid(rabXl.wb))); fd.append('pakai', JSON.stringify(rabXlDipilih())); fd.append('simpan', simpan ? '1' : '0');
    fd.append('csrf_token', rabXlCsrf());
    return fetch(RAB_XL_BASE + '/po-rab-excel/hitung', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
        .then(function (r) { return r.text(); })
        .then(function (t) {
            var j; try { j = JSON.parse(t); } catch (e) { throw new Error('Server tidak membalas dengan benar.'); }
            if (!j.ok) { throw new Error(j.pesan || 'Gagal memeriksa isi tabel.'); }
            if (simpan || ver === rabXl.ver) {
                rabXl.hasil = rabXlNormHasil(j.hasil); if (j.ukuran) rabXl.ukuran = j.ukuran;
                rabXl.status = simpan ? 'Tersimpan' : ''; rabXl.statusGalat = false;
                rabXlSegar(); rabXlStatusGambar();
            }
            return true;
        })
        .catch(function (e) { rabXl.status = e.message || 'Gagal memeriksa isi tabel.'; rabXl.statusGalat = true; rabXlStatusGambar(); return false; });
}
// Catatan sistem -> {perlu:[], oke:[]} untuk tombol ringkas + laci
function rabXlCatatan() {
    var hs = rabXl.hasil, perlu = [], oke = [], e = escHtmlRab;
    if (!hs) return { perlu: perlu, oke: oke };
    var lbl = function (sh, r) { return r ? sh + ' · baris ' + r : sh; }, hk = rabXlHanyaKontrak();
    (hs.masalah || []).forEach(function (m) {
        if (hk || m.tingkat === 'info') return;
        perlu.push({ t: m.tingkat === 'bad' ? 'bad' : 'warn', sh: m.sheet, r: m.baris, h: e(m.pesan), w: lbl(m.sheet, m.baris) });
    });
    var rekapSheet = ''; (hs.sheets || []).forEach(function (s) { if (s.jenis === 'rekap' && !rekapSheet) rekapSheet = s.nama; });
    if (!rabXlTanpaKontrak() && hs.nilai_kontrak !== null && hs.nilai_kontrak !== undefined) {
        var pk = window.rabPenerimaanTerakhir || 0;
        if (pk > 0 && Math.abs(pk - hs.nilai_kontrak) < 1) { oke.push({ t: 'ok', h: 'Nilai Kontrak di Excel <b>' + rupiah(hs.nilai_kontrak) + '</b> sama dengan Nilai Kontrak di form.', w: 'Nilai Kontrak' }); }
        else if (pk > 0) { perlu.push({ t: 'warn', h: 'Nilai Kontrak di Excel <b>' + rupiah(hs.nilai_kontrak) + '</b> beda dengan Nilai Kontrak di form (' + rupiah(pk) + '). Periksa dulu sebelum diterapkan.', w: 'Nilai Kontrak' }); }
    }
    if (rabXlTanpaKontrak() && rabXlCekNilaiKontrak()) {
        var nkx = (hs.nilai_kontrak === null || hs.nilai_kontrak === undefined) ? null : Number(hs.nilai_kontrak), pkx = rabXlNilaiKontrakForm(), lkx = rabXlLabelKontrak();
        if (nkx === null || !isFinite(nkx)) { perlu.push({ t: 'warn', h: 'Nilai Kontrak tidak ditemukan di Excel, jadi belum bisa dicocokkan dengan ' + lkx + ' (' + rupiah(pkx) + ').', w: 'Nilai Kontrak' }); }
        else if (pkx > 0 && Math.abs(pkx - nkx) < 1) { oke.push({ t: 'ok', h: 'Nilai Kontrak di Excel <b>' + rupiah(nkx) + '</b> sama dengan ' + lkx + '.', w: 'Nilai Kontrak' }); }
        else if (pkx > 0) { perlu.push({ t: 'warn', h: 'Nilai Kontrak di Excel <b>' + rupiah(nkx) + '</b> beda dengan ' + lkx + ' (' + rupiah(pkx) + '). Periksa dulu sebelum diterapkan.', w: 'Nilai Kontrak' }); }
        else { perlu.push({ t: 'warn', h: 'Nilai Kontrak di Excel <b>' + rupiah(nkx) + '</b>, sedangkan ' + lkx + ' belum terisi.', w: 'Nilai Kontrak' }); }
        var ctt = rabXlCatatanKontrakTambahan(); if (ctt) { perlu.push({ t: 'warn', h: ctt, w: 'Nilai Kontrak' }); }
    }
    if (rabXlPakaiBarisTotal()) {
        var tpx = hs.total_dari_baris;
        if (tpx) { oke.push({ t: 'ok', sh: tpx.sheet, r: tpx.baris, h: 'Total RAB diambil dari baris "Total Pengeluaran" paling bawah: <b>' + rupiah(tpx.nilai) + '</b> (sel ' + e(tpx.sel) + ').', w: lbl(tpx.sheet, tpx.baris) }); }
        else { perlu.push({ t: 'warn', h: 'Baris "Total Pengeluaran" tidak ditemukan di Excel, jadi Total RAB memakai jumlah semua baris yang terbaca (<b>' + rupiah(hs.total) + '</b>). Tambahkan baris "Total Pengeluaran" di bagian paling bawah tabel.', w: 'Total RAB' }); }
    }
    if (hk) { return { perlu: perlu, oke: oke }; }
    if (hs.cocok_rekap === true) { oke.push({ t: 'ok', sh: rekapSheet || null, h: 'Total hasil baca <b>' + rupiah(hs.total) + '</b> sama dengan sheet Rekap.', w: 'Pengecekan total' }); }
    else if (hs.cocok_rekap === false) { perlu.push({ t: 'warn', sh: rekapSheet || null, h: 'Total hasil baca <b>' + rupiah(hs.total) + '</b> beda dengan sheet Rekap (' + rupiah(hs.total_rekap) + ').', w: 'Pengecekan total' }); }
    (hs.kategori || []).forEach(function (k) {
        if (k.cocok !== false) return;
        var pembanding = (k.rekap !== null && k.rekap !== undefined) ? k.rekap : k.total_excel;
        if (pembanding === null || pembanding === undefined) return;
        perlu.push({ t: 'warn', sh: k.sheet, h: e(k.nama) + ': hasil baca <b>' + rupiah(k.total) + '</b>, di Excel tertulis ' + rupiah(pembanding) + '.', w: k.sheet });
    });
    (hs.koreksi || []).forEach(function (m) { oke.push({ t: 'ok', sh: m.sheet, r: m.baris, h: e(m.catatan) + '.', w: lbl(m.sheet, m.baris) }); });
    if (!perlu.length) { oke.unshift({ t: 'ok', h: 'Semua baris terbaca dan rumusnya utuh.', w: 'Pengecekan' }); }
    perlu.sort(function (a, b) { return (a.t === 'bad' ? 0 : 1) - (b.t === 'bad' ? 0 : 1); });
    return { perlu: perlu, oke: oke };
}
function rabXlPeranBaris() {
    var pm = {}, bad = {};
    ((rabXl.hasil && rabXl.hasil.sheets) || []).forEach(function (s) { pm[s.nama] = s.peran || {}; });
    ((rabXl.hasil && rabXl.hasil.masalah) || []).forEach(function (m) {
        if (rabXlHanyaKontrak() || m.tingkat === 'info') return; bad[m.sheet] = bad[m.sheet] || {};
        if (bad[m.sheet][m.baris] !== 'bad') bad[m.sheet][m.baris] = (m.tingkat === 'bad') ? 'bad' : 'warn';
    });
    return { peran: pm, bad: bad };
}
// Perbarui semua yang bergantung pada hasil bacaan (pilihan sheet, tanda baris, tombol ringkas + laci, tombol bawah) tanpa menggambar ulang tabel
function rabXlSegar() {
    if (!rabXl.wb || !rabXl.xg) return;
    var pk = rabXlDipilih(), el = document.getElementById('rabXlPicks');
    if (el) {
        var h = ''; rabXl.wb.order.forEach(function (n) { var on = rabXl.pilih[n] === true; var si = rabXlInfoSheet(n); var tg = si ? (si.jenis === 'rab' ? '<em class="rabxl-tag rab">Tabel biaya</em>' : (si.jenis === 'rekap' ? '<em class="rabxl-tag rekap">Rekap</em>' : '<em class="rabxl-tag lewati">Dilewati</em>')) : ''; h += '<label class="xg-pick' + (on ? ' on' : '') + '" data-xl-pilih="' + escHtmlRab(n) + '"><input type="checkbox"' + (on ? ' checked' : '') + '><span>' + escHtmlRab(n) + '</span>' + tg + '</label>'; });
        el.innerHTML = h;
        el.querySelectorAll('.xg-pick').forEach(function (c) {
            c.querySelector('input').addEventListener('change', function () {
                rabXl.pilih[c.dataset.xlPilih] = this.checked;
                var dp = rabXlDipilih(); if (dp.length && dp.indexOf(rabXl.xg.sheet) < 0) rabXl.xg.setSheet(dp[0]);
                rabXl.berubah = rabXl.berubah || false; rabXl.ver++; rabXlSegar(); rabXlHitung(false);
            });
        });
    }
    var pb = rabXlPeranBaris();
    rabXl.xg.setMarks(pb.peran); rabXl.xg.setBad(pb.bad); rabXl.xg.renderTabs();
    var kosong = document.getElementById('rabXlKosong'), gr = document.getElementById('rabXlGrid');
    if (kosong) kosong.hidden = pk.length > 0; if (gr) gr.hidden = pk.length === 0;
    if (rabXl.laci) rabXl.laci.set(rabXlCatatan());
    rabXlFootGambar();
    if (rabXl.drawer && rabXl.langkah === rabXlJmlLangkah() && !rabXlTanpaTerapkan()) { rabXlRingkasIsi(); }
    if (rabXl.tahap === 'terapkan') { rabXlTerapIsi(); }
}
function rabXlLompat(sheet, baris) {
    if (!rabXl.xg || !rabXl.wb || rabXl.wb.order.indexOf(sheet) < 0) return;
    if (rabXl.tahap === 'terapkan' && rabXl.tab !== 'xl') { rabXlTab('xl'); }
    if (!rabXl.pilih[sheet]) { rabXl.pilih[sheet] = true; rabXlSegar(); }
    if (baris) { rabXl.xg.highlightRow(sheet, baris); var sel = rabXl.xg.el.table.querySelector('tr[data-r="' + baris + '"]'); if (sel) { var sc = rabXl.xg.el.scroll; sc.scrollTop = Math.max(0, sel.offsetTop - 80); } }
    else { rabXl.xg.setSheet(sheet); }
    var w = document.getElementById('rabXlWrap'); if (w && w.scrollIntoView) { w.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }
}
// Buat tabel (sekali per tampilan panel). wb tetap hidup walau panel digambar ulang, jadi isiannya tidak hilang.
function rabXlBuatGrid(mount) {
    var dp = rabXlDipilih(); var awal = rabXl.sheetNama && rabXl.wb.order.indexOf(rabXl.sheetNama) >= 0 ? rabXl.sheetNama : (dp[0] || rabXl.wb.order[0]);
    rabXl.xg = new XL.Grid({
        mount: mount, wb: rabXl.wb, sheet: awal, fill: true, mini: !!((rabXlGayaOpti() && rabXl.drawer) || (rabXlRingkas() && rabXl.edit && rabXl.fs)), fit: !!(rabXlGayaOpti() && rabXl.drawer), maxHeight: (rabXl.drawer ? (rabXlGayaOpti() ? 0 : Math.max(240, window.innerHeight - 360)) : 400), readonly: (rabXl.tahap === 'terapkan' && !rabXl.edit), toolbar: (rabXl.tahap !== 'terapkan' || !!(rabXl.edit && rabXl.fs)), title: rabXl.nama || 'Tabel Excel',
        tabList: rabXlDipilih,
        tabExtra: rabXlTabExtra,
        tabBadge: function (n) {
            var s = rabXlInfoSheet(n), bad = (rabXlPeranBaris().bad[n]) || {}, ada = Object.keys(bad).length;
            var warna = ada ? '#dc2626' : (s && s.jenis === 'rab' ? '#2563eb' : (s && s.jenis === 'rekap' ? '#d97706' : '#94a3b8'));
            return '<span class="tb" style="background:' + warna + '"></span>';
        },
        onSheet: function (n) { rabXl.sheetNama = n; },
        onChange: rabXlCatatUbah
    });
    rabXl.xg.edited = rabXl.edited || {}; rabXl.xg.render();
    rabXlTabsLihat();
    if (rabXlGayaOpti() && rabXl.drawer) { rabXlSusunBar(); } else if (rabXlRingkas() && rabXl.fs && rabXl.edit) { rabXlSusunFs(); }
}

function rabXlBangun() {
    if (!document.getElementById('rabXlGrid')) return;
    rabXlPustaka(function () {
        var mount = document.getElementById('rabXlGrid'); if (!mount || (rabXl.tahap !== 'dibaca' && rabXl.tahap !== 'terapkan') || !rabXl.payload) return;
        var pertama = false;
        if (!rabXl.wb) { rabXl.wb = XL.fromGrid(rabXl.payload); pertama = true; }
        rabXlBuatGrid(mount);
        var pb = document.getElementById('rabXlPrevBar'); if (pb) { pb.textContent = rabXl.nama || 'Tabel Excel'; }
        rabXl.laci = new XL.Laci({ mount: document.getElementById('rabXlWrap'), pill: document.getElementById('rabXlPill'), onJump: rabXlLompat });
        // di tahap terapkan tombol ringkas bisa diklik dari tab mana pun: otomatis pindah ke tab Excel
        document.getElementById('rabXlPill').addEventListener('click', function () { if (rabXl.tahap === 'terapkan' && rabXl.tab !== 'xl') { rabXlTab('xl'); if (!rabXl.laci.open) { rabXl.laci.open = true; rabXl.laci.paint(); } } });
        rabXlSegar(); rabXlStatusGambar();
        // rumus yang belum punya hasil tersimpan di file: hitung dulu di browser, lalu periksa ulang di server dan simpan saat diterapkan
        if (pertama && XL.beda(rabXl.wb) > 0) { rabXl.berubah = true; rabXl.ver++; rabXlHitung(false); }
    });
}
function rabXlBarisLink(sheet, no) { return '<button type="button" class="rabxl-goto" data-xl-lompat="' + escHtmlRab(sheet) + '" data-r="' + no + '">baris ' + no + '</button>'; }
// Bagian bawah: ringkasan hasil + tombol
function rabXlFootGambar() {
    var foot = document.getElementById('rabXlFoot'); if (!foot || !rabXl.hasil) return;
    var hs = rabXl.hasil, nKat = (hs.kategori || []).length, adaIsi = rabXlAdaIsiKategori(), st = rabXl.langkah || 1;
    // Tabel biaya tidak dikenali tetap boleh dipakai: sheet yang dicentang ditampilkan apa adanya di dokumen PO (rincian di form tidak terisi otomatis).
    var nPilih = rabXlDipilih().length, bisa = nKat > 0 || nPilih > 0;
    var ringkas = nKat ? ('Terbaca <b>' + nKat + ' kategori</b>, total <b>' + rupiah(hs.total) + '</b>. ')
        : (nPilih ? '<span style="color:#b45309">Tabel biaya tidak dikenali otomatis. Sheet yang dicentang tetap dipakai dan tampil apa adanya di dokumen PO; rincian di form tidak terisi otomatis. </span>'
                  : '<span style="color:#b91c1c">Belum ada sheet yang dicentang. Centang sheet yang mau dipakai di dokumen. </span>');
    var info = ringkas + ((st === rabXlJmlLangkah() && adaIsi) ? 'RAB yang sudah terisi akan diganti dengan isi Excel ini.' : '');
    var tombol = '';
    if (st === 1) {
        tombol = '<button type="button" class="btn btn-sm btn-outline-dark rounded-pill px-3" id="rabXlGanti2">Ganti file</button>'
            + '<button type="button" class="btn btn-sm btn-dark rounded-pill px-3" id="rabXlLanjut"' + (!bisa ? ' disabled' : '') + '>Lanjut: Periksa isi &rsaquo;</button>';
    } else if (st === 2) {
        tombol = '<button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3" id="rabXlKembaliLg">&lsaquo; Kembali</button>'
            + '<button type="button" class="btn btn-sm btn-dark rounded-pill px-3" id="rabXlLanjut"' + (!bisa ? ' disabled' : '') + '>Lanjut: ' + (rabXlDok() ? 'Pratinjau dokumen' : 'Terapkan') + ' &rsaquo;</button>';
    } else if (st === 3 && rabXlDok() && !rabXlTanpaTerapkan()) {
        tombol = '<button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3" id="rabXlKembaliLg">&lsaquo; Kembali</button>'
            + '<button type="button" class="btn btn-sm btn-dark rounded-pill px-3" id="rabXlLanjut"' + (!bisa ? ' disabled' : '') + '>Lanjut: Terapkan &rsaquo;</button>';
    } else {
        tombol = '<button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3" id="rabXlKembaliLg">&lsaquo; Kembali</button>'
            + '<button type="button" class="btn btn-sm btn-dark rounded-pill px-3" id="rabXlTerapkan"' + ((!bisa || rabXl.terapBusy) ? ' disabled' : '') + '>' + (rabXl.terapBusy ? 'Menyimpan...' : 'Terapkan ke RAB') + '</button>';
    }
    foot.innerHTML = '<div class="rabxl-foot"><span class="info">' + info + '</span>' + tombol + '</div>';
    var reset = function () { clearTimeout(rabXl.timer); rabXl.payload = null; rabXl.wb = null; rabXl.xg = null; rabXl.laci = null; rabXl.berubah = false; rabXl.galat = ''; };
    var g = foot.querySelector('#rabXlGanti2'); if (g) g.addEventListener('click', function () { reset(); rabXl.drawer = false; rabXl.tahap = 'kosong'; rabXl.hasil = null; rabXl.kembali = false; rabXlSetHidden(); rabXlGambar(); document.getElementById('rabXlFile').click(); });
    var lj = foot.querySelector('#rabXlLanjut'); if (lj) lj.addEventListener('click', function () { rabXlLangkah((rabXl.langkah || 1) + 1); });
    var kb = foot.querySelector('#rabXlKembaliLg'); if (kb) kb.addEventListener('click', function () { rabXlLangkah((rabXl.langkah || 1) - 1); });
    var tp = foot.querySelector('#rabXlTerapkan'); if (tp) tp.addEventListener('click', rabXlTerapkanKlik);
}
/* ---------- Slide kanan "Tinjau Excel RAB": 3 langkah (Pilih sheet, Periksa isi, Terapkan) ---------- */
var RABXL_LANGKAH = ['Pilih sheet', 'Periksa isi', 'Terapkan'];
// PO Kalibrasi (adapter.pratinjauDokumen): satu langkah tambahan "Pratinjau dokumen" sebelum "Terapkan" (public/js/rab-xl-dok.js). Layanan lain tetap 3 langkah.
var RABXL_LANGKAH_DOK = ['Pilih sheet', 'Periksa isi', 'Pratinjau dokumen', 'Terapkan'];
function rabXlDok() { var A = rabXlAdapter(); return !!(A && A.pratinjauDokumen && window.RabXlDok && rabXlGayaOpti()); }
// adapter.tanpaLangkahTerapkan (PO Inspeksi): langkah Terapkan dibuang, jadi 3 langkah (Pilih sheet, Periksa isi, Pratinjau dokumen) dan tombol Terapkan ke RAB ada di Pratinjau dokumen
function rabXlTanpaTerapkan() { var A = rabXlAdapter(); return !!(rabXlDok() && A && A.tanpaLangkahTerapkan); }
function rabXlJmlLangkah() { return rabXlDok() ? (rabXlTanpaTerapkan() ? 3 : 4) : 3; }
function rabXlNamaLangkah() { return rabXlDok() ? (rabXlTanpaTerapkan() ? RABXL_LANGKAH_DOK.slice(0, 3) : RABXL_LANGKAH_DOK) : RABXL_LANGKAH; }
function rabXlIdPanel(i) { return rabXlDok() ? (i === 3 ? 'rabXlPv' : (i === 4 ? 'rabXlP3' : 'rabXlP' + i)) : 'rabXlP' + i; }
function rabXlKiri() {
    var d = document.getElementById('rabXlDrawer'), sb = document.getElementById('sidebar'); if (!d) return;
    var x = 0; if (sb) { var r = sb.getBoundingClientRect(); if (r.width > 0 && r.right > 0 && getComputedStyle(sb).display !== 'none') x = Math.round(r.right); }
    d.style.setProperty('--rabxl-kiri', x + 'px');
}
window.addEventListener('resize', rabXlKiri);
function rabXlDrawerEl() {
    var d = document.getElementById('rabXlDrawer');
    if (!d) { d = document.createElement('div'); d.id = 'rabXlDrawer'; d.className = 'rabxl-dw'; document.body.appendChild(d); }
    return d;
}
// Tutup lewat X / latar / Esc. Kalau ini tinjauan ulang file yang sudah diterapkan, sama dengan Batal (isi RAB tidak berubah).
function rabXlDrawerTutup() {
    if (rabXl.kembali) {
        clearTimeout(rabXl.timer); rabXl.payload = null; rabXl.wb = null; rabXl.xg = null; rabXl.laci = null; rabXl.berubah = false; rabXl.galat = '';
        rabXl.tahap = 'terapkan'; rabXl.kembali = false; rabXl.hasil = null; rabXl.drawer = false; rabXlSetHidden(); rabXlGambar();
        return;
    }
    rabXl.drawer = false; rabXlGambar();
}
function rabXlLangkahTanda() {
    var d = document.getElementById('rabXlDrawer'); if (!d) return;
    var st = rabXl.langkah || 1;
    d.querySelectorAll('.rabxl-stp button').forEach(function (b) {
        var n = parseInt(b.dataset.lg, 10);
        b.className = n === st ? 'on' : (n < st ? 'done' : '');
        b.querySelector('em').textContent = n < st ? '✓' : String(n);
    });
    for (var i = 1; i <= rabXlJmlLangkah(); i++) { var p = document.getElementById(rabXlIdPanel(i)); if (p) p.hidden = (i !== st); }
    if (rabXlGayaOpti()) { var pan = d.querySelector('.rabxl-dw-pan'); if (pan) { pan.classList.remove('st1', 'st2', 'st3', 'st4'); pan.classList.add('st' + st); } }
}
function rabXlLangkah(n) {
    n = Math.max(1, Math.min(rabXlJmlLangkah(), n));
    if (n >= 3 && !(((rabXl.hasil && rabXl.hasil.kategori) || []).length) && !rabXlDipilih().length) return;
    rabXl.langkah = n; rabXlLangkahTanda();
    if (n === 2 && rabXl.xg) { try { rabXl.xg.render(); } catch (e) { /* tabel dibangun ulang saat digambar */ } }
    if (n === rabXlJmlLangkah() && !rabXlTanpaTerapkan()) { rabXlRingkasIsi(); }
    else if (n === 3 && rabXlDok()) { window.RabXlDok.buka(); }
    rabXlFootGambar();
    var bd = document.querySelector('#rabXlDrawer .rabxl-dw-bd'); if (bd) bd.scrollTop = 0;
}
// Langkah 3: ringkasan sebelum diterapkan
function rabXlRingkasIsi() {
    var el = document.getElementById('rabXlP3'); if (!el || !rabXl.hasil) return;
    var hs = rabXl.hasil, kat = hs.kategori || [], C = rabXlCatatan(), e = escHtmlRab, pk = rabXlTanpaKontrak() ? 0 : (window.rabPenerimaanTerakhir || 0), h = '';
    var selisih = pk - (hs.total || 0);
    h += '<div class="rabxl-tiles">'
        + (rabXlHanyaKontrak() ? '' : '<div class="rabxl-tile"><div class="l">Kategori terbaca</div><div class="v">' + kat.length + '</div></div>'
        + '<div class="rabxl-tile"><div class="l">Total hasil baca</div><div class="v">' + rupiah(hs.total || 0) + '</div></div>')
        + rabXlTileKontrak(hs)
        + (pk > 0 ? '<div class="rabxl-tile ' + (Math.abs(selisih) < 1 ? 'ok' : 'warn') + '"><div class="l">Nilai Kontrak di form</div><div class="v">' + rupiah(pk) + '</div><div class="s">' + (Math.abs(selisih) < 1 ? 'Seimbang dengan total Excel' : ((selisih > 0 ? 'Kurang ' : 'Lebih ') + rupiah(Math.abs(selisih)) + ' dari Nilai Kontrak')) + '</div></div>' : '')
        + '</div>';
    h += '<h6>Kategori yang akan dimasukkan ke RAB</h6>';
    kat.forEach(function (k) { h += '<div class="rabxl-row"><span class="n" style="min-width:0;flex:1">' + e(k.nama) + '</span><span class="d" style="flex:none;min-width:0">' + e(k.sheet || '') + '</span><b>' + rupiah(k.total || 0) + '</b></div>'; });
    if (!kat.length) { h += rabXlDipilih().length ? '<div class="rabxl-cek warn"><span>Tabel biaya tidak dikenali otomatis, jadi tidak ada kategori yang masuk ke RAB di form. Sheet yang dicentang (' + rabXlDipilih().map(e).join(', ') + ') tetap tampil apa adanya di dokumen PO.</span></div>' : '<div class="rabxl-galat">Belum ada sheet yang dicentang. Kembali ke langkah 1 dan centang sheet yang mau dipakai.</div>'; }
    if (C.perlu.length) {
        h += '<h6 style="margin-top:14px">Perlu dicek</h6>';
        C.perlu.forEach(function (x) { h += '<div class="rabxl-cek ' + (x.t === 'bad' ? 'bad' : 'warn') + '"><span>' + (x.w ? '<b>' + e(x.w) + ':</b> ' : '') + x.h + '</span></div>'; });
    }
    if (C.oke.length) {
        h += '<h6 style="margin-top:14px">Sudah sesuai</h6>';
        C.oke.forEach(function (x) { h += '<div class="rabxl-cek ok"><span>' + x.h + '</span></div>'; });
    }
    h += '<div class="rabxl-sub" style="margin-top:12px">Belum ada yang berubah di RAB. Isi RAB baru berganti setelah kamu klik "Terapkan ke RAB".</div>';
    el.innerHTML = h;
}
function rabXlDrawerGambar() {
    var d = rabXlDrawerEl();
    var buka = !!(rabXl.drawer && rabXl.tahap === 'dibaca' && rabXl.hasil && !rabXl.busy && rabXl.mode === 'excel');
    if (!buka) {
        if (d.classList.contains('on')) {
            d.classList.remove('go'); document.body.classList.remove('rabxl-lock'); document.documentElement.classList.remove('rabxl-lock');
            clearTimeout(d._tm); d._tm = setTimeout(function () { if (!d.classList.contains('go')) { d.classList.remove('on'); d.innerHTML = ''; } }, 300);
        }
        return;
    }
    clearTimeout(d._tm); rabXlKiri();
    var sudahBuka = d.classList.contains('on') && d.classList.contains('go');
    var st = rabXl.langkah || 1, e = escHtmlRab;
    var stp = '';
    for (var i = 1; i <= rabXlJmlLangkah(); i++) { stp += (i > 1 ? '<i>›</i>' : '') + '<button type="button" data-lg="' + i + '" class="' + (i === st ? 'on' : (i < st ? 'done' : '')) + '"><em>' + (i < st ? '✓' : i) + '</em>' + rabXlNamaLangkah()[i - 1] + '</button>'; }
    if (rabXlGayaOpti()) {
    d.innerHTML = '<div class="rabxl-dw-scrim" id="rabXlDwScrim"></div><div class="rabxl-dw-pan rabxl-go st' + st + '" role="dialog" aria-modal="true" aria-label="Tinjau Excel RAB">'
        + '<div class="rabxl-dw-hd"><div class="t"><b>Tinjau Excel RAB</b><span class="s">' + e(rabXl.nama || 'Excel') + (rabXl.ukuran ? ' · ' + rabXlUkuran(rabXl.ukuran) : '') + '</span></div><div class="rabxl-stp">' + stp + '</div><span class="rabxl-tag rekap">Belum diterapkan</span><button type="button" class="rabxl-dw-x" id="rabXlDwX" aria-label="Tutup">✕</button></div>'
        + '<div class="rabxl-dw-bd">' + (rabXl.galat ? '<div class="rabxl-galat">' + e(rabXl.galat) + '</div>' : '')
        + '<div id="rabXlP1"' + (st === 1 ? '' : ' hidden') + '><h6>Pilih sheet yang dipakai</h6><div class="rabxl-sub">Centang sheet yang mau dipakai, sheet lain diabaikan. Tabel biaya dan Rekap biasanya sudah tercentang otomatis.</div><div class="xg-picks" id="rabXlPicks"></div></div>'
        + '<div id="rabXlP2"' + (st === 2 ? '' : ' hidden') + '><div class="rabxl-xtop">'
        + '<div class="rabxl-legend" id="rabXlLegend" title="Hijau: item biaya. Biru: kegiatan / lokasi / kategori. Abu-abu: dilewati / pembanding. Merah: perlu dicek. Klik sel untuk melihat rumus, ketik untuk mengubah."><span><i style="background:#16a34a"></i>Item biaya</span><span><i style="background:#2563eb"></i>Kegiatan / kategori</span><span><i style="background:#cbd5e1"></i>Dilewati</span><span><i style="background:#dc2626"></i>Perlu dicek</span></div></div>'
        + '<div class="xg-wrap" id="rabXlWrap"><div id="rabXlGrid"></div><div id="rabXlKosong" class="rabxl-galat" hidden style="margin:0">Belum ada sheet yang dicentang.</div></div></div>'
        + (rabXlDok() ? '<div id="rabXlPv"' + (st === 3 ? '' : ' hidden') + '></div>' : '')
        + '<div id="rabXlP3"' + (st === rabXlJmlLangkah() && !rabXlTanpaTerapkan() ? '' : ' hidden') + '></div></div>'
        + '<div class="rabxl-dw-ft"><div class="rabxl-ftl" id="rabXlFtL"><span class="rabxl-st" id="rabXlStatus"></span><button type="button" class="xg-pill ok" id="rabXlPill">Memeriksa...</button></div><div class="rabxl-ftr" id="rabXlFoot"></div></div></div>';
    } else {
    d.innerHTML = '<div class="rabxl-dw-scrim" id="rabXlDwScrim"></div><div class="rabxl-dw-pan" role="dialog" aria-modal="true" aria-label="Tinjau Excel RAB">'
        + '<div class="rabxl-dw-hd"><div class="t"><b>Tinjau Excel RAB</b><span class="s">' + e(rabXl.nama || 'Excel') + (rabXl.ukuran ? ' · ' + rabXlUkuran(rabXl.ukuran) : '') + '</span></div><span class="rabxl-tag rekap">Belum diterapkan</span><button type="button" class="rabxl-dw-x" id="rabXlDwX" aria-label="Tutup">✕</button></div>'
        + '<div class="rabxl-stp">' + stp + '</div>'
        + '<div class="rabxl-dw-bd">' + (rabXl.galat ? '<div class="rabxl-galat">' + e(rabXl.galat) + '</div>' : '')
        + '<div id="rabXlP1"' + (st === 1 ? '' : ' hidden') + '><h6>Pilih sheet yang dipakai</h6><div class="rabxl-sub">Centang sheet yang mau dipakai, sheet lain diabaikan. Tabel biaya dan Rekap biasanya sudah tercentang otomatis.</div><div class="xg-picks" id="rabXlPicks"></div></div>'
        + '<div id="rabXlP2"' + (st === 2 ? '' : ' hidden') + '><div class="rabxl-xtop"><b>Isi file Excel</b><span class="rabxl-sub" style="margin:0">Klik sel untuk melihat rumus, ketik untuk mengubah. Angka lain ikut berubah.</span><span class="rabxl-st" id="rabXlStatus"></span><button type="button" class="xg-pill ok" id="rabXlPill">Memeriksa...</button></div>'
        + '<div class="rabxl-legend"><span><i style="background:#16a34a"></i>Item biaya</span><span><i style="background:#2563eb"></i>Kegiatan / lokasi / kategori</span><span><i style="background:#cbd5e1"></i>Dilewati / pembanding</span><span><i style="background:#dc2626"></i>Perlu dicek</span></div>'
        + '<div class="xg-wrap" id="rabXlWrap"><div id="rabXlGrid"></div><div id="rabXlKosong" class="rabxl-galat" hidden style="margin:0">Belum ada sheet yang dicentang.</div></div></div>'
        + '<div id="rabXlP3"' + (st === 3 ? '' : ' hidden') + '></div></div>'
        + '<div class="rabxl-dw-ft" id="rabXlFoot"></div></div>';
    }
    d.classList.add('on'); document.body.classList.add('rabxl-lock'); if (rabXlGayaOpti()) { document.documentElement.classList.add('rabxl-lock'); }
    if (sudahBuka) { d.classList.add('go'); } else { void d.offsetWidth; clearTimeout(d._go); d._go = setTimeout(function () { d.classList.add('go'); }, 30); }
    d.querySelector('#rabXlDwScrim').addEventListener('click', rabXlDrawerTutup);
    d.querySelector('#rabXlDwX').addEventListener('click', rabXlDrawerTutup);
    d.querySelectorAll('.rabxl-stp button').forEach(function (b) { b.addEventListener('click', function () { rabXlLangkah(parseInt(b.dataset.lg, 10)); }); });
    rabXlFootGambar(); rabXlBangun();
    if (st === rabXlJmlLangkah() && !rabXlTanpaTerapkan()) { rabXlRingkasIsi(); }
    else if (st === 3 && rabXlDok()) { window.RabXlDok.buka(); }
}
document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape' && rabXl.drawer && document.getElementById('rabXlDrawer') && document.getElementById('rabXlDrawer').classList.contains('on')) { rabXlDrawerTutup(); } });
function rabXlTerapkanKlik() {
    if (rabXl.terapBusy) return;
    if (rabXlDok() && rabXl.token) {   // simpan dulu pengaturan tampilan dokumen (Pratinjau dokumen), supaya dokumen yang dimuat setelah diterapkan sudah memakainya
        rabXl.terapBusy = true; rabXlFootGambar();
        window.RabXlDok.simpan().then(function (ok) {
            rabXl.terapBusy = false;
            if (!ok) { rabXl.galat = 'Pengaturan tampilan dokumen belum tersimpan. Coba lagi.'; rabXlGambar(); return; }
            rabXlTerapkanKlik0();
        });
        return;
    }
    rabXlTerapkanKlik0();
}
function rabXlTerapkanKlik0() {
    if (rabXl.terapBusy) return;
    if (!rabXl.hasil || (!(rabXl.hasil.kategori || []).length && !rabXlDipilih().length)) { rabXl.galat = 'Centang minimal satu sheet yang mau dipakai.'; rabXlGambar(); return; }
    // ada perubahan di tabel: simpan dulu hasil editnya ke berkas Excel di server, baru diterapkan
    if (rabXl.wb && rabXl.berubah) {
        rabXl.terapBusy = true; rabXlFootGambar();
        rabXlHitung(true).then(function (ok) {
            rabXl.terapBusy = false;
            if (!ok) { rabXl.galat = 'Perubahan di tabel belum tersimpan: ' + (rabXl.status || 'coba lagi.'); rabXlGambar(); return; }
            rabXl.galat = ''; rabXl.berubah = false; rabXlTerapkan();
        });
        return;
    }
    rabXlTerapkan();
}
// Buka lagi tampilan Excel untuk berkas yang sudah diterapkan (atau milik PO yang sedang diedit)
function rabXlBukaEditor() {
    if (!rabXl.token) return;
    rabXl.galat = ''; rabXl.busy = true; rabXlGambar();
    fetch(RAB_XL_BASE + '/po-rab-excel/' + encodeURIComponent(rabXl.token) + '/grid', { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
        .then(function (r) { return r.text(); })
        .then(function (t) {
            var j; try { j = JSON.parse(t); } catch (e) { throw new Error('Server tidak membalas dengan benar.'); }
            if (!j.ok) { throw new Error(j.pesan || 'Berkas tidak bisa dibuka.'); }
            rabXl.busy = false; rabXl.hasil = rabXlNormHasil(j.hasil); rabXl.ukuran = j.ukuran || rabXl.ukuran; rabXlMuatGrid(j.grid);
            rabXl.tahap = 'dibaca'; rabXl.kembali = true; rabXl.drawer = true; rabXl.langkah = 2; rabXlSetHidden(); rabXlGambar();
        })
        .catch(function (e) { rabXl.busy = false; rabXl.galat = e.message || 'Berkas tidak bisa dibuka.'; rabXlGambar(); });
}
/* ---------- Tahap "terapkan": isi RAB dari Excel tampil dalam tiga tab (Ringkasan, Rincian, Excel), tanpa kotak isian manual ---------- */
function rabXlAturTampilan() {
    var sembunyi = rabXl.mode === '' || (rabXl.mode === 'excel' && !rabXl.manual); // belum pilih cara isi: form kategori & tombolnya disembunyikan
    var AD = rabXlAdapter();
    if (AD && AD.tanpaKontrak) {   // bagian bernilai kontrak / penerimaan / pengaturan label disembunyikan saat RAB dari Excel
        var hx = (rabXl.mode === 'excel');
        document.querySelectorAll('[data-xl-hide]').forEach(function (el) { if (hx) { el.style.setProperty('display', 'none', 'important'); } else { el.style.removeProperty('display'); } });
    }
    if (AD) { if (AD.tampilManual) { AD.tampilManual(!sembunyi); } return; }
    var bk = document.getElementById('bodyKategori'), bt = document.getElementById('btnTambahKategori');
    if (bk) bk.style.display = sembunyi ? 'none' : '';
    // Tombol punya kelas Bootstrap d-inline-flex (display: ... !important) yang mengalahkan style.display biasa, jadi disembunyikan dengan !important
    if (bt) { if (sembunyi) { bt.style.setProperty('display', 'none', 'important'); } else { bt.style.removeProperty('display'); } }
}
function rabXlAngka(n) { return (n === null || n === undefined) ? '' : Number(n).toLocaleString('id-ID', { maximumFractionDigits: 4 }); }
function rabXlQty(it) {
    var p = [rabXlAngka(it.kali) + ' kali'];
    if (it.dim2 !== null && it.dim2 !== undefined) p.push(rabXlAngka(it.dim2) + (it.dim2_label ? ' ' + it.dim2_label : ''));
    if (it.hari !== null && it.hari !== undefined) p.push(rabXlAngka(it.hari) + ' hari');
    return p.join(' × ') + ' × ' + rupiah(it.satuan);
}
// Kartu "Nilai Pemasukan di Excel" (susunan Pelatihan): dicocokkan dengan Total Penerimaan di form bila adapter menyediakannya.
function rabXlTilePemasukan(hs, tk) {
    if (!tk || hs.nilai_pemasukan === null || hs.nilai_pemasukan === undefined) return '';
    var A = rabXlAdapter(), np = Number(hs.nilai_pemasukan), pf = (A && A.penerimaan) ? Number(A.penerimaan()) || 0 : 0;
    var kls = pf > 0 ? (Math.abs(np - pf) < 1 ? 'ok' : 'warn') : '';
    var sub = pf > 0 ? (Math.abs(np - pf) < 1 ? 'Sama dengan Total Penerimaan di form' : 'Beda ' + rupiah(Math.abs(np - pf)) + ' dengan Total Penerimaan di form (' + rupiah(pf) + ')') : 'dari file Excel';
    return '<div class="rabxl-tile ' + kls + '"><div class="l">Nilai Pemasukan di Excel</div><div class="v">' + rupiah(np) + '</div><div class="s">' + sub + '</div></div>';
}
function rabXlTab(t) {
    if (t !== 'xl' && rabXl.fs) { rabXlFsSet(false); }
    rabXl.tab = t;
    document.querySelectorAll('#rabXlTabs [data-xt]').forEach(function (b) { b.classList.toggle('on', b.dataset.xt === t); });
    var m = { ring: 'rabXlPRing', rinci: 'rabXlPRinci', xl: 'rabXlPXl' };
    Object.keys(m).forEach(function (k) { var e = document.getElementById(m[k]); if (e) e.hidden = (k !== t); });
    if (t === 'xl') { rabXlFsLihat('xl'); }
    if (t === 'xl' && rabXl.xg) { rabXl.xg.render(); if (rabXl.laci) rabXl.laci.paint(); }
}
// Ringkasan angka + kartu kategori + tabel rincian, dihitung dari hasil bacaan terbaru
function rabXlTerapIsi() {
    var hs = rabXl.hasil, t = document.getElementById('rabXlTiles'); if (!hs || !t) return;
    var e = escHtmlRab, N = rabXlCatatan(), tk = rabXlTanpaKontrak(), nk = tk ? null : hs.nilai_kontrak, pk = tk ? 0 : (window.rabPenerimaanTerakhir || 0);
    var banding = (nk !== null && nk !== undefined) ? nk : (pk > 0 ? pk : null), sel = banding === null ? null : hs.total - banding, nKat = (hs.kategori || []).length, nItem = 0;
    (hs.kategori || []).forEach(function (k) { ((k.ringkas && k.ringkas.kegiatan) || []).forEach(function (g) { nItem += g.items.length; g.grup.forEach(function (x) { nItem += x.items.length; }); }); });
    var perlu = N.perlu.length, selKls = sel === null ? '' : (Math.abs(sel) < 1 ? 'ok' : 'warn');
    var frg = document.getElementById('rabXlPXlRingkas'); if (frg) { frg.textContent = nKat + ' kategori · ' + rupiah(hs.total || 0); }
    var tilesH = '<div class="rabxl-tiles">' +
        ((rabXlAdapter() && rabXlAdapter().tanpaKartuTotal) ? '' : '<div class="rabxl-tile"><div class="l">' + rabXlLabelTotal() + '</div><div class="v">' + rupiah(hs.total) + '</div><div class="s">' + (hs.total_dari_baris ? 'dari baris "Total Pengeluaran" (' + e(hs.total_dari_baris.sheet) + ' · sel ' + e(hs.total_dari_baris.sel) + ')' : nKat + ' kategori' + (nItem ? ' · ' + nItem + ' item' : '')) + '</div></div>') +
        rabXlTilePemasukan(hs, tk) +
        rabXlTileKontrak(hs) +
        (tk ? '' : '<div class="rabxl-tile"><div class="l">Nilai Kontrak</div><div class="v">' + (banding === null ? '-' : rupiah(banding)) + '</div><div class="s">' + ((nk !== null && nk !== undefined) ? 'dari file Excel' : 'dari penerimaan di form') + '</div></div>') +
        (tk ? '' : '<div class="rabxl-tile ' + selKls + '"><div class="l">Selisih</div><div class="v">' + (sel === null ? '-' : (Math.abs(sel) < 1 ? 'Seimbang' : (sel > 0 ? '+' : '-') + rupiah(Math.abs(sel)))) + '</div><div class="s">' + (sel === null ? '' : (Math.abs(sel) < 1 ? 'RAB sama dengan Nilai Kontrak' : (sel > 0 ? 'RAB lebih besar dari kontrak' : 'RAB kurang dari kontrak'))) + '</div></div>') +
        '<div class="rabxl-tile ' + (perlu ? 'bad' : 'ok') + '"><div class="l">Pengecekan</div><div class="v">' + (perlu ? perlu + ' perlu dicek' : 'Semua sesuai') + '</div><div class="s">' + (perlu ? 'buka tombol "perlu dicek" untuk rinciannya' : 'tidak ada catatan') + '</div></div></div>';
    t.innerHTML = tilesH; var t2 = document.getElementById('rabXlTiles2'); if (t2) { t2.innerHTML = tilesH; }
    // --- tab Ringkasan
    var h = '';
    (hs.kategori || []).forEach(function (k, i) {
        var r = k.ringkas || { kegiatan: [] }, tv = (!rabXlHanyaKontrak() && k.rekap !== null && k.rekap !== undefined) ? k.rekap : null, diff = tv === null ? 0 : k.total - tv;
        var kls = tv === null ? '' : (Math.abs(diff) < 1 ? 'ok' : (diff > 0 ? 'bad' : 'warn')), ada = r.kegiatan.length > 0;
        var itm = 0; r.kegiatan.forEach(function (g) { itm += g.items.length; g.grup.forEach(function (x) { itm += x.items.length; }); });
        h += '<div class="rabxl-kcard' + (rabXl.buka && rabXl.buka[i] ? ' open' : '') + '" data-ki="' + i + '"><div class="kh' + (ada ? '' : ' flat') + '">' + (ada ? '<span class="chev">&#9654;</span>' : '<span class="chev" style="visibility:hidden">&#9654;</span>') +
            '<div class="kn">' + e(k.nama) + '<small>' + (ada ? itm + ' item · ' + r.kegiatan.length + ' kegiatan' : (tk ? 'Tanpa rincian, memakai nilai dari Excel' : 'Tanpa rincian, dihitung dari persentase Nilai Kontrak')) + (r.persen !== '' ? ' · target ' + e(String(r.persen).replace('.', ',')) + '%' : '') + '</small></div>' +
            (tv !== null ? '<div class="kbar"><div class="bar ' + kls + '"><i style="width:' + Math.min(100, tv ? Math.round(k.total / tv * 100) : 0) + '%"></i></div><div class="bs">' + (Math.abs(diff) < 1 ? 'Sesuai target' : (diff > 0 ? 'Lebih ' : 'Kurang ') + rupiah(Math.abs(diff))) + '</div></div>' : '') +
            '<div class="kt">' + rupiah(k.total) + (tv !== null ? '<small>target ' + rupiah(tv) + '</small>' : '') + '</div></div>';
        if (ada) {
            h += '<div class="kb">';
            r.kegiatan.forEach(function (g) {
                var b0 = g.items.length ? g.items[0].baris : (g.grup.length && g.grup[0].items.length ? g.grup[0].items[0].baris : 0);
                var item = function (it) { return '<div class="it go" data-sh="' + e(k.sheet) + '" data-r="' + it.baris + '"><span>' + e(it.nama) + '</span><span class="q">' + e(rabXlQty(it)) + '</span><span class="j">' + rupiah(it.jumlah) + '</span></div>'; };
                h += '<div class="kg"><div class="gh go" data-sh="' + e(k.sheet) + '" data-r="' + b0 + '"><span>' + e(g.nama) + '</span><span>' + rupiah(g.total) + '</span></div>' + g.items.map(item).join('');
                g.grup.forEach(function (x) { h += '<div class="gh2"><span>' + e(x.nama) + '</span><span>' + rupiah(x.total) + '</span></div>' + x.items.map(item).join(''); });
                h += '</div>';
            });
            h += '</div>';
        }
        h += '</div>';
    });
    var pr = document.getElementById('rabXlPRing'); if (pr) {
        pr.innerHTML = h || '<div class="rabxl-galat" style="margin:0">Belum ada kategori yang terbaca dari sheet yang dipilih.</div>';
        pr.querySelectorAll('.kcard, .rabxl-kcard').forEach(function (c) { var kh = c.querySelector('.kh'); if (kh && !kh.classList.contains('flat')) kh.onclick = function () { rabXl.buka = rabXl.buka || {}; rabXl.buka[c.dataset.ki] = !c.classList.contains('open'); c.classList.toggle('open'); }; });
        pr.querySelectorAll('.go[data-sh]').forEach(function (x) { x.onclick = function () { rabXlLompat(x.dataset.sh, parseInt(x.dataset.r, 10) || 0); }; });
    }
    // --- tab Rincian
    var d = '<thead><tr><th>Uraian</th><th class="n">Rincian volume</th><th class="n">Jumlah</th></tr></thead><tbody>';
    (hs.kategori || []).forEach(function (k) {
        var r = k.ringkas || { kegiatan: [] };
        d += '<tr class="k"><td colspan="2">' + e(k.nama) + '</td><td class="n">' + rupiah(k.total) + '</td></tr>';
        r.kegiatan.forEach(function (g) {
            var b0 = g.items.length ? g.items[0].baris : (g.grup.length && g.grup[0].items.length ? g.grup[0].items[0].baris : 0);
            d += '<tr class="g" data-sh="' + e(k.sheet) + '" data-r="' + b0 + '"><td colspan="2">' + e(g.nama) + '</td><td class="n">' + rupiah(g.total) + '</td></tr>';
            var item = function (it) { return '<tr class="i" data-sh="' + e(k.sheet) + '" data-r="' + it.baris + '"><td>' + e(it.nama) + '</td><td class="n q">' + e(rabXlQty(it)) + '</td><td class="n">' + rupiah(it.jumlah) + '</td></tr>'; };
            g.items.forEach(function (it) { d += item(it); });
            g.grup.forEach(function (x) { d += '<tr class="g2"><td colspan="2">' + e(x.nama) + '</td><td class="n">' + rupiah(x.total) + '</td></tr>'; x.items.forEach(function (it) { d += item(it); }); });
        });
    });
    d += '<tr class="t"><td colspan="2">' + rabXlLabelTotal() + '</td><td class="n">' + rupiah(hs.total) + '</td></tr></tbody>';
    var tb = document.getElementById('rabXlDoc'); if (tb) {
        tb.innerHTML = d;
        tb.querySelectorAll('tr[data-r]').forEach(function (tr) { tr.onclick = function () { rabXlLompat(tr.dataset.sh, parseInt(tr.dataset.r, 10) || 0); }; });
    }
}
// Edit di tab Excel: simpan ke berkas Excel di server, lalu isi ulang kategori RAB dari hasilnya
function rabXlSimpanTerap() {
    if (!rabXl.wb || !rabXl.token) return;
    if (rabXl.simpanBusy) { rabXl.ulang = true; return; }
    rabXl.simpanBusy = true; rabXl.ulang = false;
    rabXlHitung(true).then(function (ok) {
        rabXl.simpanBusy = false;
        if (ok) {
            rabXl.berubah = false; rabXlIsiKategori(); rabXl.waktu = rabXlSekarang(); rabXlSetHidden(); rabXlHitungUlang(); rabXlSegar();
        }
        if (rabXl.ulang) { rabXl.ulang = false; rabXlSimpanTerap(); }
    });
}
// Untuk PO yang dibuka lagi (belum ada isi Excel di browser): ambil isi berkas dari server
function rabXlMuatTerap() {
    if (rabXl.memuat || !rabXl.token) return;
    rabXl.memuat = true;
    fetch(RAB_XL_BASE + '/po-rab-excel/' + encodeURIComponent(rabXl.token) + '/grid', { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
        .then(function (r) { return r.text(); })
        .then(function (t) {
            var j; try { j = JSON.parse(t); } catch (e) { throw new Error('Server tidak membalas dengan benar.'); }
            if (!j.ok) { throw new Error(j.pesan || 'Berkas tidak bisa dibuka.'); }
            rabXl.memuat = false; rabXl.hasil = rabXlNormHasil(j.hasil); rabXl.ukuran = j.ukuran || rabXl.ukuran; rabXlMuatGrid(j.grid); rabXl.gagalMuat = false; rabXlGambar();
        })
        .catch(function (e) { rabXl.memuat = false; rabXl.gagalMuat = true; rabXl.galat = e.message || 'Berkas tidak bisa dibuka.'; rabXlGambar(); });
}
/* ---------- Tambah / keluarkan sheet dari tab Excel (khusus Mode edit): tombol + Sheet dan tanda x di tab ---------- */
// Bar tab hanya muncul bila sheet yang dipakai lebih dari satu, atau saat Mode edit (supaya + Sheet bisa dipakai)
function rabXlTabsLihat() {
    var t = rabXl.xg && rabXl.xg.el && rabXl.xg.el.tabs; if (!t) return;
    t.style.display = (rabXl.tahap !== 'terapkan' || rabXl.edit || rabXlDipilih().length > 1) ? '' : 'none';
}
function rabXlSheetCss() {
    if (document.getElementById('rabXlSheetCss')) return;
    var st = document.createElement('style'); st.id = 'rabXlSheetCss';
    st.textContent = '.xl-tabs button.xl-plus{margin:0 0 0 6px;align-self:center;padding:2px 10px;border:1px solid #cbd5e1;border-radius:6px;background:#fff;color:#334155;font-weight:600;font-size:12px}' +
        '.xl-tabs button.xl-plus:hover{background:#e6e6e6}' +
        '.xl-tabs .xl-tx{display:inline-block;margin-left:8px;padding:0 4px;border-radius:4px;color:#64748b;font-size:14px;line-height:1.1;opacity:0}' +
        '.xl-tabs button:hover .xl-tx,.xl-tabs button.on .xl-tx{opacity:1}.xl-tabs .xl-tx:hover{background:#cbd5e1;color:#0f172a}' +
        '#rabXlPopSheet{position:fixed;z-index:3000;width:340px;max-width:calc(100vw - 20px);background:#fff;border:1px solid #cbd5e1;border-radius:12px;box-shadow:0 12px 32px rgba(15,23,42,.22);padding:12px;color:#1e293b;font-size:13px}' +
        '#rabXlPopSheet h4{margin:0 0 2px;font-size:14px;font-weight:700}#rabXlPopSheet p{margin:0 0 8px;color:#64748b;font-size:12px}' +
        '#rabXlPopSheet .ps-li{display:flex;gap:9px;align-items:center;padding:7px 8px;border:1px solid #e2e8f0;border-radius:8px;margin-bottom:6px;cursor:pointer}' +
        '#rabXlPopSheet .ps-li:hover{background:#f8fafc}#rabXlPopSheet .ps-li input{accent-color:#1e293b;width:16px;height:16px;margin:0}' +
        '#rabXlPopSheet .ps-li small{display:block;color:#64748b;font-size:11px}';
    document.head.appendChild(st);
}
function rabXlTabExtra(box) {
    if (!rabXl.edit || rabXl.tahap !== 'terapkan' || !rabXl.wb) { rabXlPopTutup(); return; }
    rabXlSheetCss();
    if (rabXlDipilih().length > 1) {
        box.querySelectorAll('button[data-sh]').forEach(function (b) {
            var x = document.createElement('span'); x.className = 'xl-tx'; x.setAttribute('role', 'button'); x.title = 'Keluarkan dari PO'; x.setAttribute('aria-label', 'Keluarkan sheet ' + b.dataset.sh); x.textContent = '\u00d7';
            x.addEventListener('click', function (e) { e.stopPropagation(); rabXlPakaiSheet(b.dataset.sh, false); });
            b.appendChild(x);
        });
    }
    var p = document.createElement('button'); p.type = 'button'; p.className = 'xl-plus'; p.id = 'rabXlPlusSheet'; p.textContent = '+ Sheet'; p.title = 'Tambah atau keluarkan sheet yang dipakai di PO'; p.setAttribute('aria-haspopup', 'true');
    p.addEventListener('click', function (e) { e.stopPropagation(); if (document.getElementById('rabXlPopSheet')) { rabXlPopTutup(); } else { rabXlPopBuka(); } });
    box.appendChild(p);
}
function rabXlPopTutup() { var e = document.getElementById('rabXlPopSheet'); if (e) e.parentNode.removeChild(e); }
function rabXlPopBuka() {
    rabXlSheetCss(); rabXlPopTutup();
    var pop = document.createElement('div'); pop.id = 'rabXlPopSheet'; document.body.appendChild(pop);
    rabXlPopIsi(); rabXlPopTaruh();
}
function rabXlPopIsi() {
    var pop = document.getElementById('rabXlPopSheet'); if (!pop || !rabXl.wb) return;
    var e = escHtmlRab, h = '<h4>Sheet di file ini</h4><p>Centang sheet yang mau dipakai di PO. Perubahan tersimpan saat kamu menekan Simpan perubahan.</p>';
    rabXl.wb.order.forEach(function (n) {
        var on = rabXl.pilih[n] === true, si = rabXlInfoSheet(n), tg = si ? (si.jenis === 'rab' ? 'Tabel biaya' : (si.jenis === 'rekap' ? 'Rekap' : 'Dilewati')) : 'Sheet biasa';
        h += '<label class="ps-li"><input type="checkbox" data-ps="' + e(n) + '"' + (on ? ' checked' : '') + '><span>' + e(n) + '<small>' + tg + (on ? '' : ' &middot; belum dipakai') + '</small></span></label>';
    });
    pop.innerHTML = h;
    pop.querySelectorAll('input[data-ps]').forEach(function (c) {
        c.addEventListener('change', function () { var ok = rabXlPakaiSheet(c.getAttribute('data-ps'), c.checked); if (!ok) { rabXlPopIsi(); } });
    });
}
function rabXlPopTaruh() {
    var pop = document.getElementById('rabXlPopSheet'), b = document.getElementById('rabXlPlusSheet'); if (!pop || !b) return;
    var r = b.getBoundingClientRect(), w = pop.offsetWidth, hh = pop.offsetHeight;
    var left = Math.max(10, Math.min(r.left, window.innerWidth - w - 10));
    var top = r.top - hh - 6; if (top < 10) { top = Math.min(r.bottom + 6, window.innerHeight - hh - 10); }
    pop.style.left = left + 'px'; pop.style.top = Math.max(10, top) + 'px';
}
// Pakai (on = true) atau keluarkan (on = false) satu sheet; hanya saat Mode edit. Nilai kembali false bila ditolak.
function rabXlPakaiSheet(n, on) {
    if (!rabXl.edit || !rabXl.wb || !rabXl.xg || rabXl.wb.order.indexOf(n) < 0) return false;
    if (!on && rabXl.pilih[n] === true && rabXlDipilih().length <= 1) { rabXl.status = 'Minimal satu sheet harus dipakai.'; rabXl.statusGalat = true; rabXlStatusGambar(); return false; }
    rabXl.pilih[n] = (on === true);
    if (rabXl.xg.editing) { rabXl.xg.commit(); }
    var dp = rabXlDipilih();
    if (on) { rabXl.xg.setSheet(n); }
    else if (dp.length && dp.indexOf(rabXl.xg.sheet) < 0) { rabXl.xg.setSheet(dp[0]); }
    rabXl.xg.renderTabs(); rabXlTabsLihat();
    rabXlSegar();
    rabXlCatatUbah({});   // menandai ada perubahan: total RAB dihitung ulang, isi RAB di form berubah setelah Simpan perubahan
    rabXlPopIsi(); rabXlPopTaruh();
    return true;
}
document.addEventListener('click', function (ev) { var p = document.getElementById('rabXlPopSheet'); if (p && !p.contains(ev.target)) { rabXlPopTutup(); } });
document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') { rabXlPopTutup(); } });
window.addEventListener('resize', function () { rabXlPopTaruh(); });
/* ---------- Edit tabel langsung di tab Excel (tanpa buka laci) ---------- */
// Tombol Edit tabel membuka tabel untuk diketik. Selama mode edit tidak ada simpan otomatis: angka total tetap dihitung ulang (tanpa menyimpan),
// isi RAB di form baru berubah setelah Simpan perubahan. Batal mengembalikan tabel ke keadaan sebelum Edit tabel.
function rabXlEditGambar() {
    if (!rabXl.edit) { rabXlPopTutup(); }
    try { if (rabXl.xg && rabXl.xg.renderTabs && rabXl.tahap === 'terapkan') { rabXl.xg.renderTabs(); } } catch (e) { /* tab digambar ulang agar + Sheet muncul / hilang mengikuti Mode edit */ }
    rabXlTabsLihat();
    var pxl = document.getElementById('rabXlPXl'); if (pxl) { pxl.classList.toggle('rabxl-editing', !!rabXl.edit); }
    var ban = document.getElementById('rabXlXBan'), box = document.getElementById('rabXlEditBox');
    if (ban) {
        ban.className = 'rabxl-xban' + (rabXl.edit ? ' edit' : '');
        ban.innerHTML = rabXl.edit
            ? '<b>Mode edit.</b> Klik sel lalu ketik, atau klik dua kali. Enter pindah ke baris bawah. Isi RAB di form baru berubah setelah kamu tekan <b>Simpan perubahan</b>.'
            : 'Tabel hanya dibaca. Tekan <b>Edit tabel</b> untuk mengubah angka.';
    }
    if (!box) return;
    box.innerHTML = rabXl.edit
        ? '<button type="button" class="btn btn-sm btn-outline-dark rounded-pill px-3" id="rabXlEditBatal">Batal</button><button type="button" class="btn btn-sm btn-dark rounded-pill px-3" id="rabXlEditSimpan">Simpan perubahan</button>'
        : '<button type="button" class="btn btn-sm btn-dark rounded-pill px-3" id="rabXlEditMulai">Edit tabel</button>';
    var m = box.querySelector('#rabXlEditMulai'), b = box.querySelector('#rabXlEditBatal'), s = box.querySelector('#rabXlEditSimpan');
    if (m) m.addEventListener('click', rabXlEditMulai);
    if (b) b.addEventListener('click', rabXlEditBatal);
    if (s) s.addEventListener('click', rabXlEditSimpan);
}
/* Pita menu lengkap ala Excel (Beranda, Tampilan, bilah rumus, bilah status) hanya tampil saat Edit tabel di layar penuh */
function rabXlRibbonSinkron() {
    var xg = rabXl.xg; if (!xg || rabXl.tahap !== 'terapkan' || !document.getElementById('rabXlGrid')) return;
    var mau = !!(rabXl.edit && rabXl.fs);
    if (!!xg.tb === mau) { try { xg.render(); } catch (e) { /* digambar ulang nanti */ } return; }
    var st = { sel: xg.sel, rng: xg.rng, anc: xg.anc, far: xg.far, sheet: xg.sheet };
    rabXl.edited = xg.edited || rabXl.edited || {};
    rabXlBuatGrid(document.getElementById('rabXlGrid'));
    var n = rabXl.xg;
    try { n.sel = st.sel; n.rng = st.rng; n.anc = st.anc; n.far = st.far; n.render(); if (mau) { n.el.scroll.focus(); } } catch (e) { /* posisi sel tidak penting */ }
}
function rabXlEditMulai() {
    if (!rabXl.xg || !rabXl.wb || rabXl.edit) return;
    rabXl.snap = { state: rabXl.wb.state(), edited: JSON.parse(JSON.stringify(rabXl.xg.edited || {})), berubah: rabXl.berubah, pilih: JSON.parse(JSON.stringify(rabXl.pilih || {})) };
    rabXl.edit = true; rabXl.xg.o.readonly = false; rabXl.status = ''; rabXl.statusGalat = false;
    rabXlEditGambar(); rabXlStatusGambar();
    rabXlRibbonSinkron();
    try { rabXl.xg.el.scroll.focus(); } catch (e) { /* fokus hanya pelengkap */ }
}
/* ---------- Tampilan ringkas (seperti form OPTI): di form hanya kartu file; tabel Excel dibuka lewat tombol Edit tabel (layar penuh) ---------- */
function rabXlRingkas() { var A = rabXlAdapter(); return !!(A && A.tampilanRingkas); }
// Layar penuh + Edit tabel: baris formula pindah ke bar bawah (sebelah Siap dan zoom) supaya tabel lebih tinggi
function rabXlSusunFs() {
    var g = rabXl.xg; if (!g || !g.tb) return;
    var bar = g.root.querySelector('.xl-bar'), stat = g.root.querySelector('.xl-stat');
    var hp = window.matchMedia && window.matchMedia('(max-width: 700px)').matches;
    if (hp) {   // layar HP: bilah formula di atas tabel (bar bawah terlalu sempit)
        var sc = g.root.querySelector('.xl-scroll');
        if (bar && sc && bar.nextSibling !== sc) { g.root.insertBefore(bar, sc); }
        return;
    }
    if (bar && stat && bar.parentNode !== stat) { stat.insertBefore(bar, stat.firstChild); }
}
// Pilihan Ringkasan / Rincian / Excel di bar atas layar penuh: Ringkasan dan Rincian tampil menutupi tabel (di bawah bar atas)
function rabXlFsLihat(k) {
    var pr = document.getElementById('rabXlPRing'), pi = document.getElementById('rabXlPRinci');
    if (pr) { pr.classList.toggle('rabxl-ov', k === 'ring'); if (k === 'ring') { pr.hidden = false; } }
    if (pi) { pi.classList.toggle('rabxl-ov', k === 'rinci'); if (k === 'rinci') { pi.hidden = false; } }
    document.querySelectorAll('#rabXlFsSeg [data-fl]').forEach(function (b) { b.classList.toggle('on', b.dataset.fl === k); });
}
function rabXlAdaUbah() {
    if (!rabXl.snap || !rabXl.wb) return false;
    return rabXl.wb.state() !== rabXl.snap.state || JSON.stringify(rabXl.pilih || {}) !== JSON.stringify(rabXl.snap.pilih || {});
}
// Tombol Edit tabel di kartu file: buka tabel Excel layar penuh langsung dalam Mode edit
function rabXlBukaFs() {
    rabXlPustaka(function () {
        if (!rabXl.xg || !rabXl.wb || rabXl.tahap !== 'terapkan') return;
        rabXlTab('xl'); rabXlFsSet(true);
    });
}
// Tombol Hapus di kartu file: buang file Excel dan (kalau sudah diterapkan) kosongkan isi RAB yang berasal dari Excel
function rabXlHapus() {
    var diterapkan = (rabXl.tahap === 'terapkan');
    var teks = diterapkan ? 'Hapus file Excel RAB ini? Isi RAB yang berasal dari Excel di form juga akan dikosongkan.' : 'Hapus file Excel RAB ini?';
    if (!window.confirm(teks)) return;
    clearTimeout(rabXl.timer);
    rabXl.lama = null; rabXl.tahap = 'kosong'; rabXl.hasil = null; rabXl.token = ''; rabXl.nama = ''; rabXl.ukuran = 0; rabXl.waktu = '';
    rabXl.dipakai = []; rabXl.koreksi = []; rabXl.masalah = []; rabXl.sheetsPakai = [];
    rabXl.payload = null; rabXl.wb = null; rabXl.xg = null; rabXl.laci = null; rabXl.edited = {}; rabXl.berubah = false; rabXl.kembali = false; rabXl.manual = false;
    rabXl.tab = 'ring'; rabXl.edit = false; rabXl.snap = null; rabXl.drawer = false; rabXl.galat = ''; rabXl.pilih = {};
    var A = rabXlAdapter();
    if (diterapkan) {
        if (A && A.kosongkan) { try { A.kosongkan(); } catch (e) { if (window.console) console.error('[RabXl] kosongkan', e); } }
        else { document.querySelectorAll('#bodyKategori > div').forEach(function (b) { b.remove(); }); }
    }
    rabXlSetHidden(); rabXlGambar(); rabXlHitungUlang();
}
function rabXlEditSimpan() {
    if (!rabXl.edit || !rabXl.xg) return;
    if (rabXl.xg.editing) { rabXl.xg.commit(); }   // sel yang sedang diketik ikut tersimpan
    clearTimeout(rabXl.timer);
    rabXl.edit = false; rabXl.xg.o.readonly = true; rabXl.snap = null;
    rabXlRibbonSinkron();
    rabXlEditGambar();
    if (rabXl.berubah) { rabXlSimpanTerap(); } else { rabXl.status = ''; rabXlStatusGambar(); }
    if (rabXlRingkas() && rabXl.fs) { rabXlFsSet(false); }   // selesai: kembali ke form (hanya kartu file)
}
function rabXlEditBatal() {
    if (!rabXl.edit || !rabXl.xg || !rabXl.snap) return;
    var xg = rabXl.xg, sn = rabXl.snap, ubah;
    if (xg.editing) { xg.cancel(); }
    clearTimeout(rabXl.timer);
    ubah = rabXl.wb.state() !== sn.state;
    if (sn.pilih && JSON.stringify(sn.pilih) !== JSON.stringify(rabXl.pilih)) {   // sheet yang dipakai ikut dikembalikan
        ubah = true; rabXl.pilih = sn.pilih; rabXlPopTutup();
        var dpB = rabXlDipilih(); if (dpB.length && dpB.indexOf(xg.sheet) < 0) { xg.sheet = dpB[0]; xg.sel = { r: 1, c: 1 }; rabXl.sheetNama = dpB[0]; }
    }
    rabXl.wb.restore(sn.state); xg.edited = sn.edited; rabXl.edited = sn.edited; xg.hist = []; xg.fut = [];
    rabXl.edit = false; xg.o.readonly = true; rabXl.berubah = sn.berubah; rabXl.snap = null; rabXl.ver++;
    try { xg.clampSel(); } catch (e) { /* posisi sel tidak penting */ }
    xg.render(); rabXlRibbonSinkron(); rabXlEditGambar();
    if (ubah) {
        rabXlHitung(false).then(function () { rabXl.status = 'Perubahan dibatalkan'; rabXl.statusGalat = false; rabXlStatusGambar(); });
    } else { rabXl.status = ''; rabXlStatusGambar(); }
    if (rabXlRingkas() && rabXl.fs) { rabXlFsSet(false); }
}
/* ---------- Lebarkan: tabel Excel meluncur dari kanan memenuhi layar. Preview dokumen bisa dimunculkan di samping lewat tombol di dalamnya ---------- */
function rabXlLebarGambar() {
    var box = document.getElementById('rabXlLebarBox'), pv = document.getElementById('rabXlFsPv'), tt = document.getElementById('rabXlFsTutup'), nm = document.getElementById('rabXlFsNama');
    if (box) {
        box.innerHTML = '<button type="button" class="btn btn-sm btn-outline-dark rounded-pill px-3" id="rabXlLebarBtn" title="Buka tabel Excel memenuhi layar">Lebarkan</button>';
        box.querySelector('#rabXlLebarBtn').addEventListener('click', function () { rabXlFsSet(true); });
    }
    if (nm) { nm.textContent = rabXl.nama || ''; }
    if (pv) {
        pv.innerHTML = '<button type="button" class="btn btn-sm btn-outline-dark rounded-pill px-3" id="rabXlFsPvBtn">' + (rabXl.fsPrev ? 'Sembunyikan preview' : 'Tampilkan preview') + '</button>';
        pv.querySelector('#rabXlFsPvBtn').addEventListener('click', function () { rabXlFsPrevSet(!rabXl.fsPrev); });
    }
    if (tt && !tt._pasang) { tt._pasang = true; tt.addEventListener('click', function () { rabXlFsSet(false); }); }
}
function rabXlFsVbar() {
    var g = document.querySelector('#rabXlGrid .xl-scroll'), v = document.getElementById('rabXlFsVbar'), i = v && v.firstChild;
    if (!g || !i) return;
    var f = g.clientHeight / Math.max(1, g.scrollHeight);
    v.style.visibility = f >= 0.999 ? 'hidden' : 'visible';
    i.style.height = Math.max(8, f * 100) + '%';
    i.style.top = (g.scrollTop / Math.max(1, g.scrollHeight) * 100) + '%';
}
function rabXlFsRender(ms) {
    clearTimeout(rabXl._fsT);
    rabXl._fsT = setTimeout(function () {
        if (rabXl.xg && rabXl.tab === 'xl' && document.getElementById('rabXlGrid')) { try { rabXl.xg.render(); } catch (e) { /* digambar ulang saat panel dibuka lagi */ } }
        if (window.currentZoomMode === 'fit' && typeof window.autoFitZoom === 'function') { window.autoFitZoom(); }
        rabXlFsVbar();
    }, ms || 340);
}
function rabXlFsPrevSet(on) {
    var x = document.getElementById('rabXlPXl'), pc = document.getElementById('poPreviewCol');
    rabXl.fsPrev = !!on && !!rabXl.fs;
    if (x) { x.classList.toggle('rabxl-fswith', rabXl.fsPrev); }
    if (pc) { pc.classList.toggle('rabxl-fsprev', rabXl.fsPrev); }
    rabXlLebarGambar(); rabXlFsRender(280);
}
function rabXlFsSet(on, cepat) {
    on = !!on; if (on === !!rabXl.fs) return;
    // Lebarkan langsung membuka mode edit lengkap (pita Excel). Kalau ditutup tanpa ada yang diubah, kembali ke mode baca.
    // Tampilan ringkas (adapter.tampilanRingkas): ada perubahan yang belum disimpan -> layar penuh tidak ditutup diam-diam
    if (!on && !cepat && rabXlRingkas() && rabXl.edit && rabXlAdaUbah()) { rabXl.status = 'Ada perubahan yang belum disimpan. Tekan Simpan perubahan atau Batal.'; rabXl.statusGalat = true; rabXlStatusGambar(); return; }
    if (!on && rabXl._fsAuto && rabXl.edit && rabXl.snap && rabXl.wb && rabXl.wb.state() === rabXl.snap.state) { rabXl._fsAuto = false; rabXlEditBatal(); }
    if (!on) { rabXl._fsAuto = false; rabXlFsLihat('xl'); }
    var x = document.getElementById('rabXlPXl'), pill = document.getElementById('rabXlPill');
    rabXl.fs = on;
    if (on) {
        document.body.classList.add('rabxl-fslock');
        if (x) { x.classList.add('rabxl-fs'); void x.offsetWidth; requestAnimationFrame(function () { x.classList.add('go'); }); }
        var hp = document.getElementById('rabXlFsPill'); if (pill && hp) { hp.appendChild(pill); }   // tombol "perlu dicek" ikut pindah ke judul layar penuh
        document.documentElement.classList.add('rabxl-fslock');
        if (x && !x._vb) { x._vb = true; x.addEventListener('scroll', rabXlFsVbar, true); }
        if (rabXl.xg) { try { rabXl.xg.setZoom(100); } catch (e) { /* ukuran huruf bawaan saja */ } }
    } else {
        rabXl.fsPrev = false;
        var pc = document.getElementById('poPreviewCol'); if (pc) { pc.classList.remove('rabxl-fsprev'); }
        if (x) { x.classList.remove('rabxl-fswith', 'go'); }
        document.body.classList.remove('rabxl-fslock');
        document.documentElement.classList.remove('rabxl-fslock');
        var tr = document.querySelector('.rabxl-tabrow'); if (pill && tr) { tr.appendChild(pill); }
        if (rabXl.xg) { try { if (rabXl.xg.editing) { rabXl.xg.commit(); } rabXl.xg.setZoom(100); } catch (e) { /* ukuran huruf bawaan saja */ } }
        if (x) { if (cepat) { x.classList.remove('rabxl-fs'); } else { setTimeout(function () { var y = document.getElementById('rabXlPXl'); if (y && !rabXl.fs) { y.classList.remove('rabxl-fs'); } }, 340); } }
    }
    if (on && !rabXl.edit && rabXl.xg && rabXl.wb && rabXl.tahap === 'terapkan') { rabXl._fsAuto = true; rabXlEditMulai(); }
    rabXlRibbonSinkron();
    rabXlLebarGambar(); rabXlFsRender(360);
}
document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Escape' || !rabXl.fs) return;
    if (rabXl.xg && rabXl.xg.editing) return;
    rabXlFsSet(false);
});
function rabXlTerapHtml() {
    var h = '';
    if (rabXl.manual) {
        h += '<div class="rabxl-peringatan"><b>Mode lanjutan.</b> RAB diedit manual di kotak isian di bawah. File Excel tidak ikut berubah, dan tab Excel dimatikan selama mode ini.' +
             ' <button type="button" class="btn btn-sm btn-outline-dark rounded-pill px-3 ms-1" id="rabXlKembali">Kembali ke Excel</button></div>';
        return h;
    }
    if (!rabXl.payload || !rabXl.hasil) {
        if (rabXl.gagalMuat) { return h + '<div id="rabXlCek" style="margin-bottom:12px;">' + rabXlCekHtml() + '</div>'; }
        rabXlMuatTerap();
        return h + '<div class="rabxl-drop"><b>Memuat isi Excel...</b><span class="t">Sebentar ya.</span></div>';
    }
    h += '<div id="rabXlTiles"></div>';
    h += '<div class="rabxl-tabrow"><div class="rabxl-tabs3" id="rabXlTabs"><button type="button" data-xt="ring">Ringkasan</button><button type="button" data-xt="rinci">Rincian</button><button type="button" data-xt="xl">Excel</button></div>' +
         '<span class="rabxl-st" id="rabXlStatus"></span><button type="button" class="xg-pill ok" id="rabXlPill">Memeriksa...</button></div>';
    h += '<div id="rabXlPRing"></div>';
    h += '<div id="rabXlPRinci" hidden><div class="rabxl-doc"><table class="rabxl-doctbl" id="rabXlDoc"></table></div></div>';
    var nKatP = (rabXl.hasil.kategori || []).length;
    h += '<div id="rabXlPXl" hidden><div class="rabxl-fshd"><b>Excel RAB</b><span class="rabxl-sub" style="margin:0" id="rabXlFsNama"></span><span class="rabxl-st" id="rabXlStatus3"></span><div id="rabXlTiles2"></div><div class="rabxl-xtool"><div class="rabxl-xban" id="rabXlXBan" style="flex:1 1 280px"></div><span class="rabxl-st" id="rabXlStatus2"></span><span class="rabxl-xbtn" id="rabXlEditBox"></span><span class="rabxl-lebar" id="rabXlLebarBox"></span></div><span style="flex:1"></span><span class="rabxl-tabs3" id="rabXlFsSeg"><button type="button" data-fl="ring">Ringkasan</button><button type="button" data-fl="rinci">Rincian</button><button type="button" data-fl="xl" class="on">Excel</button></span><span id="rabXlFsPill"></span><span id="rabXlFsPv"></span><button type="button" class="btn btn-sm btn-outline-dark rounded-pill px-3" id="rabXlFsTutup">Kecilkan (Esc)</button></div>' +
         '<div class="rabxl-prev"><div class="rabxl-prev-bar" id="rabXlPrevBar"></div><div class="xg-wrap" id="rabXlWrap"><div id="rabXlGrid"></div></div>' +
         '<div class="rabxl-prev-foot"><span id="rabXlPXlRingkas">' + nKatP + ' kategori · ' + rupiah(rabXl.hasil.total || 0) + '</span><span class="rabxl-prev-btn">' +
         '<a class="btn btn-sm btn-outline-dark rounded-pill px-3" href="' + RAB_XL_BASE + '/po-rab-excel/' + escHtmlRab(rabXl.token) + '?unduh=1">Unduh</a>' +
         '</span></div></div><div id="rabXlFsVbar"><i></i></div><div id="rabXlFsHint">Gulir: roda mouse, panah, atau PageUp / PageDown</div></div>';
    h += '<div class="rabxl-bawah"><button type="button" class="rabxl-link" id="rabXlUbahSheet">Ubah sheet yang dipakai</button><span>·</span><button type="button" class="rabxl-link" id="rabXlManual">Perlu mengubah tanpa Excel? Edit manual (lanjutan)</button></div>';
    return h;
}
function rabXlTerapPasang(p) {
    var q = function (s) { return p.querySelector(s); };
    if (q('#rabXlKembali')) q('#rabXlKembali').addEventListener('click', function () {
        if (!window.confirm('RAB akan diisi ulang dari file Excel, jadi perubahan manual di kotak isian akan hilang. Lanjutkan?')) return;
        rabXlIsiKategori(); rabXl.manual = false; rabXl.waktu = rabXlSekarang(); rabXlSetHidden(); rabXlHitungUlang(); rabXlGambar();
    });
    if (q('#rabXlEditor')) q('#rabXlEditor').addEventListener('click', rabXlBukaEditor);
    if (q('#rabXlManual')) q('#rabXlManual').addEventListener('click', function () { rabXl.manual = true; clearTimeout(rabXl.timer); rabXlGambar(); });
    if (q('#rabXlUbahSheet')) q('#rabXlUbahSheet').addEventListener('click', function () { rabXl.edit = false; rabXl.snap = null; rabXl.tahap = 'dibaca'; rabXl.kembali = true; rabXl.galat = ''; rabXl.drawer = true; rabXl.langkah = 1; rabXlSetHidden(); rabXlGambar(); });
    p.querySelectorAll('#rabXlTabs [data-xt]').forEach(function (b) { b.addEventListener('click', function () { rabXlTab(b.dataset.xt); }); });
    p.querySelectorAll('#rabXlFsSeg [data-fl]').forEach(function (b) { b.addEventListener('click', function () { rabXlFsLihat(b.dataset.fl); }); });
    if (rabXl.payload && rabXl.hasil && !rabXl.manual) { rabXlTab(rabXl.tab || 'ring'); rabXlTerapIsi(); rabXlBangun(); rabXlEditGambar(); rabXlLebarGambar(); rabXlStatusGambar(); }
}
function rabXlGambar() {
    var p = document.getElementById('rabXlPanel'); if (!p) return;
    var box = document.getElementById('rabExcelBox');
    box.querySelectorAll('[data-xl-mode]').forEach(function (b) { b.classList.toggle('on', b.dataset.xlMode === rabXl.mode); });
    var h = '';
    p.classList.toggle('rabxl-ringkas', rabXlRingkas());
    rabXlAturTampilan();
    if (rabXl.fs) { rabXlFsSet(false, true); }   // panel digambar ulang: layar penuh ditutup dulu
    if (rabXl.mode !== 'excel') { p.innerHTML = ''; rabXl.drawer = false; rabXlDrawerGambar(); return; }
    if (rabXl.galat) { h += '<div class="rabxl-galat">' + escHtmlRab(rabXl.galat) + '</div>'; }
    if (rabXl.busy) {
        h += '<div class="rabxl-drop"><b>Membaca file...</b><span class="t">Sebentar ya, sistem sedang mengenali sheet dan kolomnya.</span></div>';
    } else if (rabXl.tahap === 'kosong') {
        h += '<div class="rabxl-drop" id="rabXlDrop"><b>Tarik file Excel RAB ke sini, atau pilih dari komputer</b><span class="t">Format .xlsx, maksimal 5 MB. Bebas format, tidak perlu memakai template.</span><button type="button" class="btn btn-sm btn-dark rounded-pill px-3" id="rabXlPilih">Pilih file Excel</button></div>';
    } else if (rabXl.tahap === 'dibaca' && rabXl.hasil) {
        var hsK = rabXl.hasil, nKatK = (hsK.kategori || []).length;
        h += rabXlFileKartu('<span class="rabxl-tag rekap">Belum diterapkan</span>',
            '<button type="button" class="btn btn-sm btn-dark rounded-pill px-3" id="rabXlTinjau">Tinjau dan terapkan</button>' +
            '<button type="button" class="btn btn-sm btn-outline-dark rounded-pill px-3" id="rabXlGantiK">Ganti file</button>' +
            (rabXlRingkas() ? '<button type="button" class="btn btn-sm btn-outline-danger rounded-pill px-3" id="rabXlHapus">Hapus</button>' : ''));
        h += '<div class="rabxl-sub">' + (nKatK ? 'Terbaca <b>' + nKatK + ' kategori</b>, total <b>' + rupiah(hsK.total) + '</b>. ' : '') + 'Isi RAB di form belum berubah. Klik "Tinjau dan terapkan" untuk memeriksa Excel-nya dulu.</div>';
    } else if (rabXl.tahap === 'terapkan') {
        h += rabXlFileKartu('<span class="rabxl-tag ok">Diimpor dari Excel</span>',
            ((rabXlRingkas() && rabXl.payload && rabXl.hasil && !rabXl.manual) ? '<button type="button" class="btn btn-sm btn-dark rounded-pill px-3" id="rabXlEditKartu" title="Buka tabel Excel untuk diubah">Edit tabel</button>' : '') +
            '<a class="btn btn-sm btn-outline-dark rounded-pill px-3" href="' + RAB_XL_BASE + '/po-rab-excel/' + escHtmlRab(rabXl.token) + '?unduh=1">Unduh</a>' +
            '<button type="button" class="btn btn-sm btn-outline-dark rounded-pill px-3" id="rabXlGanti">Ganti file</button>' +
            (rabXlRingkas() ? '<button type="button" class="btn btn-sm btn-outline-danger rounded-pill px-3" id="rabXlHapus">Hapus</button>' : ''));
        h += rabXlTerapHtml();
    }
    p.innerHTML = h;
    var q = function (s) { return p.querySelector(s); };
    var pilihFile = function () { document.getElementById('rabXlFile').click(); };
    if (q('#rabXlPilih')) q('#rabXlPilih').addEventListener('click', pilihFile);
    if (q('#rabXlGanti')) q('#rabXlGanti').addEventListener('click', function () { rabXl.galat = ''; pilihFile(); });
    if (rabXl.tahap === 'terapkan' && !rabXl.busy) { rabXlTerapPasang(p); }
    if (q('#rabXlTinjau')) q('#rabXlTinjau').addEventListener('click', function () { rabXl.drawer = true; rabXl.langkah = rabXl.kembali ? 2 : 1; rabXlGambar(); });
    if (q('#rabXlGantiK')) q('#rabXlGantiK').addEventListener('click', function () { rabXl.galat = ''; pilihFile(); });
    if (q('#rabXlEditKartu')) q('#rabXlEditKartu').addEventListener('click', rabXlBukaFs);
    if (q('#rabXlHapus')) q('#rabXlHapus').addEventListener('click', rabXlHapus);
    rabXlDrawerGambar();
    var dz = q('#rabXlDrop');
    if (dz) {
        ['dragenter', 'dragover'].forEach(function (ev) { dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.add('over'); }); });
        ['dragleave', 'drop'].forEach(function (ev) { dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.remove('over'); }); });
        dz.addEventListener('drop', function (e) { var f = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0]; if (f) rabXlUnggah(f); });
    }
}
/* ============================================================ */
/* 6. JADWAL (INPUT MANUAL RENTANG TANGGAL & TABEL BERLAPIS RAPI) */
/* ============================================================ */
