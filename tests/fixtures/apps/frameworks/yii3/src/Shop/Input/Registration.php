<?php

declare(strict_types=1);

namespace App\Shop\Input;

use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Input\Http\AbstractInput;
use Yiisoft\Input\Http\Attribute\Data\FromBody;
use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

#[FromBody]
final class Registration extends AbstractInput
{
    #[Trim]
    #[Required]
    #[Length(max: 60)]
    public string $name = '';

    #[Required]
    #[Email]
    public string $email = '';

    #[Length(min: 8)]
    public string $password = '';
}
