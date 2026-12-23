<?php
declare(strict_types=1);

/**
 * ObedPrint API front controller. Only this folder (backend/public) should be web-accessible.
 * Routes are served under /api/... (see README for XAMPP and production URLs).
 */
require dirname(__DIR__) . '/src/bootstrap.php';

use ObedPrint\Controllers\AdminCatalogController as Cat;
use ObedPrint\Controllers\AdminOrderController as AdminOrders;
use ObedPrint\Controllers\AuthController as Auth;
use ObedPrint\Controllers\OrderController as Orders;
use ObedPrint\Controllers\PublicController as Pub;
use ObedPrint\Core\Cors;
use ObedPrint\Core\Env;
use ObedPrint\Core\HttpException;
use ObedPrint\Core\Logger;
use ObedPrint\Core\Request;
use ObedPrint\Core\Response;
use ObedPrint\Core\Router;
use ObedPrint\Services\UploadService;

Response::securityHeaders();

try {
    $req = Request::fromGlobals();
    Cors::handle($req);

    if ($req->method === 'POST' && $req->path === '/internal/blob-upload') {
        $expected = Env::get('OBEDPRINT_INTERNAL_TOKEN', '');
        $provided = $req->header('X-Internal-Token') ?? '';
        if ($expected === '' || !hash_equals($expected, $provided)) {
            throw new HttpException(403, 'Not authorized.');
        }
        $action = $req->body['action'] ?? 'register';
        $result = $action === 'discard'
            ? UploadService::discardPendingBlob($req->body)
            : UploadService::registerPendingBlob($req->body);
        Response::json($result);
    }

    $r = new Router();
    $s = ['session' => true];
    $cust = ['role' => 'customer'];
    $admin = ['role' => 'admin'];

    // Public
    $r->add('GET', '/health', [Pub::class, 'health']);
    $r->add('GET', '/csrf', [Pub::class, 'csrf'], $s);
    $r->add('GET', '/config', [Pub::class, 'config']);
    $r->add('GET', '/services', [Pub::class, 'services']);
    $r->add('GET', '/products', [Pub::class, 'products']);
    $r->add('GET', '/product-categories', [Pub::class, 'categories']);
    $r->add('POST', '/estimate', [Pub::class, 'estimate']);

    // Authentication
    $r->add('GET', '/auth/me', [Pub::class, 'me'], $s);
    $r->add('POST', '/auth/register', [Auth::class, 'register'], ['status' => 201]);
    $r->add('POST', '/auth/login', [Auth::class, 'login']);
    $r->add('POST', '/auth/admin-login', [Auth::class, 'adminLogin']);
    $r->add('POST', '/auth/logout', [Auth::class, 'logout']);

    // Customer
    $r->add('PUT', '/account/profile', [Auth::class, 'updateProfile'], $cust);
    $r->add('POST', '/account/password', [Auth::class, 'changePassword'], $cust);
    $r->add('GET', '/orders', [Orders::class, 'list'], $cust);
    $r->add('POST', '/orders/print', [Orders::class, 'createPrint'], $cust + ['status' => 201]);
    $r->add('POST', '/orders/stationery', [Orders::class, 'createStationery'], $cust + ['status' => 201]);
    $r->add('GET', '/orders/{ref}', [Orders::class, 'show'], $cust);
    $r->add('GET', '/orders/{ref}/files/{id}', [Orders::class, 'download'], $cust);

    // Administrator
    $r->add('POST', '/admin/password', [Auth::class, 'changePassword'], $admin);
    $r->add('GET', '/admin/dashboard', [AdminOrders::class, 'dashboard'], $admin);
    $r->add('GET', '/admin/reports', [AdminOrders::class, 'reports'], $admin);
    $r->add('GET', '/admin/orders', [AdminOrders::class, 'list'], $admin);
    $r->add('GET', '/admin/orders/{ref}', [AdminOrders::class, 'show'], $admin);
    $r->add('POST', '/admin/orders/{ref}/status', [AdminOrders::class, 'status'], $admin);
    $r->add('POST', '/admin/orders/{ref}/final-total', [AdminOrders::class, 'finalTotal'], $admin);
    $r->add('POST', '/admin/orders/{ref}/payments', [AdminOrders::class, 'payment'], $admin + ['status' => 201]);
    $r->add('GET', '/admin/orders/{ref}/files/{id}', [AdminOrders::class, 'download'], $admin);

    $r->add('GET', '/admin/services', [Cat::class, 'services'], $admin);
    $r->add('POST', '/admin/services', [Cat::class, 'saveService'], $admin + ['status' => 201]);
    $r->add('PUT', '/admin/services/{id}', [Cat::class, 'saveService'], $admin);
    $r->add('POST', '/admin/price-rules', [Cat::class, 'savePriceRule'], $admin + ['status' => 201]);
    $r->add('PUT', '/admin/price-rules/{id}', [Cat::class, 'savePriceRule'], $admin);
    $r->add('POST', '/admin/finishing', [Cat::class, 'saveFinishing'], $admin + ['status' => 201]);
    $r->add('PUT', '/admin/finishing/{id}', [Cat::class, 'saveFinishing'], $admin);
    $r->add('POST', '/admin/paper-sizes', [Cat::class, 'savePaperSize'], $admin + ['status' => 201]);
    $r->add('PUT', '/admin/paper-sizes/{id}', [Cat::class, 'savePaperSize'], $admin);

    $r->add('GET', '/admin/products', [Cat::class, 'products'], $admin);
    $r->add('POST', '/admin/products', [Cat::class, 'saveProduct'], $admin + ['status' => 201]);
    $r->add('PUT', '/admin/products/{id}', [Cat::class, 'saveProduct'], $admin);
    $r->add('POST', '/admin/products/{id}/stock', [Cat::class, 'adjustStock'], $admin);
    $r->add('GET', '/admin/products/{id}/stock', [Cat::class, 'stockHistory'], $admin);
    $r->add('POST', '/admin/categories', [Cat::class, 'saveCategory'], $admin + ['status' => 201]);
    $r->add('PUT', '/admin/categories/{id}', [Cat::class, 'saveCategory'], $admin);
    $r->add('GET', '/admin/settings', [Cat::class, 'settings'], $admin);
    $r->add('PUT', '/admin/settings', [Cat::class, 'saveSettings'], $admin);

    $r->dispatch($req);
} catch (HttpException $e) {
    Response::error($e->status, $e->getMessage(), $e->fields);
} catch (\Throwable $e) {
    Logger::error('Unhandled exception: ' . $e->getMessage(), ['file' => basename($e->getFile()), 'line' => $e->getLine()]);
    $msg = Env::bool('APP_DEBUG') ? $e->getMessage() : 'Something went wrong on our side. Please try again.';
    Response::error(500, $msg);
}
