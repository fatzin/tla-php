<?php

namespace app\models;

class VersionedItem extends Item
{
    public function optimisticLock()
    {
        return 'version';
    }
}
