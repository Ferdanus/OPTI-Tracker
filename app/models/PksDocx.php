<?php
/**
 * PksDocx
 *
 * Mengisi template PKS (.docx berplaceholder {{...}}) lalu mengembalikan isi file .docx.
 * Template: storage/templates/pks_selulosa_template.docx (bisa diedit di Word; jangan mengubah teks {{...}}).
 *
 * Jenis penanda di template:
 *   {{kunci}}               diganti nilai teks
 *   {{?kunci}}              di awal paragraf: paragraf HANYA dipertahankan kalau nilainya ada (bool true / teks tidak kosong)
 *   {{ruang_lingkup_item}}  satu paragraf berpenomoran, digandakan sesuai jumlah poin ruang lingkup
 *   {{logo_klien}}          diganti gambar logo klien (kotak yang sama dengan logo Kemenperin), atau dihapus
 *
 * Butuh ekstensi PHP zip (ZipArchive). Kompatibel PHP 7.2.
 */
class PksDocx {

    const REL_GAMBAR = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image';
    const PARAGRAF   = '/<w:p[ >].*?<\/w:p>/s';   // "<w:p " atau "<w:p>" (bukan <w:pPr>)

    /**
     * @param string      $templatePath path template .docx
     * @param array       $data         nilai: kunci => teks; 'ruang_lingkup' => array teks; 'sampel' => bool
     * @param string|null $logoPath     path logo klien (PNG/JPG) atau null
     * @return string     isi file .docx (biner)
     */
    public static function buat($templatePath, array $data, $logoPath = null) {
        if (!class_exists('ZipArchive')) {
            throw new \RuntimeException('Ekstensi PHP zip belum aktif. Aktifkan extension=zip di php.ini lalu restart server.');
        }
        if (!is_file($templatePath)) {
            throw new \RuntimeException('Template PKS tidak ditemukan: ' . $templatePath);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'pks');
        if (!copy($templatePath, $tmp)) {
            throw new \RuntimeException('Gagal menyalin template PKS.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            throw new \RuntimeException('Template PKS bukan file .docx yang valid.');
        }

        try {
            $xml = $zip->getFromName('word/document.xml');
            if ($xml === false) {
                throw new \RuntimeException('word/document.xml tidak ditemukan di template.');
            }

            $xml = self::terapkanKondisi($xml, $data);
            $xml = self::hapusKeteranganKosong($xml, $data);
            $xml = self::hapusBaris($xml, isset($data['_hapus_baris']) ? (array) $data['_hapus_baris'] : []);
            $xml = self::ulangParagraf($xml, '{{ruang_lingkup_item}}', isset($data['ruang_lingkup']) ? (array) $data['ruang_lingkup'] : []);
            $xml = self::pasangLogo($zip, $xml, $logoPath);
            foreach (['judul', 'alamat_perusahaan', 'alamat_notif', 'kepala_alamat'] as $kunciRich) {
                if (isset($data[$kunciRich])) {
                    $xml = self::gantiRich($xml, $kunciRich, self::barisDariTeks($data[$kunciRich]));
                }
            }

            foreach ($data as $kunci => $nilai) {
                if (is_scalar($nilai)) {
                    $xml = str_replace('{{' . $kunci . '}}', self::esc($nilai), $xml);
                }
            }

            if (preg_match('/\{\{[^}]+\}\}/', $xml, $sisa)) {
                throw new \RuntimeException('Penanda template belum terisi: ' . $sisa[0]);
            }

            $zip->addFromString('word/document.xml', $xml);
            $zip->close();
            $isi = file_get_contents($tmp);
        } catch (\Exception $e) {
            @$zip->close();
            @unlink($tmp);
            throw $e;
        }

        @unlink($tmp);
        return $isi;
    }

    /** Teks keterangan yang menempel di belakang {{kunci}} (mis. "(Nomor Pihak Pertama)") dibuang kalau nilai kunci itu kosong; "NOMOR :" di depannya tetap. */
    protected static function hapusKeteranganKosong($xml, array $data) {
        $daftar = (isset($data['_hapus_ket_jika_kosong']) && is_array($data['_hapus_ket_jika_kosong'])) ? $data['_hapus_ket_jika_kosong'] : [];
        foreach ($daftar as $k => $ket) {
            if (trim((string) (isset($data[$k]) ? $data[$k] : '')) === '') {
                $xml = str_replace('{{' . $k . '}}' . $ket, '{{' . $k . '}}', $xml);
            }
        }
        return $xml;
    }

    /** Hapus baris tabel (<w:tr>) yang memuat {{kunci}} untuk tiap kunci di daftar (isian opsional yang dikosongkan: barisnya tidak ikut tampil). */
    protected static function hapusBaris($xml, array $kunci) {
        foreach ($kunci as $k) {
            $penanda = '{{' . $k . '}}';
            $pos = strpos($xml, $penanda);
            if ($pos === false) { continue; }
            $awal = max((int) strrpos(substr($xml, 0, $pos), '<w:tr '), (int) strrpos(substr($xml, 0, $pos), '<w:tr>'));
            $akhir = strpos($xml, '</w:tr>', $pos);
            if ($awal <= 0 || $akhir === false) { continue; }
            $xml = substr($xml, 0, $awal) . substr($xml, $akhir + 7);
        }
        return $xml;
    }

    /** Paragraf berpenanda {{?kunci}}: hapus paragraf kalau nilainya kosong, kalau ada buang penandanya saja. */
    protected static function terapkanKondisi($xml, array $data) {
        return preg_replace_callback(self::PARAGRAF, function ($m) use ($data) {
            $p = $m[0];
            if (!preg_match('/\{\{\?([a-z_]+)\}\}/', $p, $k)) {
                return $p;
            }
            $nilai = isset($data[$k[1]]) ? $data[$k[1]] : null;
            $ada = is_bool($nilai) ? $nilai : (trim((string) $nilai) !== '');
            return $ada ? str_replace($k[0], '', $p) : '';
        }, $xml);
    }

    /**
     * Paragraf poin bernomor milik template (numId level 0, "(1)") disesuaikan untuk sub-poin:
     * a = level 1 daftar yang sama (a., b., c.; Word mengulang hurufnya tiap poin utama) dan menjorok satu tingkat;
     * b = tanpa penomoran, diawali bullet + tab, menjorok satu tingkat.
     * $label: penomoran ditulis sebagai teks (format penomoran pilihan pengguna: 1. a. A. i. I.) menggantikan penomoran otomatis Word.
     * Dipakai untuk poin utama maupun sub-poin huruf; null = pakai penomoran template.
     */
    protected static function sesuaikanTipe($p, $tp, $penanda, $label = null) {
        if ($tp === 'p') {
            // paragraf biasa (penomoran dimatikan): tanpa nomor dan tanpa jorokan
            $p = preg_replace('#<w:numPr>.*?</w:numPr>#s', '', $p, 1);
            return preg_replace('#<w:ind w:left="\d+" w:hanging="\d+"/>#', '<w:ind w:left="0" w:firstLine="0"/>', $p, 1);
        }
        if ($tp !== 'a' && $tp !== 'b' && $label === null) { return $p; }
        if ($tp === 'a' || $tp === 'b') {
            $p = preg_replace_callback('#<w:ind w:left="(\d+)" w:hanging="(\d+)"/>#', function ($m) {
                return '<w:ind w:left="' . ((int) $m[1] + (int) $m[2]) . '" w:hanging="' . (int) $m[2] . '"/>';
            }, $p, 1);
        }
        if ($tp === 'a' && $label === null) {
            return preg_replace('#(<w:numPr><w:ilvl w:val=")0(")#', '${1}1${2}', $p, 1);
        }
        $teksLabel = ($label !== null) ? $label : "\u{2022}";
        $p = preg_replace('#<w:numPr>.*?</w:numPr>#s', '', $p, 1);
        return preg_replace_callback(
            '#<w:r(?:\s[^>]*)?>((?:<w:rPr>(?:(?!</w:rPr>).)*</w:rPr>)?)<w:t(?:\s[^>]*)?>' . preg_quote($penanda, '#') . '</w:t></w:r>#s',
            function ($m) use ($teksLabel) {
                return '<w:r>' . $m[1] . '<w:t xml:space="preserve">' . self::escXml($teksLabel) . '</w:t></w:r><w:r>' . $m[1] . '<w:tab/></w:r>' . $m[0];
            },
            $p, 1
        );
    }

    /** Label nomor untuk format penomoran pilihan: 1 -> "1.", a -> "a.", A -> "A.", i -> "i.", I -> "I.". */
    public static function labelNomor($n, $fmt) {
        $n = max(1, (int) $n);
        if ($fmt === 'a' || $fmt === 'A') {
            $h = '';
            for ($x = $n; $x > 0; $x = intdiv($x - 1, 26)) { $h = chr(97 + (($x - 1) % 26)) . $h; }
            return ($fmt === 'A' ? strtoupper($h) : $h) . '.';
        }
        if ($fmt === 'i' || $fmt === 'I') {
            $r = ''; $q = $n;
            foreach ([1000 => 'm', 900 => 'cm', 500 => 'd', 400 => 'cd', 100 => 'c', 90 => 'xc', 50 => 'l', 40 => 'xl', 10 => 'x', 9 => 'ix', 5 => 'v', 4 => 'iv', 1 => 'i'] as $nilai => $rom) {
                while ($q >= $nilai) { $r .= $rom; $q -= $nilai; }
            }
            return ($fmt === 'I' ? strtoupper($r) : $r) . '.';
        }
        return $n . '.';
    }

    /** Gandakan paragraf yang memuat $penanda, satu per item. Daftar kosong: penanda dibuang (satu baris kosong). */
    protected static function ulangParagraf($xml, $penanda, array $items) {
        return preg_replace_callback(self::PARAGRAF, function ($m) use ($penanda, $items) {
            $p = $m[0];
            if (strpos($p, $penanda) === false) {
                return $p;
            }
            // paraId/textId harus unik di dokumen; salinan tidak membawanya
            $p = preg_replace('/\s+w14:(?:paraId|textId)="[^"]*"/', '', $p);
            if (empty($items)) {
                return str_replace($penanda, '', $p);
            }
            $hasil = '';
            $kUtama = 0; $kHuruf = 0;
            foreach ($items as $item) {
                if (is_array($item) && isset($item['tp'])) {
                    // poin berjenis: n = bernomor (1), a = sub-poin huruf, b = sub-poin bullet
                    $fmt = isset($item['f']) ? (string) $item['f'] : '';
                    if ($item['tp'] === 'n') { $kUtama++; $kHuruf = 0; } elseif ($item['tp'] === 'a') { $kHuruf++; }
                    $label = null;   // format penomoran pilihan: nomor ditulis sebagai teks (bawaan "(1)" tetap memakai penomoran template)
                    if ($fmt !== '' && $item['tp'] === 'n') { $label = self::labelNomor($kUtama, $fmt); }
                    elseif ($fmt !== '' && $item['tp'] === 'a') { $label = self::labelNomor($kHuruf, 'a'); }
                    $hasil .= self::gantiRich(self::sesuaikanTipe($p, $item['tp'], $penanda, $label), trim($penanda, '{}'), [$item['runs']]);
                } elseif (is_array($item)) {
                    $hasil .= self::gantiRich($p, trim($penanda, '{}'), [$item]);   // satu poin = satu baris berformat
                } else {
                    $hasil .= str_replace($penanda, self::esc($item), $p);
                }
            }
            return $hasil;
        }, $xml);
    }

    /** Ganti penanda {{logo_klien}} dengan gambar mengambang berukuran sama dengan logo Kemenperin (anchor pertama di template). */
    protected static function pasangLogo(\ZipArchive $zip, $xml, $logoPath) {
        $penanda = '<w:r><w:t>{{logo_klien}}</w:t></w:r>';
        if (strpos($xml, $penanda) === false) {
            throw new \RuntimeException('Penanda {{logo_klien}} tidak ada di template.');
        }
        if (!$logoPath || !is_file($logoPath)) {
            return str_replace($penanda, '', $xml);
        }

        $info = @getimagesize($logoPath);
        if (!$info || ($info[2] !== IMAGETYPE_PNG && $info[2] !== IMAGETYPE_JPEG) || $info[0] < 1 || $info[1] < 1) {
            return str_replace($penanda, '', $xml);
        }
        $ext  = ($info[2] === IMAGETYPE_PNG) ? 'png' : 'jpeg';
        $nama = 'logo_klien.' . $ext;
        $rid  = 'rIdLogoKlien';

        // Kotak logo = ukuran dan posisi vertikal logo Kemenperin di template
        $boxW = 2376805; $boxH = 821690; $posY = -629285;
        if (preg_match('/<wp:anchor.*?<wp:positionV[^>]*><wp:posOffset>(-?\d+)<\/wp:posOffset>.*?<wp:extent cx="(\d+)" cy="(\d+)"/s', $xml, $e)) {
            $posY = (int) $e[1]; $boxW = (int) $e[2]; $boxH = (int) $e[3];
        }

        $rasio = $info[0] / $info[1];
        if (abs($rasio - $boxW / $boxH) < 0.02) {
            // Logo sudah berrasio kotak (hasil konversi PNG): pakai ukuran kotak persis, 6,6 x 2,28 cm.
            $cx = $boxW;
            $cy = $boxH;
        } elseif ($rasio >= $boxW / $boxH) {
            $cx = $boxW;
            $cy = (int) round($boxW / $rasio);
        } else {
            $cy = $boxH;
            $cx = (int) round($boxH * $rasio);
        }
        $offsetY = $posY + (int) round(($boxH - $cy) / 2);

        $gambar = '<w:r><w:drawing><wp:anchor distT="0" distB="0" distL="114300" distR="114300" simplePos="0" relativeHeight="251660289" behindDoc="0" locked="0" layoutInCell="1" allowOverlap="1">'
            . '<wp:simplePos x="0" y="0"/><wp:positionH relativeFrom="column"><wp:posOffset>0</wp:posOffset></wp:positionH>'
            . '<wp:positionV relativeFrom="paragraph"><wp:posOffset>' . $offsetY . '</wp:posOffset></wp:positionV>'
            . '<wp:extent cx="' . $cx . '" cy="' . $cy . '"/><wp:effectExtent l="0" t="0" r="0" b="0"/><wp:wrapNone/>'
            . '<wp:docPr id="9001" name="Logo Klien"/>'
            . '<wp:cNvGraphicFramePr><a:graphicFrameLocks xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" noChangeAspect="1"/></wp:cNvGraphicFramePr>'
            . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:nvPicPr><pic:cNvPr id="9001" name="' . $nama . '"/><pic:cNvPicPr/></pic:nvPicPr>'
            . '<pic:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
            . '</pic:pic></a:graphicData></a:graphic></wp:anchor></w:drawing></w:r>';

        $rels = $zip->getFromName('word/_rels/document.xml.rels');
        $ct   = $zip->getFromName('[Content_Types].xml');
        if ($rels === false || $ct === false) {
            throw new \RuntimeException('Struktur .docx template tidak lengkap (rels atau content types).');
        }
        $rels = str_replace('</Relationships>', '<Relationship Id="' . $rid . '" Type="' . self::REL_GAMBAR . '" Target="media/' . $nama . '"/></Relationships>', $rels);
        if (stripos($ct, 'Extension="' . $ext . '"') === false) {
            $ct = preg_replace('/(<Types[^>]*>)/', '$1<Default Extension="' . $ext . '" ContentType="image/' . $ext . '"/>', $ct, 1);
        }

        $zip->addFromString('word/media/' . $nama, file_get_contents($logoPath));
        $zip->addFromString('word/_rels/document.xml.rels', $rels);
        $zip->addFromString('[Content_Types].xml', $ct);

        return str_replace($penanda, $gambar, $xml);
    }

    /* ============================================================
     * TEKS BERFORMAT (editor kotak teks: tebal, miring, garis bawah)
     * Nilai tersimpan = teks biasa, atau HTML sederhana (<div> per baris, <b> <i> <u>).
     * ============================================================ */

    /** Apakah nilai memuat markup sederhana dari editor. */
    public static function adaMarkup($v) {
        return (bool) preg_match('/<\/?(?:b|i|u|div|p|br|strong|em|span|font|ul|ol|li)\b/i', (string) $v);
    }

    /** Teks polos satu baris (daftar run). */
    public static function teksBaris(array $baris) {
        $t = '';
        foreach ($baris as $r) { $t .= $r['t']; }
        return trim($t);
    }

    /** Nilai (teks biasa atau HTML editor) -> daftar baris; tiap baris = daftar run ['t','b','i','u']. */
    public static function barisDariTeks($v) {
        return array_map(function ($x) { return $x['runs']; }, self::urai($v));
    }

    /**
     * Seperti barisDariTeks, tapi tiap baris membawa jenis poinnya: [['tp' => 'n'|'a'|'b', 'runs' => [...]], ...].
     * n = poin bernomor (1), a = sub-poin huruf (a.), b = sub-poin bullet. Jenis dibaca dari atribut data-t pada <div> editor
     * (atau dari <ol type="a"> / <ul> bila nilainya ditempel dari tempat lain). Teks biasa selalu n.
     */
    public static function barisBertipe($v) {
        return self::urai($v);
    }

    protected static function urai($v) {
        $v = (string) $v;
        $lines = [];
        $tipe = [];
        $fmts = [];
        if (!self::adaMarkup($v)) {
            foreach (preg_split('/\R/u', $v) as $b) {
                $lines[] = [['t' => $b, 'b' => false, 'i' => false, 'u' => false, 'z' => 0]];
                $tipe[] = 'n';
            }
            return self::rapikanBaris($lines, $tipe);
        }
        if (!class_exists('DOMDocument')) {
            $v = str_ireplace(['</div>', '</p>', '<br>', '<br/>', '<br />'], "\n", $v);
            foreach (preg_split('/\R/u', html_entity_decode(strip_tags($v), ENT_QUOTES, 'UTF-8')) as $b) {
                $lines[] = [['t' => $b, 'b' => false, 'i' => false, 'u' => false, 'z' => 0]];
                $tipe[] = 'n';
            }
            return self::rapikanBaris($lines, $tipe);
        }

        $pakaiErr = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body>' . $v . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($pakaiErr);
        $body = $doc->getElementsByTagName('body')->item(0);
        if (!$body) { return []; }

        $cur = null;
        $tpNow = 'n';
        $fNow = '';
        $ambil = function () use (&$lines, &$tipe, &$fmts, &$cur, &$tpNow, &$fNow) {
            if ($cur === null) { $lines[] = []; $tipe[] = $tpNow; $fmts[] = $fNow; $cur = count($lines) - 1; }
            return $cur;
        };
        $walk = function ($node, $b, $i, $u, $z) use (&$walk, &$lines, &$cur, &$tpNow, &$fNow, $ambil) {
            foreach ($node->childNodes as $c) {
                if ($c->nodeType === XML_TEXT_NODE) {
                    $t = preg_replace('/[\r\n\t]+/', ' ', str_replace("\xC2\xA0", ' ', (string) $c->nodeValue));
                    if ($t === '') { continue; }
                    $k = $ambil();
                    $lines[$k][] = ['t' => $t, 'b' => $b, 'i' => $i, 'u' => $u, 'z' => $z];
                    continue;
                }
                if ($c->nodeType !== XML_ELEMENT_NODE) { continue; }
                $tag = strtolower($c->nodeName);
                if ($tag === 'script' || $tag === 'style') { continue; }
                if ($tag === 'br') { $ambil(); $cur = null; continue; }
                if (in_array($tag, ['div', 'p', 'li', 'ul', 'ol'], true)) {
                    $cur = null;
                    $simpanTp = $tpNow;
                    $simpanF = $fNow;
                    $df = ($c instanceof \DOMElement && $c->hasAttribute('data-f')) ? (string) $c->getAttribute('data-f') : '';
                    if (in_array($df, ['1', 'a', 'A', 'i', 'I'], true)) { $fNow = $df; }
                    $dt = ($c instanceof \DOMElement && $c->hasAttribute('data-t')) ? strtolower((string) $c->getAttribute('data-t')) : '';
                    if ($dt === 'a' || $dt === 'b' || $dt === 'n' || $dt === 'p') {
                        $tpNow = $dt;
                    } elseif ($tag === 'ul') {
                        $tpNow = 'b';
                    } elseif ($tag === 'ol') {
                        $ty = ($c instanceof \DOMElement) ? strtolower((string) $c->getAttribute('type') . ' ' . (string) $c->getAttribute('style')) : '';
                        $tpNow = (strpos($ty, 'a') === 0 || strpos($ty, 'lower-alpha') !== false) ? 'a' : 'n';
                    }
                    $walk($c, $b, $i, $u, $z);
                    $tpNow = $simpanTp;
                    $fNow = $simpanF;
                    $cur = null;
                    continue;
                }
                $nb = $b; $ni = $i; $nu = $u; $nz = $z;
                if ($tag === 'b' || $tag === 'strong') { $nb = true; }
                if ($tag === 'i' || $tag === 'em') { $ni = true; }
                if ($tag === 'u') { $nu = true; }
                if ($c instanceof \DOMElement && $c->hasAttribute('style')) {
                    $st = strtolower((string) $c->getAttribute('style'));
                    if (preg_match('/font-weight\s*:\s*(bold|[6-9]00)/', $st)) { $nb = true; }
                    if (preg_match('/font-style\s*:\s*italic/', $st)) { $ni = true; }
                    if (preg_match('/text-decoration[^;]*underline/', $st)) { $nu = true; }
                    if (preg_match('/font-size\s*:\s*([0-9.]+)\s*(pt|px)/', $st, $zm)) {
                        $zv = (float) $zm[1] * ($zm[2] === 'px' ? 0.75 : 1);
                        if ($zv >= 6 && $zv <= 72) { $nz = round($zv * 2) / 2; }
                    }
                }
                $walk($c, $nb, $ni, $nu, $nz);
            }
        };
        $walk($body, false, false, false, 0);
        return self::rapikanBaris($lines, $tipe, $fmts);
    }

    /**
     * Gabungkan run bergaya sama, rapikan spasi tepi baris, buang baris kosong di ujung.
     * @return array [['tp' => jenis poin, 'runs' => daftar run], ...]
     */
    protected static function rapikanBaris(array $lines, array $tipe = [], array $fmts = []) {
        $hasil = [];
        foreach ($lines as $idx => $runs) {
            $g = [];
            foreach ($runs as $r) {
                if ($r['t'] === '') { continue; }
                $n = count($g);
                if (!isset($r['z'])) { $r['z'] = 0; }
                if ($n && $g[$n - 1]['b'] === $r['b'] && $g[$n - 1]['i'] === $r['i'] && $g[$n - 1]['u'] === $r['u'] && $g[$n - 1]['z'] === $r['z']) {
                    $g[$n - 1]['t'] .= $r['t'];
                } else {
                    $g[] = $r;
                }
            }
            if ($g) {
                $g[0]['t'] = ltrim($g[0]['t']);
                $n = count($g);
                $g[$n - 1]['t'] = rtrim($g[$n - 1]['t']);
                $g = array_values(array_filter($g, function ($r) { return $r['t'] !== ''; }));
            }
            $tp = isset($tipe[$idx]) ? $tipe[$idx] : 'n';
            $hasil[] = ['tp' => ($tp === 'a' || $tp === 'b' || $tp === 'p') ? $tp : 'n', 'runs' => $g, 'f' => isset($fmts[$idx]) ? $fmts[$idx] : ''];
        }
        while ($hasil && self::teksBaris($hasil[0]['runs']) === '') { array_shift($hasil); }
        while ($hasil && self::teksBaris($hasil[count($hasil) - 1]['runs']) === '') { array_pop($hasil); }
        return $hasil;
    }

    /** Bentuk simpan baku: teks biasa kalau tanpa format, kalau berformat HTML sederhana. '' kalau kosong. */
    public static function kanonik($v, $maks) {
        $baris = self::barisBertipe($v);
        if (!$baris) { return ''; }
        $adaGaya = false;
        $plain = [];
        foreach ($baris as $bt) {
            $plain[] = self::teksBaris($bt['runs']);
            if ($bt['tp'] !== 'n' || $bt['f'] !== '') { $adaGaya = true; }
            foreach ($bt['runs'] as $r) { if ($r['b'] || $r['i'] || $r['u'] || $r['z']) { $adaGaya = true; } }
        }
        $teks = implode("\n", $plain);
        if (!$adaGaya && !self::adaMarkup($teks)) {
            return mb_substr($teks, 0, $maks, 'UTF-8');
        }
        $html = '';
        foreach ($baris as $bt) {
            $isi = '';
            foreach ($bt['runs'] as $r) {
                $x = htmlspecialchars($r['t'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                if ($r['u']) { $x = '<u>' . $x . '</u>'; }
                if ($r['i']) { $x = '<i>' . $x . '</i>'; }
                if ($r['b']) { $x = '<b>' . $x . '</b>'; }
                if ($r['z']) { $x = '<span style="font-size:' . rtrim(rtrim(number_format((float) $r['z'], 1, '.', ''), '0'), '.') . 'pt">' . $x . '</span>'; }
                $isi .= $x;
            }
            $html .= '<div' . ($bt['tp'] !== 'n' ? ' data-t="' . $bt['tp'] . '"' : '') . ($bt['f'] !== '' ? ' data-f="' . $bt['f'] . '"' : '') . '>' . ($isi !== '' ? $isi : '<br>') . '</div>';
        }
        if (mb_strlen($html, 'UTF-8') > $maks) {
            return mb_substr($teks, 0, $maks, 'UTF-8');   // terlalu panjang: format dibuang supaya muat di kolom
        }
        return $html;
    }

    /** Sisipkan elemen rPr (b/i/u) sesuai urutan skema OOXML. */
    protected static function rprGaya($rPr, $b, $i, $u, $z = 0) {
        if (!$b && !$i && !$u && !$z) { return $rPr; }
        if ($rPr === '') { $rPr = '<w:rPr></w:rPr>'; }
        $sisip = function ($rPr, $tag, array $setelah, $cek) {
            if (preg_match('#<' . $cek . '(?:\s[^>]*)?/?>#', $rPr)) { return $rPr; }
            foreach ($setelah as $pola) {
                if (preg_match_all('#' . $pola . '#', $rPr, $mm, PREG_OFFSET_CAPTURE) && $mm[0]) {
                    $akhir = end($mm[0]);
                    $pos = $akhir[1] + strlen($akhir[0]);
                    return substr($rPr, 0, $pos) . $tag . substr($rPr, $pos);
                }
            }
            return preg_replace('#<w:rPr>#', '<w:rPr>' . $tag, $rPr, 1);
        };
        if ($b) {
            $rPr = $sisip($rPr, '<w:b/>', ['<w:rFonts[^>]*/>', '<w:rStyle[^>]*/>'], 'w:b');
            $rPr = $sisip($rPr, '<w:bCs/>', ['<w:b/>'], 'w:bCs');
        }
        if ($i) {
            $rPr = $sisip($rPr, '<w:i/>', ['<w:bCs/>', '<w:b/>', '<w:rFonts[^>]*/>', '<w:rStyle[^>]*/>'], 'w:i');
            $rPr = $sisip($rPr, '<w:iCs/>', ['<w:i/>'], 'w:iCs');
        }
        if ($z) {
            // ukuran huruf (setengah poin): ganti sz/szCs milik template, letakkan sebelum highlight/u/dst sesuai urutan skema OOXML
            $hp = (int) round($z * 2);
            $rPr = preg_replace('#<w:sz(?:Cs)?\s[^>]*/>#', '', $rPr);
            $sz = '<w:sz w:val="' . $hp . '"/><w:szCs w:val="' . $hp . '"/>';
            if (preg_match('#<w:(?:highlight|u|effect|bdr|shd|fitText|vertAlign|rtl|cs|em|lang|eastAsianLayout|specVanish|oMath)\b|<w14:#', $rPr, $mz, PREG_OFFSET_CAPTURE)) {
                $pz = $mz[0][1];
                $rPr = substr($rPr, 0, $pz) . $sz . substr($rPr, $pz);
            } else {
                $rPr = str_replace('</w:rPr>', $sz . '</w:rPr>', $rPr);
            }
        }
        if ($u && !preg_match('#<w:u(?:\s[^>]*)?/?>#', $rPr)) {
            if (preg_match('#<w:(?:effect|bdr|shd|fitText|vertAlign|rtl|cs|em|lang|eastAsianLayout|specVanish|oMath)\b|<w14:#', $rPr, $mm, PREG_OFFSET_CAPTURE)) {
                $pos = $mm[0][1];
                $rPr = substr($rPr, 0, $pos) . '<w:u w:val="single"/>' . substr($rPr, $pos);
            } else {
                $rPr = str_replace('</w:rPr>', '<w:u w:val="single"/></w:rPr>', $rPr);
            }
        }
        return $rPr;
    }

    protected static function escXml($t) {
        return htmlspecialchars((string) $t, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Daftar baris berformat -> deretan run Word (antar baris: <w:br/>). */
    protected static function runDariBaris($rPr, array $baris) {
        $out = '';
        foreach ($baris as $n => $b) {
            if ($n > 0) { $out .= '<w:r>' . $rPr . '<w:br/></w:r>'; }
            foreach ($b as $r) {
                $out .= '<w:r>' . self::rprGaya($rPr, $r['b'], $r['i'], $r['u'], isset($r['z']) ? $r['z'] : 0) . '<w:t xml:space="preserve">' . self::escXml($r['t']) . '</w:t></w:r>';
            }
        }
        return $out;
    }

    /** Ganti run yang memuat {{kunci}} dengan run berformat (teks di sekitar penanda tetap dipertahankan). */
    protected static function gantiRich($xml, $kunci, array $baris) {
        $penanda = '{{' . $kunci . '}}';
        if (strpos($xml, $penanda) === false) { return $xml; }
        return preg_replace_callback(
            '#<w:r(?:\s[^>]*)?>((?:<w:rPr>(?:(?!</w:rPr>).)*</w:rPr>)?)<w:t(?:\s[^>]*)?>([^<]*)</w:t></w:r>#s',
            function ($m) use ($penanda, $baris) {
                if (strpos($m[2], $penanda) === false) { return $m[0]; }
                $rPr = $m[1];
                $pos = strpos($m[2], $penanda);
                $pre = substr($m[2], 0, $pos);
                $post = substr($m[2], $pos + strlen($penanda));
                $out = '';
                if ($pre !== '') { $out .= '<w:r>' . $rPr . '<w:t xml:space="preserve">' . $pre . '</w:t></w:r>'; }
                $out .= self::runDariBaris($rPr, $baris);
                if ($post !== '') { $out .= '<w:r>' . $rPr . '<w:t xml:space="preserve">' . $post . '</w:t></w:r>'; }
                return $out;
            },
            $xml
        );
    }

    /** Escape XML; baris baru di dalam nilai menjadi <w:br/>. */
    protected static function esc($nilai) {
        $s = htmlspecialchars((string) $nilai, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return str_replace(["\r\n", "\r", "\n"], '</w:t><w:br/><w:t xml:space="preserve">', $s);
    }
}