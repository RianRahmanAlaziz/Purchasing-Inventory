<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Import;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Phar;
use PharData;
use Throwable;
use ZipArchive;

final class OpeningAssetWorkbook
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public const TYPES = [
        'vehicle' => 'Kendaraan', 'heavy_equipment' => 'Alat Berat',
        'office_equipment' => 'Peralatan Kantor', 'building' => 'Gedung', 'facility' => 'Fasilitas',
    ];

    public function companies(User $actor): array
    {
        $ids = app(ResolveMaintenanceCompanyScope::class)->requireIds($actor);

        return Company::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])
            ->mapWithKeys(fn ($company) => [(int) $company->id => $company->id.' | '.$company->name])->all();
    }

    public function template(User $actor): string
    {
        $companies = $this->companies($actor);
        if ($companies === []) {
            abort(403);
        }
        if (count($companies) > 5000) {
            throw ValidationException::withMessages(['company' => ['Daftar PT melebihi batas template.']]);
        }
        $reference = [['PT Pemilik'], ...array_map(fn ($name) => [$name], array_values($companies))];
        $guide = [
            ['Panduan Opening Asset', 'Isi Data Aset, maksimal 200 baris.'],
            ['Metode Manual', 'Aset belum terdaftar di Inventory. Wajib referensi/tag fisik unik. Kode Aset Inventory dikosongkan.'],
            ['Metode Inventory', 'Pilih PT pemilik asal dan kode aset Inventory dari kandidat stok awal/adjustment. Referensi aset lama dan nomor seri dikosongkan.'],
            ['PT Pemilik', 'Pilih PT dari dropdown. Verifikasi kepemilikan; PT lokasi dapat berbeda.'],
            ['Jenis Aset', 'Pilih salah satu jenis dari dropdown.'],
            ['Tanggal Perolehan', 'Opsional. Isi teks YYYY-MM-DD, bukan angka serial Excel.'],
            ['Nomor seri', 'Isi sebagai teks; tidak boleh ada rumus.'],
            ['Alasan', 'Wajib minimal 10 karakter; jelaskan sumber pendataan fisik.'],
            ['Penyimpanan', 'Preview lebih dahulu. Jika satu baris tidak valid, tidak ada data yang disimpan.'],
            ['Aset dari GRN', 'Gunakan Registrasi Aset dari GRN yang sudah tersedia.'],
            ['Stok', 'Impor tidak menambah stok, tidak membuat PO dan tidak membuat GRN.'],
        ];
        $validations = [
            ['A2:A201', '"Manual,Inventory"'],
            ['B2:B201', 'DaftarPT'],
            ['F2:F201', '"'.implode(',', self::TYPES).'"'],
        ];

        return $this->write([
            'Data Aset' => [array_values(ReadOpeningAssetWorkbook::LABELS)],
            'Referensi' => $reference, 'Panduan' => $guide,
        ], $validations, ['DaftarPT' => "'Referensi'!\$A\$2:\$A\$".count($reference)]);
    }

    /** All values are inline text; formula-like customer content never becomes executable formula. */
    public function write(array $sheets, array $validations = [], array $names = []): string
    {
        $parts = [];
        $contentTypes = '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $rels = '';
        $book = '<sheets>';
        $n = 0;
        foreach ($sheets as $name => $rows) {
            $n++;
            $book .= '<sheet name="'.$this->xml($name).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
            $rels .= '<Relationship Id="rId'.$n.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
            $contentTypes .= '<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $parts['xl/worksheets/sheet'.$n.'.xml'] = $this->sheet($rows, $n === 1 ? $validations : []);
        }
        $book .= '</sheets>';
        if ($names !== []) {
            $book .= '<definedNames>';
            foreach ($names as $name => $formula) {
                $book .= '<definedName name="'.$this->xml($name).'">'.$this->xml($formula).'</definedName>';
            }
            $book .= '</definedNames>';
        }
        $rels .= '<Relationship Id="rId'.($n + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        $parts['[Content_Types].xml'] = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'.$contentTypes.'</Types>';
        $parts['_rels/.rels'] = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
        $parts['xl/workbook.xml'] = '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'.$book.'</workbook>';
        $parts['xl/_rels/workbook.xml.rels'] = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels.'</Relationships>';
        $parts['xl/styles.xml'] = '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1E3A5F"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="3"><xf/><xf fontId="1" fillId="2" applyFont="1" applyFill="1" applyAlignment="1"><alignment wrapText="1" vertical="center"/></xf><xf numFmtId="49" applyNumberFormat="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';

        $temporary = tempnam(sys_get_temp_dir(), 'opening-asset-');
        if ($temporary === false) {
            throw new \RuntimeException('Tidak dapat menyiapkan workbook.');
        }
        $path = $temporary.'.xlsx';
        // Reserve the name without leaving an alternate temporary file.
        if (! rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException('Tidak dapat menyiapkan workbook.');
        }
        $archive = null;
        try {
            if (class_exists(ZipArchive::class)) {
                $archive = new ZipArchive;
                if ($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                    throw new \RuntimeException('Tidak dapat membuka arsip Excel.');
                }
                foreach ($parts as $name => $content) {
                    if (! $archive->addFromString($name, '<?xml version="1.0" encoding="UTF-8"?>'.$content)) {
                        throw new \RuntimeException('Tidak dapat menulis workbook.');
                    }
                }
                if (! $archive->close()) {
                    throw new \RuntimeException('Tidak dapat menyimpan workbook.');
                }
            } else {
                unlink($path);
                $archive = new PharData($path, 0, null, Phar::ZIP);
                foreach ($parts as $name => $content) {
                    $archive->addFromString($name, '<?xml version="1.0" encoding="UTF-8"?>'.$content);
                }
                $archive->compressFiles(Phar::GZ);
                unset($archive);
            }

            return $path;
        } catch (Throwable $exception) {
            unset($archive);
            @unlink($path);
            throw $exception;
        }
    }

    private function sheet(array $rows, array $validations): string
    {
        $columns = count($rows[0]);
        $last = $this->column($columns);
        $xml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="24"/><cols><col min="1" max="'.$columns.'" width="27" style="2" customWidth="1"/></cols><sheetData>';
        foreach ($rows as $index => $row) {
            $number = $index + 1;
            $xml .= '<row r="'.$number.'">';
            foreach (array_values($row) as $column => $value) {
                $xml .= '<c r="'.$this->column($column + 1).$number.'" s="'.($index === 0 ? 1 : 2).'" t="inlineStr"><is><t xml:space="preserve">'.$this->xml((string) ($value ?? '')).'</t></is></c>';
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData><autoFilter ref="A1:'.$last.max($validations !== [] ? 201 : 1, count($rows)).'"/>';
        if ($validations !== []) {
            $xml .= '<dataValidations count="'.count($validations).'">';
            foreach ($validations as [$range, $formula]) {
                $xml .= '<dataValidation type="list" allowBlank="1" showErrorMessage="1" errorStyle="stop" sqref="'.$range.'"><formula1>'.$this->xml($formula).'</formula1></dataValidation>';
            }
            $xml .= '</dataValidations>';
        }

        return $xml.'</worksheet>';
    }

    private function column(int $index): string
    {
        $result = '';
        while ($index > 0) {
            $index--;
            $result = chr(65 + $index % 26).$result;
            $index = intdiv($index, 26);
        }

        return $result;
    }

    private function xml(string $value): string
    {
        $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
