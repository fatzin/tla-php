<?php

namespace app\services;

use yii\base\Component;

class Gateway extends Component
{
    public $currency = 'USD';

    public function charge(string $key, string $amount): void
    {
        throw new \LogicException('Calls the bank');
    }
}
