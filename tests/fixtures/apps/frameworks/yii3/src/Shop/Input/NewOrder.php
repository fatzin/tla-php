<?php

declare(strict_types=1);

namespace App\Shop\Input;

use Yiisoft\Input\Http\AbstractInput;
use Yiisoft\Input\Http\Attribute\Parameter\Body;
use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\Each;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Nested;
use Yiisoft\Validator\Rule\Required;

final class NewOrder extends AbstractInput
{
    public function __construct(
        #[Body('user_id')]
        #[Required]
        #[Integer(min: 1, skipOnError: true)]
        public readonly int|string $user = '',
        #[Body('lines')]
        #[Count(min: 1)]
        #[Each([new Nested(['product_id' => [new Required(), new Integer()], 'amount' => [new Required(), new Integer(min: 1)]])])]
        public readonly array $lines = [],
    ) {
    }
}
