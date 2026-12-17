<?php

declare(strict_types=1);

namespace App\Domain\Item\Actions;

use App\Domain\Asset\Actions\AssetWorkflow;
use App\Domain\Asset\Models\OfficeAsset;
use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Inventory\Services\StockService;
use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Item\Import\ItemImportCategories;
use App\Domain\Item\Import\ReadItemWorkbook;
use App\Domain\Item\Models\Item;
use App\Domain\Item\Models\ItemImport;
use App\Domain\Item\Policies\ItemPolicy;
use App\Models\User;
use App\Support\ShortReference;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ImportItems
{
    public function execute(UploadedFile $file, ?int $companyId, string $key, User $actor): array
    {
        if (! ItemPolicy::canCreate($actor)) {
            throw new AuthorizationException;
        }
        $key = strtolower($key);
        [$fingerprint, $sourceFingerprint] = $this->fingerprints($file, $companyId, $actor);
        $prior = ItemImport::query()->where('idempotency_key', $key)->first();
        if ($prior !== null) {
            return $this->replay($prior, $fingerprint);
        }
        $workbook = app(ReadItemWorkbook::class)->inspect($file->getPathname());

        try {
            return DB::transaction(function () use ($workbook, $actor, $companyId, $key, $fingerprint, $sourceFingerprint): array {
                if (config('asset_integration.conflict_guard_enabled', false)) {
                    app(\App\Domain\Asset\Services\AssetTransactionCoordinator::class)->acquire();
                }
                $prior = ItemImport::query()->where('idempotency_key', $key)->lockForUpdate()->first();
                if ($prior !== null) {
                    return $this->replay($prior, $fingerprint);
                }
                $this->rejectRepeatedFile($fingerprint, $sourceFingerprint);
                $analysis = $this->analyze($workbook['rows'], $workbook['columns']);
                $validated = $analysis['validated'];
                $hasStock = collect($validated)->contains(static fn (array $row): bool => $row['quantity'] > 0);
                $hasHolder = collect($validated)->contains(static fn (array $row): bool => $row['holder_name'] !== null);
                if ($hasStock && ! $actor->can('inventory.adjust')) {
                    throw new AuthorizationException('Impor stok awal memerlukan izin inventory.adjust.');
                }
                if ($hasHolder && ! $actor->can('assets.manage')) {
                    throw new AuthorizationException('Impor PIC aset memerlukan izin assets.manage.');
                }
                if (($hasStock || $hasHolder) && $companyId === null) {
                    $analysis['errors']['company_id'][] = 'Pilih PT untuk menempatkan stok awal impor.';
                }
                if ($analysis['errors'] !== []) {
                    throw ValidationException::withMessages($analysis['errors']);
                }
                if ($companyId !== null && Company::query()->whereKey($companyId)->sharedLock()->first() === null) {
                    throw ValidationException::withMessages(['company_id' => ['PT tujuan tidak tersedia.']]);
                }
                $record = ItemImport::query()->create([
                    'idempotency_key' => $key, 'fingerprint' => $fingerprint, 'source_fingerprint' => $sourceFingerprint, 'actor_id' => $actor->id,
                    'company_id' => $companyId, 'status' => 'processing', 'created_count' => 0, 'item_ids' => [],
                ]);
                $ids = [];
                foreach ($validated as $number => $row) {
                    try {
                        $item = app(SaveItem::class)->create($row['item']);
                        if ($row['automatic_sku']) {
                            ShortReference::assign($item, 'sku', 'SKU');
                        }
                        if ($row['quantity'] > 0) {
                            $adjustment = app(StockService::class)->adjustTo(
                                (int) $item->id, '0.000', StockDecimal::format($row['quantity']),
                                'Stok awal impor #'.$record->id.' baris '.$number, (int) $actor->id,
                                $this->rowKey($key, $number), $companyId,
                            );
                            if ($row['holder_name'] !== null) {
                                $assets = OfficeAsset::query()->where('item_id', $item->id)
                                    ->where('source_type', 'stock_adjustment')->where('source_id', $adjustment->id)
                                    ->orderBy('id')->get();
                                if ($assets->count() !== intdiv($row['quantity'], 1000)) {
                                    throw new StockConflictException('Jumlah unit aset tidak sesuai stok awal impor.');
                                }
                                foreach ($assets as $asset) {
                                    app(AssetWorkflow::class)->transition($asset, $actor, 'assign', [
                                        'holder_name' => $row['holder_name'],
                                        'reason' => 'Penugasan PIC impor #'.$record->id.' baris '.$number,
                                        'operation_key' => 'import:'.$record->id.':asset:'.$asset->id,
                                    ]);
                                }
                            }
                        } elseif ($companyId !== null) {
                            app(InventoryLedger::class)->ensureLocation($item, $companyId);
                        }
                        $ids[] = $item->id;
                    } catch (ValidationException $exception) {
                        $errors = [];
                        foreach ($exception->errors() as $field => $messages) {
                            $header = ['category_id' => 'kode_kategori', 'name' => 'nama_barang', 'unit' => 'satuan', 'item_type' => 'jenis_barang',
                                'minimum_stock' => 'stok_minimum', 'maximum_stock' => 'stok_maksimum', 'reference_price' => 'harga'][$field] ?? $field;
                            $errors['rows.'.$number.'.'.$header] = $messages;
                        }
                        throw ValidationException::withMessages($errors);
                    } catch (StockConflictException $exception) {
                        throw ValidationException::withMessages(['rows.'.$number.'.stok_awal' => [$exception->getMessage()]]);
                    }
                }
                $record->update(['status' => 'completed', 'created_count' => count($ids), 'item_ids' => $ids]);

                return $this->result($record, false);
            }, attempts: 3);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                throw $exception;
            }
            $prior = ItemImport::query()->where('idempotency_key', $key)->first();
            if ($prior !== null) {
                return $this->replay($prior, $fingerprint);
            }
            $this->rejectRepeatedFile($fingerprint, $sourceFingerprint);

            throw $exception;
        }
    }

    public function preview(UploadedFile $file, ?int $companyId, User $actor): array
    {
        if (! ItemPolicy::canCreate($actor)) {
            throw new AuthorizationException;
        }
        $workbook = app(ReadItemWorkbook::class)->inspect($file->getPathname());
        $analysis = $this->analyze($workbook['rows'], $workbook['columns']);
        $hasStock = collect($analysis['validated'])->contains(static fn (array $row): bool => $row['quantity'] > 0);
        $hasHolder = collect($analysis['validated'])->contains(static fn (array $row): bool => $row['holder_name'] !== null);
        if ($hasStock && ! $actor->can('inventory.adjust')) {
            $analysis['errors']['stok_awal'][] = 'Akun Anda hanya dapat mengimpor stok awal 0. Stok awal di atas 0 memerlukan izin penyesuaian stok.';
        }
        if ($hasHolder && ! $actor->can('assets.manage')) {
            $analysis['errors']['holder_name'][] = 'Mengisi PIC pada impor aset memerlukan izin pengelolaan aset.';
        }
        if (($hasStock || $hasHolder) && $companyId === null) {
            $analysis['errors']['company_id'][] = 'Pilih PT untuk menempatkan stok awal impor.';
        }
        [$fingerprint, $sourceFingerprint] = $this->fingerprints($file, $companyId, $actor);
        if ($this->repeatedFile($fingerprint, $sourceFingerprint)) {
            $analysis['errors']['file'][] = $this->duplicateMessage();
        }
        unset($analysis['validated']);

        return ['can_import' => $analysis['errors'] === [], 'company_id' => $companyId,
            'company_name' => $companyId === null ? null : Company::query()->find($companyId)?->name,
            'columns' => $workbook['columns'], ...$analysis];
    }

    private function analyze(array $rows, array $columns): array
    {
        $errors = [];
        $warnings = [];
        $duplicates = [];
        $validated = [];
        $skus = [];
        $names = [];
        $assetUnits = 0;
        $assignedAssetUnits = 0;
        $categories = ItemImportCategories::active();
        $nameCategoryColumn = in_array('kategori', array_column($columns, 'field'), true);
        foreach ($rows as $number => $row) {
            $error = static function (string $field, string $message) use (&$errors, $number): void {
                $errors['rows.'.$number.'.'.$field][] = $message;
            };
            $sku = Str::upper($row['sku']);
            $name = Str::squish($row['nama_barang']);
            $specification = trim($row['specification'] ?? '');
            $holder = Str::squish($row['holder_name'] ?? '');
            $resolved = $categories->resolve($row['kode_kategori'], $row['kategori'] ?? '');
            $category = $resolved['category'];
            $unit = Str::lower($row['satuan']);
            $type = match (ItemImportCategories::normalize($row['jenis_barang'])) {
                '', 'consumable', 'habis pakai', 'barang habis pakai' => 'consumable',
                'office_asset', 'office asset', 'aset kantor' => 'office_asset',
                default => Str::lower($row['jenis_barang']),
            };
            if ($sku !== '' && (! preg_match('/^[A-Z0-9][A-Z0-9._-]{0,79}$/D', $sku) || isset($skus[$sku]))) {
                $error('sku', 'SKU harus unik dalam file, maksimal 80 karakter, dan berisi huruf, angka, titik, garis bawah, atau tanda minus.');
            }
            if ($sku !== '') {
                if (isset($skus[$sku])) {
                    $duplicates[] = ['row_number' => $number, 'sku' => $sku, 'kind' => 'sku_in_file', 'blocking' => true];
                }
                $skus[$sku][] = $number;
            }
            if ($name === '' || mb_strlen($name) > 200) {
                $error('nama_barang', 'Nama barang wajib diisi, maksimal 200 karakter.');
            }
            if (mb_strlen($specification) > 2000) {
                $error('specification', 'Spesifikasi maksimal 2000 karakter.');
            }
            if (mb_strlen($holder) > 200) {
                $error('holder_name', 'Nama PIC maksimal 200 karakter.');
            }
            if ($category === null) {
                $error($row['kode_kategori'] !== '' || ! $nameCategoryColumn ? 'kode_kategori' : 'kategori', $resolved['error']);
            }
            if (! in_array($unit, ReadItemWorkbook::UNITS, true)) {
                $error('satuan', 'Satuan harus salah satu dari: '.implode(', ', ReadItemWorkbook::UNITS).'.');
            }
            if (! in_array($type, ['consumable', 'office_asset'], true)) {
                $error('jenis_barang', 'Pilih Habis Pakai atau Aset Kantor. Nilai lama consumable dan office_asset tetap diterima.');
            }
            $quantities = [];
            foreach (['stok_awal', 'stok_minimum', 'stok_maksimum'] as $field) {
                $value = $row[$field];
                if ($value === '' && $field === 'stok_maksimum') {
                    $quantities[$field] = null;

                    continue;
                }
                $value = $value === '' ? '0' : $value;
                try {
                    $quantities[$field] = StockDecimal::parse($value);
                } catch (\InvalidArgumentException) {
                    $error($field, 'Gunakan angka positif atau nol dengan titik desimal, maksimal 3 angka pecahan; tanpa pemisah ribuan.');
                    $quantities[$field] = 0;
                }
            }
            if ($quantities['stok_maksimum'] !== null && $quantities['stok_maksimum'] < $quantities['stok_minimum']) {
                $error('stok_maksimum', 'Stok maksimum harus sama dengan atau lebih besar dari stok minimum.');
            }
            $price = $row['harga'] === '' ? '0' : $row['harga'];
            if (! preg_match('/^(0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?$/D', $price)) {
                $error('harga', 'Harga harus positif atau nol, maksimal 2 angka pecahan dengan titik desimal.');
            }
            if ($type === 'office_asset') {
                if ($quantities['stok_awal'] % 1000 !== 0) {
                    $error('stok_awal', 'Aset kantor harus menggunakan jumlah unit utuh.');
                }
                $assetUnits += intdiv($quantities['stok_awal'], 1000);
            }
            if ($holder !== '') {
                if ($type !== 'office_asset') {
                    $error('holder_name', 'PIC hanya untuk Aset Kantor. Penerima barang habis pakai dicatat melalui Distribusi Barang.');
                }
                if ($quantities['stok_awal'] <= 0) {
                    $error('holder_name', 'Isi stok awal aset di atas 0 untuk menugaskan unit kepada PIC.');
                }
            }
            $assignedUnits = $type === 'office_asset' && $holder !== '' ? intdiv($quantities['stok_awal'], 1000) : 0;
            $assignedAssetUnits += $assignedUnits;
            $names[ItemImportCategories::normalize($name)][] = $number;
            $validated[$number] = ['automatic_sku' => $sku === '', 'quantity' => $quantities['stok_awal'],
                'holder_name' => $holder === '' ? null : $holder, 'assigned_asset_units' => $assignedUnits,
                'category_code' => $category?->code, 'category_name' => $category?->name, 'item' => [
                    'sku' => $sku === '' ? 'SKU-'.Str::ulid() : $sku, 'name' => $name, 'category_id' => $category?->id,
                    'specification' => $specification === '' ? null : $specification,
                    'unit' => $unit, 'item_type' => $type, 'reference_price' => $price,
                    'minimum_stock' => StockDecimal::format($quantities['stok_minimum']),
                    'maximum_stock' => $quantities['stok_maksimum'] === null ? null : StockDecimal::format($quantities['stok_maksimum']),
                    'is_active' => true,
                ]];
        }
        foreach (Item::query()->whereIn('sku', array_keys($skus))->pluck('sku') as $sku) {
            foreach ($skus[Str::upper($sku)] as $number) {
                $errors['rows.'.$number.'.sku'][] = 'Kode barang sudah terdaftar. Impor hanya menambah barang baru, tidak memperbarui barang lama.';
                $duplicates[] = ['row_number' => $number, 'sku' => $sku, 'kind' => 'sku_existing', 'blocking' => true];
            }
        }
        $existingNames = Item::query()->whereIn(DB::raw('LOWER(TRIM(name))'), array_keys($names))->pluck('name')
            ->map(static fn (string $name): string => ItemImportCategories::normalize($name))->all();
        foreach ($names as $name => $numbers) {
            if ($name === '' || (count($numbers) < 2 && ! in_array($name, $existingNames, true))) {
                continue;
            }
            foreach ($numbers as $number) {
                $warnings['rows.'.$number.'.nama_barang'][] = 'Nama barang yang sama sudah ada di file atau daftar barang. Periksa kembali; barang tidak akan digabung otomatis.';
                $duplicates[] = ['row_number' => $number, 'name' => $validated[$number]['item']['name'], 'kind' => 'name', 'blocking' => false];
            }
        }
        if ($assetUnits > 1000) {
            $errors['file'][] = 'Jumlah stok awal aset kantor maksimal 1000 unit per impor.';
        }
        $previewRows = [];
        foreach ($validated as $number => $row) {
            $rowErrors = [];
            foreach ($errors as $field => $messages) {
                $prefix = 'rows.'.$number.'.';
                if (str_starts_with($field, $prefix)) {
                    $rowErrors[substr($field, strlen($prefix))] = $messages;
                }
            }
            $item = $row['item'];
            $previewRows[] = ['row_number' => $number, 'sku' => $row['automatic_sku'] ? '' : $item['sku'],
                'automatic_sku' => $row['automatic_sku'], 'name' => $item['name'], 'category_code' => $row['category_code'],
                'specification' => $item['specification'], 'holder_name' => $row['holder_name'],
                'assigned_asset_units' => $row['assigned_asset_units'],
                'category_name' => $row['category_name'] ?? (($rows[$number]['kategori'] ?? '') ?: $rows[$number]['kode_kategori']),
                'unit' => $item['unit'], 'item_type' => $item['item_type'], 'item_type_label' => match ($item['item_type']) {
                    'office_asset' => 'Aset Kantor', 'consumable' => 'Habis Pakai', default => $rows[$number]['jenis_barang'],
                },
                'stock_initial' => isset($rowErrors['stok_awal']) ? $rows[$number]['stok_awal'] : StockDecimal::format($row['quantity']), 'price' => $item['reference_price'],
                'minimum_stock' => isset($rowErrors['stok_minimum']) ? $rows[$number]['stok_minimum'] : $item['minimum_stock'],
                'maximum_stock' => isset($rowErrors['stok_maksimum']) ? $rows[$number]['stok_maksimum'] : $item['maximum_stock'],
                'valid' => $rowErrors === [], 'errors' => $rowErrors];
        }

        $validRows = count(array_filter($previewRows, static fn (array $row): bool => $row['valid']));

        return ['validated' => $validated, 'rows' => $previewRows, 'errors' => $errors, 'warnings' => $warnings, 'duplicates' => $duplicates,
            'totals' => ['rows' => count($rows), 'valid_rows' => $validRows, 'invalid_rows' => count($rows) - $validRows,
                'stock_rows' => count(array_filter($validated, static fn (array $row): bool => $row['quantity'] > 0)), 'asset_units' => $assetUnits,
                'assigned_asset_units' => $assignedAssetUnits, 'available_asset_units' => $assetUnits - $assignedAssetUnits]];
    }

    private function fingerprints(UploadedFile $file, ?int $companyId, User $actor): array
    {
        $hash = hash_file('sha256', $file->getPathname());

        return [hash('sha256', json_encode([$actor->id, $hash, $companyId], JSON_THROW_ON_ERROR)),
            hash('sha256', json_encode([$hash, $companyId], JSON_THROW_ON_ERROR))];
    }

    private function repeatedFile(string $fingerprint, string $sourceFingerprint): bool
    {
        return ItemImport::query()->where('status', 'completed')
            ->where(fn ($query) => $query->where('source_fingerprint', $sourceFingerprint)->orWhere('fingerprint', $fingerprint))->exists();
    }

    private function rejectRepeatedFile(string $fingerprint, string $sourceFingerprint): void
    {
        if ($this->repeatedFile($fingerprint, $sourceFingerprint)) {
            throw new StockConflictException($this->duplicateMessage());
        }
    }

    private function duplicateMessage(): string
    {
        return 'Berkas ini sudah pernah diimpor untuk PT yang sama. Periksa daftar barang agar stok tidak tercatat dua kali.';
    }

    private function rowKey(string $key, int $number): string
    {
        $hash = hash('sha256', 'item-import:'.$key.':'.$number);

        return substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-4'.substr($hash, 13, 3).'-8'.substr($hash, 17, 3).'-'.substr($hash, 20, 12);
    }

    private function replay(ItemImport $record, string $fingerprint): array
    {
        if (! hash_equals($record->fingerprint, $fingerprint) || $record->status !== 'completed') {
            throw new StockConflictException('Kunci impor sudah digunakan untuk file, PT, atau pengguna yang berbeda.');
        }

        return $this->result($record, true);
    }

    private function result(ItemImport $record, bool $replayed): array
    {
        return ['import_id' => $record->id, 'created_count' => $record->created_count, 'item_ids' => $record->item_ids, 'replayed' => $replayed];
    }
}
