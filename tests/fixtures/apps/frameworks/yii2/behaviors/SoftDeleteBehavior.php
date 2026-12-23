<?php

namespace app\behaviors;

use yii\base\Behavior;
use yii\base\Event;
use yii\base\ModelEvent;
use yii\db\ActiveRecord;
use yii\db\Expression;

/** A row that is deleted stays, with the time. */
class SoftDeleteBehavior extends Behavior
{
    const EVENT_AFTER = 'afterSoftDelete';

    public $attribute = 'deleted_at';

    public function events()
    {
        return [ActiveRecord::EVENT_BEFORE_DELETE => 'softDelete'];
    }

    public function softDelete(ModelEvent $event)
    {
        $event->isValid = false;
        $this->owner->updateAttributes([$this->attribute => new Expression('NOW()')]);
        $this->owner->trigger(self::EVENT_AFTER, new Event());
    }
}
