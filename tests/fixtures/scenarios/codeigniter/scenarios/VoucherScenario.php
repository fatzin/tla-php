<?php

namespace Scenarios;

use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** One voucher, two requests, and a unique key that says no. */
#[Scenario]
class VoucherScenario
{
    #[Process(times: 2)]
    public function redeem(): void
    {
        if (service('ticketOffice')->redeem('XMAS', 'ana@example.com')) {
            Model::record('gifts', 'XMAS');
        }
    }

    #[Invariant]
    public function oneGiftPerVoucher(): bool
    {
        return count(Model::recorded('gifts')) <= 1;
    }
}

#[Scenario]
class VoucherCheckedScenario extends VoucherScenario
{
    #[Process(times: 2)]
    public function redeem(): void
    {
        if (service('ticketOffice')->redeemChecked('XMAS', 'ana@example.com')) {
            Model::record('gifts', 'XMAS');
        }
    }
}
