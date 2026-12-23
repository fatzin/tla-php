const root = document.body.dataset.root;
const all = (selector, from = document) => [...from.querySelectorAll(selector)];

// The colors: those of the system until one is chosen
all('[data-theme-switch]').forEach((button) => button.addEventListener('click', () => {
    const isDark = (document.documentElement.dataset.theme || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')) === 'dark';
    document.documentElement.dataset.theme = isDark ? 'light' : 'dark';
    try { localStorage.setItem('theme', document.documentElement.dataset.theme); } catch {}
}));

// Copying. The text may be a promise: Safari copies only when the click itself asks for it, not after a download.
const copy = async (button, text) => {
    const label = button.querySelector('span');
    const before = label?.textContent;
    let isDone = true;
    try {
        const blob = Promise.resolve(text).then((plain) => new Blob([plain], { type: 'text/plain' }));
        await (typeof text === 'string' ? navigator.clipboard.writeText(text) : navigator.clipboard.write([new ClipboardItem({ 'text/plain': blob })]));
    } catch { isDone = false; }
    button.toggleAttribute('data-copied', isDone);
    if (label) label.textContent = isDone ? 'Copied' : 'Could not copy';
    button.setAttribute('aria-label', isDone ? 'Copied' : 'Could not copy');
    setTimeout(() => {
        button.removeAttribute('data-copied');
        if (label) label.textContent = before;
        label ? button.removeAttribute('aria-label') : button.setAttribute('aria-label', 'Copy');
    }, 1600);
};
const icon = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 9h11v11H9zM5 15H4V4h11v1"/></svg>';
all('article .code').forEach((block) => {
    block.insertAdjacentHTML('beforeend', `<button class="absolute top-2 right-2 grid size-8.5 place-items-center rounded-lg bg-raised text-quiet hover:bg-sunk hover:text-ink data-copied:text-good" type="button" data-copy-code aria-label="Copy">${icon}</button>`);
});
all('[data-copy-code]').forEach((button) => button.addEventListener('click', () => {
    const block = button.closest('.code');
    const commands = all('.command', block).map((command) => command.textContent);
    // Of a session in a terminal, what was typed
    copy(button, commands.length ? commands.join('\n') : block.querySelector('code').textContent);
}));
all('[data-copy]').forEach((button) => button.addEventListener('click', () => copy(button, button.dataset.copy)));
all('[data-copy-page]').forEach((button) => button.addEventListener('click', () => {
    copy(button, fetch(button.dataset.copyPage).then((answer) => (answer.ok ? answer.text() : document.querySelector('article').innerText)));
}));

// The menu on a small screen, and where the reader is
const opener = document.querySelector('[aria-controls="menu"]');
opener?.addEventListener('click', () => {
    opener.setAttribute('aria-expanded', String(document.getElementById('menu').toggleAttribute('data-open')));
});
document.querySelector('#menu [aria-current]')?.scrollIntoView({ block: 'nearest' });
const links = all('[data-contents] a');
if (links.length) {
    const headings = links.map((link) => document.getElementById(decodeURIComponent(link.hash.slice(1))));
    const mark = () => {
        const isEnd = innerHeight + scrollY >= document.documentElement.scrollHeight - 4;
        let at = isEnd ? headings.length - 1 : headings.findLastIndex((heading) => heading.getBoundingClientRect().top < 130);
        links.forEach((link, index) => index === Math.max(at, 0) ? link.setAttribute('aria-current', 'true') : link.removeAttribute('aria-current'));
    };
    addEventListener('scroll', mark, { passive: true });
    mark();
}

// The search
const dialog = document.querySelector('dialog');
const input = dialog.querySelector('input');
const list = dialog.querySelector('ol');
let index = null;
const open = async () => {
    dialog.showModal();
    input.select();
    index ??= await fetch(`${root}search.json`).then((answer) => answer.json()).catch(() => []);
    show();
};
const show = () => {
    const words = input.value.toLowerCase().split(/\s+/).filter(Boolean);
    const found = !words.length || !index ? [] : index.map((entry) => {
        const [title, heading, url, text] = entry.map((part) => part.toLowerCase());
        // The manual comes before the reports about bugs
        let score = url.startsWith('docs/') ? 15 : 0;
        for (const word of words) {
            const here = (title.includes(word) ? (heading ? 4 : 12) : 0) + (heading.includes(word) ? 10 : 0) + (text.includes(word) ? 1 : 0);
            if (!here) return null;
            score += here;
        }
        return { entry, score };
    }).filter(Boolean).sort((a, b) => b.score - a.score).slice(0, 12);
    list.replaceChildren(...found.map(({ entry: [title, heading, url, text] }, at) => {
        const link = Object.assign(document.createElement('a'), { href: root + url, className: 'block rounded-lg px-3 py-2 leading-6 text-ink hover:bg-sunk data-on:bg-sunk' });
        link.toggleAttribute('data-on', at === 0);
        const first = text.toLowerCase().indexOf(words[0]);
        const small = Object.assign(document.createElement('small'), { className: 'block truncate text-[13.5px] text-quiet', textContent: (first > 40 ? '… ' : '') + text.slice(Math.max(0, first - 40), first + 140) });
        link.append(heading ? `${title}: ${heading}` : title, small);
        const item = document.createElement('li');
        item.append(link);
        return item;
    }));
    dialog.querySelector('[data-none]').hidden = !words.length || found.length > 0;
};
input.addEventListener('input', show);
all('[data-search]').forEach((button) => button.addEventListener('click', open));
addEventListener('keydown', (event) => {
    const isTyping = /^(input|textarea|select)$/i.test(event.target.tagName);
    if ((event.key === 'k' && (event.ctrlKey || event.metaKey)) || (event.key === '/' && !isTyping)) {
        event.preventDefault();
        dialog.open || open();
    }
});
dialog.addEventListener('click', (event) => event.target === dialog && dialog.close());
list.addEventListener('click', () => dialog.close());
dialog.addEventListener('keydown', (event) => {
    const items = all('a', list);
    const at = items.findIndex((item) => item.hasAttribute('data-on'));
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        const to = Math.min(items.length - 1, Math.max(0, at + (event.key === 'ArrowDown' ? 1 : -1)));
        items.forEach((item, index) => item.toggleAttribute('data-on', index === to));
        items[to]?.scrollIntoView({ block: 'nearest' });
    } else if (event.key === 'Enter' && event.target === input) {
        event.preventDefault();
        items[at]?.click();
    }
});

// The table of bugs
const table = document.querySelector('[data-bugs]');
if (table) {
    const search = table.querySelector('input');
    const filters = all('[data-filter]', table);
    const filter = () => {
        const kind = filters.find((button) => button.getAttribute('aria-pressed') === 'true').dataset.filter;
        const words = search.value.toLowerCase().split(/\s+/).filter(Boolean);
        let total = 0;
        all('[data-package]', table).forEach((group) => {
            let count = 0;
            all('[data-kind]', group).forEach((bug) => {
                const text = `${group.dataset.package} ${bug.textContent}`.toLowerCase();
                bug.hidden = (kind !== '' && bug.dataset.kind !== kind) || !words.every((word) => text.includes(word));
                count += bug.hidden ? 0 : 1;
            });
            group.hidden = count === 0;
            group.querySelector('[data-count]').textContent = count === 1 ? '1 bug' : `${count} bugs`;
            total += count;
        });
        table.querySelector('[data-nothing]').hidden = total > 0;
    };
    search.addEventListener('input', filter);
    filters.forEach((button) => button.addEventListener('click', () => {
        filters.forEach((other) => other.setAttribute('aria-pressed', String(other === button)));
        filter();
    }));
}

// The example of the front page: two requests, one lamp. The steps, the lines and the end are those that `tla php` prints
// for tests/fixtures/scenarios/laravel/scenarios/PlaceOrderScenario.php; the counts are of its two scenarios.
const demo = document.querySelector('[data-demo]');
if (demo) {
    const LINES = { read: 3, refuse: 5, update: 7, insert: 8, commit: 9 };
    const RESULT = { written: '25 states tried, 1 rule broken: stockIsNeverNegative().', locked: 'No error found, in all 13 states. The lamp is sold once.' };
    const read = demo.querySelector('[data-line="3"]');
    const written = read.innerHTML;
    const steps = all('[data-step]', demo);
    const log = demo.querySelector('[data-log]');
    const verdict = demo.querySelector('[data-verdict]');
    const reset = demo.querySelector('[data-reset]');
    const check = demo.querySelector('[data-check]');
    let variant = 'written', state, timer;

    const next = (who) => {
        const { at, seen } = state.buyers[who];
        if (at === 1 && seen < 1) return 'refuse';
        return ['read', 'update', 'insert', 'commit'][at] ?? null;
    };
    const waits = (who) => state.lock !== null && state.lock !== who && (next(who) === 'update' || (next(who) === 'read' && variant === 'locked'));
    const draw = () => {
        const stock = demo.querySelector('[data-stock]');
        stock.textContent = String(state.stock).replace('-', '−');
        all('[data-line]', demo).forEach((line) => line.removeAttribute('data-at'));
        steps.forEach((button, who) => {
            const step = next(who);
            const isOver = step === null;
            button.disabled = isOver || waits(who) || state.isPlaying;
            button.querySelector('small').textContent = isOver ? 'finished' : waits(who) ? 'waits for the row' : { read: 'reads the stock', update: 'takes one', insert: 'writes the order', commit: 'commits', refuse: 'is refused' }[step];
            if (isOver) return;
            const line = demo.querySelector(`[data-line="${LINES[step]}"]`);
            line.dataset.at = line.dataset.at ? 'both' : String(who);
        });
        const isEnd = steps.every((_, who) => next(who) === null);
        const isLost = state.stock < 0;
        demo.dataset.state = isLost ? 'lost' : isEnd ? 'held' : '';
        reset.hidden = log.children.length === 0 || state.isPlaying;
        check.disabled = state.isPlaying;
        if (isLost) verdict.textContent = 'You sold one lamp twice. The stock is −1.';
        else if (isEnd) verdict.textContent = variant === 'locked' ? 'Sold once. No order can sell it twice.' : 'Sold once, this time. Another order sells it twice.';
        else if (!log.children.length) verdict.textContent = 'Both have the lamp in their cart.';
        else verdict.textContent = 'Who goes next?';
        if (state.isPlaying) verdict.textContent = 'This is the order that TLA-PHP found:';
        if ((isLost || isEnd) && state.isChecked) verdict.textContent = RESULT[variant];
    };
    const step = (who) => {
        const buyer = state.buyers[who];
        const name = next(who);
        let text, result;
        if (name === 'read') {
            buyer.seen = state.stock;
            if (variant === 'locked') state.lock = who;
            [text, result] = [`select … where id = 1${variant === 'locked' ? ' for update' : ''}`, `stock ${buyer.seen}`];
        } else if (name === 'update') {
            state.lock = who;
            [text, result] = ['update … stock = stock - 1', ''];
        } else if (name === 'insert') {
            [text, result] = ['insert into orders …', `id ${state.orders + 1}`];
        } else if (name === 'commit') {
            state.stock--;
            state.orders++;
            state.lock = null;
            [text, result] = ['commit', `stock ${state.stock}`.replace('-', '−')];
        } else {
            if (state.lock === who) state.lock = null;
            [text, result] = ['throw OutOfStock', 'Only 0 left'];
        }
        buyer.at = name === 'refuse' || name === 'commit' ? 4 : buyer.at + 1;
        const item = Object.assign(document.createElement('li'), { className: 'grid min-h-8.5 grid-cols-2 bg-linear-to-r from-line to-line bg-[length:1px_100%] bg-center bg-no-repeat motion-safe:animate-arrive' });
        const cell = Object.assign(document.createElement('span'), { className: `px-2 py-1.5 wrap-anywhere text-ink sm:px-3 ${who ? 'col-start-2' : ''}` });
        cell.append(Object.assign(document.createElement('b'), { className: who ? 'text-two' : 'text-one', textContent: `${log.children.length + 1}. ` }), text, ' ', Object.assign(document.createElement('i'), { className: 'text-quiet not-italic', textContent: result && `→ ${result}` }));
        item.append(cell);
        log.append(item);
        draw();
    };
    const start = () => {
        clearTimeout(timer);
        state = { stock: 1, orders: 0, lock: null, buyers: [{ at: 0, seen: null }, { at: 0, seen: null }], isPlaying: false, isChecked: false };
        log.replaceChildren();
        draw();
    };
    steps.forEach((button, who) => button.addEventListener('click', () => step(who)));
    reset.addEventListener('click', start);
    check.addEventListener('click', () => {
        start();
        const order = variant === 'written' ? [0, 0, 0, 1, 0, 1, 1, 1] : [0, 0, 0, 0, 1, 1];
        state.isPlaying = state.isChecked = true;
        const play = () => {
            state.isPlaying = order.length > 1;
            step(order.shift());
            if (order.length) timer = setTimeout(play, matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 520);
        };
        play();
    });
    all('[data-variant]', demo).forEach((button) => button.addEventListener('click', () => {
        variant = button.dataset.variant;
        all('[data-variant]', demo).forEach((other) => other.setAttribute('aria-pressed', String(other === button)));
        read.innerHTML = variant === 'locked' ? written.replace(/(<span class="t">Product<\/span>::)/, '$1<mark class="rounded-sm bg-good/22 text-inherit"><span class="f">lockForUpdate</span>()-&gt;</mark>') : written;
        start();
    }));
    start();
}
