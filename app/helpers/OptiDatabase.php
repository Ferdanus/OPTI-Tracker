<?php

/**
 * OptiDatabase
 * Extends Fat-Free DB\SQL to support pure dual-database architecture:
 * - Operational OPTI tables are located in `silopti2026`.
 * - Shared master tables (`tb_customer`, `tb_arsipuser`, `tb_arsipsurat`, `tb_hari_libur`, `tb_surat_keluar`, `tb_penerimaan_contoh`)
 *   remain physically in `sil2020` without requiring SQL Views in `silopti2026`.
 */
class OptiDatabase extends \DB\SQL {
    protected static $sharedTables = [
        'tb_customer',
        'tb_arsipuser',
        'tb_arsipsurat',
        'tb_hari_libur',
        'tb_tanggal_libur',
        'tb_surat_keluar',
        'tb_penerimaan_contoh'   // sumber order PO Pengujian (penerimaan contoh)
    ];

    public function exec($cmds, $args = null, $ttl = 0, $log = true, $stamp = false) {
        if (is_string($cmds)) {
            $cmds = $this->rewriteSharedTables($cmds);
        } elseif (is_array($cmds)) {
            foreach ($cmds as &$c) {
                if (is_string($c)) $c = $this->rewriteSharedTables($c);
            }
            unset($c);
        }
        return parent::exec($cmds, $args, $ttl, $log, $stamp);
    }

    protected function getSekretariatDbName(): string {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $cached = 'sil2020';
        if (class_exists('\Base')) {
            $f3 = \Base::instance();
            $dns = (string)($f3->get('db_sippisan_dns') ?: $f3->get('db_sekretariat_dns'));
            if ($dns !== '' && preg_match('/dbname=([^;]+)/i', $dns, $m)) {
                $name = trim($m[1]);
                if ($name !== '') {
                    $cached = $name;
                }
            }
        }
        return $cached;
    }

    public function schema($table, $fields = null, $ttl = 60) {
        $cleanTable = trim($table, '`');
        if (in_array($cleanTable, self::$sharedTables)) {
            $oldDb = $this->dbname;
            $this->dbname = $this->getSekretariatDbName();
            $res = parent::schema($cleanTable, $fields, $ttl);
            $this->dbname = $oldDb;
            return $res;
        }
        return parent::schema($table, $fields, $ttl);
    }

    public function quotekey($key, $split = true) {
        $cleanKey = trim($key, '`');
        if (in_array($cleanKey, self::$sharedTables)) {
            $key = $this->getSekretariatDbName() . '.' . $cleanKey;
        }
        return parent::quotekey($key, $split);
    }

    protected function rewriteSharedTables(string $sql): string {
        $sekDb = $this->getSekretariatDbName();
        $mainDb = !empty($this->dbname) ? $this->dbname : 'silopti2026';
        $tables = implode('|', self::$sharedTables);
        // 1. Pastikan tabel master sekretariat selalu diarahkan ke database sekretariat (default: sil2020)
        $sql = preg_replace('/(?<![a-zA-Z0-9_])(?:`?(?:silopti2026|silopti_2026|sil2020)`?\.)?`?(' . $tables . ')`?(?!\w)/i', '`' . $sekDb . '`.`$1`', $sql);
        // 2. Pengaman: jika ada query yang masih menulis prefix silopti2026/silopti_2026 secara eksplisit, arahkan otomatis ke dbname aktif di config.ini
        if (strcasecmp($mainDb, 'silopti2026') !== 0) {
            $sql = preg_replace('/(?<![a-zA-Z0-9_])`?(?:silopti2026|silopti_2026)`?\./i', '`' . $mainDb . '`.', $sql);
        }
        return $sql;
    }
}
