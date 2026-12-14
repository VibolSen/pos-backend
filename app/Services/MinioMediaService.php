<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MinioMediaService
{
    public const DISK = 'minio';
    public const ALLOWED_FOLDERS = ['products', 'brands', 'logos', 'khqr', 'avatars'];
    public const DEFAULT_STATIC_LOGO = '/logo/edc.svg';

    public static function publicBaseUrl(): string
    {
        $configured = config('filesystems.disks.minio.url');
        if (is_string($configured) && trim($configured) !== '') {
            return rtrim(trim($configured), '/');
        }
        $endpoint = rtrim((string) config('filesystems.disks.minio.endpoint', 'http://127.0.0.1:9000'), '/');
        $bucket = trim((string) config('filesystems.disks.minio.bucket', 'pos-media'), '/');
        return "{$endpoint}/{$bucket}";
    }

    /**
     * Upload an image strictly to the MinIO disk.
     *
     * @return array{key: string, url: string, mime: string, size: int}
     */
    public static function uploadImage(UploadedFile $file, string $folder): array
    {
        $safeFolder = in_array($folder, self::ALLOWED_FOLDERS, true) ? $folder : 'products';
        $mimeMap = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        $mime = strtolower((string) ($file->getMimeType() ?: ''));
        $ext = $mimeMap[$mime] ?? strtolower($file->extension() ?: 'png');
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $ext = 'png';
        }
        $filename = Str::uuid()->toString() . '.' . $ext;
        $key = "{$safeFolder}/{$filename}";

        $stored = Storage::disk(self::DISK)->putFileAs($safeFolder, $file, $filename, [
            'visibility' => 'public',
            'ContentType' => $mime ?: 'image/' . $ext,
        ]);

        if (!$stored) {
            throw new \RuntimeException('Failed to upload image to MinIO.');
        }

        return [
            'key' => $key,
            'url' => self::publicBaseUrl() . '/' . $key,
            'mime' => (string) ($file->getMimeType() ?: 'image/' . $ext),
            'size' => (int) $file->getSize(),
        ];
    }

    /**
     * Enforce MinIO-only URLs for all dynamic images.
     * Only empty/null values, valid MinIO public URLs, or (optionally) the default static app logo are permitted.
     */
    public static function isSafeKey(string $key): bool
    {
        $clean = ltrim(trim($key), '/');
        if ($clean === '' || str_contains($clean, '..') || str_contains($clean, '?') || str_contains($clean, '#')) {
            return false;
        }
        foreach (self::ALLOWED_FOLDERS as $folder) {
            if (str_starts_with($clean, $folder . '/') && strlen($clean) > strlen($folder) + 1) {
                return true;
            }
        }
        return false;
    }

    public static function isAllowedUrl(?string $url, bool $allowDefaultStaticLogo = false): bool
    {
        if ($url === null || trim($url) === '') {
            return true;
        }

        $trimmed = trim($url);

        if ($allowDefaultStaticLogo && $trimmed === self::DEFAULT_STATIC_LOGO) {
            return true;
        }

        $key = self::extractKey($trimmed);
        return $key !== null && self::isSafeKey($key);
    }

    /**
     * Extract the MinIO object key from a public URL, or null if it is not a MinIO URL.
     */
    public static function extractKey(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }
        $base = self::publicBaseUrl() . '/';
        $trimmed = trim($url);
        if (!str_starts_with($trimmed, $base)) {
            return null;
        }
        $key = ltrim(substr($trimmed, strlen($base)), '/');
        return self::isSafeKey($key) ? $key : null;
    }

    /**
     * Delete an object from MinIO by its public URL or key (safe no-op for static fallback / empty values).
     */
    public static function deleteByUrlOrKey(?string $urlOrKey): bool
    {
        if ($urlOrKey === null || trim($urlOrKey) === '' || trim($urlOrKey) === self::DEFAULT_STATIC_LOGO) {
            return false;
        }

        $key = self::extractKey($urlOrKey);
        if ($key === null && !str_contains($urlOrKey, '://') && !str_starts_with($urlOrKey, '/')) {
            $candidate = ltrim(trim($urlOrKey), '/');
            if (self::isSafeKey($candidate)) {
                $key = $candidate;
            }
        }

        if (!$key) {
            return false;
        }

        try {
            if (Storage::disk(self::DISK)->exists($key)) {
                return Storage::disk(self::DISK)->delete($key);
            }
        } catch (\Throwable) {
            // Do not crash entity update/delete if MinIO is temporarily unreachable during cleanup
        }

        return false;
    }
}
