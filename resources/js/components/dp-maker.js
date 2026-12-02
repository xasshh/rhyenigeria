// "Make your campaign DP": everything happens on this canvas in the browser.
// The chosen photo is never uploaded.
import { downloadCanvas, fitText, loadImage, roundRect, wrap } from './canvas-utils';

const SIZE = 1080;

/** APC flag colours. */
const APC = { green: '#0a8a3e', dark: '#05522a', blue: '#3aa8e0', red: '#d7262e' };

export default (config) => ({
    messages: config.messages,
    choice: 0,
    name: config.name || '',
    photo: null,
    busy: false,
    canShare: false,
    logos: [],
    placeholders: [],
    // 'flyer' (portrait, for status) where the site has one; otherwise the square profile picture.
    format: config.flyer ? 'flyer' : 'square',
    // Which flyer: classic (white), green, or photo (big photo on top).
    design: 'classic',

    async init() {
        // The site logo (more can be listed); a logo that fails to load is left out.
        this.logos = (await Promise.allSettled(config.logos.map(loadImage)))
            .filter((r) => r.status === 'fulfilled').map((r) => r.value);
        // The candidates' pictures, until the member adds their own photo.
        this.placeholders = (await Promise.allSettled((config.placeholders ?? []).map(loadImage)))
            .filter((r) => r.status === 'fulfilled').map((r) => r.value);
        this.canShare = !!(navigator.canShare && navigator.canShare({ files: [new File([''], 'x.png', { type: 'image/png' })] }));
        await document.fonts?.ready;
        this.draw();
        this.$watch('choice', () => this.draw());
        this.$watch('name', () => this.draw());
        this.$watch('format', () => this.draw());
        this.$watch('design', () => this.draw());
    },

    async pick(event) {
        const file = event.target.files?.[0];
        if (!file) return;
        const url = URL.createObjectURL(file);
        try { this.photo = await loadImage(url); } catch { alert('That file could not be opened. Try a JPG or PNG photo.'); }
        this.draw();
    },

    draw() {
        if (this.format === 'flyer') {
            this.drawFlyer();
            return;
        }
        const c = this.$refs.canvas, ctx = c.getContext('2d');
        c.width = SIZE; c.height = SIZE;

        // Photo (cover) or placeholder.
        const bg = ctx.createLinearGradient(0, 0, SIZE, SIZE);
        bg.addColorStop(0, '#0c7a39'); bg.addColorStop(1, '#14a352');
        ctx.fillStyle = bg; ctx.fillRect(0, 0, SIZE, SIZE);
        if (this.photo) {
            const s = Math.max(SIZE / this.photo.width, SIZE / this.photo.height);
            const w = this.photo.width * s, h = this.photo.height * s;
            ctx.drawImage(this.photo, (SIZE - w) / 2, (SIZE - h) / 2 - h * 0.04, w, h);
        } else if (this.placeholders.length) {
            // Each picture fills its share of the width, cropped to cover, faces kept near the top.
            const n = this.placeholders.length, colW = SIZE / n;
            this.placeholders.forEach((img, i) => {
                const s = Math.max(colW / img.width, SIZE / img.height);
                const w = img.width * s, h = img.height * s;
                ctx.save();
                ctx.beginPath(); ctx.rect(i * colW, 0, colW, SIZE); ctx.clip();
                ctx.drawImage(img, i * colW + (colW - w) / 2, 0, w, h);
                ctx.restore();
            });
            if (n > 1) {
                ctx.fillStyle = '#f2b705';
                for (let i = 1; i < n; i++) ctx.fillRect(i * colW - 3, 0, 6, SIZE);
            }
        } else {
            ctx.fillStyle = 'rgba(255,255,255,0.18)';
            ctx.beginPath(); ctx.arc(SIZE / 2, 400, 150, 0, Math.PI * 2); ctx.fill();
            ctx.beginPath(); ctx.ellipse(SIZE / 2, 820, 290, 230, 0, Math.PI, 0); ctx.fill();
        }

        // Green fade at the bottom for the message.
        const fade = ctx.createLinearGradient(0, SIZE * 0.42, 0, SIZE);
        fade.addColorStop(0, 'rgba(12,122,57,0)'); fade.addColorStop(0.55, 'rgba(12,122,57,0.88)'); fade.addColorStop(1, 'rgba(8,80,38,0.98)');
        ctx.fillStyle = fade; ctx.fillRect(0, SIZE * 0.42, SIZE, SIZE * 0.58);

        // Frame.
        ctx.strokeStyle = '#f2b705'; ctx.lineWidth = 14;
        roundRect(ctx, 26, 26, SIZE - 52, SIZE - 52, 36); ctx.stroke();

        // Logo plate: each logo scaled to the plate's height, keeping its shape.
        if (this.logos.length) {
            const pad = 22, gap = 26, plateH = 130, logoH = plateH - 2 * pad;
            const sizes = this.logos.map((img) => ({ img, w: logoH * img.width / img.height }));
            const plateW = 2 * pad + sizes.reduce((sum, l) => sum + l.w, 0) + gap * (sizes.length - 1);
            ctx.fillStyle = '#fff'; roundRect(ctx, 56, 56, plateW, plateH, 22); ctx.fill();
            let lx = 56 + pad;
            for (const l of sizes) { ctx.drawImage(l.img, lx, 56 + pad, l.w, logoH); lx += l.w + gap; }
        }

        // Message.
        const m = this.messages[this.choice];
        const x = 80, maxW = SIZE - 160;
        let y = SIZE - 120;
        if (this.name.trim()) {
            ctx.fillStyle = 'rgba(255,255,255,0.92)'; fitText(ctx, this.name.trim(), maxW, 34, 500);
            ctx.fillText(this.name.trim(), x, y); y -= 64;
        }
        ctx.font = '800 76px DM Sans, sans-serif';
        const lines = wrap(ctx, m.headline, maxW - (config.year ? 0 : 0));
        ctx.fillStyle = '#fff';
        for (let i = lines.length - 1; i >= 0; i--) { ctx.fillText(lines[i], x, y); y -= 84; }
        ctx.fillStyle = '#f2b705'; ctx.font = '700 32px DM Sans, sans-serif';
        if ('letterSpacing' in ctx) ctx.letterSpacing = '6px';
        ctx.fillText(m.kicker.toUpperCase(), x, y + 18);
        if ('letterSpacing' in ctx) ctx.letterSpacing = '0px';

        if (config.year) {
            ctx.font = '800 44px DM Sans, sans-serif';
            const w = ctx.measureText(config.year).width + 56;
            ctx.fillStyle = '#f2b705'; roundRect(ctx, SIZE - 70 - w, 74, w, 76, 38); ctx.fill();
            ctx.fillStyle = '#0b2a17'; ctx.fillText(config.year, SIZE - 70 - w + 28, 128);
        }
    },

    /**
     * The portrait flyers (1080×1350, for WhatsApp status): three designs in APC colours, all with the
     * campaign logo, the statement, the photo (or the candidates' pictures), the name and a social band.
     */
    drawFlyer() {
        const W = 1080, H = 1350;
        const c = this.$refs.canvas, ctx = c.getContext('2d');
        c.width = W; c.height = H;
        const f = config.flyer;
        const m = this.messages[this.choice];
        const text = m.flyer || `${m.kicker} ${m.headline}`;
        const name = this.name.trim();

        if (this.design === 'green') {
            // Solid green, white statement, photo in the middle.
            const bg = ctx.createLinearGradient(0, 0, W, H);
            bg.addColorStop(0, APC.green); bg.addColorStop(1, APC.dark);
            ctx.fillStyle = bg; ctx.fillRect(0, 0, W, H);
            this.sweeps(ctx, W, H, 0.18);
            this.logo(ctx, 60, 40, 250, true);
            this.tab(ctx, f, 740, '#ffffff', APC.dark);
            this.photoCircle(ctx, W / 2, 520, 220, '#ffffff', APC.blue);
            this.statement(ctx, text, 80, 770, W - 160, 200, '#ffffff', 'center');
            this.nameBox(ctx, name, 1010, '#ffffff');
            this.band(ctx, f, 1180, true);
            return;
        }

        if (this.design === 'photo') {
            // The photo large at the top, the statement on white below.
            ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, W, H);
            ctx.save(); ctx.beginPath(); ctx.rect(0, 0, W, 760); ctx.clip();
            this.pictures(ctx, 0, 0, W, 760);
            const shade = ctx.createLinearGradient(0, 520, 0, 760);
            shade.addColorStop(0, 'rgba(6,77,36,0)'); shade.addColorStop(1, 'rgba(6,77,36,0.85)');
            ctx.fillStyle = shade; ctx.fillRect(0, 520, W, 240);
            ctx.restore();
            ctx.fillStyle = APC.blue; ctx.fillRect(0, 760, W, 14);
            ctx.fillStyle = APC.green; ctx.fillRect(0, 774, W, 14);
            this.logo(ctx, 40, 30, 230, false);
            this.tab(ctx, f, 740, APC.green, '#ffffff');
            if (name) {
                ctx.fillStyle = '#fff'; fitText(ctx, name, W - 120, 46, 700);
                ctx.fillText(name, 60, 730);
            }
            this.statement(ctx, text, 60, 830, W - 120, 300, APC.dark, 'left');
            this.band(ctx, f, 1180, false);
            return;
        }

        // Classic: white, statement left, photo circle right.
        ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, W, H);
        this.sweeps(ctx, W, H, 1);
        this.logo(ctx, 50, 30, 260, false);
        this.tab(ctx, f, 740, APC.green, '#ffffff');
        this.photoCircle(ctx, 790, 660, 280, APC.green, APC.dark);
        this.statement(ctx, text, 56, 660, 375, 520, APC.dark, 'left', true);
        this.nameBox(ctx, name, 1010, APC.dark);
        this.band(ctx, f, 1180, false);
    },

    /** The campaign logo (the drawing has a white background, so it sits on a white card on dark designs). */
    logo(ctx, x, y, h, onDark) {
        const img = this.logos[0];
        if (!img) return;
        const w = h * img.width / img.height;
        if (onDark) { ctx.fillStyle = '#fff'; roundRect(ctx, x - 14, y - 14, w + 28, h + 28, 26); ctx.fill(); }
        ctx.drawImage(img, x, y, w, h);
    },

    /** The tab hanging from the top right ("Kaduna State / 2027"). */
    tab(ctx, f, tx, fill, ink) {
        if (!f.tab?.length) return;
        const tw = 290, th = 230;
        ctx.fillStyle = fill;
        ctx.beginPath(); ctx.moveTo(tx, 0); ctx.lineTo(tx + tw, 0); ctx.lineTo(tx + tw, th - 60);
        ctx.arcTo(tx + tw, th, tx + tw - 60, th, 60); ctx.lineTo(tx + 60, th); ctx.arcTo(tx, th, tx, th - 60, 60); ctx.closePath(); ctx.fill();
        ctx.fillStyle = ink; ctx.textAlign = 'center';
        ctx.font = '700 38px DM Sans, sans-serif'; ctx.fillText(f.tab[0], tx + tw / 2, 92);
        if (f.tab[1]) { ctx.font = '800 84px DM Sans, sans-serif'; ctx.fillText(f.tab[1], tx + tw / 2, 182); }
        ctx.textAlign = 'left';
    },

    /** Soft sweeps in APC green, sky blue and red. */
    sweeps(ctx, W, H, strength) {
        ctx.lineCap = 'round';
        [[APC.blue, 0.22, 60, 300], [APC.green, 0.16, 46, 360], [APC.red, 0.10, 34, 420]].forEach(([colour, alpha, width, r], i) => {
            ctx.globalAlpha = alpha * strength;
            ctx.strokeStyle = strength < 1 ? '#ffffff' : colour; ctx.lineWidth = width;
            ctx.beginPath(); ctx.arc(W + 40, 300 + i * 40, r + 260, Math.PI * 0.62, Math.PI * 1.08); ctx.stroke();
            ctx.beginPath(); ctx.arc(W + 120, H - 200 - i * 30, r + 120, Math.PI * 0.95, Math.PI * 1.35); ctx.stroke();
        });
        ctx.globalAlpha = 1;
    },

    /** The member's photo, or the candidates side by side, covering the box. */
    pictures(ctx, x, y, w, h) {
        const pics = this.photo ? [this.photo] : this.placeholders;
        if (!pics.length) { ctx.fillStyle = '#e7f3ec'; ctx.fillRect(x, y, w, h); return; }
        const colW = w / pics.length;
        pics.forEach((img, i) => {
            const s = Math.max(colW / img.width, h / img.height);
            const iw = img.width * s, ih = img.height * s, left = x + i * colW;
            ctx.save(); ctx.beginPath(); ctx.rect(left, y, colW, h); ctx.clip();
            ctx.drawImage(img, left + (colW - iw) / 2, this.photo ? y + (h - ih) / 2 : y, iw, ih);
            ctx.restore();
        });
        if (pics.length > 1) { ctx.fillStyle = APC.blue; ctx.fillRect(x + colW - 3, y, 6, h); }
    },

    photoCircle(ctx, cx, cy, r, ring, outer) {
        ctx.strokeStyle = outer; ctx.lineWidth = 26;
        ctx.beginPath(); ctx.arc(cx + 14, cy - 10, r + 18, Math.PI * 1.15, Math.PI * 2.35); ctx.stroke();
        ctx.save(); ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2); ctx.clip();
        this.pictures(ctx, cx - r, cy - r, r * 2, r * 2);
        ctx.restore();
        ctx.strokeStyle = ring; ctx.lineWidth = 8;
        ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2); ctx.stroke();
    },

    /** The statement, shrunk until it fits the box; `middle` centres it on y, otherwise y is the top. */
    statement(ctx, text, x, y, maxW, maxH, colour, align, middle = false) {
        let size = 58, lines;
        do {
            ctx.font = `italic 700 ${size}px DM Sans, sans-serif`;
            lines = wrap(ctx, text, maxW);
            size -= 2;
        } while (lines.length * size * 1.22 > maxH && size > 30);
        const lh = (size + 2) * 1.22;
        let ty = middle ? y - (lines.length * lh) / 2 + lh * 0.8 : y + lh * 0.8;
        ctx.fillStyle = colour; ctx.textAlign = align;
        const ax = align === 'center' ? x + maxW / 2 : x;
        lines.forEach((line) => { ctx.fillText(line, ax, ty); ty += lh; });
        ctx.textAlign = 'left';
    },

    nameBox(ctx, name, y, border) {
        const W = 1080;
        ctx.fillStyle = '#fff'; ctx.strokeStyle = border; ctx.lineWidth = 12;
        roundRect(ctx, 30, y, W - 60, 130, 56); ctx.fill(); ctx.stroke();
        const shown = name || 'Your name';
        fitText(ctx, shown, W - 160, 44, 600);
        ctx.fillStyle = name ? '#111' : '#9ca3af'; ctx.textAlign = 'center';
        ctx.fillText(shown, W / 2, y + 80);
        ctx.textAlign = 'left';
    },

    /** APC stripes (green, sky blue, red) with the social icons and the campaign name, then the footer. */
    band(ctx, f, y, onDark) {
        const W = 1080;
        [[APC.green, y + 2], [APC.blue, y + 34], [APC.red, y + 66]].forEach(([colour, sy]) => { ctx.fillStyle = colour; ctx.fillRect(0, sy, W, 22); });
        ctx.fillStyle = onDark ? '#ffffff' : APC.green; ctx.fillRect(400, y - 12, 640, 112);
        const ink = onDark ? APC.green : '#ffffff', chip = onDark ? APC.green : '#ffffff', glyphInk = onDark ? '#ffffff' : APC.green;
        let ix = 428;
        ['f', 'X', 'IG', '♪'].forEach((glyph) => {
            ctx.fillStyle = chip; roundRect(ctx, ix, y + 19, 50, 50, 10); ctx.fill();
            ctx.fillStyle = glyphInk; ctx.textAlign = 'center'; ctx.font = `800 ${glyph.length > 1 ? 22 : 30}px DM Sans, sans-serif`;
            ctx.fillText(glyph, ix + 25, y + 55); ix += 62;
        });
        ctx.textAlign = 'left'; ctx.fillStyle = ink;
        fitText(ctx, f.band || '', 1020 - ix - 6, 34, 800);
        ctx.fillText(f.band || '', ix + 10, y + 56);

        ctx.fillStyle = onDark ? APC.dark : '#f3f4f6'; ctx.fillRect(0, 1290, W, 60);
        if (f.footer) {
            ctx.fillStyle = onDark ? '#ffffff' : '#4b5563'; ctx.font = '600 28px DM Sans, sans-serif'; ctx.textAlign = 'right';
            ctx.fillText(f.footer, W - 50, 1330); ctx.textAlign = 'left';
        }
    },

    async download() {
        this.busy = true;
        try { await downloadCanvas(this.$refs.canvas, `${config.fileSlug || 'campaign'}-dp.png`); } finally { this.busy = false; }
    },

    async share() {
        this.busy = true;
        try {
            const blob = await new Promise((r) => this.$refs.canvas.toBlob(r, 'image/png'));
            const file = new File([blob], `${config.fileSlug || 'campaign'}-dp.png`, { type: 'image/png' });
            if (navigator.canShare?.({ files: [file] })) {
                await navigator.share({ files: [file], text: config.shareText });
            } else {
                await downloadCanvas(this.$refs.canvas, `${config.fileSlug || 'campaign'}-dp.png`);
            }
        } catch { /* share sheet closed */ } finally { this.busy = false; }
    },
});
