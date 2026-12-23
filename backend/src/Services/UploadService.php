<?php
declare(strict_types=1);

namespace ObedPrint\Services;

use ObedPrint\Core\Env;
use ObedPrint\Core\HttpException;
use ObedPrint\Core\Logger;
use ObedPrint\Core\Db;
use ObedPrint\Core\ValidationException;

/**
 * Validates customer documents and keeps them in private storage.
 * Local uploads use random files outside the web root; Vercel uploads use private Blob URLs.
 */
final class UploadService
{
    /** extension => [allowed detected MIME types, content check] */
    public const TYPES = [
        'pdf'  => [['application/pdf'], 'pdf'],
        'docx' => [['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'], 'ooxml'],
        'xlsx' => [['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'], 'ooxml'],
        'pptx' => [['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'], 'ooxml'],
        'doc'  => [['application/msword', 'application/x-ole-storage', 'application/vnd.ms-office', 'application/octet-stream', 'application/CDFV2'], 'ole'],
        'jpg'  => [['image/jpeg'], 'image'],
        'jpeg' => [['image/jpeg'], 'image'],
        'png'  => [['image/png'], 'image'],
    ];

    public static function storageDir(): string
    {
        $dir = Env::get('UPLOAD_DIR', APP_ROOT . '/storage/uploads');
        return rtrim($dir, '/\\');
    }

    public static function registerPendingBlob(array $data): array
    {
        $customerId = filter_var($data['customer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $url = $data['url'] ?? null;
        $pathname = $data['pathname'] ?? null;
        $name = $data['original_name'] ?? null;
        $mime = $data['mime_type'] ?? null;
        $size = filter_var($data['file_size'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $actualPathname = is_string($url) ? self::blobPathname($url) : null;
        if (!$customerId || !is_string($url) || !is_string($pathname) || !is_string($name) || !is_string($mime) || !$size
            || mb_strlen($name, 'UTF-8') > 255 || preg_match('/[\x00-\x1f\x7f]/', $name)
            || $name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, '\\')
            || strlen($mime) > 100 || $actualPathname === null
            || ($pathname !== $actualPathname && rawurldecode($pathname) !== $actualPathname)
            || !self::validBlobPathname($actualPathname, $customerId, $name)
            || $size > 52428800) {
            throw new HttpException(422, 'Invalid uploaded document metadata.');
        }

        Db::pdo()->prepare('INSERT INTO pending_blob_uploads
            (pathname, blob_url, customer_id, original_name, mime_type, file_size, expires_at)
            VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR))
            ON DUPLICATE KEY UPDATE blob_url = VALUES(blob_url), customer_id = VALUES(customer_id),
                original_name = VALUES(original_name), mime_type = VALUES(mime_type), file_size = VALUES(file_size),
                expires_at = VALUES(expires_at)')
            ->execute([$actualPathname, $url, $customerId, $name, $mime, $size]);

        return ['registered' => true];
    }

    public static function discardPendingBlob(array $data): array
    {
        $customerId = filter_var($data['customer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $url = $data['url'] ?? null;
        if (!$customerId || !is_string($url) || self::blobPathname($url) === null) {
            throw new HttpException(422, 'Invalid uploaded document metadata.');
        }
        Db::pdo()->prepare('DELETE FROM pending_blob_uploads WHERE blob_url = ? AND customer_id = ?')
            ->execute([$url, $customerId]);
        return ['discarded' => true];
    }

    /**
     * @return array{ext:string,mime:string,size:int,sha256:string,original_name:string}
     * @throws ValidationException
     */
    public static function validate(string $tmpPath, string $originalName, int $size, array $allowedExt, int $maxBytes): array
    {
        $fail = static fn (string $m) => throw new ValidationException(['file' => $m]);
        if ($size <= 0 || !is_file($tmpPath) || filesize($tmpPath) === 0) {
            $fail('The uploaded file is empty.');
        }
        if ($size > $maxBytes || filesize($tmpPath) > $maxBytes) {
            $fail('The file is too large. Maximum size is ' . round($maxBytes / 1048576, 1) . ' MB.');
        }
        $name = basename(str_replace('\\', '/', $originalName));
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, $allowedExt, true) || !isset(self::TYPES[$ext])) {
            $fail('This file type is not accepted. Allowed types: ' . strtoupper(implode(', ', $allowedExt)) . '.');
        }
        // Reject files that smuggle another extension (e.g. shell.php.pdf) in the name.
        if (preg_match('/\.(php\d?|phtml|phar|exe|js|sh|bat|cmd|html?|svg)(\.|$)/i', $name)) {
            $fail('This file name is not accepted.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmpPath);
        [$mimes, $check] = self::TYPES[$ext];
        if (!in_array($mime, $mimes, true)) {
            $fail('The file content does not match its type (.' . $ext . ').');
        }
        $head = (string) file_get_contents($tmpPath, false, null, 0, 8);
        $ok = match ($check) {
            'pdf' => str_starts_with($head, '%PDF-'),
            'ooxml' => str_starts_with($head, "PK\x03\x04") && self::zipHasEntry($tmpPath, '[Content_Types].xml'),
            'ole' => str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"),
            'image' => @getimagesize($tmpPath) !== false,
            default => false,
        };
        if (!$ok) {
            $fail('The file appears to be damaged or is not a valid .' . $ext . ' document.');
        }
        return [
            'ext' => $ext, 'mime' => $mime === 'application/octet-stream' || $mime === 'application/zip' ? self::TYPES[$ext][0][0] : $mime,
            'size' => filesize($tmpPath), 'sha256' => hash_file('sha256', $tmpPath), 'original_name' => mb_substr($name, 0, 255),
        ];
    }

    private static function zipHasEntry(string $path, string $entry): bool
    {
        if (!class_exists(\ZipArchive::class)) {
            return true; // signature already checked; zip extension not available on this host
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return false;
        }
        $has = $zip->locateName($entry) !== false;
        $zip->close();
        return $has;
    }

    /** Moves a validated local upload into private storage and returns its relative name. */
    public static function store(string $tmpPath, bool $isHttpUpload = true): string
    {
        $sub = gmdate('Y') . '/' . gmdate('m');
        $dir = self::storageDir() . '/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            Logger::error('Upload directory is not writable', ['dir' => $dir]);
            throw new HttpException(500, 'File storage is not available. Please contact the shop.');
        }
        $stored = $sub . '/' . bin2hex(random_bytes(16)) . '.dat';
        $dest = self::storageDir() . '/' . $stored;
        $moved = $isHttpUpload ? move_uploaded_file($tmpPath, $dest) : copy($tmpPath, $dest);
        if (!$moved) {
            Logger::error('Failed to move uploaded file', ['dest' => $dest]);
            throw new HttpException(500, 'The file could not be saved. Please try again.');
        }
        @chmod($dest, 0640);
        return $stored;
    }

    public static function delete(string $stored): void
    {
        if (self::blobPathname($stored) !== null) {
            $token = Env::get('BLOB_READ_WRITE_TOKEN', '');
            if ($token === '') {
                Logger::error('Cannot delete private Blob without BLOB_READ_WRITE_TOKEN');
                return;
            }
            $parts = explode('_', $token);
            $storeId = $parts[3] ?? '';
            $ch = curl_init('https://blob.vercel-storage.com/delete');
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode(['urls' => [$stored]], JSON_THROW_ON_ERROR),
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $token,
                    'Content-Type: application/json',
                    'x-api-version: 13',
                    'x-vercel-blob-store-id: ' . $storeId,
                    'x-api-blob-request-id: ' . $storeId . ':' . (int) (microtime(true) * 1000) . ':' . bin2hex(random_bytes(6)),
                    'x-api-blob-request-attempt: 0',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
            ]);
            $response = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            if ($response === false || $status < 200 || $status >= 300) {
                Logger::error('Failed to delete private Blob', ['status' => $status, 'error' => $error]);
            }
            return;
        }
        $path = self::resolve($stored);
        if ($path && is_file($path)) {
            @unlink($path);
        }
    }

    private static function validBlobPathname(string $pathname, int $customerId, string $name): bool
    {
        $parts = explode('/', $pathname);
        return count($parts) === 4
            && $parts[0] === 'uploads'
            && $parts[1] === (string) $customerId
            && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $parts[2]) === 1
            && $parts[3] === $name;
    }

    private static function blobPathname(string $url, bool $allowQuery = false): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || !preg_match('/^[a-z0-9-]+\.private\.blob\.vercel-storage\.com$/i', (string) ($parts['host'] ?? ''))
            || isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])
            || (!$allowQuery && isset($parts['query'])) || isset($parts['fragment'])) {
            return null;
        }
        $pathname = rawurldecode(ltrim((string) ($parts['path'] ?? ''), '/'));
        $newPath = preg_match('#^uploads/[1-9][0-9]*/[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}/[^/\\\\\x00-\x1f\x7f]{1,255}$#uD', $pathname) === 1;
        $legacyPath = preg_match('#^uploads/[1-9][0-9]*/[a-f0-9-]{36}\.[a-z0-9]{1,10}$#iD', $pathname) === 1;
        if (strlen($pathname) > 950 || (!$newPath && !$legacyPath)) {
            return null;
        }
        $name = basename($pathname);
        if ($name === '.' || $name === '..') return null;
        return $pathname;
    }

    private static function presignedBlobDownloadUrl(string $url): string
    {
        $pathname = self::blobPathname($url);
        $host = Env::get('VERCEL_URL', '');
        $internalToken = Env::get('OBEDPRINT_INTERNAL_TOKEN', '');
        if ($pathname === null) {
            throw new HttpException(404, 'The file is no longer available.');
        }
        if ($host === '' || !preg_match('/^[a-z0-9.-]+$/i', $host) || $internalToken === '') {
            Logger::error('Private Blob downloads are not configured');
            throw new HttpException(503, 'File storage is not available. Please contact the shop.');
        }

        $ch = curl_init('https://' . $host . '/api/blob-upload');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode([
                'action' => 'presign-download',
                'url' => $url,
                'pathname' => $pathname,
            ], JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Internal-Token: ' . $internalToken,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        $payload = is_string($response) ? json_decode($response, true) : null;
        $downloadUrl = $payload['data']['download_url'] ?? null;
        if ($response === false || $status !== 200 || !is_string($downloadUrl)
            || self::blobPathname($downloadUrl, true) !== $pathname) {
            Logger::error('Failed to presign private Blob download', ['status' => $status, 'error' => $error]);
            throw new HttpException(502, 'The uploaded document could not be retrieved. Please try again.');
        }
        return $downloadUrl;
    }

    public static function downloadToTemp(string $url, ?int $expectedSize = null): string
    {
        if (self::blobPathname($url) === null) {
            throw new HttpException(404, 'The file is no longer available.');
        }
        $token = Env::get('BLOB_READ_WRITE_TOKEN', '');
        if ($token === '') {
            Logger::error('Private Blob access is not configured');
            throw new HttpException(503, 'File storage is not available. Please contact the shop.');
        }
        $path = tempnam(sys_get_temp_dir(), 'obedprint-');
        if ($path === false || ($out = fopen($path, 'wb')) === false) {
            throw new HttpException(500, 'Temporary file storage is not available.');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $out,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 90,
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        fclose($out);

        clearstatcache(true, $path);
        $actualSize = is_file($path) ? filesize($path) : false;
        if ($ok === false || $status !== 200 || $actualSize === false || $actualSize < 1
            || ($expectedSize !== null && $actualSize !== $expectedSize)) {
            @unlink($path);
            Logger::error('Failed to retrieve private Blob', ['status' => $status, 'error' => $error]);
            throw new HttpException(502, 'The uploaded document could not be retrieved. Please upload it again.');
        }
        return $path;
    }

    /** Resolves a stored name to an absolute path, refusing anything that escapes the storage directory. */
    public static function resolve(string $stored): ?string
    {
        if (!preg_match('#^\d{4}/\d{2}/[a-f0-9]{32}\.dat$#', $stored)) {
            return null;
        }
        return self::storageDir() . '/' . $stored;
    }

    /** Streams a stored file as an attachment (authorisation must already have been checked by the caller). */
    public static function stream(array $row): never
    {
        $stored = (string) $row['stored_name'];
        $temporary = self::blobPathname($stored) !== null;
        if ($temporary) {
            $downloadUrl = self::presignedBlobDownloadUrl($stored);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: private, no-store');
            echo json_encode(['ok' => true, 'data' => ['download_url' => $downloadUrl]], JSON_THROW_ON_ERROR);
            exit;
        }
        $path = self::resolve($stored);
        if ($path === null || !is_file($path)) throw new HttpException(404, 'The file is no longer available.');
        $safeName = preg_replace('/[^A-Za-z0-9._ -]/', '_', (string) $row['original_name']) ?: 'document';
        header_remove('Content-Security-Policy');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Content-Type: ' . ($row['mime_type'] ?: 'application/octet-stream'));
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($path);
        if ($temporary) @unlink($path);
        exit;
    }
}
