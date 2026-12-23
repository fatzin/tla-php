<?php $isTable = $page->source === 'bug-hunt/bugs.json' ?>
<div class="mx-auto max-w-370 lg:grid lg:grid-cols-[272px_minmax(0,1fr)] <?= $isTable ? '' : 'xl:grid-cols-[272px_minmax(0,1fr)_236px]' ?>">
<button class="flex min-h-12 w-full items-center gap-2.5 border-b border-line px-4 text-[15px] text-ink lg:hidden" type="button" aria-expanded="false" aria-controls="menu"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>All pages</button>
<aside id="menu" class="overscroll-contain border-line px-4 pt-4 pb-6 [scrollbar-color:var(--color-line)_transparent] [scrollbar-width:thin] not-data-open:max-lg:hidden max-lg:border-b lg:sticky lg:top-15 lg:h-[calc(100dvh-60px)] lg:overflow-y-auto lg:border-r lg:pt-6 lg:pr-5 lg:pb-10 lg:pl-7">
    <button class="mb-5 flex h-10 w-full items-center gap-2 rounded-lg border border-line bg-raised px-2.5 text-[15px] text-quiet hover:border-quiet" type="button" data-search><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 5 5"/></svg>Search<kbd class="ml-auto text-xs max-lg:hidden">Ctrl K</kbd></button>
    <nav aria-label="<?= $area === 'docs' ? 'Documentation' : 'Bugs found' ?>">
<?php foreach ($menu as $group => $entries): ?>
        <details class="group mb-1"<?= isset($entries[$page->source]) || $group === array_key_first($menu) ? ' open' : '' ?>>
            <summary class="flex list-none items-center justify-between py-1.5 text-[15px] font-semibold text-ink [&::-webkit-details-marker]:hidden"><?= $e($group) ?><svg class="size-4 text-quiet transition-[rotate] group-open:rotate-90" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></summary>
            <ul class="mt-1 mb-3.5 border-l border-line">
<?php foreach ($entries as $source => $name): ?>
                <li><a class="-ml-px block border-l-2 border-transparent py-2 pr-2 pl-4 text-[14.5px]/5 hover:text-ink aria-[current]:border-one aria-[current]:font-semibold aria-[current]:text-one lg:py-1.5" href="<?= $root . $pages[$source]->target ?>"<?= $source === $page->source ? ' aria-current="page"' : '' ?>><?= $e($name) ?></a></li>
<?php endforeach ?>
            </ul>
        </details>
<?php endforeach ?>
    </nav>
</aside>
<main id="content" class="min-w-0 px-4 pt-8 pb-14 sm:px-11 lg:px-14 lg:pt-14 lg:pb-18">
    <article class="<?= $isTable ? 'max-w-250 [&>p]:mb-6 [&>p]:max-w-184 [&>p_a]:text-ink [&>p_a]:underline' : 'prose max-w-184' ?> mx-auto">
        <h1 class="mb-7 text-3xl/9 tracking-tight sm:text-[40px]/11"><?= $e($page->title) ?></h1>
<?php if (count($page->headings) > 1): ?>
        <details class="mb-7 rounded-xl bg-sunk px-4 py-3 text-[15px] xl:hidden">
            <summary class="font-medium text-ink">On this page</summary>
            <div class="mt-2">
<?php foreach ($page->headings as [$level, $id, $text]): ?>
                <p class="mb-0! <?= $level === 3 ? 'pl-3.5' : '' ?>"><a class="block py-1 text-body! no-underline!" href="#<?= $e($id) ?>"><?= $e($text) ?></a></p>
<?php endforeach ?>
            </div>
        </details>
<?php endif ?>
        <?= $page->html ?>
    </article>
    <footer class="mx-auto <?= $isTable ? 'max-w-250' : 'max-w-184' ?>">
        <nav class="mt-16 flex justify-between gap-4 border-t border-line pt-6" aria-label="Next pages">
<?php if ($previous !== null): ?>
            <a class="min-w-0 font-semibold wrap-anywhere text-ink hover:underline" rel="prev" href="<?= $previous[0] ?>"><small class="block text-[13.5px] font-normal text-quiet">Previous</small><?= $e($previous[1]) ?></a>
<?php endif ?>
<?php if ($next !== null): ?>
            <a class="ml-auto text-right min-w-0 font-semibold wrap-anywhere text-ink hover:underline" rel="next" href="<?= $next[0] ?>"><small class="block text-[13.5px] font-normal text-quiet">Next</small><?= $e($next[1]) ?></a>
<?php endif ?>
        </nav>
        <p class="mt-7 text-sm"><a class="text-ink underline decoration-ink/35 underline-offset-3 hover:decoration-ink" href="<?= $edit ?>">Edit this page on GitHub</a></p>
    </footer>
</main>
<?php if (!$isTable): ?>
<aside class="sticky top-15 max-h-[calc(100dvh-60px)] self-start overflow-y-auto pt-15 pr-7 pb-10 text-sm [scrollbar-color:var(--color-line)_transparent] [scrollbar-width:thin] max-xl:hidden" aria-label="On this page">
    <button class="flex items-center gap-2 hover:text-ink data-copied:text-good" type="button" data-copy-page="<?= basename((string) preg_replace('~\.html$~', '.md', $page->target)) ?>"><svg class="size-4" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 9h11v11H9zM5 15H4V4h11v1"/></svg><span>Copy as Markdown</span></button>
<?php if ($page->headings !== []): ?>
    <h2 class="mt-7 mb-2.5">On this page</h2>
    <ul class="border-l border-line" data-contents>
<?php foreach ($page->headings as [$level, $id, $text]): ?>
        <li><a class="-ml-px block border-l-2 border-transparent py-1 <?= $level === 3 ? 'pl-6.5' : 'pl-3.5' ?> leading-5 hover:text-ink aria-[current]:border-ink aria-[current]:text-ink" href="#<?= $e($id) ?>"><?= $e($text) ?></a></li>
<?php endforeach ?>
    </ul>
<?php endif ?>
</aside>
<?php endif ?>
</div>
