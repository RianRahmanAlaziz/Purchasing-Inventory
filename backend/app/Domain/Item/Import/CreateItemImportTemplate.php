<?php

declare(strict_types=1);

namespace App\Domain\Item\Import;

use Illuminate\Validation\ValidationException;
use Phar;
use PharData;
use Throwable;
use ZipArchive;

/** Application-side XLSX export: uses installed PHP archive support, with no spreadsheet runtime dependency. */
final class CreateItemImportTemplate
{
    public function create(): string
    {
        $categories = ItemImportCategories::active()->entries();
        if ($categories === []) {
            throw ValidationException::withMessages(['kategori' => ['Belum ada kategori aktif. Minta Super Admin menambahkan kategori sebelum mengunduh template.']]);
        }
        $temporary = tempnam(sys_get_temp_dir(), 'item-template-');
        if ($temporary === false) {
            throw new \RuntimeException('Tidak dapat menyiapkan template impor.');
        }
        unlink($temporary);
        $path = $temporary.'.xlsx';
        try {
            $parts = $this->parts($categories);
            if (class_exists(ZipArchive::class)) {
                $archive = new ZipArchive;
                if ($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                    throw new \RuntimeException('Tidak dapat membuat arsip template.');
                }
                foreach ($parts as $name => $content) {
                    $archive->addFromString($name, $content);
                }
                $archive->close();
            } else {
                $archive = new PharData($path, 0, null, Phar::ZIP);
                foreach ($parts as $name => $content) {
                    $archive->addFromString($name, $content);
                }
                $archive->compressFiles(Phar::GZ);
                unset($archive);
            }

            return $path;
        } catch (Throwable $exception) {
            if (isset($archive) && $archive instanceof ZipArchive) {
                $archive->close();
            }
            @unlink($path);
            throw $exception;
        }
    }

    private function parts(array $categories): array
    {
        $headerLabels = ['Kode Barang (Opsional)', 'Nama Barang', 'Kategori', 'Satuan', 'Jenis Barang', 'Stok Awal', 'Harga (Rp)', 'Stok Minimum', 'Stok Maksimum', 'Spesifikasi (Opsional)', 'PIC (Opsional)'];
        $data = '<sheetViews><sheetView workbookViewId="0" showGridLines="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
        $data .= '<sheetFormatPr defaultRowHeight="22"/><cols><col min="1" max="1" width="24" customWidth="1"/><col min="2" max="2" width="38" customWidth="1"/><col min="3" max="3" width="40" customWidth="1"/><col min="4" max="4" width="14" customWidth="1"/><col min="5" max="5" width="22" customWidth="1"/><col min="6" max="9" width="20" customWidth="1"/><col min="10" max="10" width="60" customWidth="1"/><col min="11" max="11" width="30" customWidth="1"/></cols><sheetData>';
        $data .= $this->row(1, $headerLabels, 1);
        for ($number = 2; $number <= 501; $number++) {
            $data .= '<row r="'.$number.'">';
            for ($column = 0; $column < count($headerLabels); $column++) {
                $style = $column === 0 ? 4 : ($column === 6 ? 3 : 2);
                $data .= '<c r="'.chr(65 + $column).$number.'" s="'.$style.'"/>';
            }
            $data .= '</row>';
        }
        $data .= '</sheetData><autoFilter ref="A1:K501"/><dataValidations count="3">';
        $data .= $this->validation('C2:C501', 'KategoriAktif', 'Kategori', 'Pilih kategori aktif dari daftar. Nama kembar ditandai kode kategori.');
        $data .= $this->validation('D2:D501', '"'.implode(',', ReadItemWorkbook::UNITS).'"', 'Satuan', 'Pilih satuan barang dari daftar.');
        $data .= $this->validation('E2:E501', '"Habis Pakai,Aset Kantor"', 'Jenis Barang', 'Aset Kantor harus memiliki stok awal dalam unit utuh.');
        $data .= '</dataValidations>';

        $reference = '<cols><col min="1" max="1" width="40" customWidth="1"/><col min="2" max="2" width="22" customWidth="1"/><col min="3" max="3" width="48" customWidth="1"/></cols><sheetData>'.$this->row(1, ['Nama Kategori', 'Kode Kategori', 'Pilihan di Template'], 1);
        foreach ($categories as $index => $category) {
            $height = max(34, (int) ceil(max(mb_strlen($category['name']) / 40, mb_strlen($category['code']) / 22, mb_strlen($category['label']) / 48)) * 15 + 8);
            $reference .= $this->row($index + 2, [$category['name'], $category['code'], $category['label']], 2, $height);
        }
        $reference .= '</sheetData>';
        $guide = '<cols><col min="1" max="1" width="31" customWidth="1"/><col min="2" max="2" width="105" customWidth="1"/></cols><sheetData>';
        $instructions = [
            ['Panduan Impor Stok Barang', 'Isi Data Barang lalu periksa pratinjau di aplikasi sebelum menyimpan.'],
            ['Baris yang diimpor', 'Isi sheet Data Barang mulai baris 2. Maksimal 500 baris. Sheet lain tidak diimpor.'],
            ['PT tujuan barang', 'Pilih PT di formulir aplikasi agar barang tercatat di sana, termasuk jika stok awal 0. Stok awal di atas 0 membutuhkan izin penyesuaian stok.'],
            ['Kode Barang', 'Boleh kosong agar kode dibuat otomatis. Kode yang sudah terdaftar atau berulang di file ditolak.'],
            ['Kategori', 'Pilih nama dari dropdown. Kategori sesuai data aktif saat template diunduh; unduh ulang jika daftar berubah.'],
            ['Nama kategori kembar', 'Pilih Nama [Kode] dari dropdown, atau gunakan judul Kode Kategori dan isi kode yang sesuai.'],
            ['Jenis Barang', 'Habis Pakai untuk barang yang digunakan sampai habis. Aset Kantor untuk unit fisik yang perlu dilacak.'],
            ['Stok Awal', 'Boleh kosong untuk 0. Aset Kantor wajib unit utuh. Maksimal 1.000 unit aset awal per impor.'],
            ['Spesifikasi', 'Opsional, maksimal 2000 karakter. Misalnya merek, model, ukuran, bahan, atau warna.'],
            ['PIC / Pemegang Aset', 'Opsional, maksimal 200 karakter. Hanya untuk Aset Kantor dengan stok awal di atas 0 dan PT tujuan dipilih. Semua unit pada baris tersebut ditugaskan kepada PIC.'],
            ['Dampak mengisi PIC', 'Aset menjadi Digunakan oleh PIC dan tidak tersedia untuk dibagikan lagi. Total aset tetap; penugasan dicatat dalam riwayat. Memerlukan izin pengelolaan aset.'],
            ['PIC berbeda per unit', 'Kosongkan PIC lalu atur pemegang setiap kode aset di Aset Kantor setelah impor. Template lama tanpa Spesifikasi dan PIC tetap diterima.'],
            ['Harga (Rp)', 'Isi angka rupiah tanpa Rp dan pemisah ribuan, misalnya 25000.50. Nilai kosong dianggap 0.'],
            ['Stok Minimum / Maksimum', 'Minimum boleh kosong untuk 0. Maksimum boleh kosong tanpa batas; jika diisi harus minimal sama dengan minimum.'],
            ['Nilai Excel', 'Gunakan nilai langsung, tanpa rumus. Maksimal 3 angka desimal untuk stok dan 2 untuk harga.'],
            ['Kesalahan dan nama sama', 'Perbaiki baris yang ditandai di pratinjau. Nama sama hanya diberi peringatan; barang tidak digabung otomatis.'],
            ['Berkas sudah diimpor', 'Berkas yang sama untuk PT yang sama tidak dapat diimpor ulang, agar stok tidak bertambah dua kali.'],
            ['Contoh Habis Pakai', 'Nama Barang: Kertas A4; Satuan: rim; Jenis Barang: Habis Pakai; Stok Awal: 5.'],
            ['Contoh Aset Kantor', 'Nama Barang: Mouse; Satuan: pcs; Jenis Barang: Aset Kantor; Stok Awal: 3.'],
        ];
        foreach ($instructions as $index => $instruction) {
            $guide .= $this->row($index + 1, $instruction, $index === 0 ? 1 : 2, $index === 0 ? 34 : 42);
        }
        $guide .= '</sheetData>';
        $lastCategory = count($categories) + 1;
        $parts = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet3.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Data Barang" sheetId="1" r:id="rId1"/><sheet name="Kategori" sheetId="2" r:id="rId2"/><sheet name="Panduan" sheetId="3" r:id="rId3"/></sheets><definedNames><definedName name="KategoriAktif">\'Kategori\'!$C$2:$C$'.$lastCategory.'</definedName></definedNames></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet3.xml"/><Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts><fonts count="2"><font><sz val="11"/><color rgb="FF111827"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1E3A5F"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="2"><border/><border><bottom style="hair"><color rgb="FFE2E8F0"/></bottom></border></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="5"><xf fontId="0" fillId="0" borderId="0"/><xf fontId="1" fillId="2" borderId="0" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf><xf fontId="0" fillId="0" borderId="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf><xf fontId="0" fillId="0" borderId="1" numFmtId="164" applyNumberFormat="1" applyAlignment="1"><alignment vertical="center"/></xf><xf fontId="0" fillId="0" borderId="1" numFmtId="49" applyNumberFormat="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
            'xl/worksheets/sheet1.xml' => $this->sheet($data),
            'xl/worksheets/sheet2.xml' => $this->sheet($reference),
            'xl/worksheets/sheet3.xml' => $this->sheet($guide),
        ];
        foreach ($parts as $content) {
            if (strlen($content) > 2 * 1024 * 1024) {
                throw ValidationException::withMessages(['kategori' => ['Daftar kategori terlalu besar untuk template impor. Hubungi administrator.']]);
            }
        }

        return $parts;
    }

    private function sheet(string $body): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$body.'</worksheet>';
    }

    private function row(int $number, array $values, int $style, int $height = 34): string
    {
        $xml = '<row r="'.$number.'" ht="'.$height.'" customHeight="1">';
        foreach ($values as $column => $value) {
            $xml .= '<c r="'.chr(65 + $column).$number.'" s="'.$style.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</t></is></c>';
        }

        return $xml.'</row>';
    }

    private function validation(string $range, string $formula, string $title, string $prompt): string
    {
        return '<dataValidation type="list" allowBlank="1" showErrorMessage="1" showInputMessage="1" showDropDown="0" errorStyle="stop" sqref="'.$range.'" promptTitle="'.$title.'" prompt="'.htmlspecialchars($prompt, ENT_XML1 | ENT_QUOTES, 'UTF-8').'" errorTitle="Pilihan tidak valid" error="Pilih nilai dari dropdown."><formula1>'.htmlspecialchars($formula, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</formula1></dataValidation>';
    }
}
