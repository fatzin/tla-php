<?php

namespace app\jobs;

/** The same key for the same enrollment, so the bank knows a repeated charge. */
class ChargeOnceJob extends ChargeJob
{
    protected function key($queue): string
    {
        return "enrollment-{$this->enrollmentId}";
    }
}
