<?php

namespace Tests\Unit;

use App\Visa\VisaRequestSearch;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\TestCase;

/** S14-B list payment filter: closed values from VisaRequestInput only; the query itself needs MariaDB. */
#[RequiresPhpExtension('intl')]
class VisaPaymentFilterTest extends TestCase
{
    public function test_payment_filter_offers_exactly_the_kinds_and_allowed_cash_branches(): void
    {
        $this->assertSame([
            'cash_customer', 'on_account', 'installment',
            'syria.cash', 'syria.transfer.sham_cash', 'syria.transfer.hawala',
            'erbil.cash', 'erbil.transfer.fib', 'erbil.transfer.super_qi', 'erbil.transfer.hawala',
            'uae.cash', 'uae.bank', 'cash.unrecorded',
        ], VisaRequestSearch::paymentFilters());
    }

    public function test_only_closed_values_are_accepted_and_others_are_reported(): void
    {
        $search = app(VisaRequestSearch::class);
        foreach (['erbil.transfer.fib', 'cash.unrecorded', 'on_account'] as $value) {
            $this->assertSame($value, $search->filters(['payment' => $value], 'employee')['filters']['payment']);
        }
        foreach (['erbil.bank', 'syria.transfer', 'uae.transfer.hawala', 'Cash_customer', ['on_account']] as $value) {
            $result = $search->filters(['payment' => $value], 'head');
            $this->assertNull($result['filters']['payment']);
            $this->assertContains('payment', $result['invalid']);
        }
        $this->assertSame(['payment' => 'uae.bank'], array_intersect_key(VisaRequestSearch::context($search->filters(['payment' => 'uae.bank'], 'employee')['filters']), ['payment' => true]));
    }
}
