/*
 * CREDIN intro. Every move is drawn three times, three frames apart (red, then
 * the lighter red, then white), so the colours trail each other. Times below are
 * frames at 30 per second.
 */
// Slow dust behind the mark, redrawn 30 times a second.
(() => {
    const canvas = document.getElementById('dust');
    const pen = canvas?.getContext('2d');
    if (!pen) return;

    const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const specks = Array.from({ length: 56 }, () => ({
        x: Math.random(),
        y: Math.random(),
        r: 0.6 + Math.random() * 1.6,
        rise: 0.004 + Math.random() * 0.012, // screens per second
        sway: Math.random() * Math.PI * 2,
    }));
    let w = 0;
    let h = 0;
    let last = 0;

    function draw(seconds) {
        pen.clearRect(0, 0, w, h);
        pen.fillStyle = '#F0525F';
        specks.forEach((s) => {
            const y = (((s.y - s.rise * seconds) % 1) + 1) % 1;
            pen.globalAlpha = 0.16 + 0.22 * Math.abs(Math.sin(seconds * 0.6 + s.sway));
            pen.beginPath();
            pen.arc(s.x * w + Math.sin(seconds * 0.3 + s.sway) * 12, y * h, s.r, 0, Math.PI * 2);
            pen.fill();
        });
    }

    function size() {
        w = canvas.width = window.innerWidth;
        h = canvas.height = window.innerHeight;
        draw(last / 1000);
    }

    window.addEventListener('resize', size);
    size();
    if (still) return;

    requestAnimationFrame(function tick(now) {
        if (now - last >= 33) {
            last = now;
            draw(now / 1000);
        }
        requestAnimationFrame(tick);
    });
})();

(() => {
    const stage = document.getElementById('stage');
    const source = document.getElementById('wordmark');
    if (!stage || !source) return;

    const NS = 'http://www.w3.org/2000/svg';
    const FPS = 30;
    const SETTLED = 86; // assembly done
    const WAKE = 92; // the background map wakes
    const HOLD = 6.6; // seconds from the start until the mark and map are cleared
    const END = 116;
    const LAYERS = [
        { name: 'red', colour: '#D81E2E', lag: 0 },
        { name: 'hot', colour: '#F0525F', lag: 3 },
        { name: 'white', colour: '#FFFFFF', lag: 6 },
    ];
    const WIDTH = 701; // wordmark width in drawing units; it is 100 tall

    let right = 800; // drawing-unit x of the screen's right edge

    const ease = (p) => (p < 0.5 ? 4 * p * p * p : 1 - Math.pow(-2 * p + 2, 3) / 2);

    /** Value at frame t along [frame, value] keys, eased between each pair. */
    function at(t, keys) {
        if (t <= keys[0][0]) return keys[0][1];
        for (let i = 1; i < keys.length; i++) {
            const [f1, v1] = keys[i];
            if (t <= f1) {
                const [f0, v0] = keys[i - 1];
                return v0 + (v1 - v0) * ease((t - f0) / (f1 - f0));
            }
        }
        return keys[keys.length - 1][1];
    }

    function node(parent, tag) {
        return parent.appendChild(document.createElementNS(NS, tag));
    }

    /** A horizontal line with the mark's slanted ends. */
    function bar(x0, x1, y, h) {
        const slant = Math.min(h * 0.75, Math.max(0, x1 - x0));
        return `M${x0 + slant} ${y}H${x1 + slant}L${x1} ${y + h}H${x0}Z`;
    }

    function box(x0, x1, y0, y1) {
        return `M${x0} ${y0}H${x1}V${y1}H${x0}Z`;
    }

    /** A shape alive from frame `from` up to `to`; `draw` returns its outline. */
    function line(from, to, draw) {
        return (group) => {
            const path = node(group, 'path');
            return (t) => path.setAttribute('d', t >= from && t < to ? draw(t) : '');
        };
    }

    /** The long line that folds itself into the C. */
    function ribbon(group) {
        const path = node(group, 'path');
        path.setAttribute('fill', 'none');
        path.setAttribute('stroke-width', '26');
        let drawnFor = null;
        let total = 0;
        return (t) => {
            if (t < 0 || t >= 15) {
                path.style.display = 'none';
                return;
            }
            if (drawnFor !== right) {
                drawnFor = right;
                path.setAttribute('d', `M${right} 13H42C24 13 16 22 16 40V60C16 78 24 87 42 87H${right}`);
                total = path.getTotalLength();
            }
            const inLetter = right - 122;
            const tail = at(t, [[5, 0], [15, inLetter]]);
            const head = at(t, [[0, right * 0.35], [3, right + 120], [6, total], [15, total - inLetter]]);
            path.style.display = '';
            path.setAttribute('stroke-dasharray', `${Math.max(0, head - tail)} ${total + 1}`);
            path.setAttribute('stroke-dashoffset', String(-tail));
        };
    }

    /** A finished letter, taken from the static wordmark, shown from `from`. */
    function letter(name, from) {
        return (group) => {
            const copy = group.appendChild(source.querySelector(`[data-letter="${name}"]`).cloneNode(true));
            return (t) => { copy.style.display = t >= from ? '' : 'none'; };
        };
    }

    /** The tumbling triangle that drops into the R. */
    function shard(group) {
        const path = node(group, 'path');
        path.setAttribute('d', 'M-11 -21.5L22 0L-11 21.5Z'); // centred on its own middle
        return (t) => {
            const shown = t >= 42 && t < 74;
            path.style.display = shown ? '' : 'none';
            if (!shown) return;
            const x = at(t, [[42, 205], [52, 190], [62, 158], [74, 152]]);
            const y = at(t, [[42, -55], [52, -85], [60, -70], [74, 75.5]]);
            const turn = at(t, [[42, -540], [74, 0]]);
            const size = at(t, [[42, 0.35], [52, 0.9], [74, 1]]);
            path.setAttribute('transform', `translate(${x} ${y}) rotate(${turn}) scale(${size})`);
        };
    }

    const dot = (x, y, from) => line(from, from + 2, () => box(x, x + 24, y, y + 24));

    const ACTORS = [
        ribbon,
        letter('C', 15),
        dot(150, 165, 2),
        dot(245, 180, 5),
        dot(200, 160, 8),

        // Upright that crosses the ribbon, breaks to a stub and drops into the R
        line(2, 29, (t) => box(
            196, 224,
            at(t, [[2, 110], [6, -90], [14, -100]]),
            at(t, [[2, 150], [6, 170], [13, 165], [19, -60], [23, -60], [28, 100]]),
        )),
        // Upright that becomes the E's stem, overshooting on the way
        line(5, 40, (t) => box(
            278, 308,
            at(t, [[5, 40], [9, -80], [22, -100], [28, 0], [32, -85], [40, 0]]),
            at(t, [[5, 120], [9, 155], [14, 150], [20, -50], [28, 100]]),
        )),

        // R: two lines race in from the right
        line(19, 29, (t) => bar(at(t, [[19, right], [28, 141]]), at(t, [[19, right + 260], [28, 229]]), 0, 26)),
        line(21, 29, (t) => bar(at(t, [[21, right], [28, 146]]), at(t, [[21, right + 200], [28, 237]]), 44, 30)),
        letter('R', 29),

        // E: three lines race in, then trim to length
        line(24, 40, (t) => bar(at(t, [[24, right], [36, 278]]), at(t, [[24, right + 300], [40, 370]]), 74, 26)),
        line(27, 40, (t) => bar(at(t, [[27, right], [38, 278]]), at(t, [[27, right + 240], [40, 370]]), 0, 26)),
        line(29, 40, (t) => bar(at(t, [[29, right], [39, 283]]), at(t, [[29, right + 180], [40, 361]]), 37, 26)),
        letter('E', 40),

        // D
        line(35, 45, (t) => bar(at(t, [[35, right], [45, 399]]), at(t, [[35, right + 220], [45, 480]]), 0, 26)),
        line(37, 45, (t) => bar(at(t, [[37, right], [45, 399]]), at(t, [[37, right + 160], [45, 480]]), 74, 26)),
        letter('D', 45),

        // I drops from above
        line(36, 47, (t) => {
            // the falling upright already has the letter's cut corners
            const y0 = at(t, [[36, -150], [46, 0]]);
            const y1 = at(t, [[36, -90], [43, 100]]);
            return `M560 ${y0}H572V${y1 - 26}L553 ${y1}H540V${y0 + 26}Z`;
        }),
        letter('I', 47),

        // N: one upright from above, one from below
        line(40, 51, (t) => box(581, 613, at(t, [[40, -140], [50, 0]]), at(t, [[40, -60], [47, 100]]))),
        line(41, 51, (t) => box(669, 701, at(t, [[41, 190], [47, 0]]), at(t, [[41, 250], [50, 100]]))),
        letter('N', 51),

        // Top line runs out to the screen edge and comes back
        line(43, 59, (t) => bar(670, at(t, [[43, 681], [47, right], [52, right], [58, 681]]), 0, 26)),

        shard,
        letter('play', 74),
    ];

    const groups = LAYERS.map((layer) => {
        const group = node(stage, 'g');
        group.setAttribute('class', `layer-${layer.name}`);
        group.setAttribute('fill', layer.colour);
        group.setAttribute('stroke', 'none');
        return group;
    });
    const layers = LAYERS.map((layer, i) => ({
        lag: layer.lag,
        group: groups[i],
        draws: ACTORS.map((actor) => actor(groups[i])),
    }));
    layers.forEach(({ group }, i) => {
        // Letters take the layer's colour; the ribbon is a stroke.
        group.querySelectorAll('[fill="none"]').forEach((p) => p.setAttribute('stroke', LAYERS[i].colour));
    });
    source.style.display = 'none';

    let frame = 0;

    function render(t) {
        frame = t;
        layers.forEach(({ lag, group, draws }) => {
            // Once settled only white stays, so no colour fringes the edges.
            group.style.display = t >= SETTLED && lag < 6 ? 'none' : '';
            draws.forEach((draw) => draw(t - lag));
        });
    }

    function fit() {
        const vw = window.innerWidth;
        const vh = window.innerHeight;
        const mark = Math.min(vw * (vw < 640 ? 0.82 : 0.56), 860, vh * 3);
        const w = (WIDTH * vw) / mark;
        const h = (w * vh) / vw;
        const left = WIDTH / 2 - w / 2;
        const top = 50 - h / 2;
        right = left + w;
        stage.setAttribute('viewBox', `${left} ${top} ${w} ${h}`);
        render(frame);
    }

    window.addEventListener('resize', fit);
    fit();

    const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (still || !window.gsap) {
        render(END);
        return;
    }

    // One timeline holds the whole intro, the mark and the map together. It clears
    // both, waits, and plays again from the empty screen.
    const clock = { frame: 0 };
    const wake = WAKE / FPS;
    const intro = window.gsap.timeline({ repeat: -1, repeatDelay: 0.6 });

    intro
        .set([stage, '.india'], { opacity: 1 }, 0)
        .fromTo(clock, { frame: 0 }, {
            frame: END,
            duration: END / FPS,
            ease: 'none',
            onUpdate: () => render(clock.frame),
        }, 0)
        .fromTo('.india-line', { strokeDashoffset: 1 }, { strokeDashoffset: 0, autoRound: false, duration: 3.2, ease: 'power2.inOut' }, 0)
        .fromTo('.india-dots', { opacity: 0 }, { opacity: 0.2, duration: 2 }, wake)
        .fromTo('.india-glow', { opacity: 0.05 }, { opacity: 0.13, duration: 1.2 }, wake)
        .fromTo('.india-links path', { strokeDashoffset: 1 }, { strokeDashoffset: 0, autoRound: false, duration: 1.1, ease: 'sine.inOut', stagger: 0.07 }, wake)
        .fromTo('.india-nodes circle', { opacity: 0 }, { opacity: 0.9, duration: 0.6, stagger: 0.11 }, wake)
        .to([stage, '.india'], { opacity: 0, duration: 0.6, ease: 'power2.in' }, HOLD);

    render(0);

    // Holds the intro at one frame, for checking it against the reference.
    window.credinSeek = (t) => {
        intro.pause(t / FPS);
        render(t);
    };
})();

// Says whether the backend answers, from its own health check.
(() => {
    const badge = document.getElementById('status');
    const label = badge?.querySelector('span');
    if (!label) return;

    let timer = 0;
    let busy = false;
    let wasDown = false;

    function show(state, text) {
        badge.dataset.state = state;
        // Written only on a change, so screen readers are not told every time.
        if (label.textContent !== text) label.textContent = text;
    }

    async function check() {
        clearTimeout(timer);
        if (busy || document.hidden) return; // asked again when the tab comes back
        busy = true;
        let health = null;
        try {
            const reply = await fetch(badge.dataset.health, {
                cache: 'no-store',
                headers: { Accept: 'application/json' },
                signal: AbortSignal.timeout(8000),
            });
            if (reply.ok) health = await reply.json();
        } catch {
            // no answer: offline
        }
        busy = false;

        const up = health?.status === 'healthy';
        if (up) show('online', wasDown ? 'BACK ONLINE' : 'SYSTEM ONLINE');
        else if (health) show('degraded', 'SYSTEM DEGRADED');
        else show('offline', 'SYSTEM OFFLINE');
        wasDown = !up;
        timer = setTimeout(check, up ? 30000 : 10000);
    }

    document.addEventListener('visibilitychange', check);
    window.addEventListener('online', check);
    window.addEventListener('offline', () => {
        wasDown = true;
        show('offline', 'SYSTEM OFFLINE');
    });
    check();
})();
