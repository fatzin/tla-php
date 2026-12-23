<?php

declare(strict_types=1);

namespace TlaPhp\Site;

/** One Markdown file and where it goes. */
final class Page
{
    public string $title = '';
    public string $description = '';
    public string $html = '';
    /** @var list<array{int, string, string}> level, id and text of the headings below the title */
    public array $headings = [];
    /** @var list<array{string, string, string}> id, heading and text of each section, for the search */
    public array $sections = [];

    /**
     * @param string $source from the root of the repository
     * @param string $target from the root of the site
     */
    public function __construct(public readonly string $source, public readonly string $target)
    {
    }

    /** What leads from this page to the root of the site. */
    public function toRoot(): string
    {
        return str_repeat('../', substr_count($this->target, '/'));
    }
}
