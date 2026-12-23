// The playground: an editor, and TLA-PHP itself in a worker. Nothing is loaded before the first run, and the code stays in the browser.
const page = document.querySelector('[data-playground]');
const find = (name) => page.querySelector(`[data-${name}]`);
const examples = JSON.parse(find('examples').textContent);
const [editor, colors, numbers, output, status, label, run, stop, undo, bar] = ['editor', 'colors', 'numbers', 'output', 'status', 'label', 'run', 'stop', 'undo', 'bar'].map(find);
const changed = new Map(); // what the visitor wrote, by file
let shown = examples[0].versions[0];

const escape = (text) => text.replace(/[&<>"]/g, (sign) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[sign]);
const mark = (kind, text) => `<span class="${kind}">${escape(text)}</span>`;

// The same names of colors as lib/Highlighter.php. Without a parser: good enough while somebody types.
const PHP = /(?<c>\/\/[^\n]*|#(?!\[)[^\n]*|\/\*[\s\S]*?(?:\*\/|$))|(?<s>'(?:[^'\\]|\\[\s\S])*'?|"(?:[^"\\]|\\[\s\S])*"?)|(?<a>#\[[\w\\]+)|(?<v>\$\w+)|(?<n>\b\d[\d_.]*\b)|(?<k><\?php|\b(?:abstract|and|array|as|bool|break|case|catch|class|clone|const|continue|declare|default|do|echo|else|elseif|enum|extends|false|final|finally|float|fn|for|foreach|function|global|if|implements|instanceof|int|interface|match|mixed|namespace|new|null|or|private|protected|public|readonly|return|self|static|string|switch|throw|trait|true|try|use|void|while|yield)\b(?!\())/g;
const paint = () => {
    let html = '';
    let end = 0;
    for (const match of editor.value.matchAll(PHP)) {
        const kind = Object.keys(match.groups).find((name) => match.groups[name] !== undefined);
        html += escape(editor.value.slice(end, match.index)) + mark(kind, match[0]);
        end = match.index + match[0].length;
    }
    // A last line that is empty has no height of its own
    colors.innerHTML = `${html}${escape(editor.value.slice(end))}\n`;
    const count = editor.value.split('\n').length;
    numbers.textContent = Array.from({ length: count }, (_, line) => line + 1).join('\n');
    undo.hidden = editor.value === shown.code;
};

// What a command prints, as on the other pages, and each place in the code leads there
const print = (text) => {
    output.innerHTML = text.replace(/\n+$/, '').split('\n').map((line) => {
        const step = /^(\s*\d+\.) (.*?#(\d+):)(.*)$/.exec(line);
        if (step) return `${step[1]} ${mark(`p${((step[3] - 1) % 3) + 1}`, step[2])}${escape(step[4])}`;
        const place = /^(\s+at )(\S+):(\d+)$/.exec(line) ?? /^(.*?\()(line )(\d+)\)$/.exec(line);
        if (place) return `${escape(place[1])}<button type="button" class="underline decoration-ink/35 underline-offset-3 hover:decoration-ink" data-line="${place[3]}">${escape(line.slice(place[1].length).replace(/\)$/, ''))}</button>${line.endsWith(')') ? ')' : ''}`;
        if (/^(Invariant|Property|Action property|Temporal|Deadlock|They got in|Not true|Error)\b/.test(line)) return mark('bad', line);
        return line.startsWith('No error found') ? mark('good', line) : escape(line);
    }).join('\n');
    output.parentElement.hidden = text === '';
    output.parentElement.scrollTop = 0;
};
output.addEventListener('click', ({ target }) => {
    const line = Number(target.closest('[data-line]')?.dataset.line);
    if (!line) return;
    const lines = editor.value.split('\n');
    const start = lines.slice(0, line - 1).join('\n').length + (line > 1 ? 1 : 0);
    editor.focus({ preventScroll: true });
    editor.setSelectionRange(start, start + (lines[line - 1]?.length ?? 0));
    const height = parseFloat(getComputedStyle(editor).lineHeight);
    const box = editor.closest('[data-scroll]');
    box.scrollTo({ top: (line - 1) * height - box.clientHeight / 2 });
    box.scrollIntoView({ block: 'nearest' });
});

const say = (state, text) => {
    page.dataset.state = state;
    status.textContent = text;
};
// The exit codes of docs/cli.md
const judge = (exit) => ({
    0: ['good', 'No error found'], 2: ['unsure', 'Not finished: nothing was found in what was tried'], 11: ['bad', 'Processes that wait for ever'], 12: ['bad', 'Rule broken'],
    13: ['bad', 'Rule broken'], 14: ['bad', 'The code itself fails'], 150: ['unsure', 'This is not PHP that can be read'],
})[exit] ?? ['unsure', 'TLA-PHP cannot check this'];

const show = (version) => {
    halt();
    shown = version;
    editor.value = changed.get(version.file) ?? version.code;
    const example = examples.find(({ versions }) => versions.includes(version));
    page.querySelectorAll('[data-example]').forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.example === example.name)));
    page.querySelectorAll('[data-version]').forEach((button) => button.setAttribute('aria-pressed', String(Number(button.dataset.version) === example.versions.indexOf(version))));
    find('text').textContent = version.text;
    find('file').textContent = version.file;
    history.replaceState(null, '', `#${version.file.replace('.php', '')}`);
    editor.closest('[data-scroll]').scrollTo(0, 0);
    paint();
    record();
};
const record = () => {
    if (editor.value === shown.code) {
        say(...judge(shown.exit));
        label.textContent = 'Recorded when this page was made. Press Run to check the code here, in your browser.';
        print(shown.output);
    } else {
        say('', 'Changed, and not checked yet');
        label.textContent = '';
        print('');
    }
};

// Loading: once for all runs, and again after it failed
let parts = null;
let isLoaded = false;
const load = () => parts ??= (async () => {
    const { php, archive, bytes } = page.dataset;
    let done = 0;
    bar.value = 0;
    const get = async (url) => {
        const answer = await fetch(url);
        if (!answer.ok) throw new Error(`${url}: ${answer.status}`);
        const count = new TransformStream({
            transform(chunk, controller) {
                done += chunk.length;
                bar.value = Math.min(1, done / Number(bytes));
                controller.enqueue(chunk);
            },
        });
        const file = await new Response(answer.body.pipeThrough(count)).blob();
        // A server that knows .gz may have had the browser unpack it already
        const [first, second] = new Uint8Array(await file.slice(0, 2).arrayBuffer());
        const isPacked = first === 0x1f && second === 0x8b;
        return new Response(isPacked ? file.stream().pipeThrough(new DecompressionStream('gzip')) : file).arrayBuffer();
    };
    const [module, files] = await Promise.all([get(php).then((binary) => WebAssembly.compile(binary)), get(archive)]);
    isLoaded = true;
    return { module, archive: files };
})().catch((error) => {
    parts = null;
    throw error;
});

let worker = null;
let timer = 0;
let turn = 0; // which run is the last: an answer to another one comes too late
const halt = () => {
    turn++;
    clearTimeout(timer);
    worker?.terminate();
    worker = null;
    const hadFocus = document.activeElement === stop;
    [run.hidden, stop.hidden, bar.hidden] = [false, true, true];
    if (hadFocus) run.focus();
};
const start = async () => {
    halt();
    const mine = turn;
    const code = editor.value;
    const { file } = shown;
    const hadFocus = document.activeElement === run;
    [run.hidden, stop.hidden] = [true, false];
    if (hadFocus) stop.focus();
    label.textContent = '';
    print('');
    const finish = (state, text, about = '', printed = '') => {
        if (mine !== turn) return;
        halt();
        say(state, text);
        label.textContent = about;
        print(printed);
        // On a phone the answer is below the code
        if (status.getBoundingClientRect().bottom > innerHeight) status.scrollIntoView({ block: 'start', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
    };
    bar.hidden = isLoaded;
    say('busy', isLoaded ? 'Trying every order' : 'Loading PHP. This happens once.');
    let loaded;
    try {
        loaded = await load();
    } catch {
        return finish('unsure', 'PHP could not be loaded', 'Look at your connection, and press Run again.');
    }
    if (mine !== turn) return;
    bar.hidden = true;
    say('busy', 'Trying every order');
    const began = performance.now();
    const limit = Number(page.dataset.limit);
    let [out, errors] = ['', ''];
    worker = new Worker(page.dataset.worker, { type: 'module' });
    worker.onerror = (event) => {
        event.preventDefault();
        finish('unsure', 'PHP did not start', 'This needs a current version of Firefox, Chrome, Edge or Safari.', event.message ?? '');
    };
    worker.onmessage = ({ data }) => {
        if (mine !== turn) return;
        if (data.type === 'output') out += data.text;
        if (data.type === 'progress') {
            errors += data.text;
            const line = errors.trimEnd().split('\n').at(-1);
            if (/states? so far/.test(line)) say('busy', `Trying every order: ${line}`);
        }
        if (data.type !== 'end') return;
        const seconds = `${((performance.now() - began) / 1000).toFixed(1)} s`;
        if (data.failure) return finish('unsure', 'PHP ended before TLA-PHP had an answer', data.failure, errors + out);
        // How far it was is no part of an answer
        const said = errors.split('\n').filter((line) => !/states? so far/.test(line)).join('\n');
        finish(...judge(data.exit), `Checked in your browser in ${seconds}. The exit code is ${data.exit}.`, said.trim() === '' ? out : `${said}${out}`);
    };
    timer = setTimeout(() => finish('unsure', `Stopped after ${limit} seconds, without an answer`, 'Fewer processes or smaller values need less time. On your own computer there is no such limit.'), limit * 1000);
    worker.postMessage({ ...loaded, file, code, options: JSON.parse(page.dataset.options) });
};

run.addEventListener('click', start);
stop.addEventListener('click', () => {
    halt();
    say('', 'Stopped');
    label.textContent = 'Nothing is known about this code.';
});
undo.addEventListener('click', () => {
    changed.delete(shown.file);
    show(shown);
    editor.focus({ preventScroll: true });
});
page.querySelectorAll('[data-example]').forEach((button) => button.addEventListener('click', () => show(examples.find(({ name }) => name === button.dataset.example).versions[0])));
page.querySelectorAll('[data-version]').forEach((button) => button.addEventListener('click', () => show(examples.find(({ versions }) => versions.includes(shown)).versions[button.dataset.version])));
editor.addEventListener('input', () => {
    editor.value === shown.code ? changed.delete(shown.file) : changed.set(shown.file, editor.value);
    halt();
    paint();
    record();
});
editor.addEventListener('keydown', (event) => {
    if (event.key !== 'Enter' || event.isComposing) return;
    if (event.ctrlKey || event.metaKey) {
        event.preventDefault();
        start();
    } else if (!event.shiftKey && !event.altKey) {
        // Goes on as far to the right as this line. Tab leaves the editor, for those who have only the keyboard.
        const line = editor.value.slice(0, editor.selectionStart).split('\n').at(-1);
        event.preventDefault();
        document.execCommand('insertText', false, `\n${/^ */.exec(line)[0]}`);
    }
});

const wanted = () => examples.flatMap(({ versions }) => versions).find(({ file }) => file === `${location.hash.slice(1)}.php`);
addEventListener('hashchange', () => wanted() && wanted() !== shown && show(wanted()));
show(wanted() ?? shown);
