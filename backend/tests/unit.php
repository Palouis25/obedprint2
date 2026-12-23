<?php
declare(strict_types=1);

/**
 * Unit tests (no database, no web server). Run:  php backend/tests/unit.php
 * Exit code 0 = all passed.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

use ObedPrint\Core\Money;
use ObedPrint\Core\Request;
use ObedPrint\Core\ValidationException;
use ObedPrint\Core\Validator;
use ObedPrint\Services\PriceCalculator;
use ObedPrint\Services\UploadService;

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  PASS  $name\n";
    } else {
        $fail++;
        echo "  FAIL  $name" . ($detail ? "  -> $detail" : '') . "\n";
    }
}
function throws(callable $fn, string $class = \Throwable::class): bool
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return $e instanceof $class;
    }
    return false;
}

echo "PriceCalculator\n";
$rule = ['unit_price' => '1.00', 'price_basis' => 'page', 'sides' => 'single', 'min_charge' => '0.00'];
$r = PriceCalculator::calculate($rule, [], 10, 2);
check('documentation example 10 pages x 2 copies x 1.00 = 20.00', $r['total'] === '20.00', $r['total']);
$r = PriceCalculator::calculate(['unit_price' => '0.80'] + $rule, [], 7, 3);
check('0.80 x 7 x 3 = 16.80 (no float drift)', $r['total'] === '16.80', $r['total']);
$r = PriceCalculator::calculate(['unit_price' => '0.10'] + $rule, [], 3, 1);
check('0.10 x 3 = 0.30 exactly', $r['total'] === '0.30', $r['total']);
$sheet = ['price_basis' => 'sheet', 'sides' => 'double', 'unit_price' => '2.00', 'min_charge' => '0'];
$r = PriceCalculator::calculate($sheet, [], 5, 1);
check('sheet basis, double-sided, 5 pages = 3 sheets', $r['billable_units'] === 3 && $r['total'] === '6.00', json_encode($r));
$r = PriceCalculator::calculate(['sides' => 'single'] + $sheet, [], 5, 1);
check('sheet basis, single-sided, 5 pages = 5 sheets', $r['billable_units'] === 5, (string) $r['billable_units']);
$r = PriceCalculator::calculate(['min_charge' => '5.00'] + $rule, [], 2, 1);
check('minimum charge raises small job', $r['total'] === '5.00' && $r['minimum_charge_applied'], $r['total']);
$r = PriceCalculator::calculate(['min_charge' => '5.00'] + $rule, [], 10, 1);
check('minimum charge not applied to larger job', $r['total'] === '10.00' && !$r['minimum_charge_applied']);
$fin = [
    ['name' => 'A', 'charge_type' => 'per_order', 'charge' => '3.00'],
    ['name' => 'B', 'charge_type' => 'per_copy', 'charge' => '10.00'],
    ['name' => 'C', 'charge_type' => 'per_page', 'charge' => '0.25'],
];
$r = PriceCalculator::calculate($rule, $fin, 4, 2);
check('finishing: order 3 + copy 20 + page 2.00 + printing 8.00 = 33.00', $r['finishing_subtotal'] === '25.00' && $r['total'] === '33.00', json_encode([$r['finishing_subtotal'], $r['total']]));
check('rejects zero pages', throws(fn () => PriceCalculator::calculate($rule, [], 0, 1), \InvalidArgumentException::class));
check('rejects zero copies', throws(fn () => PriceCalculator::calculate($rule, [], 1, 0), \InvalidArgumentException::class));
check('rejects unknown finishing charge type', throws(fn () => PriceCalculator::calculate($rule, [['name' => 'x', 'charge_type' => 'weird', 'charge' => '1']], 1, 1)));

echo "Money\n";
check('cents/fmt round trip', Money::fmt(Money::cents('1234.56')) === '1234.56');
check('cents handles 19.99', Money::cents('19.99') === 1999);

echo "Validator\n";
$v = new Validator(['name' => "  Ab\x00c  ", 'phone' => '+220 (123) 4567', 'email' => 'Test@Example.COM', 'n' => '12', 'm' => '12.5', 'e' => 'bw', 'ids' => '1,2,2,3']);
check('str trims and strips control chars', $v->str('name') === 'Abc');
check('phone normalised', $v->phone('phone') === '+2201234567');
check('email lower-cased', $v->email('email') === 'test@example.com');
check('int in range', $v->int('n', 1, 20) === 12);
check('money normalised', $v->money('m') === '12.50');
check('enum accepted', $v->enum('e', ['bw', 'colour']) === 'bw');
check('ids deduplicated', $v->ids('ids') === [1, 2, 3]);
$v->fail();
check('valid input raises no error', true);
$bad = new Validator(['phone' => 'abc', 'email' => 'nope', 'n' => '99', 'm' => '1.234', 'e' => 'x', 'p' => 'short']);
$bad->phone('phone'); $bad->email('email', true); $bad->int('n', 1, 20); $bad->money('m'); $bad->enum('e', ['a']); $bad->password('p');
$fields = [];
try { $bad->fail(); } catch (ValidationException $e) { $fields = array_keys($e->fields); }
check('invalid input flags every bad field', count($fields) === 6, implode(',', $fields));
check('money rejects negative', throws(function () { $x = new Validator(['m' => '-5']); $x->money('m'); $x->fail(); }, ValidationException::class));
check('int rejects non-numeric', throws(function () { $x = new Validator(['n' => '1e3']); $x->int('n', 1, 5000); $x->fail(); }, ValidationException::class));
check('normalizePhone rejects too short', Validator::normalizePhone('12345') === null);

echo "Request path parsing\n";
foreach ([
    '/obedprint/backend/public/api/services?x=1' => '/services',
    '/api/orders/OP-ABCD-2345' => '/orders/OP-ABCD-2345',
    '/obedprint/backend/public/index.php/api/health' => '/health',
    '/api/index.php/api/health' => '/health',
    '/api' => '/',
] as $uri => $expected) {
    $_SERVER['REQUEST_URI'] = $uri;
    check("path for $uri", Request::fromGlobals()->path === $expected, Request::fromGlobals()->path);
}

echo "UploadService::validate\n";
$tmp = sys_get_temp_dir() . '/obed_unit_' . bin2hex(random_bytes(4));
@mkdir($tmp);
$allowed = ['pdf', 'docx', 'jpg', 'jpeg', 'png'];
$max = 1048576;
$mk = function (string $name, string $bytes) use ($tmp): string {
    $p = $tmp . '/' . $name . '.tmp';
    file_put_contents($p, $bytes);
    return $p;
};
$pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
$ok = fn (string $path, string $name) => UploadService::validate($path, $name, filesize($path), $allowed, $max);
check('valid PDF accepted', $ok($mk('a', $pdf), 'report.pdf')['ext'] === 'pdf');
$img = imagecreatetruecolor(4, 4); ob_start(); imagepng($img); $png = ob_get_clean();
check('valid PNG accepted', $ok($mk('b', $png), 'pic.png')['mime'] === 'image/png');
$zipPath = $tmp . '/d.docx'; $z = new ZipArchive(); $z->open($zipPath, ZipArchive::CREATE);
$z->addFromString('[Content_Types].xml', '<Types/>'); $z->addFromString('word/document.xml', '<w/>'); $z->close();
check('valid DOCX accepted', $ok($zipPath, 'essay.docx')['ext'] === 'docx');
check('PHP script renamed .pdf rejected', throws(fn () => $ok($mk('c', "<?php system(\$_GET['c']); ?>"), 'shell.pdf'), ValidationException::class));
check('plain text renamed .png rejected', throws(fn () => $ok($mk('e', 'hello world'), 'x.png'), ValidationException::class));
check('.php extension rejected', throws(fn () => $ok($mk('f', $pdf), 'a.php'), ValidationException::class));
check('double extension shell.php.pdf rejected', throws(fn () => $ok($mk('g', $pdf), 'shell.php.pdf'), ValidationException::class));
check('.exe rejected', throws(fn () => $ok($mk('h', 'MZ......'), 'setup.exe'), ValidationException::class));
check('no extension rejected', throws(fn () => $ok($mk('i', $pdf), 'noext'), ValidationException::class));
check('empty file rejected', throws(fn () => UploadService::validate($mk('j', ''), 'a.pdf', 0, $allowed, $max), ValidationException::class));
check('oversize rejected', throws(fn () => UploadService::validate($mk('k', $pdf), 'a.pdf', 5 * 1048576, $allowed, $max), ValidationException::class));
check('pdf disallowed when not in allow-list', throws(fn () => UploadService::validate($mk('l', $pdf), 'a.pdf', strlen($pdf), ['png'], $max), ValidationException::class));
check('zip without Content_Types rejected as docx', throws(function () use ($tmp, $allowed, $max) {
    $p = $tmp . '/bad.docx'; $zz = new ZipArchive(); $zz->open($p, ZipArchive::CREATE); $zz->addFromString('x.txt', 'y'); $zz->close();
    UploadService::validate($p, 'bad.docx', filesize($p), $allowed, $max);
}, ValidationException::class));
check('resolve rejects path traversal', UploadService::resolve('../../etc/passwd') === null);
check('resolve rejects wrong shape', UploadService::resolve('2026/11/abc.dat') === null);
check('resolve accepts generated shape', UploadService::resolve('2026/11/' . str_repeat('a', 32) . '.dat') !== null);

array_map('unlink', glob($tmp . '/*') ?: []);
@rmdir($tmp);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
