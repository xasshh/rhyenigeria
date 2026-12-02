// "Make your campaign DP": everything happens on this canvas in the browser.
// The chosen photo is never uploaded.
import { downloadCanvas, fitText, loadImage, roundRect, wrap } from './canvas-utils';

const SIZE = 1080;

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
     * The portrait flyer: logos top left, a green tab top right, the statement in green on the left,
     * the photo in a ringed circle on the right, the name in a rounded box and a striped social band.
     */
    drawFlyer() {
        const W = 1080, H = 1350, GREEN = '#0b6b34', DARK = '#064d24';
        const c = this.$refs.canvas, ctx = c.getContext('2d');
        c.width = W; c.height = H;
        const f = config.flyer;

        ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, W, H);

        // Soft campaign-colour sweeps behind the photo.
        ctx.lineCap = 'round';
        [['rgba(242,183,5,0.22)', 60, 300], ['rgba(16,150,72,0.16)', 46, 360], ['rgba(225,29,72,0.10)', 34, 420]].forEach(([colour, width, r], i) => {
            ctx.strokeStyle = colour; ctx.lineWidth = width;
            ctx.beginPath(); ctx.arc(W + 40, 300 + i * 40, r + 260, Math.PI * 0.62, Math.PI * 1.08); ctx.stroke();
            ctx.beginPath(); ctx.arc(W + 120, 1150 - i * 30, r + 120, Math.PI * 0.95, Math.PI * 1.35); ctx.stroke();
        });

        // Logos, top left (no plate: the page is white).
        let lx = 60;
        this.logos.forEach((img, i) => {
            const h = i === 0 ? 190 : 130;
            const w = h * img.width / img.height;
            ctx.drawImage(img, lx, i === 0 ? 40 : 70, w, h);
            lx += w + 24;
        });

        // Green tab, top right.
        if (f.tab?.length) {
            const tx = 740, tw = 290, th = 230;
            ctx.fillStyle = GREEN;
            ctx.beginPath(); ctx.moveTo(tx, 0); ctx.lineTo(tx + tw, 0); ctx.lineTo(tx + tw, th - 60);
            ctx.arcTo(tx + tw, th, tx + tw - 60, th, 60); ctx.lineTo(tx + 60, th); ctx.arcTo(tx, th, tx, th - 60, 60); ctx.closePath(); ctx.fill();
            ctx.fillStyle = '#fff'; ctx.textAlign = 'center';
            ctx.font = '700 38px DM Sans, sans-serif'; ctx.fillText(f.tab[0], tx + tw / 2, 92);
            if (f.tab[1]) { ctx.font = '800 84px DM Sans, sans-serif'; ctx.fillText(f.tab[1], tx + tw / 2, 182); }
            ctx.textAlign = 'left';
        }

        // The photo (or the candidates' pictures) in a ringed circle.
        const cx = 790, cy = 650, r = 280;
        ctx.strokeStyle = DARK; ctx.lineWidth = 26;
        ctx.beginPath(); ctx.arc(cx + 14, cy - 10, r + 18, Math.PI * 1.15, Math.PI * 2.35); ctx.stroke();
        ctx.save();
        ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2); ctx.clip();
        ctx.fillStyle = '#e7f3ec'; ctx.fillRect(cx - r, cy - r, r * 2, r * 2);
        const pics = this.photo ? [this.photo] : this.placeholders;
        const colW = (r * 2) / Math.max(1, pics.length);
        pics.forEach((img, i) => {
            const s = Math.max(colW / img.width, (r * 2) / img.height);
            const w = img.width * s, h = img.height * s, left = cx - r + i * colW;
            ctx.save(); ctx.beginPath(); ctx.rect(left, cy - r, colW, r * 2); ctx.clip();
            ctx.drawImage(img, left + (colW - w) / 2, this.photo ? cy - h / 2 : cy - r, w, h);
            ctx.restore();
        });
        if (pics.length > 1) { ctx.fillStyle = '#f2b705'; ctx.fillRect(cx - 3, cy - r, 6, r * 2); }
        ctx.restore();
        ctx.strokeStyle = GREEN; ctx.lineWidth = 8;
        ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2); ctx.stroke();

        // The statement, left.
        const m = this.messages[this.choice];
        const text = m.flyer || `${m.kicker} ${m.headline}`;
        let size = 54;
        let lines;
        do {
            ctx.font = `italic 600 ${size}px DM Sans, sans-serif`;
            lines = wrap(ctx, text, 375);
            size -= 2;
        } while (lines.length * size * 1.22 > 520 && size > 30);
        ctx.fillStyle = GREEN;
        const lh = (size + 2) * 1.22;
        let ty = cy - (lines.length * lh) / 2 + lh * 0.8;
        lines.forEach((line) => { ctx.fillText(line, 56, ty); ty += lh; });

        // Name box.
        ctx.fillStyle = '#fff'; ctx.strokeStyle = DARK; ctx.lineWidth = 12;
        roundRect(ctx, 30, 1000, W - 60, 130, 56); ctx.fill(); ctx.stroke();
        const name = this.name.trim() || 'Your name';
        fitText(ctx, name, W - 160, 44, 600);
        ctx.fillStyle = this.name.trim() ? '#111' : '#9ca3af'; ctx.textAlign = 'center';
        ctx.fillText(name, W / 2, 1080);
        ctx.textAlign = 'left';

        // Striped band with the social icons and campaign name.
        [['#f2b705', 1182], ['#109648', 1214], ['#e11d48', 1246]].forEach(([colour, y]) => { ctx.fillStyle = colour; ctx.fillRect(0, y, W, 22); });
        ctx.fillStyle = '#119548'; ctx.fillRect(400, 1168, 640, 112);
        let ix = 428;
        ['f', 'X', 'IG', '♪'].forEach((glyph) => {
            ctx.fillStyle = '#fff'; roundRect(ctx, ix, 1199, 50, 50, 10); ctx.fill();
            ctx.fillStyle = '#119548'; ctx.textAlign = 'center'; ctx.font = `800 ${glyph.length > 1 ? 22 : 30}px DM Sans, sans-serif`;
            ctx.fillText(glyph, ix + 25, 1235); ix += 62;
        });
        ctx.textAlign = 'left'; ctx.fillStyle = '#fff';
        fitText(ctx, f.band || '', 1020 - ix - 6, 34, 800);
        ctx.fillText(f.band || '', ix + 10, 1236);

        // Footer.
        ctx.fillStyle = '#f3f4f6'; ctx.fillRect(0, 1290, W, 60);
        if (f.footer) {
            ctx.fillStyle = '#4b5563'; ctx.font = '600 28px DM Sans, sans-serif'; ctx.textAlign = 'right';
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
