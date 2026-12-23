<?php

namespace Refused;

use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

/** A form with one rule that is not modelled; validating it is refused, and the refusal names the rule or the option. */
abstract class RefusedForm extends \yii\base\Model
{
    public $a = 'x';

    #[Process]
    public function run(): void
    {
        $this->validate();
    }
}

#[Scenario]
final class RefusedUrl extends RefusedForm
{
    public function rules()
    {
        return [['a', 'url']];
    }
}

#[Scenario]
final class RefusedDate extends RefusedForm
{
    public function rules()
    {
        return [['a', 'date', 'format' => 'php:Y-m-d']];
    }
}

#[Scenario]
final class RefusedEncoding extends RefusedForm
{
    public function rules()
    {
        return [['a', 'string', 'encoding' => 'ISO-8859-1']];
    }
}
