<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Support;

use App\Domain\Maintenance\Exceptions\MaintenanceDocumentFileException;
use App\Domain\Maintenance\Models\MaintenanceDocumentFile;
use App\Domain\Maintenance\Models\MaintenanceLeaseFile;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderEvidence;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Internal local-disk I/O; no authorization or database writes here.
 * Only server-generated keys are accepted. Never expose a filesystem path.
 */
final class MaintenanceDocumentFileStorage
{
    public function write(string $key, string $bytes, bool &$created): void
    {
        $created = false;
        try {
            $disk = Storage::disk(MaintenanceDocumentFile::DISK);
            $this->assertKey($key);
            $disk->makeDirectory('files');
            $path = $this->path($key);
            // Exclusive creation: do not overwrite an existing object, even
            // in the unlikely event of an identifier collision.
            $stream = @fopen($path, 'xb');
            if ($stream === false) {
                throw new MaintenanceDocumentFileException('storage_write_failed', 503, 'Berkas belum dapat disimpan.');
            }
            $created = true;
            try {
                $offset = 0;
                $length = strlen($bytes);
                while ($offset < $length) {
                    $written = @fwrite($stream, substr($bytes, $offset, 65536));
                    if ($written === false || $written === 0) {
                        throw new MaintenanceDocumentFileException('storage_write_failed', 503, 'Berkas belum dapat disimpan.');
                    }
                    $offset += $written;
                }
                if (! fflush($stream)) {
                    throw new MaintenanceDocumentFileException('storage_write_failed', 503, 'Berkas belum dapat disimpan.');
                }
            } finally {
                fclose($stream);
            }
            if (! $disk->setVisibility($key, 'private')) {
                throw new MaintenanceDocumentFileException('storage_write_failed', 503, 'Berkas belum dapat disimpan.');
            }
        } catch (MaintenanceDocumentFileException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new MaintenanceDocumentFileException('storage_write_failed', 503, 'Berkas belum dapat disimpan.');
        }
    }

    public function verifiedBytes(
        MaintenanceDocumentFile|MaintenanceWorkOrderEvidence|MaintenanceLeaseFile $file
    ): string {
        $extension = MaintenanceDocumentFile::EXTENSIONS[$file->mime_type] ?? null;
        if (
            $extension === null || ! str_ends_with($file->storage_key, '.'.$extension)
            || $file->size_bytes < 1 || $file->size_bytes > MaintenanceDocumentFile::MAX_BYTES
            || preg_match('/\A[0-9a-f]{64}\z/', (string) $file->sha256) !== 1
        ) {
            throw new MaintenanceDocumentFileException('metadata_invalid', 409, 'Metadata berkas tidak valid.');
        }

        try {
            $path = $this->path($file->storage_key);
            clearstatcache(true, $path);
            if (! is_file($path)) {
                throw new MaintenanceDocumentFileException('file_missing', 404, 'Berkas tidak tersedia.');
            }
            $stream = @fopen($path, 'rb');
            if ($stream === false) {
                throw new MaintenanceDocumentFileException('storage_read_failed', 503, 'Berkas belum dapat dibaca.');
            }
            try {
                // Return exactly the verified snapshot; never reopen after
                // checksum verification. At most MAX_BYTES + 1 is read.
                $bytes = stream_get_contents($stream, MaintenanceDocumentFile::MAX_BYTES + 1);
            } finally {
                fclose($stream);
            }
            if ($bytes === false) {
                throw new MaintenanceDocumentFileException('storage_read_failed', 503, 'Berkas belum dapat dibaca.');
            }
        } catch (MaintenanceDocumentFileException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new MaintenanceDocumentFileException('storage_read_failed', 503, 'Berkas belum dapat dibaca.');
        }
        if (strlen($bytes) !== $file->size_bytes || ! hash_equals($file->sha256, hash('sha256', $bytes))) {
            throw new MaintenanceDocumentFileException('checksum_mismatch', 409, 'Integritas berkas tidak sesuai.');
        }

        return $bytes;
    }

    public function deleteUncommitted(string $key): bool
    {
        try {
            // Never delete a path that fails the same containment checks.
            $path = $this->path($key);
            clearstatcache(true, $path);

            return ! file_exists($path) || @unlink($path);
        } catch (Throwable) {
            return false;
        }
    }

    private function assertKey(string $key): void
    {
        if (preg_match('/\Afiles\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.(pdf|jpg|png)\z/', $key) !== 1) {
            throw new MaintenanceDocumentFileException('metadata_invalid', 409, 'Metadata berkas tidak valid.');
        }
    }

    private function path(string $key): string
    {
        $this->assertKey($key);
        $disk = Storage::disk(MaintenanceDocumentFile::DISK);
        $root = $disk->path('');
        $directory = $disk->path('files');
        $path = $disk->path($key);
        clearstatcache(true, $directory);
        clearstatcache(true, $path);
        // The disk root and its files directory must be private server-owned
        // directories. Refuse existing symlink entries and unexpected parents.
        if (is_link(rtrim($root, '/\\')) || is_link($directory) || is_link($path)) {
            throw new MaintenanceDocumentFileException('metadata_invalid', 409, 'Lokasi berkas tidak valid.');
        }
        $realRoot = realpath($root);
        $realDirectory = realpath($directory);
        if ($realDirectory === false) {
            throw new MaintenanceDocumentFileException('file_missing', 404, 'Berkas tidak tersedia.');
        }
        if ($realRoot === false || $realDirectory !== rtrim($realRoot, '/\\').DIRECTORY_SEPARATOR.'files') {
            throw new MaintenanceDocumentFileException('metadata_invalid', 409, 'Lokasi berkas tidak valid.');
        }

        return $path;
    }
}
