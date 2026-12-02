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
     * The portrait flyer (1080×1350, for WhatsApp status), in APC colours: the logos, the "Kaduna State
     * 2027" tab, the statement, the candidates in a ringed circle, the member's own photo in a smaller
     * circle ("I support"), their name ("I will vote") and the social band.
     */
    drawFlyer() {
        const W = 1080, H = 1350;
        const c = this.$refs.canvas, ctx = c.getContext('2d');
        c.width = W; c.height = H;
        const f = config.flyer;
        const m = this.messages[this.choice];
        const font = (weight, size, italic = false) => `${italic ? 'italic ' : ''}${weight} ${size}px DM Sans, sans-serif`;

        ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, W, H);

        // Sweeping APC-colour ribbons behind the circles.
        ctx.lineCap = 'round'; ctx.lineWidth = 40; ctx.globalAlpha = 0.2;
        [[APC.red, 560], [APC.green, 650], [APC.blue, 740], [APC.green, 830]].forEach(([colour, x]) => {
            ctx.strokeStyle = colour;
            ctx.beginPath(); ctx.moveTo(x, 250); ctx.quadraticCurveTo(x - 200, 700, x - 20, 1130); ctx.stroke();
        });
        ctx.globalAlpha = 1;

        // Logos, top left: the campaign logo, then the partner logo (APC).
        let lx = 50;
        this.logos.forEach((img, i) => {
            const h = i === 0 ? 170 : 125;
            const w = h * img.width / img.height;
            ctx.drawImage(img, lx, i === 0 ? 40 : 62, w, h);
            lx += w + 28;
        });

        // Tab, top right.
        if (f.tab?.length) {
            const tx = 770, tw = 262, th = 250;
            ctx.fillStyle = APC.dark;
            ctx.beginPath(); ctx.moveTo(tx, 0); ctx.lineTo(tx + tw, 0); ctx.lineTo(tx + tw, th - 40);
            ctx.arcTo(tx + tw, th, tx + tw - 40, th, 40); ctx.lineTo(tx + 40, th); ctx.arcTo(tx, th, tx, th - 40, 40); ctx.closePath(); ctx.fill();
            ctx.fillStyle = '#fff'; ctx.textAlign = 'center';
            ctx.font = font(700, 34); ctx.fillText(f.tab[0], tx + tw / 2, 92);
            if (f.tab[1]) { ctx.font = font(800, 100); ctx.fillText(f.tab[1], tx + tw / 2, 205); }
            ctx.textAlign = 'left';
        }

        // The statement, left: as large as fits.
        const text = m.flyer || `${m.kicker} ${m.headline}`;
        let size = 56, lines;
        do {
            ctx.font = font(800, size, true);
            lines = wrap(ctx, text, 420);
            size -= 2;
        } while (lines.length * size * 1.18 > 450 && size > 30);
        const lh = (size + 2) * 1.18;
        ctx.fillStyle = APC.dark;
        lines.forEach((line, i) => ctx.fillText(line, 55, 290 + lh * 0.8 + i * lh));

        // The candidates in a ringed circle, with their names on a pill below.
        const cx = 770, cy = 575, r = 232;
        ctx.strokeStyle = APC.dark; ctx.lineWidth = 16;
        ctx.beginPath(); ctx.arc(cx, cy, r + 34, Math.PI * 0.98, Math.PI * 1.98); ctx.stroke();
        ctx.beginPath(); ctx.arc(cx, cy, r + 34, Math.PI * 0.04, Math.PI * 0.32); ctx.stroke();
        ctx.save(); ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2); ctx.clip();
        this.pictures(ctx, this.placeholders, cx - r, cy - r, r * 2, r * 2);
        ctx.restore();
        ctx.strokeStyle = APC.green; ctx.lineWidth = 9;
        ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2); ctx.stroke();
        ctx.fillStyle = APC.green; roundRect(ctx, 570, 800, 400, 52, 26); ctx.fill();
        ctx.fillStyle = '#fff'; ctx.textAlign = 'center'; ctx.font = font(800, 24);
        ctx.fillText(f.pill || 'TINUBU  •  UBA SANI', 770, 835); ctx.textAlign = 'left';

        // The member's own photo, bottom left ("I support").
        const px = 250, py = 965, pr = 172;
        ctx.fillStyle = '#fff'; ctx.beginPath(); ctx.arc(px, py, pr + 12, 0, Math.PI * 2); ctx.fill();
        ctx.save(); ctx.beginPath(); ctx.arc(px, py, pr, 0, Math.PI * 2); ctx.clip();
        if (this.photo) {
            this.pictures(ctx, [this.photo], px - pr, py - pr, pr * 2, pr * 2);
        } else {
            ctx.fillStyle = '#e8f3ec'; ctx.fillRect(px - pr, py - pr, pr * 2, pr * 2);
            ctx.fillStyle = '#bfdcc9';
            ctx.beginPath(); ctx.arc(px, py - 60, 62, 0, Math.PI * 2); ctx.fill();
            ctx.beginPath(); ctx.ellipse(px, py + 150, 130, 110, 0, Math.PI, 0); ctx.fill();
            ctx.fillStyle = APC.dark; ctx.textAlign = 'center'; ctx.font = font(700, 28);
            ctx.fillText('Your photo here', px, py + 45); ctx.textAlign = 'left';
        }
        ctx.restore();
        ctx.strokeStyle = APC.green; ctx.lineWidth = 9;
        ctx.beginPath(); ctx.arc(px, py, pr, 0, Math.PI * 2); ctx.stroke();
        ctx.fillStyle = APC.blue; roundRect(ctx, px - 70, py - pr - 22, 140, 44, 22); ctx.fill();
        ctx.fillStyle = '#fff'; ctx.textAlign = 'center'; ctx.font = font(800, 22);
        ctx.fillText('I SUPPORT', px, py - pr + 8); ctx.textAlign = 'left';

        // Name ("I will vote"), right of the photo.
        ctx.fillStyle = APC.green; ctx.font = font(800, 24);
        if ('letterSpacing' in ctx) ctx.letterSpacing = '1px';
        ctx.fillText('I WILL VOTE', 452, 905);
        if ('letterSpacing' in ctx) ctx.letterSpacing = '0px';
        ctx.fillStyle = '#fff'; ctx.strokeStyle = APC.dark; ctx.lineWidth = 10;
        roundRect(ctx, 446, 924, 590, 128, 64); ctx.fill(); ctx.stroke();
        const name = this.name.trim();
        const shown = name || 'Your name';
        fitText(ctx, shown, 540, 46, 800);
        ctx.fillStyle = name ? '#111' : '#6b7280'; ctx.textAlign = 'center';
        ctx.fillText(shown, 741, 1004); ctx.textAlign = 'left';

        // APC stripes with the social icons and the campaign name.
        [[APC.blue, 1175], [APC.green, 1207], [APC.red, 1239]].forEach(([colour, y]) => { ctx.fillStyle = colour; ctx.fillRect(0, y, W, 20); });
        ctx.fillStyle = APC.green; ctx.fillRect(431, 1160, 649, 109);
        let ix = 456;
        ['f', 'X', 'IG', '♪'].forEach((glyph) => {
            ctx.fillStyle = '#fff'; roundRect(ctx, ix, 1192, 46, 46, 9); ctx.fill();
            ctx.fillStyle = APC.green; ctx.textAlign = 'center'; ctx.font = font(800, glyph.length > 1 ? 20 : 26);
            ctx.fillText(glyph, ix + 23, 1224); ix += 56;
        });
        ctx.textAlign = 'left'; ctx.fillStyle = '#fff';
        fitText(ctx, f.band || '', 1060 - ix - 10, 32, 800);
        ctx.fillText(f.band || '', ix + 14, 1226);

        // Footer.
        ctx.fillStyle = '#eef1ef'; ctx.fillRect(0, 1281, W, 69);
        if (f.footer) {
            ctx.fillStyle = '#4b5563'; ctx.font = font(700, 28); ctx.textAlign = 'right';
            ctx.fillText(f.footer, W - 45, 1326); ctx.textAlign = 'left';
        }
    },

    /** Pictures covering the box side by side (the candidates), faces kept near the top. */
    pictures(ctx, pics, x, y, w, h) {
        if (!pics.length) { ctx.fillStyle = '#e8f3ec'; ctx.fillRect(x, y, w, h); return; }
        const colW = w / pics.length;
        pics.forEach((img, i) => {
            const s = Math.max(colW / img.width, h / img.height);
            const iw = img.width * s, ih = img.height * s, left = x + i * colW;
            ctx.save(); ctx.beginPath(); ctx.rect(left, y, colW, h); ctx.clip();
            ctx.drawImage(img, left + (colW - iw) / 2, pics.length > 1 ? y : y + (h - ih) / 2, iw, ih);
            ctx.restore();
        });
        if (pics.length > 1) { ctx.fillStyle = APC.blue; ctx.fillRect(x + colW - 3, y, 6, h); }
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
