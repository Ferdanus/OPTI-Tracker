/* ===== Langkah "Pratinjau dokumen" di slide Tinjau Excel RAB (PO Kalibrasi) =====
 * Tabel RAB di dokumen = isi sheet Excel. Di langkah ini tabelnya tampil persis seperti di dokumen (HTML dari server yang sama dengan
 * dokumen / PDF), dan bisa diatur seperti di Word: perataan, tebal, miring, ukuran huruf, lebar kolom, lebar + letak tabel.
 *  - Isi sel, perataan (kiri / tengah / kanan) dan tebal disimpan DI EXCEL (gaya sel), jadi ikut berubah di langkah "Periksa isi".
 *  - Miring, ukuran huruf, lebar kolom, lebar + letak tabel hanya berlaku di dokumen: disimpan di <token>.tampilan.json di server.
 * Hanya aktif bila RabXlAdapter.pratinjauDokumen === true. Dipanggil dari rab-xl-po.js: RabXlDok.buka() dan RabXlDok.simpan(). */
(function () {
    'use strict';
    if (window.RabXlDok) { return; }
    var D = window.RabXlDok = {};
    var idKotak = 'rabXlPv';   // wadah pratinjau: laci langkah 3 (bawaan) atau layar penuh Edit tabel (rabXlPvFs)
    var st = { token: '', muat: false, opsi: {}, gayaAwal: {}, sel: [], sheet: '', ver: 0, tm: 0, drag: false };

    function $(id) { return document.getElementById(id); }
    function esc(s) { return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }
    function csrf() { return (typeof rabXlCsrf === 'function') ? rabXlCsrf() : ''; }
    function base() { return window.RAB_XL_BASE || ''; }
    function klon(o) { return JSON.parse(JSON.stringify(o === undefined ? null : o)); }
    // pengaturan tampilan (miring, ukuran huruf, lebar kolom/tabel) dibandingkan dengan yang tersimpan; sheet tanpa isi diabaikan
    function ringkas() { var o = {}; Object.keys(st.opsi || {}).forEach(function (s) { if (st.opsi[s] && Object.keys(st.opsi[s]).length) { o[s] = st.opsi[s]; } }); return JSON.stringify(o); }
    D.berubah = function () { return st.muat && st.dasar !== undefined && ringkas() !== st.dasar; };
    function ops(sh) { if (!st.opsi[sh]) { st.opsi[sh] = {}; } return st.opsi[sh]; }
    function kunci(sh, a) { return sh + '|' + a; }
    function pecah(k) { var i = k.lastIndexOf('|'); return [k.slice(0, i), k.slice(i + 1)]; }

    var CSS = '' +
        '.dkv-info{background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:9px 12px;margin-bottom:10px;font-size:12.5px;color:#334155;display:flex;gap:12px;align-items:center;flex-wrap:wrap}' +
        '.dkv-info.dkv-bawah{display:none}' +   /* strip bawah disembunyikan (elemen tetap ada agar status dan tombol reset tidak memutus skrip) */
        '.dkv-info .sp{margin-left:auto;display:flex;gap:10px;align-items:center}' +
        '.dkv-lk{border:0;background:none;color:#1d4ed8;font:inherit;font-weight:600;cursor:pointer;padding:0}.dkv-lk:disabled{color:#94a3b8;cursor:default}' +
        '.dkv-tb{display:flex;align-items:center;gap:6px;flex-wrap:wrap;border:1px solid #cbd5e1;border-radius:10px;padding:6px 10px;margin-bottom:12px;background:#fff}' +
        '.dkv-tb .g{display:flex;align-items:center;gap:3px;padding-right:8px;margin-right:4px;border-right:1px solid #e2e8f0}.dkv-tb .g:last-child{border-right:0}' +
        '.dkv-tb .lb{font-size:11.5px;color:#64748b;margin-right:4px}' +
        '.dkv-b{border:1px solid transparent;background:none;border-radius:6px;min-width:30px;height:30px;display:grid;place-items:center;cursor:pointer;color:#334155;font:inherit;font-weight:700;padding:0 7px}' +
        '.dkv-b:hover{background:#f1f5f9}.dkv-b.on{background:#e2e8f0;border-color:#94a3b8;color:#0f172a}.dkv-b.t{font-weight:600;font-size:12px}.dkv-b svg{display:block}' +
        '.dkv-tb select{border:1px solid #cbd5e1;border-radius:6px;height:30px;font:inherit;font-size:12.5px;background:#fff}' +
        '.dkv-tb input[type=range]{width:90px}' +
        '.dkv-tb .rt{margin-left:auto;font-size:12px;color:#64748b;display:flex;gap:10px;align-items:center}' +
        '.dkv-paper{background:#fff;border:1px solid #cbd5e1;box-shadow:0 6px 24px rgba(15,23,42,.10);max-width:794px;margin:0 auto 12px;padding:30px 36px 28px;font-family:"Times New Roman",Times,serif;color:#000}' +
        '.dkv-paper .sec{font-weight:700;font-size:11pt;margin:0 0 8px}' +
        '.dkv-paper table td[data-a]{cursor:text}.dkv-paper table td[data-a]:hover{background:#f1f5f9}' +
        '.dkv-paper table td.dkv-fm{cursor:default}' +
        '.dkv-paper table td.dkv-pick{box-shadow:inset 0 0 0 2px #2563eb;background:#eff6ff !important}' +
        '.dkv-paper table td[contenteditable="true"]:focus{outline:2px solid #2563eb;outline-offset:-2px;background:#fff !important}' +
        '.dkv-tw{position:relative}' +
        '.dkv-rul{position:relative;height:14px;margin-bottom:3px;background:repeating-linear-gradient(90deg,#cbd5e1 0 1px,transparent 1px 12px) bottom/100% 5px no-repeat,#f1f5f9;border-radius:3px}' +
        '.dkv-gp{position:absolute;top:0;bottom:0;width:9px;margin-left:-4px;cursor:col-resize;background:#94a3b8;border-radius:2px;opacity:.85}.dkv-gp:hover,.dkv-gp.drag{background:#2563eb;opacity:1}' +
        '.dkv-ms{padding:30px;text-align:center;color:#64748b;font-size:13px}.dkv-sh{font:600 12px system-ui,sans-serif;color:#64748b;margin:6px 0 4px}';
    function pasangCss() {
        if ($('rabXlDokCss')) { return; }
        var s = document.createElement('style'); s.id = 'rabXlDokCss'; s.textContent = CSS; document.head.appendChild(s);
    }

    /* ---------- pengaturan tersimpan di server ---------- */
    function muat() {
        var tk = (typeof rabXl !== 'undefined' && rabXl) ? rabXl.token : '';
        if (!tk) { return Promise.resolve(); }
        if (st.token === tk && st.muat) { return Promise.resolve(); }
        st = { token: tk, muat: false, opsi: {}, gayaAwal: {}, sel: [], sheet: '', ver: 0, tm: 0, drag: false };
        return fetch(base() + '/po-rab-excel/' + encodeURIComponent(tk) + '/tampilan', { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
            .then(function (r) { return r.text(); })
            .then(function (t) { var j = null; try { j = JSON.parse(t); } catch (e) { j = null; } if (st.token === tk) { st.opsi = (j && j.ok && j.tampilan && typeof j.tampilan === 'object') ? j.tampilan : {}; st.muat = true; st.dasar = ringkas(); } })
            .catch(function () { if (st.token === tk) { st.muat = true; } });
    }
    // dipanggil saat "Terapkan ke RAB": menyimpan pengaturan tampilan dokumen (juga sebagai penanda perataan mengikuti Excel)
    D.simpan = function () {
        var tk = (typeof rabXl !== 'undefined' && rabXl) ? rabXl.token : '';
        if (!tk) { return Promise.resolve(true); }
        return muat().then(function () {
            var pakai = (typeof rabXlDipilih === 'function') ? rabXlDipilih() : [], o = {};
            Object.keys(st.opsi).forEach(function (sh) { if (!pakai.length || pakai.indexOf(sh) !== -1) { o[sh] = st.opsi[sh]; } });
            var fd = new FormData(); fd.append('token', tk); fd.append('tampilan', JSON.stringify(o)); fd.append('csrf_token', csrf());
            return fetch(base() + '/po-rab-excel/tampilan', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
                .then(function (r) { return r.text(); })
                .then(function (t) { var j = null; try { j = JSON.parse(t); } catch (e) { j = null; } if (j && j.ok) { st.dasar = ringkas(); } return !!(j && j.ok); })
                .catch(function () { return false; });
        });
    };

    /* ---------- rangka langkah ---------- */
    function ik(p) {
        var y = { l: [[3, 12], [3, 8], [3, 12], [3, 8]], c: [[3, 15], [5, 13], [3, 15], [5, 13]], r: [[3, 15], [7, 15], [3, 15], [7, 15]] }[p];
        return '<svg width="16" height="14" viewBox="0 0 18 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round">' + y.map(function (r, i) { return '<line x1="' + r[0] + '" y1="' + (2.5 + i * 3.7) + '" x2="' + r[1] + '" y2="' + (2.5 + i * 3.7) + '"/>'; }).join('') + '</svg>';
    }
    // gayaPo (PO Konsultansi dan OPTI): kotak penjelasan di bawah, menempel di atas tombol Kembali / Terapkan; toolbar tetap di atas
    function rangka() {
        var h = rangka0(), i = h.indexOf('<div class="dkv-tb"');
        if (i > 0) {   // semua layanan: kotak penjelasan dipindah ke bawah lalu disembunyikan
             h = h.slice(i) + h.slice(0, i).replace('class="dkv-info"', 'class="dkv-info dkv-bawah"').replace(/<span>Beginilah[\s\S]*?<\/span>/, ''); }   // teks penjelasan dihapus; tinggal status dan Kembalikan format
        return h;
    }
    function rangka0() {
        return '<div class="dkv-info"><span>Beginilah tabel RAB akan tampil di dokumen PO. Perataan awal <b>mengikuti Excel</b>. Klik sel untuk mengubah isinya, atur perataan seperti di Word, dan tarik pembatas kolom di penggaris. Isi, perataan, dan tebal ikut berubah di Excel (langkah Periksa isi).</span>' +
            '<span class="sp"><span id="dkvSt"></span><button type="button" class="dkv-lk" id="dkvReset">Kembalikan format</button></span></div>' +
            '<div class="dkv-tb" id="dkvTb">' +
            '<div class="g"><span class="lb">Perataan</span>' + [['l', 'Rata kiri'], ['c', 'Rata tengah'], ['r', 'Rata kanan']].map(function (a) { return '<button type="button" class="dkv-b" data-a="' + a[0] + '" title="' + a[1] + '">' + ik(a[0]) + '</button>'; }).join('') + '</div>' +
            '<div class="g"><button type="button" class="dkv-b" data-b="1" title="Tebal">B</button><button type="button" class="dkv-b" data-i="1" title="Miring" style="font-style:italic;font-family:serif">I</button>' +
            '<select id="dkvFs" title="Ukuran huruf"><option value="0">Ukuran</option>' + [8, 9, 10, 10.5, 11, 12].map(function (z) { return '<option value="' + z + '">' + z + ' pt</option>'; }).join('') + '</select></div>' +
            '<div class="g"><span class="lb">Tabel</span><span class="lb">Lebar</span><input type="range" id="dkvW" min="60" max="100" step="5" value="100"><span class="lb" id="dkvWv" style="min-width:34px">100%</span>' +
            [['l', 'Kiri'], ['c', 'Tengah'], ['r', 'Kanan']].map(function (a) { return '<button type="button" class="dkv-b t" data-p="' + a[0] + '" title="Letak tabel di halaman">' + a[1] + '</button>'; }).join('') + '</div>' +
            '<div class="g"><button type="button" class="dkv-b t" data-rc="1" title="Kembalikan lebar kolom">Lebar kolom awal</button></div>' +
            '<div class="g"><span class="lb">Baris</span><button type="button" class="dkv-b t" data-s="ra" title="Sisipkan baris kosong di atas sel terpilih">+ Atas</button><button type="button" class="dkv-b t" data-s="rb" title="Sisipkan baris kosong di bawah sel terpilih">+ Bawah</button><button type="button" class="dkv-b t" data-s="dr" title="Hapus baris sel terpilih">Hapus</button></div>' +
            '<div class="g"><span class="lb">Kolom</span><button type="button" class="dkv-b t" data-s="kl" title="Sisipkan kolom kosong di kiri sel terpilih">+ Kiri</button><button type="button" class="dkv-b t" data-s="kr" title="Sisipkan kolom kosong di kanan sel terpilih">+ Kanan</button><button type="button" class="dkv-b t" data-s="dc" title="Hapus kolom sel terpilih">Hapus</button><button type="button" class="dkv-b t" data-s="un" title="Batalkan tambah / hapus baris atau kolom terakhir">Urungkan</button></div>' +
            '<div class="rt"><span id="dkvN">0 sel terpilih</span><button type="button" class="dkv-lk" data-all="1">Pilih semua</button></div></div>' +
            // gayaPo (PO Konsultansi dan OPTI): kertas dan judul disamakan dengan dokumen PO (margin 20 mm kiri-kanan, judul "(RAB)"), supaya lebar tabel dan ukuran hurufnya sama dengan pratinjau dokumen
            '<div class="dkv-paper"' + ((window.RabXlAdapter && window.RabXlAdapter.gayaPo) ? ' style="padding:28px 76px 28px"' : '') + '><div class="sec">' + ((window.RabXlAdapter && window.RabXlAdapter.nomorBagian) || '5') + '.&nbsp;&nbsp;RENCANA ANGGARAN BIAYA' + ((window.RabXlAdapter && window.RabXlAdapter.gayaPo) ? ' (RAB)' : '') + '</div><div id="dkvDok"><div class="dkv-ms">Memuat pratinjau...</div></div></div>';
    }

    // dipanggil saat Edit tabel dibatalkan: pengaturan dimuat ulang dari server (yang tersimpan), riwayat urung dibuang
    D.lepas = function () { st.muat = false; st.token = ''; undoSt.length = 0; };
    D.buka = function (id) {
        idKotak = (typeof id === 'string' && id) ? id : 'rabXlPv';
        var box = $(idKotak); if (!box) { return; }
        ['rabXlPv', 'rabXlPvFs'].forEach(function (n) { var o = $(n); if (o && o !== box) { o.innerHTML = ''; } });   // satu wadah saja agar id dkvDok tidak ganda
        pasangCss();
        if (!box.querySelector('#dkvTb')) { box.innerHTML = rangka(); pasangAcara(box); }
        muat().then(function () {
            ambilGayaAwal();
            render();
        });
    };

    function ambilGayaAwal() {
        if (typeof rabXl === 'undefined' || !rabXl.wb) { return; }
        rabXl.wb.order.forEach(function (n) { if (!st.gayaAwal[n]) { st.gayaAwal[n] = klon(rabXl.wb.sheets[n].gaya || {}); } });
    }

    /* ---------- ambil HTML dokumen dari server ---------- */
    function render(tahanFokus) {
        var dok = $('dkvDok'); if (!dok) { return; }
        if (typeof rabXl === 'undefined' || !rabXl.wb || !rabXl.token) { dok.innerHTML = '<div class="dkv-ms">Isi Excel belum siap. Kembali ke langkah sebelumnya.</div>'; return; }
        var pakai = rabXlDipilih();
        if (!pakai.length) { dok.innerHTML = '<div class="dkv-ms">Belum ada sheet yang dicentang. Kembali ke langkah 1.</div>'; return; }
        var ver = ++st.ver, fd = new FormData();
        fd.append('token', rabXl.token); fd.append('data', JSON.stringify(XL.toGrid(rabXl.wb, pakai))); fd.append('pakai', JSON.stringify(pakai));
        fd.append('opsi', JSON.stringify(st.opsi)); fd.append('csrf_token', csrf());
        var Ad = window.RabXlAdapter; if (Ad && Ad.ukuranHurufDok) { fd.append('fs', String(Ad.ukuranHurufDok)); }   // ukuran huruf tabel dokumen (PO Inspeksi: 12)
        $('dkvSt').textContent = 'Memuat...';
        fetch(base() + '/po-rab-excel/dokumen-grid', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
            .then(function (r) { return r.text(); })
            .then(function (t) {
                if (ver !== st.ver) { return; }
                var j = null; try { j = JSON.parse(t); } catch (e) { j = null; }
                if (!j || !j.ok) { dok.innerHTML = '<div class="dkv-ms">' + esc((j && j.pesan) || 'Pratinjau dokumen tidak bisa dimuat.') + '</div>'; $('dkvSt').textContent = ''; return; }
                var sc = ($(idKotak).parentNode || {}).scrollTop;
                dok.innerHTML = j.html; pasangTabel(dok);
                if ($(idKotak).parentNode && sc !== undefined) { $(idKotak).parentNode.scrollTop = sc; }
                $('dkvSt').textContent = ''; segarToolbar();
                if (st.pesan) { toastKecil(st.pesan); st.pesan = ''; }
                if (tahanFokus) { var td = dok.querySelector('td[data-a="' + tahanFokus.a + '"]'); if (td && td.getAttribute('contenteditable') === 'true' && td.closest('table').getAttribute('data-sh') === tahanFokus.sh) { td.focus(); } }
            })
            .catch(function () { if (ver === st.ver) { dok.innerHTML = '<div class="dkv-ms">Pratinjau dokumen tidak bisa dimuat. Periksa koneksi lalu buka langkah ini lagi.</div>'; $('dkvSt').textContent = ''; } });
    }
    function jadwalRender(tahanFokus) { clearTimeout(st.tm); st.tm = setTimeout(function () { render(tahanFokus); }, 120); }

    function adalahRumus(sh, a) { var raw = rabXl.wb.getRaw(sh, a); return typeof raw === 'string' && raw.charAt(0) === '='; }

    function gayaWrap(w, t) {
        t = t || { w: 100, pos: 'c' };
        w.style.width = t.w + '%'; w.style.margin = t.w >= 100 ? '0' : (t.pos === 'l' ? '0 auto 0 0' : (t.pos === 'r' ? '0 0 0 auto' : '0 auto'));
    }
    function pasangTabel(dok) {
        Array.prototype.forEach.call(dok.querySelectorAll('table[data-sh]'), function (tb) {
            var sh = tb.getAttribute('data-sh'), o = ops(sh);
            lengkapiTabel(tb, sh);
            var wrap = document.createElement('div'); wrap.className = 'dkv-tw'; wrap.setAttribute('data-sh', sh);
            tb.parentNode.insertBefore(wrap, tb); gayaWrap(wrap, o.tbl);
            var rul = document.createElement('div'); rul.className = 'dkv-rul'; rul.title = 'Tarik pembatas untuk mengubah lebar kolom';
            wrap.appendChild(rul); wrap.appendChild(tb); tb.style.width = '100%'; tb.style.margin = '0';
            var cols = Array.prototype.slice.call(tb.querySelectorAll('colgroup col')), w = cols.map(function (c) { return parseFloat(c.style.width) || 0; }), x = 0;
            for (var i = 0; i < w.length - 1; i++) {
                x += w[i]; var g = document.createElement('i'); g.className = 'dkv-gp'; g.setAttribute('data-g', i); g.style.left = x + '%'; rul.appendChild(g);
            }
            Array.prototype.forEach.call(tb.querySelectorAll('td[data-a]'), function (td) {
                var a = td.getAttribute('data-a');
                if (adalahRumus(sh, a)) { td.className += ' dkv-fm'; td.title = 'Hasil rumus: ubah angka sumbernya'; }
                else { td.setAttribute('contenteditable', 'true'); td.setAttribute('spellcheck', 'false'); }
                if (st.sel.indexOf(kunci(sh, a)) !== -1) { td.classList.add('dkv-pick'); }
            });
        });
        var tabel = dok.querySelectorAll('table[data-sh]');
        if (tabel.length > 1) { Array.prototype.forEach.call(dok.querySelectorAll('.dkv-tw'), function (w) { /* judul sheet dari server sudah tampil di atas tabel */ }); }
    }

    /* ---------- pilih sel + toolbar ---------- */
    function selTd(sh, a) { var t = document.querySelector('#dkvDok .dkv-tw[data-sh="' + sh.replace(/"/g, '\\"') + '"] td[data-a="' + a + '"]'); return t; }
    function cat() { if (typeof rabXlCatatUbah === 'function') { rabXlCatatUbah({}); } }
    function segarToolbar() {
        var tb = $('dkvTb'); if (!tb) { return; }
        var tds = st.sel.map(function (k) { var p = pecah(k); return selTd(p[0], p[1]); }).filter(Boolean), cs = tds.map(function (t) { return getComputedStyle(t); });
        var sama = function (fn) { return cs.length && cs.every(function (c) { return fn(c) === fn(cs[0]); }) ? fn(cs[0]) : null; };
        var al = sama(function (c) { var a = c.textAlign; return a === 'start' ? 'left' : (a === 'end' ? 'right' : a); });
        Array.prototype.forEach.call(tb.querySelectorAll('[data-a]'), function (b) { b.classList.toggle('on', ({ l: 'left', c: 'center', r: 'right' })[b.getAttribute('data-a')] === al); });
        tb.querySelector('[data-b]').classList.toggle('on', sama(function (c) { return parseInt(c.fontWeight, 10) >= 600; }) === true);
        tb.querySelector('[data-i]').classList.toggle('on', sama(function (c) { return c.fontStyle === 'italic'; }) === true);
        var fs = sama(function (c) { return Math.round(parseFloat(c.fontSize) * 0.75 * 2) / 2; });   // px -> pt
        var pil = $('dkvFs'); pil.value = '0'; if (fs) { Array.prototype.forEach.call(pil.options, function (o) { if (parseFloat(o.value) === fs) { pil.value = o.value; } }); }
        var o = ops(st.sheet || sheetPertama()), t = o.tbl || { w: 100, pos: 'c' };
        $('dkvW').value = t.w; $('dkvWv').textContent = t.w + '%';
        Array.prototype.forEach.call(tb.querySelectorAll('[data-p]'), function (b) { b.classList.toggle('on', b.getAttribute('data-p') === t.pos); });
        $('dkvN').textContent = st.sel.length + ' sel terpilih' + (document.querySelectorAll('#dkvDok .dkv-tw').length > 1 ? ' · tabel: ' + (st.sheet || sheetPertama()) : '');
    }
    function sheetPertama() { var w = document.querySelector('#dkvDok .dkv-tw'); return w ? w.getAttribute('data-sh') : ''; }
    function lukisPilihan() {
        Array.prototype.forEach.call(document.querySelectorAll('#dkvDok td.dkv-pick'), function (t) { t.classList.remove('dkv-pick'); });
        st.sel.forEach(function (k) { var p = pecah(k), t = selTd(p[0], p[1]); if (t) { t.classList.add('dkv-pick'); } });
        segarToolbar();
    }
    // simpan isi sel yang sedang diketik ke Excel; true bila berubah
    function simpanKetik() {
        var a = document.activeElement;
        if (a && a.getAttribute && a.getAttribute('contenteditable') === 'true' && a.closest && a.closest('#dkvDok')) { return commit(a); }
        return false;
    }
    function teksSel(td) { return (td.innerText || td.textContent || '').replace(/\s+$/, ''); }
    function commit(td) {
        var wrap = td.closest('.dkv-tw'); if (!wrap) { return false; }
        var sh = wrap.getAttribute('data-sh'), a = td.getAttribute('data-a'), baru = teksSel(td).trim();
        var lama = td.getAttribute('data-lama'); if (lama === null) { return false; }
        if (baru === lama.trim()) { return false; }
        if (rabXl.xg && typeof rabXl.xg.setCell === 'function') { rabXl.xg.setCell(sh, a, baru); }
        else { rabXl.wb.setRaw(sh, a, XL.parseInput(baru, rabXl.wb.fmtOf(sh, a))); cat(); }
        td.setAttribute('data-lama', baru);
        return true;
    }
    function ubahGaya(fn) {
        if (!st.sel.length) { toastKecil('Klik sel dulu, lalu pilih perataan.'); return; }
        var ketik = simpanKetik();
        st.sel.forEach(function (k) {
            var p = pecah(k), s = rabXl.wb.sheets[p[0]]; if (!s) { return; }
            var g = klon(s.gaya[p[1]] || {}); fn(g, p[0], p[1]);
            if (Object.keys(g).length) { s.gaya[p[1]] = g; } else { delete s.gaya[p[1]]; }
        });
        cat(); render();
    }
    function ubahDok(fn) {
        if (!st.sel.length) { toastKecil('Klik sel dulu.'); return; }
        simpanKetik();
        st.sel.forEach(function (k) {
            var p = pecah(k), o = ops(p[0]); o.cell = o.cell || {}; var c = klon(o.cell[p[1]] || {}); fn(c);
            if (c.i || c.fs) { o.cell[p[1]] = c; } else { delete o.cell[p[1]]; }
            if (!Object.keys(o.cell).length) { delete o.cell; }
        });
        render();
    }
    function toastKecil(t) { var s = $('dkvSt'); if (s) { s.textContent = t; setTimeout(function () { if (s.textContent === t) { s.textContent = ''; } }, 2200); } }
    function adaGayaSemua(fn) { return st.sel.length && st.sel.every(function (k) { var p = pecah(k), s = rabXl.wb.sheets[p[0]]; return fn(s && s.gaya[p[1]] || {}, p); }); }

    /* ---------- sel kosong dibuat bisa diklik + baris / kolom baru yang masih kosong ikut tampil ----------
     * Server hanya menggambar baris dan kolom yang ada isinya, dan sel kosong tidak diberi alamat. Di sini alamatnya dihitung dari posisi sel di tabel,
     * sehingga sel kosong bisa diklik / diisi, dan baris / kolom kosong yang baru disisipkan tampil sebagai sel bergaris putus-putus sampai diisi. */
    function petaTabel(tb) {
        var occ = [], cells = [];
        Array.prototype.forEach.call(tb.rows, function (tr, ri) {
            occ[ri] = occ[ri] || []; var ci = 0;
            Array.prototype.forEach.call(tr.cells, function (td) {
                while (occ[ri][ci]) { ci++; }
                var cs = td.colSpan || 1, rs = td.rowSpan || 1, c = { td: td, tr: tr, ri: ri, ci: ci, cs: cs, rs: rs };
                for (var a = 0; a < rs; a++) { occ[ri + a] = occ[ri + a] || []; for (var b = 0; b < cs; b++) { occ[ri + a][ci + b] = c; } }
                cells.push(c); ci += cs;
            });
        });
        return { occ: occ, cells: cells };
    }
    function infoTabel(tb) {
        var pt = petaTabel(tb), huruf = [], nomor = {}, nk = 0;
        pt.cells.forEach(function (c) {
            nk = Math.max(nk, c.ci + c.cs);
            var a = c.td.getAttribute('data-a'); if (!a) { return; }
            var p = XL.parseAddr(a); if (!p) { return; }
            if (huruf[c.ci] === undefined) { huruf[c.ci] = p.c; }
            if (nomor[c.ri] === undefined) { nomor[c.ri] = p.r; }
        });
        pt.huruf = huruf; pt.nomor = nomor; pt.nk = nk; return pt;
    }
    function lengkapiTabel(tb, sh) {
        var pt = infoTabel(tb), sudah = {};
        // 1. sel kosong di baris yang tampil -> beri alamat
        pt.cells.forEach(function (c) {
            if (c.td.getAttribute('data-a')) { return; }
            var r = pt.nomor[c.ri], k = pt.huruf[c.ci];
            if (r === undefined || k === undefined) { return; }
            c.td.setAttribute('data-a', XL.addr(r, k));
        });
        // 2. kolom kosong baru -> sisipkan kolom penanda
        var kb = ((st.kolBaru || {})[sh] || []).slice().sort(function (a, b) { return a - b; }), kolPos = pt.huruf.slice();
        kb.forEach(function (cn) {
            if (kolPos.indexOf(cn) !== -1) { return; }
            var p = 0; kolPos.forEach(function (v) { if (v !== undefined && v < cn) { p++; } });
            sisipKolom(tb, p, cn, pt); kolPos.splice(p, 0, cn);
            pt = infoTabel(tb); pt.huruf = kolPos.slice();   // letak kolom terbaru
        });
        // 3. baris kosong baru -> sisipkan baris penanda
        var rb = ((st.baru || {})[sh] || []).slice().sort(function (a, b) { return a - b; });
        rb.forEach(function (rn) {
            var inf = infoTabel(tb), huruf = kolPos.length >= inf.huruf.length ? kolPos : inf.huruf, ada = false, sebelum = null;
            inf.cells.forEach(function (c) { var a = c.td.getAttribute('data-a'), p = a && XL.parseAddr(a); if (p && p.r === rn) { ada = true; } });
            if (ada) { return; }
            Object.keys(inf.nomor).map(Number).sort(function (a, b) { return a - b; }).forEach(function (ri) { if (!sebelum && inf.nomor[ri] > rn) { sebelum = tb.rows[ri]; } });
            var tr = document.createElement('tr'), gaya = 'border:1px dashed #60a5fa;background:#eff6ff;padding:1px 3px;font-size:7.5pt;height:14px;';
            for (var k = 0; k < inf.nk; k++) {
                var td = document.createElement('td'); td.setAttribute('style', gaya); td.className = 'dkv-new';
                if (huruf[k] !== undefined) { td.setAttribute('data-a', XL.addr(rn, huruf[k])); }
                tr.appendChild(td);
            }
            if (sebelum) { sebelum.parentNode.insertBefore(tr, sebelum); } else { (tb.tBodies[tb.tBodies.length - 1] || tb).appendChild(tr); }
        });
    }
    function sisipKolom(tb, p, cn, pt) {
        var cols = tb.querySelectorAll('colgroup col'), baru = 10, w = Array.prototype.map.call(cols, function (c) { return parseFloat(c.style.width) || 0; });
        var skala = (100 - baru) / 100;
        Array.prototype.forEach.call(cols, function (c, i) { c.style.width = (w[i] * skala).toFixed(2) + '%'; });
        var kc = document.createElement('col'); kc.style.width = baru + '%';
        if (cols[p]) { cols[p].parentNode.insertBefore(kc, cols[p]); } else { cols[0].parentNode.appendChild(kc); }
        var sudahSpan = {};
        pt.cells.forEach(function (c) { if (c.td.style.width && /%/.test(c.td.style.width) && c.td.style.height === '0px') { c.td.style.width = (parseFloat(c.td.style.width) * skala).toFixed(2) + '%'; } });
        Array.prototype.forEach.call(tb.rows, function (tr, ri) {
            var tutup = pt.occ[ri] && pt.occ[ri][p], melintas = tutup && tutup.ci < p;
            if (melintas) { if (tutup.ri === ri && !sudahSpan[ri + ':' + tutup.ci]) { tutup.td.colSpan = tutup.cs + 1; sudahSpan[ri + ':' + tutup.ci] = true; } return; }
            var r = pt.nomor[ri], td = document.createElement('td'), sebelum = null;
            pt.cells.forEach(function (c) { if (c.tr === tr && !sebelum && c.ci >= p) { sebelum = c.td; } });
            if (r !== undefined) { td.setAttribute('style', 'border:1px dashed #60a5fa;background:#eff6ff;padding:1px 3px;font-size:7.5pt;'); td.className = 'dkv-new'; td.setAttribute('data-a', XL.addr(r, cn)); }
            else { td.setAttribute('style', 'padding:0;border:0;height:0;font-size:1px;line-height:1px;width:' + baru + '%;'); }
            if (sebelum) { tr.insertBefore(td, sebelum); } else { tr.appendChild(td); }
        });
    }
    function geserDaftar(d, op, at, n) {
        var out = [];
        (d || []).forEach(function (v) { if (op === 'ins') { out.push(v >= at ? v + n : v); } else { if (v >= at && v < at + n) { return; } out.push(v >= at + n ? v - n : v); } });
        return out;
    }

    /* ---------- tambah / hapus baris & kolom (mengubah tabel Excel-nya, rumus ikut bergeser) ---------- */
    var undoSt = [];
    function geserKunci(o, ax, op, at, n) {   // alamat sel di pengaturan tampilan (miring / ukuran huruf) ikut bergeser
        if (!o || !o.cell) { return; }
        var baru = {};
        Object.keys(o.cell).forEach(function (a) {
            var p = XL.parseAddr(a); if (!p) { return; }
            var v = ax === 'r' ? p.r : p.c;
            if (op === 'ins') { if (v >= at) { v += n; } } else { if (v >= at && v < at + n) { return; } if (v >= at + n) { v -= n; } }
            baru[ax === 'r' ? XL.addr(v, p.c) : XL.addr(p.r, v)] = o.cell[a];
        });
        o.cell = baru; if (!Object.keys(o.cell).length) { delete o.cell; }
    }
    function struktur(k) {
        simpanKetik();
        if (typeof rabXl === 'undefined' || !rabXl.wb) { return; }
        if (k === 'un') {
            var u = undoSt.pop(); if (!u) { toastKecil('Belum ada yang bisa diurungkan.'); return; }
            rabXl.wb.restore(u.wb); st.opsi = u.opsi; st.sel = u.sel; st.baru = u.baru; st.kolBaru = u.kolBaru; if (rabXl.xg) { rabXl.xg.edited = {}; }
            cat(); render(); return;
        }
        if (!st.sel.length) { toastKecil('Klik sel dulu, lalu pilih tambah / hapus baris atau kolom.'); return; }
        var sh = pecah(st.sel[0])[0], s = rabXl.wb.sheets[sh]; if (!s) { return; }
        var ps = st.sel.filter(function (q) { return pecah(q)[0] === sh; }).map(function (q) { return XL.parseAddr(pecah(q)[1]); }).filter(Boolean);
        if (!ps.length) { return; }
        var r1 = Math.min.apply(null, ps.map(function (p) { return p.r; })), r2 = Math.max.apply(null, ps.map(function (p) { return p.r; }));
        var c1 = Math.min.apply(null, ps.map(function (p) { return p.c; })), c2 = Math.max.apply(null, ps.map(function (p) { return p.c; }));
        var ax = (k === 'ra' || k === 'rb' || k === 'dr') ? 'r' : 'c', op = (k === 'dr' || k === 'dc') ? 'del' : 'ins', at, n;
        if (ax === 'r') { n = r2 - r1 + 1; at = (k === 'rb') ? r2 + 1 : r1; } else { n = c2 - c1 + 1; at = (k === 'kr') ? c2 + 1 : c1; }
        if (op === 'ins' && ax === 'r' && s.nrows + n > 600) { toastKecil('Maksimal 600 baris.'); return; }
        if (op === 'ins' && ax === 'c' && s.ncols + n > 30) { toastKecil('Maksimal 30 kolom.'); return; }
        if (op === 'del' && ((ax === 'r' && n >= s.nrows) || (ax === 'c' && n >= s.ncols))) { toastKecil('Tidak bisa menghapus semuanya.'); return; }
        undoSt.push({ wb: rabXl.wb.state(), opsi: klon(st.opsi), sel: st.sel.slice(), baru: klon(st.baru || {}), kolBaru: klon(st.kolBaru || {}) }); if (undoSt.length > 30) { undoSt.shift(); }
        rabXl.wb.structural(sh, ax, op, at, n);
        var o = ops(sh); geserKunci(o, ax, op, at, n); if (ax === 'c') { delete o.cw; }   // lebar kolom kembali otomatis setelah kolom berubah
        st.baru = st.baru || {}; st.kolBaru = st.kolBaru || {};
        if (ax === 'r') { st.baru[sh] = geserDaftar(st.baru[sh], op, at, n); if (op === 'ins') { for (var q = 0; q < n; q++) { st.baru[sh].push(at + q); } } }
        else { st.kolBaru[sh] = geserDaftar(st.kolBaru[sh], op, at, n); if (op === 'ins') { for (var q2 = 0; q2 < n; q2++) { st.kolBaru[sh].push(at + q2); } } }
        if (rabXl.xg) { rabXl.xg.edited = {}; }
        st.sheet = sh;
        st.sel = op === 'ins' ? [kunci(sh, ax === 'r' ? XL.addr(at, c1) : XL.addr(r1, at))] : [];
        cat(); st.pesan = (op === 'ins' ? (ax === 'r' ? 'Baris kosong ditambahkan. Klik selnya untuk mengisi.' : 'Kolom kosong ditambahkan. Klik selnya untuk mengisi.') : (ax === 'r' ? 'Baris dihapus. Salah? klik Urungkan.' : 'Kolom dihapus. Salah? klik Urungkan.')); render();
    }

    /* ---------- pilih blok (aktif untuk semua halaman yang memakai langkah ini; bisa dimatikan dengan RabXlAdapter.pilihBlok = false) ----------
     * Tarik dari satu sel ke sel lain, atau klik satu sel lalu Shift+klik sel lain: semua sel di antaranya (baris dan kolom sekaligus) terpilih.
     * Ctrl+klik tetap menambah / mengurangi satu sel. Layanan lain tidak memakai ini, jadi perilakunya tidak berubah. */
    var jangkar = null, mouseTekan = false, tarikBlok = false, mouseupPasang = false;
    function blokAktif() { var A = window.RabXlAdapter; return !!(A && A.pilihBlok !== false); }
    function pilihBlok(t1, t2) {
        var w = t1.closest('.dkv-tw'); if (!w || w !== t2.closest('.dkv-tw')) { return; }
        var s = w.getAttribute('data-sh'), r1 = t1.getBoundingClientRect(), r2 = t2.getBoundingClientRect();
        var L = Math.min(r1.left, r2.left), R = Math.max(r1.right, r2.right), T = Math.min(r1.top, r2.top), B = Math.max(r1.bottom, r2.bottom);
        st.sel = [];
        Array.prototype.forEach.call(w.querySelectorAll('td[data-a]'), function (t) {
            var r = t.getBoundingClientRect(), cx = (r.left + r.right) / 2, cy = (r.top + r.bottom) / 2;
            if (cx >= L && cx <= R && cy >= T && cy <= B) { st.sel.push(kunci(s, t.getAttribute('data-a'))); }
        });
        st.sheet = s; lukisPilihan();
    }

    function pasangAcara(box) {
        if (!mouseupPasang) { mouseupPasang = true; document.addEventListener('mouseup', function () { mouseTekan = false; tarikBlok = false; }); }
        box.addEventListener('mouseover', function (e) {
            if (!mouseTekan || !blokAktif() || !jangkar) { return; }
            var tdO = e.target.closest && e.target.closest('#dkvDok td[data-a]');
            if (!tdO || tdO.closest('.dkv-tw') !== jangkar.closest('.dkv-tw')) { return; }
            if (tdO === jangkar && !tarikBlok) { return; }
            tarikBlok = true;
            try { window.getSelection().removeAllRanges(); } catch (x) {}
            var ae = document.activeElement; if (ae && ae.blur && ae.closest && ae.closest('#dkvDok')) { ae.blur(); }
            pilihBlok(jangkar, tdO);
        });
        box.addEventListener('mousedown', function (e) {
            var tb = e.target.closest && e.target.closest('.dkv-b, [data-all], #dkvReset');
            if (tb) {
                e.preventDefault();
                if (tb.hasAttribute('data-a')) { var a = tb.getAttribute('data-a'); ubahGaya(function (g) { g.a = a; }); }
                else if (tb.hasAttribute('data-b')) { var on = !adaGayaSemua(function (g) { return !!g.b; }); ubahGaya(function (g) { if (on) { g.b = 1; } else { delete g.b; } }); }
                else if (tb.hasAttribute('data-i')) {
                    var oni = !st.sel.every(function (k) { var p = pecah(k), c = (ops(p[0]).cell || {})[p[1]]; return c && c.i; });
                    ubahDok(function (c) { if (oni) { c.i = 1; } else { delete c.i; } });
                } else if (tb.hasAttribute('data-p')) { simpanKetik(); var sh = st.sheet || sheetPertama(), o = ops(sh); o.tbl = o.tbl || { w: 100, pos: 'c' }; o.tbl.pos = tb.getAttribute('data-p'); render(); }
                else if (tb.hasAttribute('data-s')) { struktur(tb.getAttribute('data-s')); }
                else if (tb.hasAttribute('data-rc')) { simpanKetik(); var sh2 = st.sheet || sheetPertama(); delete ops(sh2).cw; render(); }
                else if (tb.hasAttribute('data-all')) { simpanKetik(); st.sel = []; Array.prototype.forEach.call(document.querySelectorAll('#dkvDok .dkv-tw'), function (w) { Array.prototype.forEach.call(w.querySelectorAll('td[data-a]'), function (t) { st.sel.push(kunci(w.getAttribute('data-sh'), t.getAttribute('data-a'))); }); }); lukisPilihan(); }
                else if (tb.id === 'dkvReset') { kembalikan(); }
                return;
            }
            var gp = e.target.closest && e.target.closest('.dkv-gp');
            if (gp) { e.preventDefault(); simpanKetik(); mulaiTarik(gp, e); return; }
            var td = e.target.closest && e.target.closest('#dkvDok td[data-a]');
            if (td) {
                var w = td.closest('.dkv-tw'), s = w.getAttribute('data-sh'), k = kunci(s, td.getAttribute('data-a'));
                st.sheet = s; td.setAttribute('data-lama', teksSel(td));
                if (blokAktif() && e.shiftKey && jangkar && jangkar.closest('.dkv-tw') === w) { e.preventDefault(); simpanKetik(); pilihBlok(jangkar, td); return; }
                if (e.ctrlKey || e.metaKey || e.shiftKey) { e.preventDefault(); var ix = st.sel.indexOf(k); if (ix === -1) { st.sel.push(k); } else { st.sel.splice(ix, 1); } jangkar = td; }
                else { st.sel = [k]; jangkar = td; mouseTekan = true; }
                lukisPilihan();
            }
        });
        box.addEventListener('focusin', function (e) { var td = e.target; if (td.getAttribute && td.getAttribute('contenteditable') === 'true' && td.closest('#dkvDok')) { td.setAttribute('data-lama', teksSel(td)); } });
        box.addEventListener('focusout', function (e) {
            var td = e.target; if (!td.getAttribute || td.getAttribute('contenteditable') !== 'true' || !td.closest('#dkvDok')) { return; }
            if (!commit(td)) { return; }
            var r = e.relatedTarget, tf = null;
            if (r && r.getAttribute && r.getAttribute('data-a') && r.closest('.dkv-tw')) { tf = { sh: r.closest('.dkv-tw').getAttribute('data-sh'), a: r.getAttribute('data-a') }; }
            jadwalRender(tf);
        });
        box.addEventListener('keydown', function (e) {
            var td = e.target; if (!td.getAttribute || td.getAttribute('contenteditable') !== 'true') { return; }
            if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); td.blur(); }
            else if (e.key === 'Escape') { td.textContent = td.getAttribute('data-lama') || ''; td.blur(); }
        });
        box.addEventListener('change', function (e) {
            if (e.target.id !== 'dkvFs') { return; }
            var z = parseFloat(e.target.value) || 0;
            if (!st.sel.length) { toastKecil('Klik sel dulu.'); e.target.value = '0'; return; }
            ubahDok(function (c) { if (z) { c.fs = z; } else { delete c.fs; } });
        });
        box.addEventListener('input', function (e) {
            if (e.target.id !== 'dkvW') { return; }
            var sh = st.sheet || sheetPertama(), o = ops(sh); o.tbl = o.tbl || { w: 100, pos: 'c' }; o.tbl.w = +e.target.value; $('dkvWv').textContent = o.tbl.w + '%';
            var w = document.querySelector('#dkvDok .dkv-tw[data-sh="' + sh.replace(/"/g, '\\"') + '"]'); if (w) { gayaWrap(w, o.tbl); }
        });
    }

    function mulaiTarik(gp, e) {
        var wrap = gp.closest('.dkv-tw'), sh = wrap.getAttribute('data-sh'), tb = wrap.querySelector('table'), i = +gp.getAttribute('data-g');
        var cols = Array.prototype.slice.call(tb.querySelectorAll('colgroup col')), awal = cols.map(function (c) { return parseFloat(c.style.width) || 0; }), x0 = e.clientX, W = wrap.offsetWidth || 1;
        var baris0 = tb.querySelector('tr'), tds0 = baris0 ? Array.prototype.slice.call(baris0.children) : [];
        var gps = wrap.querySelectorAll('.dkv-gp'), cur = awal.slice();
        gp.classList.add('drag'); st.sheet = sh;
        var mv = function (ev) {
            var d = (ev.clientX - x0) / W * 100, a = awal[i] + d, b = awal[i + 1] - d, tot = awal[i] + awal[i + 1];
            if (a < 2) { a = 2; b = tot - 2; } if (b < 2) { b = 2; a = tot - 2; }
            cur = awal.slice(); cur[i] = Math.round(a * 100) / 100; cur[i + 1] = Math.round(b * 100) / 100;
            cols.forEach(function (c, q) { c.style.width = cur[q] + '%'; if (tds0.length === cols.length && tds0[q]) { tds0[q].style.width = cur[q] + '%'; } });
            var x = 0; Array.prototype.forEach.call(gps, function (g, q) { x += cur[q]; g.style.left = x + '%'; });
        };
        var up = function () {
            document.removeEventListener('mousemove', mv); document.removeEventListener('mouseup', up); gp.classList.remove('drag');
            ops(sh).cw = cur.slice();
        };
        document.addEventListener('mousemove', mv); document.addEventListener('mouseup', up);
    }

    function kembalikan() {
        simpanKetik();
        st.opsi = {};
        Object.keys(st.gayaAwal).forEach(function (n) { if (rabXl.wb.sheets[n]) { rabXl.wb.sheets[n].gaya = klon(st.gayaAwal[n]); } });
        cat(); render();
    }
})();
