<?php

declare(strict_types=1);

namespace App\Domain\Item\Import;

use App\Domain\Category\Models\Category;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** A single active-category snapshot shared by validation and template generation. */
final class ItemImportCategories
{
    private array $byCode = [];

    private array $byName = [];

    private array $byLabel = [];

    private array $entries = [];

    public function __construct(Collection $categories)
    {
        foreach ($categories as $category) {
            $this->byCode[Str::upper($category->code)] = $category;
            $this->byName[self::normalize($category->name)][] = $category;
        }
        foreach ($categories as $category) {
            $label = count($this->byName[self::normalize($category->name)]) > 1
                ? $category->name.' ['.$category->code.']' : $category->name;
            $this->byLabel[self::normalize($label)][] = $category;
            $this->entries[] = ['code' => $category->code, 'name' => $category->name, 'label' => $label];
        }
    }

    public static function active(): self
    {
        return new self(Category::query()->where('is_active', true)->orderBy('name')->orderBy('id')->get(['id', 'code', 'name']));
    }

    public function entries(): array
    {
        return $this->entries;
    }

    /** @return array{category: ?Category, error: ?string} */
    public function resolve(string $code, string $name): array
    {
        if ($code !== '') {
            $category = $this->byCode[Str::upper($code)] ?? null;
            if ($category === null) {
                return ['category' => null, 'error' => 'Kode kategori tidak ditemukan atau sudah tidak aktif. Pilih kategori aktif dari template terbaru.'];
            }
            $nameKey = self::normalize($name);
            $labelMatches = $this->byLabel[$nameKey] ?? [];
            if ($name !== '' && $nameKey !== self::normalize($category->name)
                && ! collect($labelMatches)->contains(static fn (Category $value): bool => $value->id === $category->id)
                && $nameKey !== self::normalize($category->code)) {
                return ['category' => null, 'error' => 'Nama dan kode kategori menunjuk kategori berbeda. Periksa pilihan kategori.'];
            }

            return ['category' => $category, 'error' => null];
        }
        $key = self::normalize($name);
        $matches = collect([...($this->byName[$key] ?? []), ...($this->byLabel[$key] ?? [])])->unique('id')->values();
        if ($matches->count() > 1) {
            return ['category' => null, 'error' => 'Nama kategori memiliki lebih dari satu pilihan. Pilih nama dengan kode dalam kurung pada template, atau gunakan kolom Kode Kategori.'];
        }
        if ($matches->count() === 1) {
            return ['category' => $matches->first(), 'error' => null];
        }
        $category = $this->byCode[Str::upper($name)] ?? null;

        return ['category' => $category, 'error' => $category === null
            ? 'Kategori tidak ditemukan atau tidak aktif. Pilih nama kategori dari template terbaru; jika belum tersedia, minta Super Admin menambahkannya.' : null];
    }

    public static function normalize(string $value): string
    {
        return Str::lower(Str::squish($value));
    }
}
