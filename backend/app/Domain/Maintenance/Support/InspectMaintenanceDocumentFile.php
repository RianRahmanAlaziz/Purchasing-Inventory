<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Support;

use App\Domain\Maintenance\Models\MaintenanceDocumentFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Internal byte-level inspection. Persist precisely the returned bytes, not
 * the original temp path. Never serialize this payload to an HTTP response.
 * Basic format checks are not full parsing, sanitization or malware scanning.
 */
final class InspectMaintenanceDocumentFile
{
    /** @return array{bytes:string, mime_type:string, size_bytes:int, sha256:string, extension:string} */
    public function inspect(UploadedFile $file): array
    {
        if (! $file->isValid() || ! is_file($file->getPathname()) || ! is_readable($file->getPathname())) {
            $this->invalid('Upload file tidak valid.');
        }

        // Actual bytes, not client size or client MIME. Read at most 10 MiB + 1.
        $bytes = @file_get_contents($file->getPathname(), false, null, 0, MaintenanceDocumentFile::MAX_BYTES + 1);
        if ($bytes === false || $bytes === '' || strlen($bytes) > MaintenanceDocumentFile::MAX_BYTES) {
            $this->invalid('Ukuran file harus 1 byte sampai 10 MiB.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! is_string($mime) || ! isset(MaintenanceDocumentFile::EXTENSIONS[$mime])) {
            $this->invalid('Format file harus PDF, JPEG atau PNG.');
        }
        $extension = MaintenanceDocumentFile::EXTENSIONS[$mime];
        $clientExtension = strtolower($file->getClientOriginalExtension());
        if ($clientExtension !== $extension && ! ($mime === 'image/jpeg' && $clientExtension === 'jpeg')) {
            $this->invalid('Ekstensi file tidak sesuai dengan isi file.');
        }

        if ($mime === 'application/pdf') {
            if (preg_match('/\A%PDF-(?:1\.[0-7]|2\.0)(?:\r\n|\r|\n)/', $bytes) !== 1
                || preg_match('/%%EOF[\x09\x0A\x0C\x0D\x20]*\z/', $bytes) !== 1) {
                $this->invalid('Penanda format PDF tidak lengkap.');
            }
        } else {
            $image = @getimagesizefromstring($bytes);
            $expectedType = $mime === 'image/png' ? IMAGETYPE_PNG : IMAGETYPE_JPEG;
            if ($image === false || $image[2] !== $expectedType
                || $image[0] < 1 || $image[1] < 1
                || $image[0] > 10000 || $image[1] > 10000
                || $image[0] * $image[1] > 40_000_000) {
                $this->invalid('Format atau dimensi gambar tidak didukung.');
            }
            if (($mime === 'image/png' && (! str_starts_with($bytes, "\x89PNG\r\n\x1a\n")
                    || ! str_ends_with($bytes, "\x00\x00\x00\x00IEND\xae\x42\x60\x82")))
                || ($mime === 'image/jpeg' && (! str_starts_with($bytes, "\xff\xd8\xff")
                    || ! str_ends_with($bytes, "\xff\xd9")))) {
                $this->invalid('Penanda format gambar tidak lengkap.');
            }
        }

        return [
            'bytes' => $bytes,
            'mime_type' => $mime,
            'size_bytes' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'extension' => $extension,
        ];
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['file' => [$message]]);
    }
}
