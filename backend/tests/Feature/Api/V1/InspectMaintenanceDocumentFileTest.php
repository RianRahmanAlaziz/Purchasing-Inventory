<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Maintenance\Models\MaintenanceDocumentFile;
use App\Domain\Maintenance\Support\InspectMaintenanceDocumentFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class InspectMaintenanceDocumentFileTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAFklEQVR4nGP8//8/AwMDEwMDAwMDAwAkBgMB/DXemwAAAABJRU5ErkJggg==';
    private const JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAACAAIDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwD3+iiigD//2Q==';

    private function inspect(string $bytes, string $name, string $claimed = 'application/octet-stream', int $error = UPLOAD_ERR_OK): array
    {
        $path = tempnam(sys_get_temp_dir(), 'mga-inspect-');
        $this->assertNotFalse($path);
        try {
            $this->assertSame(strlen($bytes), file_put_contents($path, $bytes));
            $file = new UploadedFile($path, $name, $claimed, $error, true);

            return app(InspectMaintenanceDocumentFile::class)->inspect($file);
        } finally {
            unlink($path);
        }
    }

    private function assertInvalid(string $bytes, string $name, int $error = UPLOAD_ERR_OK): void
    {
        try {
            $this->inspect($bytes, $name, 'application/pdf', $error);
            $this->fail('Expected file validation failure.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
        }
    }

    public function test_private_disk_is_separate_not_served_and_not_symlinked(): void
    {
        $disk = config('filesystems.disks.maintenance_private');
        $this->assertSame('local', $disk['driver']);
        $this->assertSame(storage_path('app/maintenance-private'), $disk['root']);
        $this->assertNotSame(config('filesystems.disks.local.root'), $disk['root']);
        $this->assertNotSame(config('filesystems.disks.public.root'), $disk['root']);
        $this->assertSame('private', $disk['visibility']);
        $this->assertFalse($disk['serve']);
        $this->assertTrue($disk['throw']);
        $this->assertNotContains($disk['root'], config('filesystems.links'));
        $this->assertArrayNotHasKey('url', $disk);
    }

    public function test_pdf_inspection_uses_bytes_not_claimed_client_mime(): void
    {
        $actual = $this->inspect(self::PDF, 'document.PDF', 'text/plain');
        $this->assertSame('application/pdf', $actual['mime_type']);
        $this->assertSame('pdf', $actual['extension']);
        $this->assertSame(self::PDF, $actual['bytes']);
        $this->assertSame(strlen(self::PDF), $actual['size_bytes']);
        $this->assertSame(hash('sha256', self::PDF), $actual['sha256']);
    }

    public function test_real_png_and_jpeg_are_accepted_without_gd(): void
    {
        foreach ([
            [self::PNG, 'photo.png', 'image/png', 'png'],
            [self::JPEG, 'photo.jpg', 'image/jpeg', 'jpg'],
            [self::JPEG, 'photo.JPEG', 'image/jpeg', 'jpg'],
        ] as [$encoded, $name, $mime, $extension]) {
            $bytes = base64_decode($encoded, true);
            $this->assertNotFalse($bytes);
            $actual = $this->inspect($bytes, $name);
            $this->assertSame($mime, $actual['mime_type']);
            $this->assertSame($extension, $actual['extension']);
            $this->assertSame(hash('sha256', $bytes), $actual['sha256']);
            $this->assertSame(strlen($bytes), $actual['size_bytes']);
        }
    }

    public function test_rejects_renamed_text_html_and_svg(): void
    {
        foreach (['plain text', '<html><script>alert(1)</script></html>', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'] as $bytes) {
            $this->assertInvalid($bytes, 'fake.pdf');
        }
    }

    public function test_rejects_mismatched_or_unsafe_extension(): void
    {
        foreach (['document.php', 'document.png', 'document', 'document.pdf.exe'] as $name) {
            $this->assertInvalid(self::PDF, $name);
        }
    }

    public function test_rejects_missing_format_markers(): void
    {
        $this->assertInvalid(str_replace('%%EOF', '', self::PDF), 'broken.pdf');
        $this->assertInvalid(self::PDF.'unexpected payload', 'broken.pdf');
        $this->assertInvalid(substr(base64_decode(self::PNG), 0, -12), 'broken.png');
        $this->assertInvalid(substr(base64_decode(self::JPEG), 0, -2), 'broken.jpg');
    }

    public function test_rejects_empty_and_oversized_actual_bytes(): void
    {
        $this->assertInvalid('', 'empty.pdf');
        $this->assertInvalid(str_repeat('x', MaintenanceDocumentFile::MAX_BYTES + 1), 'large.pdf');
    }

    public function test_accepts_exact_size_limit_and_hashes_entire_payload(): void
    {
        $prefix = "%PDF-1.4\n%";
        $suffix = "\n%%EOF\n";
        $bytes = $prefix.str_repeat('x', MaintenanceDocumentFile::MAX_BYTES - strlen($prefix) - strlen($suffix)).$suffix;
        $actual = $this->inspect($bytes, 'limit.pdf');
        $this->assertSame(MaintenanceDocumentFile::MAX_BYTES, $actual['size_bytes']);
        $this->assertSame(hash('sha256', $bytes), $actual['sha256']);
    }

    public function test_rejects_php_upload_failure_even_if_bytes_look_valid(): void
    {
        $this->assertInvalid(self::PDF, 'partial.pdf', UPLOAD_ERR_PARTIAL);
    }
}
