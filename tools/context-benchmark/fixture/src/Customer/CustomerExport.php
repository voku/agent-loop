<?php

declare(strict_types=1);

namespace Shop\Customer;

final class CustomerExport
{
    /**
     * @param list<Customer> $customers
     */
    public function toCsv(array $customers): string
    {
        $rows = [['id', 'name', 'email']];
        foreach ($customers as $customer) {
            $rows[] = [$customer->id, $customer->name, $customer->email];
        }

        $out = '';
        foreach ($rows as $row) {
            $out .= implode(';', $row) . "\n";
        }

        return $out;
    }
}
