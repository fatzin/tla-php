<?php

declare(strict_types=1);

// Needs PHP 8.4.

namespace Hooks;

abstract class Item
{
    public int $pages = 1 { set => max(1, $value); }
}

final class Book extends Item
{
    public private(set) int $sold = 0;
    public string $title { get => ucfirst($this->title); set(string $value) { $this->title = trim($value); } }
    public string $label { get { return "{$this->title} ({$this->pages})"; } }

    public function __construct(string $title) { $this->title = $title; }
    public function sell(): void { $this->sold++; }
}

function main(): void
{
    $book = new Book(' php ');
    $book->pages = -5;
    echo $book->pages, "\n";
    $book->pages = 9;
    echo $book->pages, ' ', $book->title, ' ', $book->label, "\n";
    $book->sell();
    echo $book->sold, "\n";
    try {
        $book->sold = 5;
    } catch (\Error $error) {
        echo $error->getMessage(), "\n";
    }
}
