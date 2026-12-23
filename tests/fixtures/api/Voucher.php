<?php

declare(strict_types=1);

namespace Api\Fixtures;

use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** Its result depends on settings and names that the program around TLA-PHP may change, and on the database. */
final class Vouchers
{
    public function __construct(private readonly \PDO $pdo) {}

    public function redeem(): void
    {
        $said = [
            defined('OF_THE_HOST') ? OF_THE_HOST : 'no constant',
            isset(get_defined_constants()['OF_THE_HOST']) ? 'one of them' : 'not in the list',
            function_exists('of_the_host') ? 'a function' : 'no function',
            json_encode(0.1),
            (string) (1 / 3),
            bcdiv('1', '3'),
            mb_strlen('é'),
            date('H', 0),
            sprintf('%.1f', 1.5),
            strtoupper('é'),
        ];
        Model::record('said', implode(' ', $said));
        // The two databases read || in different ways, and the steps say which one it was.
        $row = $this->pdo->query("SELECT ('a' || 'b') AS joined, used FROM vouchers WHERE id = 1")->fetch(\PDO::FETCH_ASSOC);
        Model::record('joined', (string) $row['joined']);
        if ((int) $row['used'] === 0) {
            $this->pdo->exec('UPDATE vouchers SET used = used + 1 WHERE id = 1');
        }
    }
}

#[Scenario]
final class Voucher
{
    public function setUp(): void
    {
        Model::table('vouchers', ['used' => 'int']);
        Model::insert('vouchers', ['used' => 0]);
    }

    #[Process(times: 2)]
    public function redeem(Vouchers $vouchers): void
    {
        $vouchers->redeem();
    }

    #[Invariant]
    public function isUsedOnce(): bool
    {
        return Model::rows('vouchers')[0]['used'] <= 1;
    }
}
