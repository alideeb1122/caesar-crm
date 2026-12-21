/*
 * CRM-MOTION-21: the illustrated states of the approved Flight Atlas V5 reference (errors, offline, empty, no results,
 * login loading and saved), drawn for the Caesar (navy and gold) or Argo (blue and yellow) brand. Every scene paints its
 * V5 drawing at once; the scenes V5 plays from a LottieFiles animation then swap that animation in from public/ui/motion
 * through the local lottie-web player, fetched only when the scene is on screen. Nothing comes from another origin and a
 * failed load keeps the drawing. Reduced motion shows one still frame. Scenes are decorative; the page text carries meaning.
 */
(function () {
    'use strict';

    const script = document.currentScript;
    const base = script ? script.src.replace(/js\/motion-scenes\.js(\?.*)?$/, '') : '/';
    const reduced = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    // Scene key -> [V5 index, layout, big code]; the index keeps the V5 drawing and timing for that state.
    const SCENES = {
        404: [0, '', '404'], 401: [1, 'ticket', '401'], 403: [2, 'ticket', '403'], 419: [3, 'ticket', '419'], 429: [4, '', '429'],
        500: [5, 'split', '500'], 502: [6, 'skyview', '502'], 503: [7, 'split', '503'], 504: [8, '', '504'],
        offline: [9, 'split', 'NET'], empty: [10, 'split', ''], search: [11, 'split', ''], login: [12, '', ''], saved: [15, '', ''],
    };
    const LOTTIE = { 404: '404', 500: '500', 502: '502', 503: '503', offline: 'offline', empty: 'empty', login: 'login' };
    const TYPES = { 0: 'plane', 1: 'ticket', 2: 'passport', 3: 'clock', 4: 'clock', 5: 'repair', 6: 'tower', 7: 'repair', 8: 'clock', 9: 'tower', 10: 'bag', 11: 'search', 12: 'plane', 15: 'done' };

    function faces(blue) {
        const n = blue ? '#124e98' : '#19354c', g = blue ? '#2485de' : '#d6a64d', y = blue ? '#ffdc38' : '#ffce69';
        const plane = `<g transform="translate(4 46) rotate(-13 145 60)"><path d="M140 47L77 1H104L204 49" fill="${g}"/><path d="M36 58L9 4H31L90 55" fill="${n}"/><path d="M18 20L40 12L49 21L23 31" fill="${y}"/><path d="M21 43L220 43Q256 43 270 59Q312 80 255 86L112 86Q46 83 21 55Z" fill="#fff" stroke="${n}" stroke-width="3"/><path d="M40 68Q78 75 153 72L284 68Q294 85 252 86H108Q67 82 40 68" fill="${n}"/><path d="M28 52Q52 72 135 69L284 66L286 70L112 76Q50 73 28 52" fill="${y}"/><path d="M237 46Q259 48 268 59L245 59Z" fill="${n}"/>${Array.from({ length: 12 }, (_, i) => `<rect x="${71 + i * 13}" y="51" width="7" height="10" rx="3" fill="${n}"/>`).join('')}<rect x="163" y="86" width="46" height="19" rx="9" fill="${n}"/><ellipse cx="204" cy="95" rx="6" ry="10" fill="${y}"/><path d="M142 68L69 133L100 133L211 68Z" fill="${g}" stroke="${n}" stroke-width="2"/><path d="M80 124L126 118L100 133H69Z" fill="${n}"/></g>`;
        return { n, g, y, plane, shapes: {
            plane,
            clock: `<circle cx="150" cy="102" r="73" fill="white" stroke="${n}" stroke-width="12"/><path d="M150 55V102L185 118" fill="none" stroke="${g}" stroke-width="10" stroke-linecap="round"/><circle cx="150" cy="102" r="8" fill="${n}"/>`,
            ticket: `<g transform="rotate(-12 150 100)"><rect x="28" y="44" width="244" height="121" rx="15" fill="white" stroke="${n}" stroke-width="4"/><path d="M30 80V57Q30 46 45 46H256Q270 46 270 58V80" fill="${g}"/><path d="M208 46V165" stroke="${n}" stroke-dasharray="4 5" stroke-width="3"/><path d="M49 105H180M49 123H155M49 141H111" stroke="${n}" stroke-width="8"/><path d="M221 120H259" stroke="${n}" stroke-dasharray="3 2 6 3" stroke-width="52"/></g>`,
            passport: `<g transform="rotate(-12 150 100)"><rect x="83" y="11" width="134" height="179" rx="14" fill="${n}"/><path d="M98 17V181" stroke="white" opacity=".3"/><g stroke="${y}" stroke-width="4" fill="none"><circle cx="155" cy="87" r="39"/><ellipse cx="155" cy="87" rx="17" ry="39"/><path d="M116 87H194M124 66H186M124 108H186M122 146H188"/></g></g><circle cx="213" cy="148" r="37" fill="#dc5c48" stroke="white" stroke-width="5"/><path d="M191 148H235" stroke="white" stroke-width="10"/>`,
            repair: `<path d="M65 70V180M235 70V180" stroke="${n}" stroke-width="13"/><rect x="30" y="65" width="240" height="71" rx="7" fill="white" stroke="${n}" stroke-width="5"/><path d="M37 132L76 69H109L70 132ZM115 132L154 69H187L148 132ZM193 132L232 69H265L226 132Z" fill="${g}"/><circle cx="65" cy="47" r="15" fill="#ff8758"/><circle cx="235" cy="47" r="15" fill="#ff8758"/>`,
            tower: `<path d="M122 185L136 94H164L178 185" fill="${n}"/><path d="M95 69H205L188 115H112Z" fill="${y}" stroke="${n}" stroke-width="7"/><path d="M150 69V30M130 70L135 113M170 70L165 113M93 121H207" stroke="${n}" stroke-width="6"/><circle cx="150" cy="29" r="10" fill="#ed7452"/><path d="M128 10Q110 29 128 47M172 10Q190 29 172 47" fill="none" stroke="${g}" stroke-width="6"/>`,
            bag: `<rect x="117" y="31" width="66" height="48" rx="9" fill="none" stroke="${n}" stroke-width="12"/><rect x="50" y="60" width="200" height="120" rx="21" fill="${g}" stroke="${n}" stroke-width="5"/><path d="M89 62V180M211 62V180" stroke="${n}" stroke-width="15"/><rect x="130" y="82" width="42" height="59" rx="6" fill="white" transform="rotate(18 151 110)"/>`,
            search: `<path d="M49 57L115 33L182 57L244 30V148L182 174L115 149L49 172Z" fill="${y}" stroke="${n}" stroke-width="4"/><path d="M115 33L182 57V174L115 149" fill="${g}"/><circle cx="145" cy="86" r="51" fill="white" fill-opacity=".85" stroke="${n}" stroke-width="11"/><path d="M181 122L235 176" stroke="${n}" stroke-width="17" stroke-linecap="round"/>`,
            done: `<circle cx="150" cy="100" r="82" fill="#21876f"/><path d="M108 101L140 133L197 68" stroke="white" stroke-width="15" stroke-linecap="round" fill="none"/>`,
        } };
    }

    /** The V5 drawing of one scene: only the illustration group survives, as in the approved reference. */
    function draw(art, index, code, blue) {
        const { n, g, y, plane, shapes } = faces(blue);
        const fg = shapes[TYPES[index]];
        const part = (id, html) => '<g data-part="' + id + '">' + html + '</g>';
        const line = (d, c = n, w = 5) => '<path d="' + d + '" stroke="' + c + '" stroke-width="' + w + '" fill="none" stroke-linecap="round" stroke-linejoin="round"/>';
        const circle = (x, z, r, c) => '<circle cx="' + x + '" cy="' + z + '" r="' + r + '" fill="' + c + '"/>';
        const label = (x, z, str, c = n) => '<text x="' + x + '" y="' + z + '" font-size="21" font-family="Arial" font-weight="bold" text-anchor="middle" fill="' + c + '">' + str + '</text>';
        let face = fg;
        if (index === 0 || index === 12) face = part('bob', fg);
        if (index === 1) face = part('pass', fg) + part('reader', line('M208 65L234 169', '#e75449', 4) + line('M207 64L233 168', '#ffd5c8', 1)) + part('ok', circle(261, 149, 27, '#178368') + line('M248 150l9 9 17 -20', 'white'));
        if (index === 2) { const k = fg.indexOf('<circle cx="213'); face = part('book', fg.slice(0, k)) + part('stamp', fg.slice(k)) + part('handle', '<rect x="163" y="123" width="100" height="33" rx="8" fill="' + n + '"/>' + line('M213 121v-34', g, 25) + circle(213, 77, 24, n)); }
        if (index === 3) face = fg.replace(/<path [^>]+\/>/, line('M150 103V65', n, 9) + part('minute', line('M150 102L150 47', g, 8))) + part('expired', circle(205, 154, 31, '#ca5440') + line('M192 141l26 26m0 -26l-26 26', 'white', 7));
        if (index === 4) face = [0, 1, 2].map(j => part('slot' + j, '<rect x="34" y="49" width="232" height="113" rx="14" fill="white" stroke="' + n + '" stroke-width="4"/>' + line('M63 80h102m-102 21h77m-77 21h55', g, 9) + label(217, 112, '0' + (j + 1)))).join('') + part('stop', circle(233, 148, 34, n) + line('M225 136v24m16 -24v24', y, 8));
        if (index === 5) face = part('gear', '<circle r="52" fill="white" stroke="' + n + '" stroke-width="32"/>' + Array.from({ length: 10 }, (_, i) => '<rect x="-12" y="-80" width="24" height="29" rx="4" fill="' + n + '" transform="rotate(' + i * 36 + ')"/>').join('') + circle(0, 0, 20, g)) + part('wrench', '<path d="M141 92L209 24Q232 5 241 24L260 13Q274 53 239 56L164 132Q150 146 135 131T141 92Z" fill="' + y + '" stroke="' + n + '" stroke-width="5"/>' + circle(151, 115, 8, n));
        if (index === 6) face = '<g transform="translate(-60 42) scale(.73)">' + fg + '</g><g transform="translate(144 42) scale(.73)">' + fg + '</g>' + part('packet', circle(0, 0, 10, g)) + part('break', line('M137 43l26 26m0 -26l-26 26', '#cf5340', 8));
        if (index === 7) face = part('ground', line('M20 183H280', n, 5)) + part('gate', fg) + part('lights', circle(65, 47, 24, y) + circle(235, 47, 24, y));
        if (index === 8) face = part('glass', '<path d="M95 27H205C205 78 158 85 158 105S205 141 205 183H95C95 141 142 122 142 105S95 78 95 27Z" fill="white" stroke="' + n + '" stroke-width="6"/>' + line('M84 23H216M84 187H216', n, 13) + part('sand1', '<path d="M104 42H196L150 98Z" fill="' + g + '"/>') + part('sand2', '<path d="M104 177H196L150 121Z" fill="' + g + '"/>') + part('stream', line('M150 96V171', g, 3)));
        if (index === 9) face = fg.split('<path d="M128')[0] + [1, 2, 3].map(j => part('wave' + j, '<g transform="translate(150 29) scale(' + j * 0.71 + ')">' + line('M-22 -19Q-40 0 -22 18 M22 -19Q40 0 22 18', g, 3) + '</g>')).join('') + part('lost', circle(209, 140, 26, '#cc5340') + line('M199 130l20 20m0 -20l-20 20', 'white'));
        if (index === 10) face = part('case', fg) + part('lid', line('M53 84H246', n, 7)) + part('paper', '<g transform="scale(.4) translate(215 0)">' + plane + '</g>');
        if (index === 11) { const k = fg.indexOf('<circle'); face = fg.slice(0, k) + part('pin', circle(169, 91, 16, '#c74a3c') + circle(169, 91, 6, 'white')) + part('lens', fg.slice(k).replace('.85', '.3')); }
        if (index === 15) face = part('seal', fg.split('<path')[0]) + fg.slice(fg.indexOf('<path')).replace('<path', '<path data-tick pathLength="1" stroke-dasharray="1"') + Array.from({ length: 10 }, (_, j) => part('spark' + j, line('M0 0v-13', j % 2 ? g : '#21876f', 6))).join('');
        const box = index === 1 || index === 2 || index === 3 ? '40 72 760 300' : index === 11 ? '186 0 388 330' : index === 15 ? '190 -20 380 360' : '85 57 590 325';
        art.innerHTML = '<svg viewBox="' + box + '" aria-hidden="true" focusable="false"><g transform="translate(230 ' + (code.length === 3 ? 127 : 63) + ')">' + face + '</g></svg>' + (index >= 1 && index <= 3 ? '<b>' + code + '</b>' : '');
        const svg = art.querySelector('svg');
        const parts = {};
        svg.querySelectorAll('[data-part]').forEach(el => { parts[el.getAttribute('data-part')] = el; });
        const tick = svg.querySelector('[data-tick]');
        const set = (id, t = '', a = 1) => { const el = parts[id]; if (!el) return; el.setAttribute('transform', t); el.style.opacity = a; };
        const mv = (x, z) => 'translate(' + x + ' ' + z + ') ', rot = (a, x = 0, z = 0) => 'rotate(' + a + ' ' + x + ' ' + z + ') ', sc = (s, x, z) => mv(x, z) + 'scale(' + s + ') ' + mv(-x, -z);
        const clamp = v => Math.max(0, Math.min(v, 1)), ease = v => v * v * (3 - 2 * v);
        return function run(t) {
            const e = (a, b) => ease(clamp((t - a) / (b - a))), pulse = (a, b, c, d) => e(a, b) - e(c, d);
            switch (index) {
            case 0: case 12: set('bob', mv(0, 6 * Math.sin(t * 2 * Math.PI)) + rot(3 * Math.sin(t * 2 * Math.PI), 150, 100)); break;
            case 1: set('pass', mv(-95 * (1 - e(0, 0.27)) + 95 * e(0.84, 1), 0), pulse(0, 0.15, 0.84, 1)); set('reader', mv(-23 + 52 * e(0.23, 0.57), 0), pulse(0.19, 0.28, 0.54, 0.6)); set('ok', sc(e(0.56, 0.68), 261, 149), 1 - e(0.84, 0.94)); break;
            case 2: { const hit = pulse(0.31, 0.36, 0.36, 0.43); set('book', mv(0, 6 * hit)); set('handle', mv(0, -180 * (1 - pulse(0.1, 0.35, 0.37, 0.57))), pulse(0.08, 0.2, 0.44, 0.55)); set('stamp', sc(1.2 - 0.2 * e(0.34, 0.44), 213, 148), pulse(0.33, 0.35, 0.86, 0.98)); break; }
            case 3: set('minute', rot(720 * e(0.04, 0.65), 150, 102)); set('expired', sc(e(0.62, 0.73), 205, 154), 1 - e(0.88, 1)); break;
            case 4: for (let j = 0; j < 3; j++) { const v = e(0.13 * j, 0.13 * j + 0.22); set('slot' + j, mv(160 * (1 - v) + j * 9, -28 + j * 25) + rot((j - 1) * 6, 150, 100), v - e(0.84, 1)); } set('stop', sc(e(0.43, 0.58), 233, 148), 1 - e(0.84, 1)); break;
            case 5: set('gear', mv(149, 113) + rot(72 * e(0.14, 0.46) + 36 * e(0.58, 0.8))); set('wrench', rot(34 * Math.sin(t * 4 * Math.PI) - 16, 151, 115)); break;
            case 6: set('packet', mv(52 + 160 * Math.min(t, 1 - t), 56)); set('break', sc(pulse(0.35, 0.47, 0.59, 0.72), 150, 56)); break;
            case 7: set('gate', rot(-19 * (1 - pulse(0, 0.27, 0.76, 1)), 64, 178)); set('lights', rot(-19 * (1 - pulse(0, 0.27, 0.76, 1)), 64, 178), pulse(0.27, 0.3, 0.74, 0.78) * (0.35 + 0.32 * Math.cos(t * 10 * Math.PI))); break;
            case 8: set('glass', rot(180 * e(0.72, 1), 150, 105)); set('sand1', sc(1 - e(0.02, 0.7), 150, 98)); set('sand2', sc(e(0.02, 0.7), 150, 177)); set('stream', '', pulse(0, 0.04, 0.65, 0.71)); break;
            case 9: for (let j = 1; j <= 3; j++) set('wave' + j, '', pulse(0.09 * j, 0.09 * j + 0.1, 0.44, 0.58)); set('lost', sc(pulse(0.48, 0.62, 0.86, 1), 209, 140)); break;
            case 10: set('case', mv(0, 9 * pulse(0.2, 0.3, 0.37, 0.5))); set('lid', rot(-12 * pulse(0.12, 0.29, 0.52, 0.7), 53, 84)); set('paper', mv(151 * e(0.27, 0.85), -102 * e(0.26, 0.8)) + rot(-29 * e(0.31, 0.81), 150, 100), pulse(0.24, 0.38, 0.68, 0.85)); break;
            case 11: set('lens', mv(58 * Math.sin(t * 2 * Math.PI), 29 * Math.cos(t * 2 * Math.PI))); set('pin', '', pulse(0.29, 0.42, 0.54, 0.64)); break;
            case 15: set('seal', sc(0.8 + 0.2 * e(0, 0.19), 150, 100)); if (tick) tick.style.strokeDashoffset = 1 - e(0.16, 0.41); for (let j = 0; j < 10; j++) set('spark' + j, mv(150, 100) + rot(j * 36) + mv(0, -83 - 48 * e(0.36, 0.65)), pulse(0.36, 0.4, 0.47, 0.66)); break;
            }
        };
    }

    // V5 recolouring of the licensed animations: 500 and 502 by palette, the staff travel agent by its own table.
    const PALETTE = { 110426: ['192e40', '102f54'], '1d043d': ['233e54', '12447f'], '2a115b': ['112538', '123562'], 862989: ['bf903e', '2377c7'], f3edff: ['f7f1e4', 'e7f2ff'], dcd0fb: ['e7d5b4', 'bddafa'], ffd876: ['d7a544', 'ffcd14'], '74a9ed': ['789cab', '4594df'], ff8d7b: ['ba4b36', 'c44c33'], '00ed11': ['258169', '138669'], d75d0d: ['ad7432', 'da9e0c'], '31305a': ['1b354a', '0e498e'], '5e5e92': ['385368', '1e70bb'], '89899e': ['aa8135', '246fc4'], e8b3a9: ['cca048', 'ffcf16'], fbf2f0: ['fdfbf4', 'f9fcff'], f1d1cc: ['f2ddad', 'ffe561'], e0f6f7: ['f9f2e0', 'e0f2ff'], '98f4f8': ['ead6a6', 'a1d0f7'], a1e8ec: ['f0e2c4', 'c2e2fc'] };
    function tint(node, pick) {
        if (!node || typeof node !== 'object') return;
        if ((node.ty === 'fl' || node.ty === 'st') && node.c && node.c.a === 0) {
            const key = node.c.k.slice(0, 3).map(v => Math.round(v * 255).toString(16).padStart(2, '0')).join('');
            const hex = pick(key);
            if (hex) node.c.k = [...hex.match(/../g).map(x => parseInt(x, 16) / 255), 1];
        }
        Object.values(node).forEach(value => tint(value, pick));
    }
    function staffAgent(data, art, blue) {
        const [ink, primary, gold, mist, light, mid] = blue ? ['104982', '297cce', 'ffda28', 'e7f2fe', 'aacef1', '609ad3'] : ['192e43', '324d62', 'd2a74f', 'f7efde', 'decba5', 'aa905e'];
        const table = { a2c7eb: light, '6f8bbf': mid, '0097d8': primary, '0b2d50': ink, '325f73': primary, ffc73c: primary, '3a92c9': gold, '3d86e0': gold, '56c4f9': gold, '262d40': ink, dff3fc: mist, '3c738c': primary, 225570: ink, fce172: gold, ffbb33: ink, f2ae30: gold };
        data.layers = data.layers.filter((layer, i) => (i > 0 && i < 14) || i === 21);
        tint(data, key => table[key]);
        art.innerHTML = `<div class="motion-agent"></div><svg aria-hidden="true" focusable="false" viewBox="0 0 1004 744"><g transform="translate(570 36)" font-family="Arial" direction="ltr"><g transform="rotate(-5 172 110)"><rect x="-7" y="12" width="360" height="196" rx="18" fill="#${light}"/><rect width="360" height="196" rx="18" fill="white" stroke="#${ink}" stroke-width="4"/><path d="M0 50V18Q0 0 18 0H342Q360 0 360 18V50" fill="#${ink}"/><text x="20" y="34" fill="white" font-weight="bold" font-size="23" letter-spacing="2">BOARDING PASS</text><rect x="298" y="15" width="40" height="19" rx="4" fill="#${gold}"/><g fill="#${ink}" font-size="32" font-weight="bold"><text x="20" y="115">DAM</text><text x="261" y="115">DXB</text></g><path d="M112 108Q178 53 246 108" stroke="#${mid}" fill="none" stroke-width="4" stroke-dasharray="6 6"/><path class="motion-miniflight" d="M-19 -3H-5L-13 -21H-6L6 -3H18Q29 0 18 4H6L-6 21H-13L-5 4H-19L-25 10H-29L-26 0L-29 -10H-25Z" fill="#${primary}"/><path d="M20 140H340" stroke="#${light}" stroke-width="3" stroke-dasharray="8 5"/><path d="M24 165h110" stroke="#${ink}" stroke-width="24" stroke-dasharray="2 5 7 3 3 4"/><text x="234" y="174" font-size="23" font-weight="bold" fill="#${ink}">GATE 07</text></g></g></svg>`;
        return art.querySelector('.motion-agent');
    }

    // Icons and scenes must share one SVG ID sequence for masks and clip paths.
    function loadPlayer() {
        if (window.lottie) return Promise.resolve(window.lottie);
        window.caesarLottieReady ??= new Promise((resolve, reject) => {
            const tag = document.createElement('script');
            tag.src = base + 'ui/lottie/lottie.min.js';
            tag.onload = () => (window.lottie ? resolve(window.lottie) : reject(new Error('lottie')));
            tag.onerror = reject;
            document.head.append(tag);
        });
        return window.caesarLottieReady;
    }

    /** Draws one scene and returns its play/pause controls; the licensed animation replaces the drawing once it loads. */
    function mount(scene) {
        const key = scene.getAttribute('data-motion-scene');
        const config = SCENES[key];
        if (!config) return null;
        const [index, layout, code] = config;
        const blue = scene.getAttribute('data-motion-brand') === 'argo' || !!scene.closest('.workspace-theme-argo,[data-motion-brand="argo"]');
        if (layout) scene.classList.add('is-' + layout);
        const run = draw(scene, index, code, blue);
        let elapsed = reduced() ? 2900 : 750, last = 0, frame = 0, active = false, animation = null;
        const step = now => { if (!active) return; elapsed += last ? Math.min(60, now - last) : 0; last = now; run((elapsed % 5000) / 5000); frame = requestAnimationFrame(step); };
        const play = () => {
            if (reduced()) return;
            if (animation) { animation.play(); return; }
            if (!active) { active = true; frame = requestAnimationFrame(step); }
        };
        const pause = () => { active = false; last = 0; cancelAnimationFrame(frame); if (animation) animation.pause(); };
        run(elapsed / 5000);
        const file = LOTTIE[key];
        if (file && window.fetch) {
            Promise.all([fetch(base + 'ui/motion/' + file + '.json', { credentials: 'same-origin' }).then(r => (r.ok ? r.json() : Promise.reject(new Error(r.status)))), loadPlayer()])
                .then(([data, lottie]) => {
                    if (index === 5 || index === 6) tint(data, k => PALETTE[k] && PALETTE[k][blue ? 1 : 0]);
                    pause();
                    scene.classList.add('is-lottie');
                    const container = index === 10 ? staffAgent(data, scene, blue) : (scene.replaceChildren(), scene);
                    animation = lottie.loadAnimation({ container, renderer: 'svg', loop: true, autoplay: !reduced() && scene.hasAttribute('data-motion-visible'), animationData: data,
                        rendererSettings: index === 6 ? { preserveAspectRatio: 'xMidYMax meet' } : {} });
                    if (reduced()) animation.addEventListener('DOMLoaded', () => animation.goToAndStop(animation.totalFrames * 0.47, true));
                })
                .catch(() => { /* The drawing stays: a missing or blocked asset never empties the state. */ });
        }
        return { play, pause };
    }

    // Each scene is drawn the first time it comes on screen and only moves while it stays there.
    function start() {
        // Login loading: shown once the browser really submits a marked form, gone again when the page returns from history.
        const loading = document.querySelector('[data-motion-loading-screen]');
        if (loading) {
            document.addEventListener('submit', event => {
                if (!event.target.matches('form[data-motion-loading]')) return;
                setTimeout(() => { if (!event.defaultPrevented) loading.hidden = false; }, 0);
            });
            window.addEventListener('pageshow', () => { loading.hidden = true; });
        }
        // The "previous page" action of an error page exists only when this tab has a page to return to.
        document.querySelectorAll('[data-motion-back]').forEach(button => {
            if (window.history.length < 2) return;
            button.hidden = false;
            button.addEventListener('click', () => window.history.back());
        });
        const scenes = document.querySelectorAll('[data-motion-scene]');
        const controls = new WeakMap();
        const toggle = (scene, visible) => {
            if (visible && !controls.has(scene)) controls.set(scene, mount(scene));
            const control = controls.get(scene);
            scene.toggleAttribute('data-motion-visible', visible);
            if (control && visible) control.play();
            else if (control) control.pause();
        };
        if (!('IntersectionObserver' in window)) { scenes.forEach(scene => toggle(scene, true)); return; }
        const seen = new IntersectionObserver(entries => entries.forEach(entry => toggle(entry.target, entry.isIntersecting)), { rootMargin: '120px' });
        scenes.forEach(scene => seen.observe(scene));
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
}());
