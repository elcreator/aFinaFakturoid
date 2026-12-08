<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFinaFakturoid\Export\OrderPayments;

beforeEach(function () {
    $this->records = fn (int $n) => array_map(fn (int $i) => fakturoidFinancePayment(100, sprintf('0192a4f0-7c1e-7d3a-9b1e-%012d', $i)), range(1, $n));
    $this->pager = function (array $records, int $size, int $pages) {
        $this->calls = [];

        return new OrderPayments(function ($order, int $limit, int $offset) use ($records) {
            $this->calls[] = [$limit, $offset];

            return array_slice($records, $offset, $limit);
        }, $size, $pages);
    };
});

it('reads every page of an order\'s Finance payments', function () {
    $all = (($this->pager)(($this->records)(23), 10, 5))(fakturoidOrder());

    expect($all)->toHaveCount(23)
        ->and(array_sum(array_map(fn ($p) => $p->capturedMinor, $all)))->toBe(2300)
        ->and($this->calls)->toBe([[10, 0], [10, 10], [10, 20]]);
});

it('reads exactly the bound in full pages, and gives null past it instead of a partial sum', function () {
    $exact = (($this->pager)(($this->records)(20), 10, 2))(fakturoidOrder());
    $over = (($this->pager)(($this->records)(21), 10, 2))(fakturoidOrder());

    expect($exact)->toHaveCount(20)
        ->and($over)->toBeNull();
});

it('counts a payment repeated across pages once', function () {
    $records = ($this->records)(12);
    $shifted = new OrderPayments(fn ($order, int $limit, int $offset) => array_slice([$records[0], ...$records], $offset, $limit), 10, 5);

    expect($shifted(fakturoidOrder()))->toHaveCount(12);
});
