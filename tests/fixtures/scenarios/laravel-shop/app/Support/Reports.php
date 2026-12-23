<?php

namespace App\Support;

class Reports
{
    /** @param iterable<Report> $reports */
    public function __construct(public iterable $reports)
    {
    }

    public function titles(): array
    {
        $titles = [];
        foreach ($this->reports as $report) {
            $titles[] = $report->title();
        }

        return $titles;
    }
}
