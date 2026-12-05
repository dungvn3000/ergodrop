// Coin sounds synthesized with Web Audio: no audio files to load.
// Browsers start an AudioContext suspended until a user gesture: call unlock() from a click handler.
let ctx;
const ac = () => (ctx ??= new AudioContext());
export const unlock = () => ac().resume();
export const state = () => ctx?.state ?? 'none';
// any click/key on the page unlocks audio, so a result that arrives later (e.g. after a reload while waiting) can play
for (const ev of ['pointerdown', 'keydown']) addEventListener(ev, unlock, { capture: true });

/** Play sfx[name] once the context runs; skipped (not queued) if the browser still blocks audio, so it never plays late. */
export async function play(name) {
    const c = ac();
    if (c.state !== 'running') await Promise.race([c.resume(), new Promise((r) => setTimeout(r, 300))]);
    if (c.state === 'running') sfx[name]();
    else console.warn('[ergodrop] audio blocked until you click the page');
}

function tone(freq, at, dur, { type = 'sine', gain = 0.2, to } = {}) {
    const c = ac(), o = c.createOscillator(), g = c.createGain(), t = c.currentTime + at;
    o.type = type;
    o.frequency.setValueAtTime(freq, t);
    if (to) o.frequency.exponentialRampToValueAtTime(to, t + dur);
    g.gain.setValueAtTime(gain, t);
    g.gain.exponentialRampToValueAtTime(0.0001, t + dur);
    o.connect(g).connect(c.destination);
    o.start(t);
    o.stop(t + dur);
}

// a very short burst of filtered noise: the metal "click" of a strike
function click(at, freq, dur, gain) {
    const c = ac(), t = c.currentTime + at, n = Math.ceil(c.sampleRate * dur);
    const buf = c.createBuffer(1, n, c.sampleRate), data = buf.getChannelData(0);
    for (let i = 0; i < n; i++) data[i] = (Math.random() * 2 - 1) * (1 - i / n) ** 3;
    const src = c.createBufferSource(), f = c.createBiquadFilter(), g = c.createGain();
    src.buffer = buf;
    f.type = 'bandpass';
    f.frequency.value = freq;
    f.Q.value = 0.8;
    g.gain.value = gain;
    src.connect(f).connect(g).connect(c.destination);
    src.start(t);
}

export const sfx = {
    // a gold coin lands: a single long shimmering "keng"
    claim() {
        click(0, 6000, 0.01, 0.2);
        [1, 2.01, 3.03, 5.1].forEach((m, i) => tone(2200 * m, 0, 1.2 / (1 + i * 0.7), { gain: 0.16 / (1 + i) }));
    },
    // gold for a kill: two quick bright "ting-ting" hits, the second higher
    coin() {
        [[0, 2600], [0.075, 3400]].forEach(([at, f]) => {
            click(at, 7000, 0.006, 0.18);
            [1, 2.76, 5.4].forEach((m, i) => tone(f * m, at, 0.35 / (1 + i), { gain: 0.14 / (1 + i * 1.5) }));
        });
    },
    // lucky drop: three coins land, each one higher
    lucky() {
        [0, 0.13, 0.26].forEach((at, n) => {
            click(at, 6000, 0.01, 0.15);
            [1, 2.01, 3.03].forEach((m, i) => tone((1800 + n * 450) * m, at, 0.6 / (1 + i * 0.7), { gain: 0.13 / (1 + i) }));
        });
    },
    // jackpot: a short retro fanfare, then a long shimmering coin
    jackpot() {
        [523, 659, 784].forEach((f, i) => tone(f, i * 0.11, 0.1, { type: 'square', gain: 0.06 }));
        tone(1047, 0.33, 0.5, { type: 'square', gain: 0.06 });
        click(0.45, 6000, 0.01, 0.2);
        [1, 2.01, 3.03, 5.1].forEach((m, i) => tone(2600 * m, 0.45, 1.6 / (1 + i * 0.7), { gain: 0.14 / (1 + i) }));
    },
    // refused: two falling retro blips. Not lower than ~400 Hz and loud enough: phone speakers drop the low notes
    denied() {
        tone(523, 0, 0.12, { type: 'square', gain: 0.12 });
        tone(392, 0.14, 0.25, { type: 'square', gain: 0.12 });
    },
};
