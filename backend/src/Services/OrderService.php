<?php
declare(strict_types=1);

namespace ObedPrint\Services;

use ObedPrint\Core\Db;
use ObedPrint\Core\HttpException;
use ObedPrint\Core\Money;
use ObedPrint\Core\ValidationException;
use PDO;

final class OrderService
{
    public const STATUSES = ['pending_review', 'confirmed', 'processing', 'ready_for_collection', 'collected', 'cancelled'];

    /** Allowed status transitions (admin only). */
    public const TRANSITIONS = [
        'pending_review' => ['confirmed', 'cancelled'],
        'confirmed' => ['processing', 'ready_for_collection', 'cancelled'],
        'processing' => ['ready_for_collection', 'cancelled'],
        'ready_for_collection' => ['collected', 'processing', 'cancelled'],
        'collected' => [],
        'cancelled' => [],
    ];

    public static function generateRef(PDO $pdo): string
    {
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', Settings::get('order_ref_prefix', 'OP')) ?? 'OP');
        $prefix = substr($prefix === '' ? 'OP' : $prefix, 0, 6);
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        for ($try = 0; $try < 10; $try++) {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $ref = $prefix . '-' . substr($code, 0, 4) . '-' . substr($code, 4);
            $st = $pdo->prepare('SELECT 1 FROM orders WHERE order_ref = ?');
            $st->execute([$ref]);
            if (!$st->fetchColumn()) {
                return $ref;
            }
        }
        throw new HttpException(500, 'Could not generate an order reference. Please try again.');
    }

    private static function addHistory(PDO $pdo, int $orderId, ?int $adminId, ?string $old, string $new, ?string $note): void
    {
        $pdo->prepare('INSERT INTO order_status_history (order_id, changed_by_admin_id, old_status, new_status, note) VALUES (?,?,?,?,?)')
            ->execute([$orderId, $adminId, $old, $new, $note]);
    }

    /**
     * Creates a printing order. $file is validated metadata plus 'stored_name', already saved to
     * local private storage or private Blob storage by the caller.
     */
    public static function createPrintOrder(array $customer, array $estimate, array $file, string $phone, ?string $note): array
    {
        return Db::transaction(function (PDO $pdo) use ($customer, $estimate, $file, $phone, $note) {
            $calc = $estimate['calc'];
            $spec = $estimate['spec'];
            $ref = self::generateRef($pdo);
            $pdo->prepare('INSERT INTO orders (order_ref, customer_id, order_type, status, estimated_total, contact_phone, customer_note)
                VALUES (?,?,?,?,?,?,?)')->execute([$ref, $customer['id'], 'print', 'pending_review', $calc['total'], $phone, $note]);
            $orderId = (int) $pdo->lastInsertId();

            $desc = sprintf('%s - %s, %s, %s, %d page(s) x %d cop%s',
                $spec['service_name'], $spec['paper_size'], $spec['colour_mode'] === 'bw' ? 'Black & white' : 'Colour',
                $spec['sides'] === 'single' ? 'single-sided' : 'double-sided', $spec['pages'], $spec['copies'], $spec['copies'] === 1 ? 'y' : 'ies');
            $pdo->prepare('INSERT INTO order_items (order_id, service_id, description, quantity, unit_price, line_total, options_json)
                VALUES (?,?,?,?,?,?,?)')->execute([
                $orderId, $spec['service_id'], $desc, $spec['copies'], $calc['unit_price'], $calc['printing_subtotal'],
                json_encode(['spec' => $spec, 'calc' => $calc], JSON_UNESCAPED_UNICODE),
            ]);
            foreach ($calc['finishing_lines'] as $line) {
                $pdo->prepare('INSERT INTO order_items (order_id, description, quantity, unit_price, line_total, options_json) VALUES (?,?,?,?,?,?)')
                    ->execute([$orderId, 'Finishing: ' . $line['label'], 1, $line['amount'], $line['amount'], json_encode(['finishing_id' => $line['finishing_id']])]);
            }
            $pdo->prepare('INSERT INTO uploads (order_id, customer_id, stored_name, original_name, mime_type, file_size, sha256) VALUES (?,?,?,?,?,?,?)')
                ->execute([$orderId, $customer['id'], $file['stored_name'], $file['original_name'], $file['mime'], $file['size'], $file['sha256']]);
            if (isset($file['pending_blob_url'])) {
                $pdo->prepare('DELETE FROM pending_blob_uploads WHERE blob_url = ? AND customer_id = ?')
                    ->execute([$file['pending_blob_url'], $customer['id']]);
            }
            self::addHistory($pdo, $orderId, null, null, 'pending_review', 'Order submitted by customer');
            return ['order_ref' => $ref, 'estimated_total' => $calc['total']];
        });
    }

    /** @param list<array{product_id:int,quantity:int}> $lines */
    public static function createStationeryOrder(array $customer, array $lines, string $phone, ?string $note): array
    {
        if (!$lines) {
            throw new ValidationException(['items' => 'Your cart is empty.']);
        }
        return Db::transaction(function (PDO $pdo) use ($customer, $lines, $phone, $note) {
            $policy = Settings::get('stock_policy', 'submission');
            $qty = [];
            foreach ($lines as $l) {
                $qty[$l['product_id']] = ($qty[$l['product_id']] ?? 0) + $l['quantity'];
            }
            ksort($qty); // consistent lock order avoids deadlocks
            $in = implode(',', array_fill(0, count($qty), '?'));
            $st = $pdo->prepare("SELECT product_id, product_name, unit_price, stock_qty, active FROM products WHERE product_id IN ($in) ORDER BY product_id FOR UPDATE");
            $st->execute(array_keys($qty));
            $products = [];
            foreach ($st->fetchAll() as $p) {
                $products[(int) $p['product_id']] = $p;
            }
            $errors = [];
            $totalCents = 0;
            foreach ($qty as $pid => $q) {
                $p = $products[$pid] ?? null;
                if (!$p || !(int) $p['active']) {
                    $errors['items'] = 'An item in your cart is no longer available. Please review your cart.';
                    continue;
                }
                if ((int) $p['stock_qty'] < $q) {
                    $errors['items'] = sprintf('Not enough stock for "%s" (available: %d). Please reduce the quantity.', $p['product_name'], (int) $p['stock_qty']);
                    continue;
                }
                $totalCents += Money::cents($p['unit_price']) * $q;
            }
            if ($errors) {
                throw new ValidationException($errors, $errors['items']);
            }

            $ref = self::generateRef($pdo);
            $commit = $policy !== 'confirmation';
            $pdo->prepare('INSERT INTO orders (order_ref, customer_id, order_type, status, estimated_total, contact_phone, customer_note, stock_committed)
                VALUES (?,?,?,?,?,?,?,?)')->execute([$ref, $customer['id'], 'stationery', 'pending_review', Money::fmt($totalCents), $phone, $note, $commit ? 1 : 0]);
            $orderId = (int) $pdo->lastInsertId();
            foreach ($qty as $pid => $q) {
                $p = $products[$pid];
                $line = Money::fmt(Money::cents($p['unit_price']) * $q);
                $pdo->prepare('INSERT INTO order_items (order_id, product_id, description, quantity, unit_price, line_total) VALUES (?,?,?,?,?,?)')
                    ->execute([$orderId, $pid, $p['product_name'], $q, $p['unit_price'], $line]);
                if ($commit) {
                    self::moveStock($pdo, $pid, -$q, 'order_commit', null, $orderId, 'Reserved for order ' . $ref);
                }
            }
            self::addHistory($pdo, $orderId, null, null, 'pending_review', 'Order submitted by customer');
            return ['order_ref' => $ref, 'estimated_total' => Money::fmt($totalCents)];
        });
    }

    /** Applies a signed stock change and logs it. Caller must hold a row lock (inside a transaction). */
    public static function moveStock(PDO $pdo, int $productId, int $delta, string $type, ?int $adminId, ?int $orderId, ?string $reason): void
    {
        $pdo->prepare('UPDATE products SET stock_qty = stock_qty + ? WHERE product_id = ?')->execute([$delta, $productId]);
        $pdo->prepare('INSERT INTO stock_movements (product_id, admin_id, order_id, movement_type, quantity, reason) VALUES (?,?,?,?,?,?)')
            ->execute([$productId, $adminId, $orderId, $type, $delta, $reason]);
    }

    public static function changeStatus(array $admin, string $ref, string $newStatus, ?string $note): array
    {
        if (!in_array($newStatus, self::STATUSES, true)) {
            throw new ValidationException(['status' => 'Choose a valid status.']);
        }
        if ($newStatus === 'cancelled' && ($note === null || $note === '')) {
            throw new ValidationException(['note' => 'A reason is required when cancelling an order.']);
        }
        return Db::transaction(function (PDO $pdo) use ($admin, $ref, $newStatus, $note) {
            $st = $pdo->prepare('SELECT * FROM orders WHERE order_ref = ? FOR UPDATE');
            $st->execute([$ref]);
            $o = $st->fetch();
            if (!$o) {
                throw new HttpException(404, 'Order not found.');
            }
            $old = $o['status'];
            if (!in_array($newStatus, self::TRANSITIONS[$old], true)) {
                throw new HttpException(409, sprintf('An order that is "%s" cannot be changed to "%s".', $old, $newStatus));
            }
            $orderId = (int) $o['order_id'];
            $committed = (int) $o['stock_committed'];

            if ($o['order_type'] === 'stationery') {
                $items = $pdo->prepare('SELECT product_id, quantity FROM order_items WHERE order_id = ? AND product_id IS NOT NULL ORDER BY product_id');
                $items->execute([$orderId]);
                $rows = $items->fetchAll();
                if ($newStatus === 'confirmed' && !$committed) {
                    foreach ($rows as $r) {
                        $s = $pdo->prepare('SELECT product_name, stock_qty FROM products WHERE product_id = ? FOR UPDATE');
                        $s->execute([$r['product_id']]);
                        $p = $s->fetch();
                        if (!$p || (int) $p['stock_qty'] < (int) $r['quantity']) {
                            throw new HttpException(409, sprintf('Cannot confirm: not enough stock for "%s".', $p['product_name'] ?? 'a product'));
                        }
                    }
                    foreach ($rows as $r) {
                        self::moveStock($pdo, (int) $r['product_id'], -(int) $r['quantity'], 'order_commit', (int) $admin['id'], $orderId, 'Stock committed on confirmation of ' . $ref);
                    }
                    $committed = 1;
                } elseif ($newStatus === 'cancelled' && $committed) {
                    foreach ($rows as $r) {
                        $pdo->prepare('SELECT stock_qty FROM products WHERE product_id = ? FOR UPDATE')->execute([$r['product_id']]);
                        self::moveStock($pdo, (int) $r['product_id'], (int) $r['quantity'], 'order_release', (int) $admin['id'], $orderId, 'Order ' . $ref . ' cancelled');
                    }
                    $committed = 0;
                }
            }

            $pdo->prepare('UPDATE orders SET status = ?, stock_committed = ?, cancel_reason = ?, collected_at = ? WHERE order_id = ?')->execute([
                $newStatus, $committed, $newStatus === 'cancelled' ? $note : $o['cancel_reason'],
                $newStatus === 'collected' ? gmdate('Y-m-d H:i:s') : $o['collected_at'], $orderId,
            ]);
            self::addHistory($pdo, $orderId, (int) $admin['id'], $old, $newStatus, $note);
            return ['order_ref' => $ref, 'status' => $newStatus];
        });
    }

    public static function setFinalTotal(array $admin, string $ref, string $newTotal, string $reason): array
    {
        return Db::transaction(function (PDO $pdo) use ($admin, $ref, $newTotal, $reason) {
            $st = $pdo->prepare('SELECT * FROM orders WHERE order_ref = ? FOR UPDATE');
            $st->execute([$ref]);
            $o = $st->fetch();
            if (!$o) {
                throw new HttpException(404, 'Order not found.');
            }
            if (in_array($o['status'], ['collected', 'cancelled'], true)) {
                throw new HttpException(409, 'The price of a completed or cancelled order cannot be changed.');
            }
            $old = $o['final_total'] ?? $o['estimated_total'];
            $paid = self::paidCents($pdo, (int) $o['order_id']);
            if ($paid > Money::cents($newTotal)) {
                throw new HttpException(409, 'The new total is lower than the amount already paid.');
            }
            $pdo->prepare('UPDATE orders SET final_total = ? WHERE order_id = ?')->execute([$newTotal, $o['order_id']]);
            $pdo->prepare('INSERT INTO order_price_changes (order_id, admin_id, old_total, new_total, reason) VALUES (?,?,?,?,?)')
                ->execute([$o['order_id'], $admin['id'], $old, $newTotal, $reason]);
            self::refreshPaymentStatus($pdo, (int) $o['order_id']);
            return ['order_ref' => $ref, 'final_total' => $newTotal];
        });
    }

    public static function paidCents(PDO $pdo, int $orderId): int
    {
        $st = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE order_id = ?');
        $st->execute([$orderId]);
        return Money::cents($st->fetchColumn());
    }

    public static function refreshPaymentStatus(PDO $pdo, int $orderId): string
    {
        $st = $pdo->prepare('SELECT COALESCE(final_total, estimated_total) FROM orders WHERE order_id = ?');
        $st->execute([$orderId]);
        $total = Money::cents($st->fetchColumn());
        $paid = self::paidCents($pdo, $orderId);
        $status = $paid <= 0 ? 'unpaid' : ($paid >= $total ? 'paid' : 'partial');
        $pdo->prepare('UPDATE orders SET payment_status = ? WHERE order_id = ?')->execute([$status, $orderId]);
        return $status;
    }

    public static function recordPayment(array $admin, string $ref, string $amount, string $method, ?string $note): array
    {
        if (!in_array($method, array_filter(array_map('trim', explode(',', Settings::get('payment_methods', 'Cash')))), true)) {
            throw new ValidationException(['method' => 'Choose a valid payment method.']);
        }
        return Db::transaction(function (PDO $pdo) use ($admin, $ref, $amount, $method, $note) {
            $st = $pdo->prepare('SELECT * FROM orders WHERE order_ref = ? FOR UPDATE');
            $st->execute([$ref]);
            $o = $st->fetch();
            if (!$o) {
                throw new HttpException(404, 'Order not found.');
            }
            if ($o['status'] === 'cancelled') {
                throw new HttpException(409, 'Payments cannot be recorded on a cancelled order.');
            }
            $total = Money::cents($o['final_total'] ?? $o['estimated_total']);
            $paid = self::paidCents($pdo, (int) $o['order_id']);
            if ($paid + Money::cents($amount) > $total) {
                throw new HttpException(409, sprintf('This payment exceeds the outstanding balance (%s).', Money::fmt($total - $paid)));
            }
            $pdo->prepare('INSERT INTO payments (order_id, amount, method, received_by_admin_id, note) VALUES (?,?,?,?,?)')
                ->execute([$o['order_id'], $amount, $method, $admin['id'], $note]);
            $status = self::refreshPaymentStatus($pdo, (int) $o['order_id']);
            return ['order_ref' => $ref, 'payment_status' => $status, 'balance' => Money::fmt($total - $paid - Money::cents($amount))];
        });
    }

    /** Full order detail. $forAdmin adds payments with staff names and internal fields. */
    public static function detail(array $order, bool $forAdmin): array
    {
        $pdo = Db::pdo();
        $id = (int) $order['order_id'];
        $items = $pdo->prepare('SELECT item_id, description, quantity, unit_price, line_total, options_json FROM order_items WHERE order_id = ? ORDER BY item_id');
        $items->execute([$id]);
        $itemRows = array_map(static function ($r) {
            $opts = $r['options_json'] ? json_decode($r['options_json'], true) : null;
            unset($r['options_json']);
            $r['spec'] = $opts['spec'] ?? null;
            return $r;
        }, $items->fetchAll());

        $files = $pdo->prepare('SELECT upload_id, original_name, mime_type, file_size, uploaded_at FROM uploads WHERE order_id = ? AND deleted_at IS NULL ORDER BY upload_id');
        $files->execute([$id]);

        $hist = $pdo->prepare('SELECT h.old_status, h.new_status, h.note, h.changed_at' . ($forAdmin ? ', a.full_name AS changed_by' : '') . '
            FROM order_status_history h' . ($forAdmin ? ' LEFT JOIN admins a ON a.admin_id = h.changed_by_admin_id' : '') . ' WHERE h.order_id = ? ORDER BY h.history_id');
        $hist->execute([$id]);

        $pc = $pdo->prepare('SELECT old_total, new_total, reason, changed_at FROM order_price_changes WHERE order_id = ? ORDER BY change_id');
        $pc->execute([$id]);

        $paid = self::paidCents($pdo, $id);
        $total = Money::cents($order['final_total'] ?? $order['estimated_total']);
        $out = [
            'order_ref' => $order['order_ref'], 'order_type' => $order['order_type'], 'status' => $order['status'],
            'estimated_total' => $order['estimated_total'], 'final_total' => $order['final_total'],
            'payment_status' => $order['payment_status'], 'amount_paid' => Money::fmt($paid), 'balance' => Money::fmt(max(0, $total - $paid)),
            'contact_phone' => $order['contact_phone'], 'customer_note' => $order['customer_note'], 'cancel_reason' => $order['cancel_reason'],
            'order_date' => $order['order_date'], 'updated_at' => $order['updated_at'], 'collected_at' => $order['collected_at'],
            'items' => $itemRows, 'files' => $files->fetchAll(), 'history' => $hist->fetchAll(), 'price_changes' => $pc->fetchAll(),
        ];
        if ($forAdmin) {
            $pay = $pdo->prepare('SELECT p.amount, p.method, p.note, p.paid_at, a.full_name AS received_by FROM payments p
                LEFT JOIN admins a ON a.admin_id = p.received_by_admin_id WHERE p.order_id = ? ORDER BY p.payment_id');
            $pay->execute([$id]);
            $out['payments'] = $pay->fetchAll();
            $out['stock_committed'] = (bool) $order['stock_committed'];
            $c = $pdo->prepare('SELECT customer_id, full_name, phone, email FROM customers WHERE customer_id = ?');
            $c->execute([$order['customer_id']]);
            $out['customer'] = $c->fetch();
        }
        return $out;
    }
}
