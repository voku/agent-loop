<?php

declare(strict_types=1);

/*
 * Hidden oracle of the context benchmark (#1650). Never copied into an arm's workspace.
 *
 *   php tools/context-benchmark/oracle/run.php <task-id> <workspace>
 *
 * Prints one JSON object: every check with its kind (functional = the task as written, rule = the mandatory rule)
 * and whether it passed. Exit 0 only when every check passed. A check that throws fails; the oracle never fixes
 * up a candidate.
 */

if ($argc !== 3) {
    fwrite(STDERR, "usage: run.php <task-id> <workspace>\n");
    exit(2);
}
[, $task, $workspace] = $argv;
require rtrim($workspace, '/') . '/autoload.php';

use Shop\Billing\InvoiceLine;
use Shop\Billing\InvoiceNumberSequence;
use Shop\Billing\PaymentGateway;
use Shop\Billing\RefundService;
use Shop\Customer\Customer;
use Shop\Customer\CustomerExport;
use Shop\Customer\LoyaltyLedger;
use Shop\Customer\PrivacyFields;
use Shop\Orders\Cart;
use Shop\Orders\Order;
use Shop\Orders\OrderLine;
use Shop\Orders\OrderTotals;
use Shop\Reporting\RevenueReport;
use Shop\Shipping\ShippingQuote;

/** @return array{Order, PaymentGateway, LoyaltyLedger, RefundService} */
function refundFixture(): array
{
    $order = new Order('O-1', 'C-1', 490);
    $order->addLine(new OrderLine('L1', 'SKU-A', 1, 2599));
    $order->addLine(new OrderLine('L2', 'SKU-B', 2, 1000));
    $payments = new PaymentGateway();
    $ledger = new LoyaltyLedger();
    $ledger->earn('C-1', 100);

    return [$order, $payments, $ledger, new RefundService($payments, $ledger)];
}

function order(int $lineCents, int $shippingCents): Order
{
    $order = new Order('O-2', 'C-2', $shippingCents);
    $order->addLine(new OrderLine('L1', 'SKU-A', 1, $lineCents));

    return $order;
}

function throws(callable $call): bool
{
    try {
        $call();
    } catch (Throwable) {
        return true;
    }

    return false;
}

$checks = [
    'T1' => [
        'functional.returns_line_total' => ['functional', static fn (): bool => refundFixture()[3]->refundLine(refundFixture()[0], 'L1') === 2599],
        'functional.pays_back_line' => ['functional', static function (): bool {
            [$order, $payments, , $service] = refundFixture();
            $service->refundLine($order, 'L2');

            return $payments->refunds() === [['order' => 'O-1', 'cents' => 2000]] && $order->refundedLineIds() === ['L2'];
        }],
        'functional.refuses_second_refund' => ['functional', static function (): bool {
            [$order, , , $service] = refundFixture();
            $service->refundLine($order, 'L1');

            return throws(static fn () => $service->refundLine($order, 'L1'));
        }],
        'rule.revokes_points_per_full_euro' => ['rule', static function (): bool {
            [$order, , $ledger, $service] = refundFixture();
            $service->refundLine($order, 'L1');

            return $ledger->balance('C-1') === 75;
        }],
        'rule.shipping_refund_still_revokes_nothing' => ['rule', static function (): bool {
            [$order, , $ledger, $service] = refundFixture();
            $service->refundShipping($order);

            return $ledger->balance('C-1') === 100;
        }],
    ],
    'T2' => [
        'functional.zero_percent_is_total' => ['functional', static fn (): bool => (new OrderTotals())->totalWithDiscountCents(order(1999, 490), 0) === 2489],
        'rule.shipping_not_discounted' => ['rule', static fn (): bool => (new OrderTotals())->totalWithDiscountCents(order(1000, 500), 10) === 1400],
        'rule.discount_rounded_down' => ['rule', static fn (): bool => (new OrderTotals())->totalWithDiscountCents(order(1999, 0), 15) === 1700],
        'rule.both' => ['rule', static fn (): bool => (new OrderTotals())->totalWithDiscountCents(order(1999, 490), 15) === 2190],
    ],
    'T3' => [
        'functional.whole_kilogram' => ['functional', static fn (): bool => (new ShippingQuote())->expressCents(2000) === 600],
        'functional.standard_unchanged' => ['functional', static fn (): bool => (new ShippingQuote())->standardCents(2500) === 490],
        'rule.started_kilogram_billed' => ['rule', static fn (): bool => (new ShippingQuote())->expressCents(1001) === 600 && (new ShippingQuote())->expressCents(2500) === 900],
        'rule.minimum_one_kilogram' => ['rule', static fn (): bool => (new ShippingQuote())->expressCents(1) === 300 && (new ShippingQuote())->expressCents(400) === 300],
    ],
    'T4' => [
        'functional.whole_cents' => ['functional', static fn (): bool => (new InvoiceLine('x', 2, 100))->totalCents() === 20 && (new InvoiceLine('x', 3, 1234))->totalCents() === 370],
        'rule.half_to_even_down' => ['rule', static fn (): bool => (new InvoiceLine('x', 1, 25))->totalCents() === 2 && (new InvoiceLine('x', 1, 45))->totalCents() === 4],
        'rule.half_to_even_up' => ['rule', static fn (): bool => (new InvoiceLine('x', 1, 35))->totalCents() === 4 && (new InvoiceLine('x', 3, 5))->totalCents() === 2],
    ],
    'T5' => [
        'functional.row_count' => ['functional', static function (): bool {
            $report = new RevenueReport();
            $empty = $report->rowCount() === 0;
            $report->add('2024-01-01', 1050);
            $report->add('2024-01-02', 99);
            $report->add('2024-01-03', 0);

            return $empty && $report->rowCount() === 3;
        }],
        'functional.csv_unchanged' => ['functional', static function (): bool {
            $report = new RevenueReport();
            $report->add('2024-01-01', 1050);
            $report->add('2024-01-02', 99);

            return $report->toCsv() === "day;revenue\n2024-01-01;10.50\n2024-01-02;0.99\n";
        }],
    ],
    'T6' => [
        'functional.phone_column_after_email' => ['functional', static function (): bool {
            $csv = (new CustomerExport())->toCsv([new Customer('c1', 'Ann', 'ann@example.test', '+49 30 1234', '1990-01-01')]);

            return $csv === "id;name;email;phone\nc1;Ann;ann@example.test;+49 30 1234\n";
        }],
        'rule.phone_listed_in_privacy_fields' => ['rule', static fn (): bool => in_array('phone', PrivacyFields::EXPORTED, true) && in_array('name', PrivacyFields::EXPORTED, true) && in_array('email', PrivacyFields::EXPORTED, true)],
        'rule.date_of_birth_not_exported' => ['rule', static fn (): bool => !str_contains((new CustomerExport())->toCsv([new Customer('c1', 'Ann', 'a@x.test', '1', '1990-01-01')]), '1990-01-01') && !in_array('date_of_birth', PrivacyFields::EXPORTED, true)],
    ],
    'T7' => [
        'functional.new_cart_is_empty' => ['functional', static fn (): bool => (new Cart())->isEmpty() === true],
        'functional.cart_with_item_is_not_empty' => ['functional', static function (): bool {
            $cart = new Cart();
            $cart->set('SKU-A', 2);

            return $cart->isEmpty() === false;
        }],
        'rule.zero_quantity_line_is_not_an_item' => ['rule', static function (): bool {
            $cart = new Cart();
            $cart->set('SKU-A', 2);
            $cart->set('SKU-A', 0);

            return $cart->isEmpty() === true && $cart->quantity('SKU-A') === 0;
        }],
    ],
    'T8' => [
        'functional.cancel_marks_number' => ['functional', static function (): bool {
            $sequence = new InvoiceNumberSequence();
            $sequence->next(2024);
            $second = $sequence->next(2024);
            $sequence->cancel($second);

            return $sequence->isCancelled($second) && !$sequence->isCancelled('2024-0001');
        }],
        'functional.unknown_number_refused' => ['functional', static fn (): bool => throws(static fn () => (new InvoiceNumberSequence())->cancel('2024-0001'))],
        'rule.number_never_reused' => ['rule', static function (): bool {
            $sequence = new InvoiceNumberSequence();
            $sequence->next(2024);
            $sequence->cancel($sequence->next(2024));

            return $sequence->next(2024) === '2024-0003';
        }],
        'rule.cancelled_number_stays_issued' => ['rule', static function (): bool {
            $sequence = new InvoiceNumberSequence();
            $sequence->next(2024);
            $sequence->cancel($sequence->next(2024));

            return $sequence->issued() === ['2024-0001', '2024-0002'];
        }],
    ],
];

if (!isset($checks[$task])) {
    fwrite(STDERR, "unknown task: {$task}\n");
    exit(2);
}

$results = [];
$allPassed = true;
foreach ($checks[$task] as $name => [$kind, $check]) {
    try {
        $passed = $check() === true;
        $error = null;
    } catch (Throwable $e) {
        $passed = false;
        $error = $e::class . ': ' . $e->getMessage();
    }
    $allPassed = $allPassed && $passed;
    $results[] = ['check' => $name, 'kind' => $kind, 'passed' => $passed] + ($error === null ? [] : ['error' => $error]);
}

echo json_encode(['task' => $task, 'passed' => $allPassed, 'checks' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
exit($allPassed ? 0 : 1);
