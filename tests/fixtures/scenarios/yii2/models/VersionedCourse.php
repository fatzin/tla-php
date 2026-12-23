<?php

namespace app\models;

class VersionedCourse extends Course
{
    public function optimisticLock()
    {
        return 'version';
    }
}
