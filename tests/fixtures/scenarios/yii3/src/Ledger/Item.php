<?php

declare(strict_types=1);

namespace App\Ledger;

use DateTimeImmutable;
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Trait\RepositoryTrait;

/** Every kind of column, typed. */
class Item extends ActiveRecord
{
    use RepositoryTrait;

    public int $id;
    public string $name;
    public int $qty = 0;
    public bool $flag = false;
    public ?float $ratio = null;
    public ?string $price = null;
    public ?string $note = null;
    public ?DateTimeImmutable $born = null;
    public ?DateTimeImmutable $at = null;
    public ?array $data = null;
    public ?int $big = null;
    public int $version = 0;

    public function tableName(): string
    {
        return 'item';
    }
}
