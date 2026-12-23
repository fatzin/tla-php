<?php

declare(strict_types=1);

namespace Checks;

use Illuminate\Pagination\UrlWindow;
use TlaPhp\Php\Attribute\{Ignore, Invariant, Range};

/** What UrlWindow needs of a paginator, with the page number as the link (AbstractPaginator::getUrlRange gives page => url). */
final class FakePaginator implements \Illuminate\Contracts\Pagination\LengthAwarePaginator
{
    public $onEachSide;

    public function __construct(private int $last, private int $current, int $each)
    {
        $this->onEachSide = $each;
    }

    public function lastPage() { return $this->last; }
    public function currentPage() { return $this->current; }

    public function getUrlRange($start, $end)
    {
        $range = [];
        foreach (range($start, $end) as $page) {
            $range[$page] = "/?page={$page}";
        }
        return $range;
    }
}

/**
 * The real Illuminate\Pagination\UrlWindow, for every page count from 1 to 16, every current page and
 * 0 to 3 links on each side. What the pagination view shows is first, then "..." and slider, then "..." and last.
 * Documented in the view: page 1 and the last page and the current page are shown, with $onEachSide links around the current one;
 * and a "..." stands for at least one page that is left out.
 */
final class UrlWindowMutant extends UrlWindow
{
    private FakePaginator $fake;

    public function __construct(#[Range(1, 16)] int $last, #[Range(1, 16)] int $current, #[Range(0, 3)] int $each)
    {
        $this->fake = new FakePaginator($last, min($current, $last), $each);
        parent::__construct($this->fake);
    }

    #[Ignore('called by get() with the paginator\'s own value')]
    public function getAdjacentUrlRange($onEachSide) { return parent::getAdjacentUrlRange($onEachSide); }

    /** @return list<int> the pages shown, in the order of the view, and which segments they belong to */
    private function shown(): array
    {
        $window = $this->get();
        $pages = [];
        foreach (['first', 'slider', 'last'] as $part) {
            foreach (array_keys($window[$part] ?? []) as $page) {
                $pages[] = $page;
            }
        }
        return $pages;
    }

    #[Invariant]
    public function everyPageOnceAndInOrder(): bool
    {
        $pages = $this->shown();
        for ($i = 1; $i < count($pages); $i++) {
            if ($pages[$i] <= $pages[$i - 1]) {
                return false;
            }
        }
        return $pages === [] || ($pages[0] >= 1 && $pages[count($pages) - 1] <= $this->fake->lastPage());
    }

    #[Invariant]
    public function firstLastAndCurrentAreShown(): bool
    {
        if ($this->fake->lastPage() === 1) {
            return true; // no links at all, the view shows nothing
        }
        $pages = $this->shown();
        return in_array(1, $pages, true) && in_array($this->fake->lastPage(), $pages, true) && in_array($this->fake->currentPage(), $pages, true);
    }

    #[Invariant]
    public function theNeighboursOfTheCurrentPageAreShown(): bool
    {
        if ($this->fake->lastPage() === 1) {
            return true;
        }
        $pages = $this->shown();
        $each = $this->fake->onEachSide;
        for ($page = max(1, $this->fake->currentPage() - $each); $page <= min($this->fake->lastPage(), $this->fake->currentPage() + $each); $page++) {
            if (!in_array($page, $pages, true)) {
                return false;
            }
        }
        return true;
    }

    #[Invariant]
    public function anEllipsisHidesAtLeastTwoPages(): bool
    {
        $pages = $this->shown();
        for ($i = 1; $i < count($pages); $i++) {
            if ($pages[$i] - $pages[$i - 1] === 3) {
                return false; // "..." for one page: showing the page takes the same room
            }
        }
        return true;
    }
}
