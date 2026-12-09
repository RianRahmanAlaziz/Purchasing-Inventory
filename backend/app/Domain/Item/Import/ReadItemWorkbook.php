<?php

declare(strict_types=1);

namespace App\Domain\Item\Import;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PharData;
use Throwable;
use ZipArchive;

/** Reads bounded worksheet values only; never extracts files or evaluates Excel expressions. */
final class ReadItemWorkbook
{
    public const HEADERS = ['sku', 'nama_barang', 'kode_kategori', 'satuan', 'jenis_barang', 'stok_awal', 'harga', 'stok_minimum', 'stok_maksimum'];

    public const UNITS = ['pcs', 'unit', 'set', 'pack', 'box', 'dus', 'rim', 'roll', 'kg', 'gram', 'liter', 'meter'];

    public const LABELS = [
        'sku' => 'Kode Barang', 'nama_barang' => 'Nama Barang', 'kategori' => 'Kategori', 'kode_kategori' => 'Kode Kategori',
        'satuan' => 'Satuan', 'jenis_barang' => 'Jenis Barang', 'stok_awal' => 'Stok Awal', 'harga' => 'Harga (Rp)',
        'stok_minimum' => 'Stok Minimum', 'stok_maksimum' => 'Stok Maksimum',
        'specification' => 'Spesifikasi', 'holder_name' => 'PIC / Pemegang Aset',
    ];

    public function read(string $path): array
    {
        return $this->inspect($path)['rows'];
    }

    /** @return array{rows: array<int, array<string, string>>, columns: array<int, array{source: string, field: string, label: string}>} */
    public function inspect(string $path): array
    {
        $bytes = file_get_contents($path);
        if ($bytes === false || strlen($bytes) > 5 * 1024 * 1024) {
            $this->invalid('Ukuran file Excel maksimal 5 MB.');
        }
        $entries = $this->entries($bytes);
        try {
            if (class_exists(ZipArchive::class)) {
                $archive = new ZipArchive;
                if ($archive->open($path) !== true) {
                    $this->invalid('File bukan workbook XLSX yang valid.');
                }
                $read = static fn (string $name): string|false => $archive->getFromName($name);
            } else {
                $archive = new PharData($path);
                $read = static fn (string $name): string => $archive[$name]->getContent();
            }
            $xml = function (string $name) use ($entries, $read): DOMDocument {
                if (! isset($entries[$name])) {
                    $this->invalid('Struktur workbook tidak lengkap: '.$name.'.');
                }
                $content = $read($name);
                if (! is_string($content) || strlen($content) !== $entries[$name]) {
                    $this->invalid('Isi workbook tidak sesuai ukuran ZIP.');
                }

                return $this->xml($content);
            };
            $book = new DOMXPath($xml('xl/workbook.xml'));
            $sheets = $book->query('//*[local-name()="sheets"]/*[local-name()="sheet"]');
            $sheet = null;
            foreach ($sheets as $candidate) {
                if (in_array($candidate->getAttribute('name'), ['Data Barang', 'DataBarang'], true)) {
                    $sheet = $candidate;
                    break;
                }
            }
            if (! $sheet instanceof DOMElement) {
                $this->invalid('Sheet Data Barang tidak ditemukan. Gunakan template impor Stok Barang.');
            }
            $relationshipId = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            $relationships = new DOMXPath($xml('xl/_rels/workbook.xml.rels'));
            $target = null;
            foreach ($relationships->query('//*[local-name()="Relationship"]') as $relationship) {
                if ($relationship->getAttribute('TargetMode') === 'External') {
                    $this->invalid('Workbook dengan relasi eksternal tidak didukung.');
                }
                if ($relationship->getAttribute('Id') === $relationshipId) {
                    $target = $relationship->getAttribute('Target');
                }
            }
            if (! is_string($target) || ! preg_match('#^(?:/?xl/)?worksheets/[A-Za-z0-9_.-]+\.xml$#D', $target)) {
                $this->invalid('Lokasi sheet Data Barang tidak valid.');
            }
            $target = str_starts_with($target, '/') ? substr($target, 1) : (str_starts_with($target, 'xl/') ? $target : 'xl/'.$target);
            $strings = [];
            if (isset($entries['xl/sharedStrings.xml'])) {
                $shared = new DOMXPath($xml('xl/sharedStrings.xml'));
                foreach ($shared->query('//*[local-name()="sst"]/*[local-name()="si"]') as $value) {
                    $text = '';
                    foreach ($shared->query('.//*[local-name()="t"]', $value) as $part) {
                        $text .= $part->textContent;
                    }
                    $strings[] = $text;
                }
            }

            return $this->rows($xml($target), $strings);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            $this->invalid('File XLSX rusak atau tidak dapat dibaca. Simpan ulang dengan template yang tersedia.');
        } finally {
            if (isset($archive) && $archive instanceof ZipArchive) {
                $archive->close();
            }
        }
    }

    /** ZIP directory preflight bounds decompression before either native reader opens an entry. */
    private function entries(string $bytes): array
    {
        $size = strlen($bytes);
        $end = strrpos($bytes, "PK\x05\x06");
        if ($end === false || $end < max(0, $size - 65557) || $end + 22 > $size || ! str_starts_with($bytes, "PK\x03\x04")) {
            $this->invalid('File harus berformat XLSX, bukan CSV, XLS, atau file lain yang diganti namanya.');
        }
        $directory = unpack('vdisk/vstart/vdisk_count/vcount/Vlength/Voffset/vcomment', substr($bytes, $end + 4, 18));
        if ($directory['disk'] !== 0 || $directory['start'] !== 0 || $directory['count'] < 1
            || $directory['count'] > 256 || $directory['disk_count'] !== $directory['count']
            || $end + 22 + $directory['comment'] !== $size || $end !== $directory['offset'] + $directory['length']) {
            $this->invalid('Struktur atau jumlah entri workbook tidak didukung.');
        }
        $entries = [];
        $seen = [];
        $expanded = 0;
        $position = $directory['offset'];
        for ($index = 0; $index < $directory['count']; $index++) {
            if (substr($bytes, $position, 4) !== "PK\x01\x02" || $position + 46 > $end) {
                $this->invalid('Direktori ZIP workbook tidak valid.');
            }
            $flags = unpack('vflags/vmethod', substr($bytes, $position + 8, 4));
            $entry = unpack('Vcrc/Vcompressed/Vsize/vname/vextra/vcomment/vdisk', substr($bytes, $position + 16, 20));
            $offset = unpack('Voffset', substr($bytes, $position + 42, 4))['offset'];
            $name = substr($bytes, $position + 46, $entry['name']);
            $expanded += $entry['size'];
            if ($entry['name'] < 1 || $entry['name'] > 240 || $position + 46 + $entry['name'] + $entry['extra'] + $entry['comment'] > $end
                || str_contains($name, "\0") || str_contains($name, '\\') || str_contains($name, ':') || str_starts_with($name, '/')
                || preg_match('#(?:^|/)\.\.?(/|$)#', $name) || isset($seen[strtolower($name)])
                || ($flags['flags'] & 65) !== 0 || ! in_array($flags['method'], [0, 8], true) || $entry['disk'] !== 0
                || $entry['size'] > 2 * 1024 * 1024 || $expanded > 16 * 1024 * 1024
                || ($entry['size'] > 0 && $entry['compressed'] === 0)
                || ($entry['size'] > 1024 * 1024 && $entry['size'] > $entry['compressed'] * 200)
                || substr($bytes, $offset, 4) !== "PK\x03\x04" || $offset + 30 > $directory['offset']) {
                $this->invalid('Workbook terenkripsi, terlalu besar, atau memiliki struktur ZIP yang tidak aman.');
            }
            $local = unpack('vname/vextra', substr($bytes, $offset + 26, 4));
            if (substr($bytes, $offset + 30, $local['name']) !== $name
                || $offset + 30 + $local['name'] + $local['extra'] + $entry['compressed'] > $directory['offset']) {
                $this->invalid('Entri ZIP workbook tidak konsisten.');
            }
            $compressed = substr($bytes, $offset + 30 + $local['name'] + $local['extra'], $entry['compressed']);
            $content = $flags['method'] === 8 ? @gzinflate($compressed, 2 * 1024 * 1024 + 1) : $compressed;
            if (! is_string($content) || strlen($content) !== $entry['size']
                || sprintf('%u', crc32($content)) !== sprintf('%u', $entry['crc'])) {
                $this->invalid('Ukuran isi atau checksum workbook tidak valid.');
            }
            $seen[strtolower($name)] = true;
            $entries[$name] = $entry['size'];
            $position += 46 + $entry['name'] + $entry['extra'] + $entry['comment'];
        }
        if ($position !== $end) {
            $this->invalid('Direktori ZIP workbook tidak konsisten.');
        }

        return $entries;
    }

    private function xml(string $content): DOMDocument
    {
        if (substr_count($content, '<') > 60000) {
            $this->invalid('Struktur XML workbook terlalu kompleks untuk impor 500 baris.');
        }
        if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i', $content)) {
            $this->invalid('XML dengan DTD atau entity tidak diperbolehkan.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument;
            $document->resolveExternals = false;
            $document->substituteEntities = false;
            if (! $document->loadXML($content, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOBLANKS)) {
                $this->invalid('XML workbook tidak valid.');
            }
            if ($document->doctype !== null) {
                $this->invalid('XML dengan DTD atau entity tidak diperbolehkan.');
            }

            return $document;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function rows(DOMDocument $sheet, array $strings): array
    {
        $xpath = new DOMXPath($sheet);
        $rows = [];
        $headers = null;
        $columns = [];
        $nodes = $xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"]');
        if ($nodes->length > 1000) {
            $this->invalid('Worksheet terlalu besar. Maksimal 500 baris data.');
        }
        foreach ($nodes as $node) {
            $number = (int) $node->getAttribute('r');
            if ($number < 1 || $number > 1048576) {
                $this->invalid('Nomor baris worksheet tidak valid.');
            }
            $values = [];
            foreach ($xpath->query('./*[local-name()="c"]', $node) as $cell) {
                if ($xpath->query('./*[local-name()="f"]', $cell)->length !== 0) {
                    throw ValidationException::withMessages(['rows.'.$number.'.file' => ['Rumus Excel tidak diperbolehkan. Gunakan nilai langsung.']]);
                }
                $reference = $cell->getAttribute('r');
                if (! preg_match('/^([A-Z]{1,3})([1-9][0-9]*)$/D', $reference, $match) || (int) $match[2] !== $number) {
                    $this->invalid('Referensi sel workbook tidak valid.');
                }
                $column = 0;
                foreach (str_split($match[1]) as $letter) {
                    $column = $column * 26 + ord($letter) - 64;
                }
                $type = $cell->getAttribute('t');
                $value = '';
                if ($type === 'inlineStr') {
                    foreach ($xpath->query('.//*[local-name()="t"]', $cell) as $part) {
                        $value .= $part->textContent;
                    }
                } else {
                    $value = $xpath->query('./*[local-name()="v"]', $cell)->item(0)?->textContent ?? '';
                    if ($type === 's') {
                        if (! ctype_digit($value) || ! array_key_exists((int) $value, $strings)) {
                            $this->invalid('Referensi teks workbook tidak valid.');
                        }
                        $value = $strings[(int) $value];
                    } elseif (! in_array($type, ['', 'n', 'str'], true)) {
                        throw ValidationException::withMessages(['rows.'.$number.'.file' => ['Sel tanggal, boolean, atau error Excel tidak didukung pada data impor.']]);
                    }
                }
                $maxBytes = ($headers[$column] ?? null) === 'specification' ? 8000 : 4096;
                if (strlen($value) > $maxBytes || isset($values[$column])) {
                    $this->invalid('Sel terlalu panjang atau berulang.');
                }
                $values[$column] = trim($value);
            }
            if (array_filter($values, static fn (string $value): bool => $value !== '') === []) {
                continue;
            }
            if ($headers === null) {
                ksort($values);
                $headers = [];
                foreach ($values as $column => $label) {
                    $field = $this->headerField($label);
                    if ($field === null) {
                        $this->invalid('Kolom "'.$label.'" tidak dikenali. Gunakan template impor atau judul kolom yang sesuai.');
                    }
                    $headers[$column] = $field;
                    $columns[] = ['source' => $label, 'field' => $field, 'label' => self::LABELS[$field]];
                }
                if (array_diff(['nama_barang', 'satuan'], $headers) !== []
                    || (! in_array('kategori', $headers, true) && ! in_array('kode_kategori', $headers, true))
                    || count(array_unique($headers)) !== count($headers)) {
                    $this->invalid('Kolom wajib: Nama Barang, Kategori (atau Kode Kategori), dan Satuan. Setiap kolom hanya boleh muncul sekali.');
                }

                continue;
            }
            if (isset($rows[$number]) || count($rows) >= 500 || array_diff_key(array_filter($values, static fn (string $value): bool => $value !== ''), $headers) !== []) {
                $this->invalid('Baris berulang, kolom tidak dikenali, atau jumlah data melebihi 500 baris.');
            }
            $rows[$number] = array_fill_keys([...self::HEADERS, 'kategori', 'specification', 'holder_name'], '');
            foreach ($headers as $column => $header) {
                $rows[$number][$header] = $values[$column] ?? '';
            }
        }
        if ($rows === []) {
            $this->invalid('Sheet Data Barang harus memiliki minimal satu baris data.');
        }

        return ['rows' => $rows, 'columns' => $columns];
    }

    private function headerField(string $label): ?string
    {
        $label = Str::lower(Str::squish(str_replace('_', ' ', $label)));

        return match ($label) {
            'sku', 'kode barang', 'kode barang (opsional)', 'kode barang (boleh kosong)' => 'sku',
            'nama barang' => 'nama_barang',
            'kategori', 'nama kategori' => 'kategori',
            'kode kategori' => 'kode_kategori',
            'satuan' => 'satuan',
            'jenis barang' => 'jenis_barang',
            'stok awal' => 'stok_awal',
            'harga', 'harga (rp)', 'harga rp' => 'harga',
            'stok minimum', 'stok min' => 'stok_minimum',
            'stok maksimum', 'stok maks', 'stok max' => 'stok_maksimum',
            'specification', 'spesifikasi', 'spesifikasi (opsional)' => 'specification',
            'holder name', 'pic', 'pic (opsional)', 'pemegang', 'pemegang aset', 'pengguna aset', 'pic / pemegang aset', 'pic/pemegang aset' => 'holder_name',
            default => null,
        };
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['file' => [$message]]);
    }
}
