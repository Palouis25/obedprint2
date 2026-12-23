<?php
declare(strict_types=1);

namespace ObedPrint\Controllers;

use ObedPrint\Core\Db;
use ObedPrint\Core\HttpException;
use ObedPrint\Core\Logger;
use ObedPrint\Core\RateLimiter;
use ObedPrint\Core\Request;
use ObedPrint\Core\ValidationException;
use ObedPrint\Core\Validator;
use ObedPrint\Services\OrderService;
use ObedPrint\Services\PricingService;
use ObedPrint\Services\Settings;
use ObedPrint\Services\UploadService;

/** Customer-facing order endpoints. Every query is scoped to the logged-in customer. */
final class OrderController
{
    public static function list(Request $r, array $p, array $user): array
    {
        $st = Db::pdo()->prepare('SELECT order_ref, order_type, status, payment_status, estimated_total, final_total, order_date
            FROM orders WHERE customer_id = ? ORDER BY order_date DESC, order_id DESC LIMIT 200');
        $st->execute([$user['id']]);
        return $st->fetchAll();
    }

    private static function owned(string $ref, int $customerId): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM orders WHERE order_ref = ? AND customer_id = ?');
        $st->execute([strtoupper($ref), $customerId]);
        $o = $st->fetch();
        if (!$o) {
            throw new HttpException(404, 'Order not found.'); // same answer for "not yours" and "does not exist"
        }
        return $o;
    }

    public static function show(Request $r, array $p, array $user): array
    {
        return OrderService::detail(self::owned($p['ref'], (int) $user['id']), false);
    }

    public static function download(Request $r, array $p, array $user): never
    {
        $o = self::owned($p['ref'], (int) $user['id']);
        $st = Db::pdo()->prepare('SELECT * FROM uploads WHERE upload_id = ? AND order_id = ? AND customer_id = ? AND deleted_at IS NULL');
        $st->execute([(int) $p['id'], $o['order_id'], $user['id']]);
        $f = $st->fetch();
        if (!$f) {
            throw new HttpException(404, 'File not found.');
        }
        UploadService::stream($f);
    }

    private static function throttleOrders(int $customerId): string
    {
        $key = RateLimiter::key('order', (string) $customerId, '-');
        if (RateLimiter::tooMany($key, 30, 3600)) {
            throw new HttpException(429, 'You have submitted many orders recently. Please try again later or contact the shop.');
        }
        return $key;
    }

    public static function createPrint(Request $r, array $p, array $user): array
    {
        $key = self::throttleOrders((int) $user['id']);
        // PHP silently drops the whole body when post_max_size is exceeded.
        $len = (int) ($r->server['CONTENT_LENGTH'] ?? 0);
        if ($len > 0 && !$r->body && !$r->files) {
            throw new ValidationException(['file' => 'The upload is larger than this server allows.'], 'The upload is larger than this server allows.');
        }
        $estimate = PricingService::estimate($r->body);
        $v = new Validator($r->body);
        $phone = $v->phone('contact_phone', false) ?? (string) $user['phone'];
        $note = $v->str('customer_note', false, 0, 1000, true);
        $v->fail();

        $blobUrl = $r->body['blob_url'] ?? null;
        $isBlob = $blobUrl !== null;
        $temporary = null;
        if ($isBlob) {
            if (!is_string($blobUrl)) {
                throw new ValidationException(['file' => 'The uploaded document is invalid.']);
            }
            $st = Db::pdo()->prepare('SELECT original_name, mime_type, file_size FROM pending_blob_uploads
                WHERE blob_url = ? AND customer_id = ? AND expires_at > UTC_TIMESTAMP()');
            $st->execute([$blobUrl, $user['id']]);
            $pending = $st->fetch();
            if (!$pending) {
                throw new ValidationException(['file' => 'The uploaded document expired. Please upload it again.']);
            }
            $temporary = UploadService::downloadToTemp($blobUrl, (int) $pending['file_size']);
            $f = [
                'tmp_name' => $temporary,
                'name' => $pending['original_name'],
                'size' => (int) $pending['file_size'],
            ];
        } else {
            $f = $r->files['file'] ?? null;
            if (!is_array($f) || is_array($f['error'] ?? null)) {
                throw new ValidationException(['file' => 'Please choose a document to upload.']);
            }
            match ($f['error']) {
                UPLOAD_ERR_OK => null,
                UPLOAD_ERR_NO_FILE => throw new ValidationException(['file' => 'Please choose a document to upload.']),
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => throw new ValidationException(['file' => 'The file is larger than this server allows.']),
                default => throw new ValidationException(['file' => 'The upload failed. Please try again.']),
            };
            if (!is_uploaded_file($f['tmp_name'])) {
                throw new ValidationException(['file' => 'The upload failed. Please try again.']);
            }
        }

        try {
            $info = UploadService::validate($f['tmp_name'], (string) $f['name'], (int) $f['size'], Settings::allowedExtensions(), Settings::maxUploadBytes());
            $stored = $isBlob ? $blobUrl : UploadService::store($f['tmp_name']);
            $file = $info + ['stored_name' => $stored];
            if ($isBlob) $file['pending_blob_url'] = $blobUrl;
            $res = OrderService::createPrintOrder($user, $estimate, $file, $phone, $note);
        } catch (\Throwable $e) {
            if (!$isBlob && isset($stored)) UploadService::delete($stored);
            throw $e;
        } finally {
            if ($temporary !== null) @unlink($temporary);
        }
        RateLimiter::hit($key);
        Logger::info('Print order created', ['ref' => $res['order_ref'], 'customer' => $user['id']]);
        return $res;
    }

    public static function createStationery(Request $r, array $p, array $user): array
    {
        $key = self::throttleOrders((int) $user['id']);
        $v = new Validator($r->body);
        $phone = $v->phone('contact_phone', false) ?? (string) $user['phone'];
        $note = $v->str('customer_note', false, 0, 1000, true);
        $items = $r->body['items'] ?? null;
        $lines = [];
        if (!is_array($items) || !$items || count($items) > 60) {
            $v->error('items', 'Your cart is empty or has too many items.');
        } else {
            foreach ($items as $i) {
                $iv = new Validator(is_array($i) ? $i : []);
                $pid = $iv->int('product_id', 1, PHP_INT_MAX);
                $qty = $iv->int('quantity', 1, 1000);
                try {
                    $iv->fail();
                    $lines[] = ['product_id' => $pid, 'quantity' => $qty];
                } catch (ValidationException) {
                    $v->error('items', 'One of the cart items is invalid.');
                }
            }
        }
        $v->fail();
        $res = OrderService::createStationeryOrder($user, $lines, $phone, $note);
        RateLimiter::hit($key);
        Logger::info('Stationery order created', ['ref' => $res['order_ref'], 'customer' => $user['id']]);
        return $res;
    }
}
