<?php

namespace App\Helpers;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Unduhan .xlsx satu lembar: baris judul lalu data.
 *
 * Ditulis langsung baris demi baris, bukan lewat PhpSpreadsheet: objek per sel membuat history
 * print satu hari (±30 ribu baris × 19 kolom) butuh ±590 MB dan ±6 menit, sehingga ekspor hari
 * biasa gagal di batas memori. Dengan cara ini memori tidak bergantung pada jumlah baris.
 */
class ExcelExportHelper
{
    /**
     * Stream a simple one-sheet xlsx (header row + data rows) as a download.
     *
     * @param string $title     Sheet title / report title
     * @param array  $headers   Column headers
     * @param array  $rows      Rows, each an array of values in header order
     * @param string $filename  Downloaded file name
     */
    public static function download(string $title, array $headers, array $rows, string $filename): StreamedResponse
    {
        $file = self::tulis($title, $headers, $rows);

        return response()->streamDownload(function () use ($file) {
            readfile($file);
            @unlink($file);
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Length' => (string) filesize($file),
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /** Tulis ke file sementara dan kembalikan lokasinya; pemanggil yang menghapusnya. */
    public static function tulis(string $title, array $headers, array $rows): string
    {
        // Excel sheet titles are capped at 31 chars and reject : \ / ? * [ ]
        $judul  = mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', '', $title), 0, 31) ?: 'Sheet1';
        $jumlah = max(count($headers), 1);
        $kolom  = array_map(fn ($i) => Coordinate::stringFromColumnIndex($i), range(1, $jumlah));

        $lebar = array_map(fn ($h) => mb_strlen((string) $h), array_pad(array_values($headers), $jumlah, ''));
        foreach ($rows as $baris) {
            $i = 0;
            foreach ($baris as $v) {
                if ($i < $jumlah && ($n = mb_strlen((string) $v)) > $lebar[$i]) {
                    $lebar[$i] = $n;
                }
                $i++;
            }
        }

        $xml = tempnam(sys_get_temp_dir(), 'xls');
        $h   = fopen($xml, 'wb');
        fwrite($h, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<dimension ref="A1:' . end($kolom) . (count($rows) + 1) . '"/>'
            . '<sheetViews><sheetView tabSelected="1" workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/><cols>');
        foreach ($lebar as $i => $n) {
            fwrite($h, '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . min(80, $n + 3) . '" customWidth="1"/>');
        }
        fwrite($h, '</cols><sheetData>');
        self::baris($h, $kolom, 1, array_pad(array_values($headers), $jumlah, ''), 1, true);
        $no = 2;
        foreach ($rows as $baris) {
            self::baris($h, $kolom, $no++, array_slice(array_pad(array_values($baris), $jumlah, null), 0, $jumlah), 2, false);
        }
        fwrite($h, '</sheetData></worksheet>');
        fclose($h);

        $file = tempnam(sys_get_temp_dir(), 'xls');
        $zip  = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::OVERWRITE) !== true) {
            @unlink($xml);
            throw new \RuntimeException('File Excel tidak bisa dibuat.');
        }
        foreach (self::rangka($judul) as $nama => $isi) {
            $zip->addFromString($nama, $isi);
        }
        $zip->addFile($xml, 'xl/worksheets/sheet1.xml');
        $selesai = $zip->close();
        @unlink($xml);
        if (!$selesai) {
            @unlink($file);
            throw new \RuntimeException('File Excel tidak bisa ditulis (disk penuh?).');
        }

        return $file;
    }

    /** @param resource $h */
    private static function baris($h, array $kolom, int $no, array $nilai, int $gaya, bool $teks): void
    {
        $x = '<row r="' . $no . '">';
        foreach ($nilai as $i => $v) {
            $sel = '<c r="' . $kolom[$i] . $no . '" s="' . $gaya . '"';
            // Jenis sel sama dengan fromArray(): angka tetap angka, teks berawalan 0 tetap teks.
            $jenis = $teks ? DataType::TYPE_STRING : DefaultValueBinder::dataTypeForValue($v);
            if ($v === null || $v === '') {
                $x .= $sel . '/>';
            } elseif ($jenis === DataType::TYPE_NUMERIC) {
                // 0 + $v: teks angka seperti "+5" ditolak Excel bila ditulis apa adanya.
                $x .= $sel . '><v>' . (0 + $v) . '</v></c>';
            } elseif ($jenis === DataType::TYPE_BOOL) {
                $x .= $sel . ' t="b"><v>' . (int) $v . '</v></c>';
            } else {
                // Rumus pun ditulis sebagai teks: isi ekspor berasal dari data, bukan rumus.
                $teksnya = strlen((string) $v) > DataType::MAX_STRING_LENGTH ? mb_substr((string) $v, 0, DataType::MAX_STRING_LENGTH) : (string) $v;
                $aman = htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $teksnya), ENT_XML1 | ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8');
                $x .= $sel . ' t="inlineStr"><is><t xml:space="preserve">' . $aman . '</t></is></c>';
            }
        }
        fwrite($h, $x . '</row>');
    }

    /** @return array<string, string> bagian tetap berkas xlsx; gaya 1 = judul, 2 = data */
    private static function rangka(string $judul): array
    {
        $kepala = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $utama  = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rel    = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $paket  = 'http://schemas.openxmlformats.org/package/2006';
        $jenis  = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
        $garis  = implode('', array_map(fn ($s) => "<{$s} style=\"thin\"><color auto=\"1\"/></{$s}>", ['left', 'right', 'top', 'bottom']));

        return [
            '[Content_Types].xml' => $kepala . "<Types xmlns=\"{$paket}/content-types\"><Default Extension=\"rels\" ContentType=\"application/vnd.openxmlformats-package.relationships+xml\"/>"
                . "<Default Extension=\"xml\" ContentType=\"application/xml\"/><Override PartName=\"/xl/workbook.xml\" ContentType=\"{$jenis}.sheet.main+xml\"/>"
                . "<Override PartName=\"/xl/worksheets/sheet1.xml\" ContentType=\"{$jenis}.worksheet+xml\"/><Override PartName=\"/xl/styles.xml\" ContentType=\"{$jenis}.styles+xml\"/></Types>",
            '_rels/.rels' => $kepala . "<Relationships xmlns=\"{$paket}/relationships\"><Relationship Id=\"rId1\" Type=\"{$rel}/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>",
            'xl/workbook.xml' => $kepala . "<workbook xmlns=\"{$utama}\" xmlns:r=\"{$rel}\"><sheets><sheet name=\"" . htmlspecialchars($judul, ENT_XML1 | ENT_COMPAT, 'UTF-8') . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => $kepala . "<Relationships xmlns=\"{$paket}/relationships\"><Relationship Id=\"rId1\" Type=\"{$rel}/worksheet\" Target=\"worksheets/sheet1.xml\"/>"
                . "<Relationship Id=\"rId2\" Type=\"{$rel}/styles\" Target=\"styles.xml\"/></Relationships>",
            'xl/styles.xml' => $kepala . "<styleSheet xmlns=\"{$utama}\"><fonts count=\"2\"><font><sz val=\"11\"/><name val=\"Calibri\"/></font><font><b/><sz val=\"11\"/><name val=\"Calibri\"/></font></fonts>"
                . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFD9E1F2"/><bgColor indexed="64"/></patternFill></fill></fills>'
                . "<borders count=\"2\"><border><left/><right/><top/><bottom/><diagonal/></border><border>{$garis}<diagonal/></border></borders>"
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
                . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
        ];
    }
}
