/* Map Kendali (F.PJT-12-03/1) bersama untuk semua halaman yang menampilkan kartu Map Kendali.
 * Dipakai lewat: MapKendali.kerangka(p) -> tempat kartu (diisi otomatis dari GET /po-map-kendali/@id),
 *                MapKendali.cetak(p, areaEl, siapCetak) -> isi area cetak dengan bentuk formulir kertas.
 * Validasi = klik oleh pemegang baris (POST /po-map-kendali/@id/validasi); hanya catatan, tidak menahan alur PO. */
(function () {
    'use strict';
    if (window.MapKendali) { return; }
    var cs = document.currentScript, BASE = (cs && cs.getAttribute('data-base')) || '';
    var cache = {};
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function fmt(d) { var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(d || ''); return m ? m[3] + '/' + m[2] + '/' + m[1] : ''; }
    function hariIni() { var n = new Date(), z = function (x) { return (x < 10 ? '0' : '') + x; }; return n.getFullYear() + '-' + z(n.getMonth() + 1) + '-' + z(n.getDate()); }
    var HDR = { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' };

    var CSS = '' +
        '.mkx{font-family:inherit;color:#0f172a}.mkx-muat{padding:14px;color:#64748b;font-size:.85rem}' +
        '.mkx-meta{display:grid;grid-template-columns:120px 1fr;gap:2px 8px;font-size:.84rem;margin:2px 0 12px}.mkx-meta span:nth-child(odd){color:#64748b}' +
        '.mkx-t{width:100%;border-collapse:collapse;font-size:.85rem;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden}' +
        '.mkx-t th{background:#f8fafc;color:#64748b;font-size:.7rem;text-transform:uppercase;letter-spacing:.4px;text-align:left;padding:9px 12px;border-bottom:1px solid #e2e8f0}' +
        '.mkx-t td{padding:9px 12px;border-bottom:1px solid #f1f5f9;vertical-align:middle;background:#fff}' +
        '.mkx-t tr.g td{background:#f8fafc;font-weight:700;font-size:.72rem;letter-spacing:.4px;color:#475569;padding:7px 12px}' +
        '.mkx-t td.sub{padding-left:24px;color:#0f172a}.mkx-t tr:last-child td{border-bottom:0}' +
        '.mkx-tgl{font-variant-numeric:tabular-nums;font-weight:700;font-size:.84rem;display:block}.mkx-nm{display:block;color:#64748b;font-size:.72rem;font-weight:500}' +
        '.mkx-dim{color:#94a3b8;font-size:.78rem}' +
        '.mkx-chip{display:inline-flex;align-items:center;gap:6px;border-radius:999px;padding:4px 11px;font-size:.74rem;font-weight:700;background:#f1f5f9;color:#64748b;white-space:nowrap}' +
        '.mkx-vf{border:1px solid #1e293b;background:#fff;color:#1e293b;border-radius:10px;padding:3px 10px 3px 7px;display:inline-flex;gap:8px;align-items:center;cursor:pointer;text-align:left;font-family:inherit;transition:.15s}' +
        '.mkx-vf:hover{background:#f8fafc;box-shadow:0 4px 10px -6px rgba(15,23,42,.5)}' +
        '.mkx-vf i{width:19px;height:19px;border-radius:50%;background:#1e293b;color:#fff;display:grid;place-items:center;font-size:.68rem;flex:none}' +
        '.mkx-rnd{width:32px;height:32px;border-radius:50%;border:2px dashed #94a3b8;background:#fff;color:#94a3b8;cursor:pointer;display:grid;place-items:center;font-size:.95rem;transition:.15s;padding:0}' +
        '.mkx-rnd:hover{border-color:#1e293b;color:#1e293b;border-style:solid}' +
        '.mkx-note{font-size:.72rem;color:#64748b;margin-top:8px}' +
        '.mkx-kode{display:inline-flex;align-items:center;gap:6px}.mkx-kode button{border:0;background:none;color:#64748b;cursor:pointer;padding:2px 5px;border-radius:6px;font-size:.8rem}.mkx-kode button:hover{background:#f1f5f9;color:#1e293b}' +
        '.mkx-ket{border:0;background:none;padding:2px 4px;margin:-2px -4px;border-radius:6px;font:inherit;font-size:.8rem;color:#334155;text-align:left;cursor:pointer;max-width:220px;overflow-wrap:anywhere}.mkx-ket:hover{background:#f1f5f9}' +
        '.mkx-kett{font-size:.8rem;color:#334155;overflow-wrap:anywhere;display:block;max-width:220px}' +
        '.mkx-add{border:1px dashed #94a3b8;background:#fff;color:#64748b;border-radius:999px;padding:3px 10px;font-size:.74rem;font-weight:600;cursor:pointer;font-family:inherit;white-space:nowrap}.mkx-add:hover{border-style:solid;border-color:#1e293b;color:#1e293b}' +
        '.mkx-pop textarea{width:100%;min-height:74px;resize:vertical;border:1px solid #cbd5e1;border-radius:8px;padding:7px 9px;font:inherit;font-size:.84rem;box-sizing:border-box}' +
        '@keyframes mkxFl{0%,40%{background:#1e293b}100%{background:#fff}}.mkx-t tr.mkx-fresh td{animation:mkxFl 1.4s ease-out}' +
        '@keyframes mkxPop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.08)}100%{transform:none;opacity:1}}.mkx-t tr.mkx-fresh .mkx-vf{animation:mkxPop .5s}' +
        '.mkx-pop{position:fixed;z-index:5000;width:250px;background:#fff;border:1px solid #cbd5e1;border-radius:12px;padding:12px;box-shadow:0 18px 40px -12px rgba(15,23,42,.45);font-family:inherit;color:#0f172a;font-size:.82rem}' +
        '.mkx-pop h6{margin:0 0 6px;font-size:.84rem;font-weight:700}.mkx-pop .k{font-size:.76rem;color:#64748b;margin:6px 0 3px}' +
        '.mkx-pop input[type=date]{width:100%;border:1px solid #cbd5e1;border-radius:8px;padding:7px 9px;font:inherit;font-size:.84rem}' +
        '.mkx-pop .row{display:flex;gap:6px;margin-top:10px;justify-content:flex-end}' +
        '.mkx-pop .info{background:#f8fafc;border:1px solid #e2e8f0;border-radius:9px;padding:7px 10px;font-size:.78rem}.mkx-pop .info div{display:flex;justify-content:space-between;gap:8px}.mkx-pop .info span:first-child{color:#64748b}' +
        '.mkx-b{border:1px solid #cbd5e1;background:#fff;color:#334155;border-radius:8px;padding:6px 12px;font-size:.78rem;font-weight:700;cursor:pointer;font-family:inherit}.mkx-b.pri{background:#1e293b;color:#fff;border-color:#1e293b}.mkx-b:disabled{opacity:.6;cursor:wait}' +
        '.mkx-toast{position:fixed;left:50%;bottom:24px;transform:translate(-50%,30px);background:#0f172a;color:#fff;border-radius:999px;padding:9px 18px;font-size:.82rem;font-weight:600;opacity:0;transition:.3s;z-index:5001;pointer-events:none}.mkx-toast.on{opacity:1;transform:translate(-50%,0)}';
    (function () { var s = document.createElement('style'); s.textContent = CSS; (document.head || document.documentElement).appendChild(s); })();

    function ambil(id) {
        return fetch(BASE + '/po-map-kendali/' + id, { credentials: 'same-origin', headers: HDR }).then(function (r) { return r.json(); })
            .then(function (j) { if (!j || !j.ok) { throw new Error((j && j.pesan) || 'gagal'); } cache[id] = j; return j; });
    }
    function kerangka(p) {
        var id = p && +p.id; if (!id) { return ''; }
        return '<div class="mkx" data-mkx="' + id + '"><div class="mkx-muat">Memuat Map Kendali...</div></div>';
    }

    function selVer(b) { return b.ver ? '<span class="mkx-tgl">' + fmt(b.ver.d) + '</span>' + (b.ver.o ? '<span class="mkx-nm">' + esc(b.ver.o) + '</span>' : '') : '<span class="mkx-dim">Belum</span>'; }
    function selKet(b) {
        if (b.ket) { return b.bisa_ket ? '<button type="button" class="mkx-ket" data-mkx-a="ket" data-k="' + b.k + '" title="Ubah keterangan">' + esc(b.ket) + '</button>' : '<span class="mkx-kett">' + esc(b.ket) + '</span>'; }
        if (b.mati_ket) { return '<button type="button" class="mkx-add" data-mkx-a="mati" data-t="ket" style="opacity:.5">+ Keterangan</button>'; }
        if (b.bisa_ket) { return '<button type="button" class="mkx-add" data-mkx-a="ket" data-k="' + b.k + '">+ Keterangan</button>'; }
        return '<span class="mkx-dim">&mdash;</span>';
    }
    function selVal(b) {
        if (b.val) { return '<button type="button" class="mkx-vf" data-mkx-a="det" data-k="' + b.k + '"><i class="bi bi-check-lg"></i><span><span class="mkx-tgl">' + fmt(b.val.d) + '</span>' + (b.val.o ? '<span class="mkx-nm">' + esc(b.val.o) + '</span>' : '') + '</span></button>'; }
        if (b.mati) { return '<button type="button" class="mkx-rnd" data-mkx-a="mati" data-t="validasi" style="opacity:.45" title="Tabel belum dibuat"><i class="bi bi-check-lg"></i></button>'; }
        if (b.bisa) { return '<button type="button" class="mkx-rnd" data-mkx-a="val" data-k="' + b.k + '" title="Validasi"><i class="bi bi-check-lg"></i></button>'; }
        if (b.k === 'tu') { return '<span class="mkx-dim">Diisi tangan pada cetakan</span>'; }
        if (!b.ver) { return '<span class="mkx-dim">Menunggu verifikasi</span>'; }
        return '<span class="mkx-chip"><i class="bi bi-hourglass-split"></i> Menunggu validasi</span>';
    }
    function gambar(el, d, segar) {
        var baris = d.baris.filter(function (b) { return b.tampil && b.k !== 'tu'; }), tu = d.baris.filter(function (b) { return b.k === 'tu'; })[0], h = '';
        h += '<div class="mkx-meta"><span>Nomor</span><span>: ' + esc(d.nomor) + '</span><span>Judul Kegiatan</span><span>: ' + esc(d.judul) + '</span><span>Disiapkan Oleh</span><span>: ' + esc(d.disiapkan) + '</span><span>Kode Formulir</span><span class="mkx-kode">: ' + esc(d.kode || '') + (d.bisa_kode ? ' <button type="button" data-mkx-a="' + (d.tabel_ket === false ? 'mati" data-t="ket' : 'kode') + '" title="Ubah kode formulir"><i class="bi bi-pencil"></i></button>' : '') + '</span></div>';
        h += '<table class="mkx-t"><thead><tr><th>Tahap Proses</th><th>Verifikasi</th><th>Validasi</th><th>Keterangan</th></tr></thead><tbody><tr class="g"><td colspan="4">PETUNJUK OPERASIONAL</td></tr>';
        baris.forEach(function (b) { h += '<tr' + (segar === b.k ? ' class="mkx-fresh"' : '') + ' data-k="' + b.k + '"><td class="sub">' + esc(b.label) + '</td><td>' + selVer(b) + '</td><td>' + selVal(b) + '</td><td>' + selKet(b) + '</td></tr>'; });
        h += '<tr class="g"><td colspan="4">DISTRIBUSI</td></tr><tr' + (segar === 'tu' ? ' class="mkx-fresh"' : '') + '><td class="sub">Bag. TU</td><td><span class="mkx-dim">&mdash;</span></td><td>' + (tu ? selVal(tu) : '<span class="mkx-dim">Diisi tangan pada cetakan</span>') + '</td><td>' + (tu ? selKet(tu) : '') + '</td></tr></tbody></table>';
        h += '<div class="mkx-note">Verifikasi terisi otomatis dari sistem (jam tidak ditampilkan). Validasi diklik oleh pemegang tahap itu sendiri dan hanya menjadi catatan, tidak menahan alur PO.</div>';
        if (d.tabel === false) { h += '<div class="mkx-note" style="color:#b91c1c"><i class="bi bi-exclamation-circle"></i> Tabel po_map_validasi belum dibuat di database, jadi tombol Validasi belum aktif. Jalankan SQL-nya dulu.</div>'; }
        if (d.tabel_ket === false) { h += '<div class="mkx-note" style="color:#b91c1c"><i class="bi bi-exclamation-circle"></i> Tabel po_map_ket belum dibuat di database, jadi isian Keterangan belum aktif. Jalankan SQL-nya dulu.</div>'; }
        el.innerHTML = h; el.setAttribute('data-mkx-ok', '1');
    }
    function segarkanSemua(id, segar) { Array.prototype.forEach.call(document.querySelectorAll('[data-mkx="' + id + '"]'), function (el) { gambar(el, cache[id], segar); }); }
    function pasang(el) {
        var id = +el.getAttribute('data-mkx'); el.setAttribute('data-mkx-ok', '1');
        if (cache[id]) { gambar(el, cache[id]); }
        ambil(id).then(function (d) { segarkanSemua(id); }).catch(function () { if (!cache[id]) { el.innerHTML = '<div class="mkx-muat">Map Kendali belum bisa dimuat.</div>'; } });
    }
    var tunggu = false;
    function pindai() {
        if (tunggu) { return; } tunggu = true;
        requestAnimationFrame(function () { tunggu = false; Array.prototype.forEach.call(document.querySelectorAll('[data-mkx]:not([data-mkx-ok])'), pasang); });
    }
    if (window.MutationObserver) { new MutationObserver(pindai).observe(document.documentElement, { childList: true, subtree: true }); }
    document.addEventListener('DOMContentLoaded', pindai); pindai();

    /* ---- klik Validasi ---- */
    var pop = null, tm = null;
    function tutup() { if (pop) { pop.remove(); pop = null; } }
    function toast(t) { var e = document.querySelector('.mkx-toast'); if (!e) { e = document.createElement('div'); e.className = 'mkx-toast'; document.body.appendChild(e); } e.textContent = t; e.className = 'mkx-toast on'; clearTimeout(tm); tm = setTimeout(function () { e.className = 'mkx-toast'; }, 2200); }
    function kirim(id, aksi, data) {
        var fd = new FormData(); Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        var m = document.querySelector('meta[name="csrf-token"]'), tk = (m && m.getAttribute('content')) || (cs && cs.getAttribute('data-csrf')) || '';
        fd.append('csrf_token', tk);
        var h = {}; Object.keys(HDR).forEach(function (k) { h[k] = HDR[k]; }); h['X-CSRF-Token'] = tk;
        return fetch(BASE + '/po-map-kendali/' + id + '/' + aksi, { method: 'POST', body: fd, credentials: 'same-origin', headers: h }).then(function (r) { return r.json(); });
    }
    function bukaPop(btn, id, b) {
        tutup();
        var p = document.createElement('div'); p.className = 'mkx-pop';
        var info = '<div class="info"><div><span>Tahap</span><b>' + esc(b.label) + '</b></div>' + (b.ver ? '<div><span>Verifikasi</span><span>' + fmt(b.ver.d) + (b.ver.o ? ' &middot; ' + esc(b.ver.o) : '') + '</span></div>' : '') + (b.val ? '<div><span>Validasi</span><span>' + fmt(b.val.d) + (b.val.o ? ' &middot; ' + esc(b.val.o) : '') + '</span></div>' : '') + '</div>';
        if (b.val) {
            p.innerHTML = '<h6>Sudah divalidasi</h6>' + info + '<div class="row">' + (b.bisa_batal ? '<button type="button" class="mkx-b" data-mkx-a="batal" data-k="' + b.k + '">Batalkan</button>' : '') + '<button type="button" class="mkx-b pri" data-mkx-a="x">Tutup</button></div>';
        } else {
            p.innerHTML = '<h6>Validasi: ' + esc(b.label) + '</h6><div class="k">Tanggal validasi</div><input type="date" id="mkxTg" value="' + hariIni() + '" min="' + (b.ver ? b.ver.d : '') + '" max="' + hariIni() + '"><div class="row"><button type="button" class="mkx-b" data-mkx-a="x">Batal</button><button type="button" class="mkx-b pri" data-mkx-a="simpan" data-k="' + b.k + '">Simpan</button></div>';
        }
        taruh(p, btn, id);
    }
    function taruh(p, btn, id) {
        var r = btn.getBoundingClientRect();
        p.setAttribute('data-id', id); document.body.appendChild(p);
        var l = Math.max(8, Math.min(r.left, window.innerWidth - 266)), t = r.bottom + 8;
        if (t + p.offsetHeight > window.innerHeight - 8) { t = Math.max(8, r.top - p.offsetHeight - 8); }
        p.style.left = l + 'px'; p.style.top = t + 'px'; pop = p;
    }
    function bukaKode(btn, id, d) {
        tutup();
        var p = document.createElement('div'); p.className = 'mkx-pop';
        p.innerHTML = '<h6>Kode formulir</h6><div class="k">Tampil di pojok kanan atas cetakan</div><input type="text" id="mkxKode" maxlength="30" value="' + esc(d.kode || '') + '" style="width:100%;border:1px solid #cbd5e1;border-radius:8px;padding:7px 9px;font:inherit;font-size:.84rem;box-sizing:border-box"><div class="row"><button type="button" class="mkx-b" data-mkx-a="resetkode">Kembalikan awal</button><button type="button" class="mkx-b" data-mkx-a="x">Batal</button><button type="button" class="mkx-b pri" data-mkx-a="simpankode">Simpan</button></div>';
        taruh(p, btn, id);
        p.setAttribute('data-def', d.kode_default || '');
        var ip = document.getElementById('mkxKode'); if (ip) { ip.focus(); ip.select(); }
    }
    function bukaKet(btn, id, b) {
        tutup();
        var p = document.createElement('div'); p.className = 'mkx-pop';
        p.innerHTML = '<h6>Keterangan: ' + esc(b.label) + '</h6><textarea id="mkxKet" maxlength="200" placeholder="Tulis keterangan...">' + esc(b.ket || '') + '</textarea><div class="row">' + (b.ket ? '<button type="button" class="mkx-b" data-mkx-a="hapusket" data-k="' + b.k + '">Hapus</button>' : '') + '<button type="button" class="mkx-b" data-mkx-a="x">Batal</button><button type="button" class="mkx-b pri" data-mkx-a="simpanket" data-k="' + b.k + '">Simpan</button></div>';
        taruh(p, btn, id);
        var ta = document.getElementById('mkxKet'); if (ta) { ta.focus(); ta.setSelectionRange(ta.value.length, ta.value.length); }
    }
    document.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-mkx-a]') : null;
        if (!b) { if (pop && !pop.contains(e.target)) { tutup(); } return; }
        var a = b.getAttribute('data-mkx-a'), k = b.getAttribute('data-k');
        if (a === 'x') { tutup(); return; }
        if (a === 'mati') {
            toast(b.getAttribute('data-t') === 'ket' ? 'Tabel po_map_ket belum dibuat di database. Jalankan SQL-nya dulu.' : 'Tabel po_map_validasi belum dibuat di database. Jalankan SQL-nya dulu.');
            return;
        }
        if (a === 'kode') {
            var hostC = b.closest('[data-mkx]'), idC = +hostC.getAttribute('data-mkx'), dC = cache[idC]; if (dC) { e.stopPropagation(); bukaKode(b, idC, dC); }
            return;
        }
        if (a === 'simpankode' || a === 'resetkode') {
            var idD = +pop.getAttribute('data-id'); b.disabled = true;
            var kd = a === 'resetkode' ? '' : ((document.getElementById('mkxKode') || {}).value || '');
            kirim(idD, 'ket', { tahap: 'kode', teks: kd }).then(function (j) {
                if (!j || !j.ok) { b.disabled = false; toast((j && j.pesan) || 'Gagal menyimpan.'); return; }
                cache[idD] = j; tutup(); segarkanSemua(idD, null); toast('Kode formulir tersimpan');
            }).catch(function () { b.disabled = false; toast('Gagal menyimpan, coba lagi.'); });
            return;
        }
        if (a === 'ket') {
            var hostK = b.closest('[data-mkx]'), idK = +hostK.getAttribute('data-mkx'), dK = cache[idK]; if (!dK) { return; }
            var barK = dK.baris.filter(function (x) { return x.k === k; })[0]; if (barK) { e.stopPropagation(); bukaKet(b, idK, barK); }
            return;
        }
        if (a === 'simpanket' || a === 'hapusket') {
            var idT = +pop.getAttribute('data-id'); b.disabled = true;
            var teks = a === 'hapusket' ? '' : ((document.getElementById('mkxKet') || {}).value || '');
            kirim(idT, 'ket', { tahap: k, teks: teks }).then(function (j) {
                if (!j || !j.ok) { b.disabled = false; toast((j && j.pesan) || 'Gagal menyimpan.'); return; }
                cache[idT] = j; tutup(); segarkanSemua(idT, null);
                toast(teks.trim() === '' ? 'Keterangan dihapus' : 'Keterangan tersimpan');
            }).catch(function () { b.disabled = false; toast('Gagal menyimpan, coba lagi.'); });
            return;
        }
        if (a === 'val' || a === 'det') {
            var host = b.closest('[data-mkx]'), id = +host.getAttribute('data-mkx'), d = cache[id]; if (!d) { return; }
            var bar = d.baris.filter(function (x) { return x.k === k; })[0]; if (bar) { e.stopPropagation(); bukaPop(b, id, bar); }
            return;
        }
        if (a === 'simpan' || a === 'batal') {
            var id2 = +pop.getAttribute('data-id'); b.disabled = true;
            var data = { tahap: k }; if (a === 'simpan') { data.tanggal = (document.getElementById('mkxTg') || {}).value || ''; }
            kirim(id2, a === 'simpan' ? 'validasi' : 'batal', data).then(function (j) {
                if (!j || !j.ok) { b.disabled = false; toast((j && j.pesan) || 'Gagal menyimpan.'); return; }
                cache[id2] = j; tutup(); segarkanSemua(id2, a === 'simpan' ? k : null);
                toast(a === 'simpan' ? 'Validasi tersimpan' : 'Validasi dibatalkan');
            }).catch(function () { b.disabled = false; toast('Gagal menyimpan, coba lagi.'); });
        }
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { tutup(); } });

    /* ---- bentuk formulir kertas (untuk cetak) ---- */
    var HITAM = 'color:#111;';
    function sel(d) { return '<td class="tgl" style="' + HITAM + '">' + (d ? fmt(d) : '') + '</td>'; }
    function baris(kelas, tinggi, no, label, ver, val, ket) {
        return '<tr class="' + kelas + '" style="height:calc(' + tinggi + ' * var(--u, 1px))"><td class="no" style="' + HITAM + '">' + no + '</td><td style="' + HITAM + '">' + label + '</td>' + sel(ver) + '<td></td>' + sel(val) + '<td></td>' +
            '<td style="' + HITAM + 'text-align:left;font-size:calc(12 * var(--u, 1px));line-height:1.25;overflow-wrap:anywhere;padding-top:calc(5 * var(--u, 1px))">' + esc(ket || '') + '</td></tr>';
    }
    function kertas(d) {
        var per = {}; d.baris.forEach(function (b) { per[b.k] = b; });
        function v(k) { return per[k] && per[k].ver ? per[k].ver.d : ''; }
        function w(k) { return per[k] && per[k].val ? per[k].val.d : ''; }
        function t(k) { return per[k] ? per[k].ket : ''; }
        return '<div class="mk-paper">' +
            '<div class="mk-top"><div class="mk-logo"><img src="' + BASE + '/public/img/bbspjis-logo.png" alt="BBSPJIS"></div><div class="mk-title">MAP Kendali</div><div class="mk-kode">' + esc(d.kode || 'F.PJT-12-03/1') + '</div></div>' +
            '<div class="mk-meta"><div><span class="k">Nomor</span><span>: ' + esc(d.nomor) + '</span></div><div><span class="k">Judul Kegiatan</span><span>: ' + esc(d.judul) + '</span></div><div><span class="k">Disiapkan Oleh</span><span>: ' + esc(d.disiapkan) + '</span></div></div>' +
            '<table class="mk-table"><colgroup><col style="width:7.4%"><col style="width:31%"><col style="width:11.9%"><col style="width:12.7%"><col style="width:12.8%"><col style="width:12.7%"><col style="width:11.5%"></colgroup><thead>' +
            '<tr><th rowspan="2">No.</th><th rowspan="2" style="font-size:calc(16 * var(--u, 1px));">Tahap Proses</th><th colspan="2">Verifikasi</th><th colspan="2">Validasi</th><th rowspan="2">Ket</th></tr><tr><th>Tanggal</th><th>Tanda Tangan</th><th>Tanggal</th><th>Tanda Tangan</th></tr></thead><tbody>' +
            baris('head', 30, '1.', 'PETUNJUK OPERASIONAL', '', '') +
            baris('rw', 30, '', 'Pengaju PO / Ketua Tim', v('pengaju'), w('pengaju'), t('pengaju')) +
            baris('rw', 30, '', 'Tim Mitra Industri', v('mitra'), w('mitra'), t('mitra')) +
            baris('rw', 30, '', 'PPK BLU', v('ppk'), w('ppk'), t('ppk')) +
            baris('rw', 30, '', 'Ka. Balai Besar', v('kabalai'), w('kabalai'), t('kabalai')) +
            baris('head', 40, '2.', 'DISTRIBUSI', '', '') +
            baris('rw', 30, '', 'Bag. TU', '', w('tu'), t('tu')) +
            baris('rw', 60, '', '', '', '') +
            '</tbody></table></div>';
    }
    function cetak(p, area, siap) {
        var id = p && +p.id; if (!id) { return; }
        ambil(id).then(function (d) { area.innerHTML = kertas(d); siap(); }).catch(function () { alert('Map Kendali belum bisa dimuat. Coba lagi.'); });
    }
    window.MapKendali = { kerangka: kerangka, cetak: cetak, kertas: kertas, base: BASE };
})();
