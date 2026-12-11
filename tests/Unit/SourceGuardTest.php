<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The package talks to the shop only through aFina (spec §3.3): src/ names no shop package or class, no shop table
 * and no kernel table, and composer.json requires or suggests no shop package.
 */

it('finds nothing in src/', function () {
    expect(fakturoidGuardViolations(fakturoidPath('src')))->toBe([])
        ->and(count(fakturoidFiles(['php'])))->toBeGreaterThan(10);
});

it('finds no shop package in composer.json', function () {
    $composer = json_decode((string) file_get_contents(fakturoidPath('composer.json')), true, 512, JSON_THROW_ON_ERROR);

    expect(fakturoidComposerViolations($composer))->toBe([])
        ->and(array_keys($composer['suggest']))->toBe(['evolution-cms/emcp']);
});

it('catches each forbidden pattern in a planted file', function (string $code, string $rule) {
    $dir = fakturoidTempDir('guard');
    @mkdir($dir . '/Nested', 0775, true);
    file_put_contents($dir . '/Nested/Offender.php', "<?php\n\n" . $code . "\n");

    expect(fakturoidGuardViolations($dir))->toHaveCount(1)
        ->and(fakturoidGuardViolations($dir)[0])->toStartWith('Nested/Offender.php: ' . $rule);
})->with([
    'vendor namespace' => ['use Seiger\\Models\\Order;', 'shop package'],
    'package name in a comment' => ['// works with SCOMMERCE only', 'shop package'],
    'shop class' => ['$x = sOrder::find(1);', 'shop class'],
    'cart class' => ['$cart = new sCart();', 'shop class'],
    'checkout class' => ['return sCheckout::class;', 'shop class'],
    'shop table in single quotes' => ["DB::table('s_orders')->get();", 'shop table'],
    'shop table inside SQL' => ['DB::select("select * from s_order_items where id = 1");', 'shop table'],
    'shop table interpolated' => ['$q = "select * from s_products where id = {$id}";', 'shop table'],
    'kernel table' => ["DB::table('afina_connections')->get();", 'kernel table'],
    'kernel table in a comment' => ['// reads afina_deliveries directly', 'kernel table'],
]);

it('reports one line per hit across several files', function () {
    $dir = fakturoidTempDir('guard');
    file_put_contents($dir . '/A.php', "<?php\n\$a = 'afina_events'; \$b = sCart::class;\n");
    file_put_contents($dir . '/B.php', "<?php\n// Seiger\n");
    file_put_contents($dir . '/notes.txt', "afina_events sCart Seiger\n");

    expect(fakturoidGuardViolations($dir))->toEqualCanonicalizing([
        'A.php: shop class: sCart',
        'A.php: kernel table: afina_events',
        'B.php: shop package: Seiger',
    ]);
});

it('leaves similar but allowed names alone', function (string $code) {
    $dir = fakturoidTempDir('guard');
    file_put_contents($dir . '/Fine.php', "<?php\n\n" . $code . "\n");

    expect(fakturoidGuardViolations($dir))->toBe([]);
})->with([
    'hasOrder' => ['if ($this->hasOrder()) { return; }'],
    'thisOrder' => ['$thisOrder = 1;'],
    'isOrderCancelled' => ['function isOrderCancelled(): bool { return false; }'],
    'sOrders plural and prefixed words' => ['$sOrders = []; $isCart = true; $sCartItems = 0;'],
    'permission names' => ["\$p = ['afina_view', 'afina_manage'];"],
    'upper-case code' => ["\$c = 'AFINA_TOO_OLD';"],
    'prefixed code' => ["\$k = 'error_afina_too_old';"],
    'kernel config key' => ["\$c = 'cms.settings.aFina.minimisation';"],
    'shop table words outside strings' => ['$s_orders = 1; // s_orders is a column name here'],
    'format strings and ordinary words' => ["\$f = sprintf('%s_%d', 'is_array', 'has_items');"],
]);

it('catches shop packages in every package list of composer.json', function () {
    expect(fakturoidComposerViolations([
        'require' => ['php' => '^8.3', 'seiger/scommerce' => '*'],
        'require-dev' => ['seiger/stask' => '*'],
        'suggest' => ['seiger/smultisite' => 'x', 'evolution-cms/emcp' => 'x'],
    ]))->toBe([
        'require: seiger/scommerce',
        'require-dev: seiger/stask',
        'suggest: seiger/smultisite',
    ]);
});

it('starts every PHP file with the SPDX licence line', function () {
    $missing = array_values(array_filter(fakturoidFiles(['php']), static fn (string $file) => !str_contains(
        (string) file_get_contents(fakturoidPath($file)),
        '// SPDX-License-Identifier: GPL-3.0-or-later',
    )));

    expect($missing)->toBe([]);
});

it('requires the aFina kernel with its wake signals (0.1.34 or later)', function () {
    $composer = json_decode((string) file_get_contents(fakturoidPath('composer.json')), true, 512, JSON_THROW_ON_ERROR);

    expect($composer['require']['elcreator/afina'])->toStartWith('^0.1.34');
});
