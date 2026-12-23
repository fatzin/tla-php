// The first example of the front page: a cart as PHP, as TLA+, and as the states it can reach. The data of the chart comes from
// the files that TLA-PHP writes (site/examples), and one number, the step, moves everything.
const example = document.querySelector('[data-example]');
const { states, calls, rule } = JSON.parse(example.querySelector('[data-states]').textContent);
const find = (selector) => [...example.querySelectorAll(selector)];
const isCalm = matchMedia('(prefers-reduced-motion: reduce)').matches;
const LAST = Math.max(...states.map((state) => state.step ?? 0));
const clamp = (value, low = 0, high = 1) => Math.min(high, Math.max(low, value));
const ease = (p) => 1 - (1 - p) ** 3;

// ---------------------------------------------------------------- the drawings
const [CARD_W, CARD_H] = [168, 128];
const FONT = getComputedStyle(document.body).fontFamily;
const MONO = 'ui-monospace, "SF Mono", Menlo, Consolas, "Liberation Mono", monospace';
let ink = {};
const readColors = () => {
    const probe = example.appendChild(document.createElement('i'));
    for (const name of ['raised', 'sunk', 'line', 'ink', 'body', 'quiet', 'bad', 'ground']) {
        probe.style.color = `var(--color-${name})`;
        ink[name] = getComputedStyle(probe).color;
    }
    probe.remove();
};
const fade = (c, x, y, r0, r1, from, to) => { const g = c.createRadialGradient(x, y, r0, x, y, r1); g.addColorStop(0, from); g.addColorStop(1, to); return g; };
const slope = (c, y0, y1, from, to) => { const g = c.createLinearGradient(0, y0, 0, y1); g.addColorStop(0, from); g.addColorStop(1, to); return g; };
const pill = (c, x, y, w, h, r) => { c.beginPath(); c.roundRect(x, y, w, h, r); };

/** A lamp that is on; x, y is the middle of its foot. */
const paintLamp = (c, x, y, on) => {
    c.save();
    c.translate(x, y);
    c.globalCompositeOperation = 'screen';
    c.fillStyle = fade(c, 0, -34, 2, 58, `rgba(255, 205, 110, ${0.6 * on})`, 'rgba(255, 190, 90, 0)');
    c.fillRect(-60, -94, 120, 120);
    c.globalCompositeOperation = 'source-over';
    c.fillStyle = '#f3e9d8';
    pill(c, -1.6, -26, 3.2, 26, 1.6); c.fill();
    pill(c, -9, -3, 18, 3.6, 1.8); c.fill();
    c.fillStyle = slope(c, -50, -24, '#ffe9ae', '#ffb94a');
    c.beginPath(); c.moveTo(-8, -49); c.quadraticCurveTo(0, -51.5, 8, -49); c.lineTo(17, -25); c.quadraticCurveTo(0, -20, -17, -25); c.closePath(); c.fill();
    c.fillStyle = 'rgba(255, 255, 255, .5)';
    c.beginPath(); c.moveTo(-5.5, -47.5); c.lineTo(-1.5, -48); c.lineTo(-4.5, -25); c.lineTo(-11, -26); c.closePath(); c.fill();
    c.restore();
};
/** The coupon, on a string from the handle. */
const paintCoupon = (c, x, y, swing) => {
    c.save();
    c.translate(x, y);
    c.rotate(swing);
    c.strokeStyle = 'rgba(255, 255, 255, .75)'; c.lineWidth = 1.4;
    c.beginPath(); c.moveTo(0, 0); c.lineTo(0, 11); c.stroke();
    c.translate(0, 22);
    c.shadowColor = 'rgba(20, 22, 50, .35)'; c.shadowBlur = 8; c.shadowOffsetY = 3;
    c.fillStyle = '#fff';
    c.beginPath(); c.roundRect(-21, -12, 42, 24, 5); c.fill();
    c.shadowColor = 'transparent';
    c.fillStyle = '#2f9e6e';
    c.beginPath(); c.roundRect(-21, -12, 9, 24, [5, 0, 0, 5]); c.fill();
    c.fillStyle = '#1b6b4a'; c.font = `700 11.5px ${FONT}`; c.textAlign = 'center'; c.textBaseline = 'middle';
    c.fillText('−$10', 5, 0.5);
    c.restore();
};
const paintCart = (c, { lamps, coupon, isBroken = false, tilt = 0, time = 0, pop = [1, 1] }) => {
    c.save();
    // Its shadow stays on the floor
    c.fillStyle = 'rgba(18, 20, 48, .28)';
    c.beginPath(); c.ellipse(-2, 44, 42, 4.5, 0, 0, 7); c.fill();
    c.translate(-22, 42); c.rotate(tilt + (isBroken ? -0.1 : 0)); c.translate(22, -42);
    const wire = isBroken ? '#ffd9dc' : '#ffffff';
    c.strokeStyle = wire; c.lineCap = c.lineJoin = 'round';
    // The far side of the basket, the lamps, and the near side over them
    c.fillStyle = isBroken ? 'rgba(110, 10, 30, .35)' : 'rgba(35, 38, 80, .3)';
    c.beginPath(); c.moveTo(-43, -8); c.lineTo(37, -8); c.lineTo(29, 23); c.lineTo(-33, 23); c.closePath(); c.fill();
    for (let i = 0; i < Math.ceil(lamps); i++) paintLamp(c, (lamps > 1 ? [-20, 13] : [-3])[i] ?? 0, 18 - (1 - clamp(pop[i] ?? 1)) * 46, clamp(pop[i] ?? 1));
    c.globalAlpha = 0.85; c.lineWidth = 1.5;
    c.beginPath();
    for (let i = 1; i < 7; i++) { const p = i / 7; c.moveTo(-43 + 80 * p, -8); c.lineTo(-33 + 62 * p, 23); }
    for (const y of [2.5, 12.5]) { const p = (y + 8) / 31; c.moveTo(-43 + 10 * p, y); c.lineTo(37 - 8 * p, y); }
    c.stroke();
    c.globalAlpha = 1; c.lineWidth = 3.4;
    c.beginPath(); c.moveTo(-43, -8); c.lineTo(37, -8); c.lineTo(29, 23); c.lineTo(-33, 23); c.closePath(); c.stroke();
    c.beginPath(); c.moveTo(37, -8); c.lineTo(45, -29); c.quadraticCurveTo(46, -32, 50, -32); c.lineTo(58, -32); c.stroke();
    c.lineWidth = 3; c.beginPath(); c.moveTo(29, 23); c.lineTo(32, 32); c.lineTo(-32, 32); c.stroke();
    for (const x of [-24, 24]) { c.fillStyle = isBroken ? '#5d1020' : '#2b2e52'; c.beginPath(); c.arc(x, 38, 6, 0, 7); c.fill(); c.fillStyle = wire; c.beginPath(); c.arc(x, 38, 2.6, 0, 7); c.fill(); }
    if (coupon) paintCoupon(c, 53, -31, Math.sin(time * 2.2) * 0.07 - tilt * 2.5 + (isBroken ? 0.1 : 0));
    c.restore();
};
/** The cart in its room; 0, 0 is the middle of the card. */
const paintRoom = (c, state, { w = CARD_W, h = CARD_H, r = 18, zoom = 1, ...cart }) => {
    c.save();
    pill(c, -w / 2, -h / 2, w, h, r); c.clip();
    const { isBroken } = state;
    c.fillStyle = slope(c, -h / 2, h / 2, isBroken ? '#c4465c' : '#8a8fca', isBroken ? '#7d1f38' : '#5a5f9e');
    c.fillRect(-w / 2, -h / 2, w, h);
    c.fillStyle = isBroken ? 'rgba(70, 6, 24, .4)' : 'rgba(48, 52, 104, .42)';
    c.fillRect(-w / 2, h * 0.22, w, h);
    c.save(); c.translate(-6 * zoom, 10 * zoom); c.scale(zoom, zoom); paintCart(c, { ...state, ...cart }); c.restore();
    // What it costs
    c.font = `700 ${17 * zoom}px ${FONT}`; c.textAlign = 'left'; c.textBaseline = 'middle';
    c.fillStyle = '#fff';
    c.fillText(state.total, -w / 2 + 13 * zoom, -h / 2 + 18 * zoom);
    c.restore();
};

// ---------------------------------------------------------------- the chart
const canvas = example.querySelector('[data-chart]');
const preview = example.querySelector('[data-preview]');
const HOME = new Map(states.map((state) => [state.id, [state.coupon ? 305 : 0, state.lamps * 226]]));
const nodes = new Map(states.map((state) => [state.id, { state, x: HOME.get(state.id)[0], y: HOME.get(state.id)[1], home: [...HOME.get(state.id)], vx: 0, vy: 0, lit: 0, tilt: 0 }]));
const edges = calls.map((call) => ({ ...call, a: nodes.get(call.from), b: nodes.get(call.to), lit: call.step ? 0 : null }));
let view = { x: 0, y: 0, zoom: 1 }, size = [0, 0], step = LAST, held = null, isRunning = false, isSeen = false, last = 0, since = 0, isFitted = true;

const fit = () => {
    const xs = [...nodes.values()].map((node) => node.x), ys = [...nodes.values()].map((node) => node.y);
    const [left, right, top, bottom] = [Math.min(...xs) - CARD_W / 2 - 24, Math.max(...xs) + CARD_W / 2 + 24, Math.min(...ys) - CARD_H / 2 - 26, Math.max(...ys) + CARD_H / 2 + 14];
    const zoom = clamp(Math.min(size[0] / (right - left), (size[1] - 48) / (bottom - top)), 0.2, 1.25);
    view = { zoom, x: size[0] / 2 - (left + right) / 2 * zoom, y: (size[1] - 48) / 2 - (top + bottom) / 2 * zoom };
    isFitted = true;
};
const zoomBy = (factor, x = size[0] / 2, y = size[1] / 2) => {
    const zoom = clamp(view.zoom * factor, 0.3, 2.6);
    view = { zoom, x: x - (x - view.x) * zoom / view.zoom, y: y - (y - view.y) * zoom / view.zoom };
    isFitted = false;
    wake();
};
/** The line from card to card, bent to its left, so that a call and the one back do not meet. */
const curve = ({ a, b }) => {
    const [dx, dy] = [b.x - a.x, b.y - a.y], length = Math.hypot(dx, dy) || 1, [nx, ny] = [dy / length, -dx / length];
    const from = [a.x + nx * 26, a.y + ny * 26], to = [b.x + nx * 26, b.y + ny * 26], by = [(a.x + b.x) / 2 + nx * 72, (a.y + b.y) / 2 + ny * 72];
    const point = (p) => [0, 1].map((i) => (1 - p) ** 2 * from[i] + 2 * (1 - p) * p * by[i] + p * p * to[i]);
    const isIn = (node, [x, y], more) => Math.abs(x - node.x) < CARD_W / 2 + more && Math.abs(y - node.y) < CARD_H / 2 + more;
    let [start, end] = [0, 1];
    while (start < 0.48 && isIn(a, point(start), 3)) start += 0.01;
    while (end > 0.52 && isIn(b, point(end), 7)) end -= 0.01;
    return { point, start, end };
};
const paintEdge = (c, edge) => {
    const { point, start, end } = curve(edge);
    const line = (color, width, until) => {
        c.strokeStyle = color; c.lineWidth = width; c.lineCap = c.lineJoin = 'round';
        c.beginPath();
        for (let i = 0; i <= 26; i++) c.lineTo(...point(start + (until - start) * i / 26));
        c.stroke();
        const [x, y] = point(until), [px, py] = point(until - 0.03), turn = Math.atan2(y - py, x - px), reach = 6 + width * 1.3;
        c.beginPath(); c.moveTo(x - Math.cos(turn - 0.55) * reach, y - Math.sin(turn - 0.55) * reach); c.lineTo(x, y); c.lineTo(x - Math.cos(turn + 0.55) * reach, y - Math.sin(turn + 0.55) * reach); c.stroke();
    };
    const lit = edge.lit === null ? 0 : ease(clamp(edge.lit));
    c.globalAlpha = 0.45; line(ink.quiet, 1.8, end); c.globalAlpha = 1;
    if (lit > 0.02) line(ink.bad, 3.4, start + (end - start) * lit);
    const [x, y] = point((start + end) / 2), text = `${edge.name}()`;
    c.font = `${lit > 0.5 ? 600 : 400} 12.5px ${MONO}`; c.textAlign = 'center'; c.textBaseline = 'middle';
    const w = c.measureText(text).width + 18;
    c.fillStyle = ink.raised; c.strokeStyle = lit > 0.5 ? ink.bad : ink.line; c.lineWidth = 1.4;
    pill(c, x - w / 2, y - 12, w, 24, 12); c.fill(); c.stroke();
    c.fillStyle = lit > 0.5 ? ink.ink : ink.quiet; c.fillText(text, x, y + 0.5);
    if (lit > 0.5) {
        c.fillStyle = ink.bad; c.beginPath(); c.arc(x - w / 2 + 1, y - 10, 10, 0, 7); c.fill();
        c.fillStyle = ink.ground; c.font = `700 12px ${FONT}`; c.fillText(edge.step, x - w / 2 + 1, y - 9.5);
    }
};
const paintNode = (c, node, time) => {
    const { state } = node, isLit = node.lit > 0.5, isNow = state.step === step, isBroken = state.isBroken && isLit;
    c.save();
    c.translate(node.x, node.y);
    const grow = 1 + Math.sin(clamp(node.lit) * Math.PI) * 0.06 + (held?.node === node ? 0.03 : 0);
    c.scale(grow, grow);
    c.save();
    c.shadowColor = isBroken ? `rgba(229, 60, 80, ${0.55 + Math.sin(time * 3) * 0.15})` : 'rgba(20, 22, 50, .26)';
    c.shadowBlur = (isBroken ? 34 : held?.node === node ? 30 : 16) * view.zoom * devicePixelRatio; c.shadowOffsetY = (isBroken ? 0 : 6) * view.zoom * devicePixelRatio;
    c.fillStyle = '#6a6fae'; pill(c, -CARD_W / 2, -CARD_H / 2, CARD_W, CARD_H, 18); c.fill();
    c.restore();
    paintRoom(c, { ...state, isBroken }, { tilt: node.tilt, time: isCalm ? 0 : time + state.lamps });
    if (isLit) {
        c.strokeStyle = ink.bad; c.lineWidth = isNow ? 4 : 2.5; pill(c, -CARD_W / 2 - 3, -CARD_H / 2 - 3, CARD_W + 6, CARD_H + 6, 21); c.stroke();
    }
    if (isBroken) {
        c.font = `600 13px ${FONT}`; c.textAlign = 'left'; c.textBaseline = 'middle';
        const w = c.measureText('violated').width + 38;
        c.fillStyle = ink.bad; pill(c, -w / 2, -CARD_H / 2 - 16, w, 26, 13); c.fill();
        c.strokeStyle = c.fillStyle = ink.ground; c.lineWidth = 2; c.lineCap = 'round';
        const x = -w / 2 + 15, y = -CARD_H / 2 - 3; c.beginPath(); c.moveTo(x - 4, y - 4); c.lineTo(x + 4, y + 4); c.moveTo(x + 4, y - 4); c.lineTo(x - 4, y + 4); c.stroke();
        c.fillText('violated', x + 11, y + 0.5);
    }
    c.restore();
};
const draw = (time) => {
    const c = canvas.getContext('2d'), scale = devicePixelRatio;
    c.setTransform(scale, 0, 0, scale, 0, 0);
    c.clearRect(0, 0, ...size);
    c.fillStyle = ink.line;
    const gap = 22 * view.zoom, [ox, oy] = [((view.x % gap) + gap) % gap, ((view.y % gap) + gap) % gap];
    for (let x = ox; x < size[0]; x += gap) for (let y = oy; y < size[1]; y += gap) { c.beginPath(); c.arc(x, y, 1.1, 0, 7); c.fill(); }
    c.setTransform(scale * view.zoom, 0, 0, scale * view.zoom, scale * view.x, scale * view.y);
    edges.toSorted((a, b) => (a.lit ?? -1) - (b.lit ?? -1)).forEach((edge) => paintEdge(c, edge));
    [...nodes.values()].toSorted((a, b) => (held?.node === a) - (held?.node === b)).forEach((node) => paintNode(c, node, time));
};
const drawPreview = (time) => {
    const c = preview.getContext('2d'), scale = devicePixelRatio, [w, h] = [preview.clientWidth, preview.clientHeight];
    if (!w) return;
    if (preview.width !== Math.round(w * scale)) { preview.width = Math.round(w * scale); preview.height = Math.round(h * scale); }
    const state = states.find((one) => one.step === step), p = clamp((time - since) / 0.5), zoom = h / 128;
    c.setTransform(scale, 0, 0, scale, scale * w / 2, scale * h / 2);
    c.clearRect(-w, -h, w * 2, h * 2);
    paintRoom(c, state, { w, h, r: 14, zoom, time: isCalm ? 0 : time, pop: step === 1 ? [ease(p)] : [1, 1], tilt: isCalm ? 0 : Math.sin(clamp((time - since) / 0.7) * Math.PI * 2) * -0.05 });
};

// ---------------------------------------------------------------- the movement: cards on springs, tied to their neighbors
const frame = (now) => {
    const delta = Math.min(0.032, (now - last) / 1000 || 0.016), time = now / 1000;
    last = now;
    let isMoving = held !== null;
    for (const node of nodes.values()) {
        if (held?.node === node) {
            node.tilt += (clamp(-node.vx * 0.00035, -0.24, 0.24) - node.tilt) * 0.2;
            node.vx *= 0.8; node.vy *= 0.8;
        } else {
            let [fx, fy] = [(node.home[0] - node.x) * 90, (node.home[1] - node.y) * 90];
            for (const { a, b } of edges) {
                const other = a === node ? b : b === node ? a : null;
                if (other) { fx += (other.x - other.home[0] - node.x + node.home[0]) * 9; fy += (other.y - other.home[1] - node.y + node.home[1]) * 9; }
            }
            node.vx = (node.vx + fx * delta) * Math.exp(-7 * delta); node.vy = (node.vy + fy * delta) * Math.exp(-7 * delta);
            node.x += node.vx * delta; node.y += node.vy * delta;
            node.tilt += (clamp(-node.vx * 0.0006, -0.24, 0.24) - node.tilt) * 0.15;
        }
        const lit = node.state.step !== null && node.state.step <= step ? 1 : 0, speed = isCalm ? 99 : 2.6;
        // A card lights up when its arrow arrives
        const wait = node.state.step === step && step > 0 && time - since < 0.45 && !isCalm;
        node.lit = lit ? (wait ? node.lit : Math.min(1, node.lit + delta * speed)) : Math.max(0, node.lit - delta * 6);
        isMoving ||= Math.abs(node.vx) + Math.abs(node.vy) > 0.5 || (node.lit > 0 && node.lit < 1) || Math.abs(node.tilt) > 0.002;
    }
    for (const edge of edges) if (edge.lit !== null) { edge.lit = edge.step <= step ? Math.min(1, edge.lit + delta * (isCalm ? 99 : 2)) : 0; isMoving ||= edge.lit > 0 && edge.lit < 1; }
    if (size[0]) draw(time);
    drawPreview(time);
    // It rests when nobody looks, and for people who want no movement
    isRunning = isSeen && (!isCalm || isMoving);
    if (isRunning) requestAnimationFrame(frame);
};
const wake = () => { if (!isRunning) { isRunning = true; last = performance.now(); requestAnimationFrame(frame); } };

// ---------------------------------------------------------------- hands
const toWorld = (event) => { const box = canvas.getBoundingClientRect(), [x, y] = [event.clientX - box.left, event.clientY - box.top]; return { x, y, wx: (x - view.x) / view.zoom, wy: (y - view.y) / view.zoom }; };
const pick = ({ wx, wy }) => [...nodes.values()].findLast((node) => Math.abs(wx - node.x) < CARD_W / 2 && Math.abs(wy - node.y) < CARD_H / 2) ?? null;
canvas.addEventListener('pointerdown', (event) => {
    const at = toWorld(event), node = pick(at);
    // With a finger, only the cards move: elsewhere the page scrolls
    if (!node && event.pointerType === 'touch') return;
    held = { node, x: at.x, y: at.y, dx: node ? at.wx - node.x : 0, dy: node ? at.wy - node.y : 0 };
    canvas.setPointerCapture(event.pointerId);
    canvas.style.cursor = 'grabbing';
    wake();
});
canvas.addEventListener('touchstart', (event) => { if (pick(toWorld(event.touches[0]))) event.preventDefault(); }, { passive: false });
canvas.addEventListener('pointermove', (event) => {
    const at = toWorld(event);
    if (!held) { canvas.style.cursor = pick(at) ? 'grab' : 'default'; return; }
    if (held.node) {
        const [x, y] = [at.wx - held.dx, at.wy - held.dy];
        held.node.vx = held.node.vx * 0.7 + (x - held.node.x) * 18; held.node.vy = held.node.vy * 0.7 + (y - held.node.y) * 18;
        [held.node.x, held.node.y] = held.node.home = [x, y];
        held.node.home = [x, y];
    } else { view.x += at.x - held.x; view.y += at.y - held.y; held.x = at.x; held.y = at.y; }
    isFitted = false;
});
for (const end of ['pointerup', 'pointercancel']) canvas.addEventListener(end, () => { held = null; canvas.style.cursor = ''; });
canvas.addEventListener('wheel', (event) => { if (event.ctrlKey || event.metaKey) { event.preventDefault(); const at = toWorld(event); zoomBy(Math.exp(-event.deltaY * 0.01), at.x, at.y); } }, { passive: false });
find('[data-zoom]').forEach((button) => button.addEventListener('click', () => {
    if (button.dataset.zoom === 'fit') { nodes.forEach((node, id) => { node.home = [...HOME.get(id)]; }); const [now, places] = [view, [...nodes.values()].map((node) => [node.x, node.y])]; nodes.forEach((node) => { [node.x, node.y] = node.home; }); fit(); [...nodes.values()].forEach((node, i) => { [node.x, node.y] = places[i]; }); wake(); }
    else zoomBy(button.dataset.zoom === 'in' ? 1.25 : 0.8);
}));

// ---------------------------------------------------------------- the step, in all the views
let timer;
const reveal = (panel) => {
    const block = panel.querySelector(step === LAST ? '[data-rule]' : `[data-code-step="${step}"]`);
    if (block) panel.scrollTo({ top: block.offsetTop - panel.clientHeight / 2 + 40, behavior: isCalm ? 'auto' : 'smooth' });
};
const go = (to) => {
    step = to; since = performance.now() / 1000;
    find('[data-step]').forEach((item) => { item.toggleAttribute('data-on', Number(item.dataset.step) <= step); item.setAttribute('aria-current', Number(item.dataset.step) === step ? 'step' : 'false'); });
    find('[data-code-step]').forEach((line) => line.toggleAttribute('data-on', Number(line.dataset.codeStep) === step));
    find('[data-rule]').forEach((line) => { line.dataset.rule = step === LAST ? 'violated' : 'holds'; });
    example.toggleAttribute('data-violated', step === LAST);
    example.querySelector('[data-said]').textContent = step === LAST ? `Rule broken: ${rule}()` : `Step ${step} of ${LAST}: the rule holds`;
    find('pre[data-panel]:not([hidden])').forEach(reveal);
    wake();
};
const play = (to = 0) => {
    clearTimeout(timer);
    go(to);
    if (to < LAST) timer = setTimeout(play, 1500, to + 1);
};
const show = (name) => {
    find('[data-view]').forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.view === name)));
    find('[data-panel]').forEach((panel) => { panel.hidden = panel.dataset.panel !== name; });
    const panel = example.querySelector(`pre[data-panel="${name}"]`);
    if (panel) reveal(panel);
    wake();
};
find('[data-view]').forEach((button) => button.addEventListener('click', () => show(button.dataset.view)));
find('[data-step]').forEach((button) => button.addEventListener('click', () => { clearTimeout(timer); go(Number(button.dataset.step)); }));
example.querySelector('[data-replay]').addEventListener('click', () => play());

new ResizeObserver(() => {
    size = [canvas.clientWidth, canvas.clientHeight];
    canvas.width = Math.round(size[0] * devicePixelRatio); canvas.height = Math.round(size[1] * devicePixelRatio);
    if (!size[0]) return;
    if (isFitted) fit();
    draw(performance.now() / 1000);
}).observe(canvas);
const recolor = () => { readColors(); wake(); };
new MutationObserver(recolor).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
matchMedia('(prefers-color-scheme: dark)').addEventListener('change', recolor);
readColors();
go(LAST);
let isFirst = true;
new IntersectionObserver(([entry]) => {
    isSeen = entry.isIntersecting;
    if (!isSeen) return;
    wake();
    if (isFirst && !isCalm) play();
    isFirst = false;
}, { threshold: 0.35 }).observe(example);
