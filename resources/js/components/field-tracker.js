// Field work page for approved canvassers. While a shift is running and this
// page is open, the phone's GPS position is recorded and sent in small
// batches. Points wait in the phone's storage if the signal drops, and go up
// when it comes back. Nothing is recorded outside a shift.
const QUEUE_KEY = 'rhye-field-queue';
const MIN_MOVE_M = 15;          // keep a fix if the phone moved this far...
const MAX_GAP_MS = 60_000;      // ...or this long has passed since the last kept fix
const FLUSH_MS = 30_000;
const FLUSH_AT = 10;
// Visits, events and registrations saved without signal wait here (per person) and go up when it returns.
const OUTBOX_KEY = (id) => `rhye-field-outbox-${id}`;
const WARDS_KEY = (lga) => `rhye-wards-${lga}`;

/** Is this a failure to reach the server (no signal), rather than an answer from it? */
const offline = (e) => e instanceof TypeError || !navigator.onLine;

const uuid = () => (crypto.randomUUID ? crypto.randomUUID()
    : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
        const r = (Math.random() * 16) | 0;
        return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
    }));

/** Inside the campaign's own phone app, tracking runs natively and keeps going with the screen off. */
const nativeTracker = () => {
    const cap = window.Capacitor;
    if (!cap?.isNativePlatform?.()) return null;
    return cap.Plugins?.FieldTracker ?? cap.registerPlugin?.('FieldTracker') ?? null;
};

const metres = (a, b) => {
    const R = 6371000, rad = (d) => (d * Math.PI) / 180;
    const dLat = rad(b.latitude - a.latitude), dLng = rad(b.longitude - a.longitude);
    const h = Math.sin(dLat / 2) ** 2 + Math.cos(rad(a.latitude)) * Math.cos(rad(b.latitude)) * Math.sin(dLng / 2) ** 2;
    return 2 * R * Math.asin(Math.sqrt(h));
};

export default (config) => ({
    onShift: config.onShift,
    startedAt: config.startedAt,
    busy: false,
    gps: { status: 'idle', accuracy: null, at: null, message: '' },
    queue: [],
    sent: 0,
    flushing: false,
    lastKept: null,
    lastFix: null,
    watchId: null,
    timer: null,
    wakeLock: null,
    activities: config.activities || [],
    form: { kind: 'door_to_door', households: '', outcome: '', event_id: '', note: '' },
    photo: null,
    errors: {},
    formMessage: '',
    // Registering someone in person (often without a smartphone).
    reg: { name: '', phone: '', gender: '', age_range: '', lga_id: '', ward_id: '', polling_unit_id: '', polling_unit_name: '', has_pvc: null, nin: '', consent: false },
    regWards: [], regUnits: [], regLoading: false, regBusy: false, regErrors: {}, regMessage: '',
    registered: config.registered || [],
    registeredToday: config.registeredToday || 0,
    outbox: [],
    failed: [],
    sending: false,
    signedOut: false,
    // The phone app's own tracker (null in a normal browser).
    native: false,
    app: { running: false, queued: 0, lastSent: 0, lastError: null },

    init() {
        this.native = nativeTracker() !== null;
        try { this.queue = JSON.parse(localStorage.getItem(QUEUE_KEY) || '[]'); } catch { this.queue = []; }
        try {
            const saved = JSON.parse(localStorage.getItem(OUTBOX_KEY(config.userId)) || '{}');
            this.outbox = saved.outbox || [];
            this.failed = saved.failed || [];
        } catch { this.outbox = []; this.failed = []; }
        window.addEventListener('online', () => this.sendOutbox());
        setInterval(() => this.sendOutbox(), FLUSH_MS);
        this.sendOutbox();
        this.cacheWards();
        if (this.native) {
            this.syncApp();
            setInterval(() => document.hidden || this.refreshApp(), 15_000);
        } else if (this.onShift) {
            this.startTracking();
        }
        document.addEventListener('visibilitychange', () => {
            if (this.native) { if (document.visibilityState === 'visible') this.syncApp(); return; }
            if (document.visibilityState === 'visible' && this.onShift) { this.keepAwake(); this.flush(); }
        });
        window.addEventListener('online', () => this.flush());
        // Leaving the page stops the GPS; say so rather than let it look like it is still running.
        window.addEventListener('beforeunload', (e) => {
            if (this.onShift && !this.native) { this.flush(true); e.preventDefault(); e.returnValue = ''; }
        });
    },

    destroy() { this.stopTracking(); },

    get shiftLength() {
        if (!this.startedAt) return '';
        const mins = Math.max(0, Math.floor((Date.now() - new Date(this.startedAt).getTime()) / 60000));
        return mins < 60 ? `${mins} min` : `${Math.floor(mins / 60)} h ${mins % 60} min`;
    },

    async send(url, method, body, isForm = false) {
        const res = await fetch(url, {
            method,
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': config.csrf, ...(isForm ? {} : { 'Content-Type': 'application/json' }) },
            body: isForm ? body : (body ? JSON.stringify(body) : undefined),
            credentials: 'same-origin',
        });
        const data = await res.json().catch(() => ({}));
        return { ok: res.ok, status: res.status, data };
    },

    async start() {
        if (this.busy) return;
        if (this.native) return this.startApp();
        if (!('geolocation' in navigator)) { this.gps = { ...this.gps, status: 'error', message: 'This phone or browser cannot share its location.' }; return; }
        this.busy = true;
        try {
            const { ok, data } = await this.send(config.urls.start, 'POST');
            if (!ok) { this.gps.message = data.message || 'Could not start the shift. Try again.'; return; }
            this.onShift = true;
            this.startedAt = data.shift.started_at;
            this.startTracking();
        } catch { this.gps.message = 'No connection. Check your data and try again.'; }
        finally { this.busy = false; }
    },

    async end() {
        if (this.busy) return;
        this.busy = true;
        await this.flush(true);
        try {
            await this.send(config.urls.end, 'DELETE');
            this.onShift = false;
            this.startedAt = null;
            this.stopTracking();
            if (this.native) await nativeTracker().stop().catch(() => {});
            this.app.running = false;
            this.gps = { status: 'idle', accuracy: null, at: null, message: 'Shift ended. Location sharing is off.' };
        } catch { this.gps.message = 'No connection. Your shift will end when you are back online.'; }
        finally { this.busy = false; }
    },

    /** App: start the shift, get a tracker code for this phone and hand it to the native tracker. */
    async startApp() {
        this.busy = true;
        this.gps.message = '';
        try {
            const { ok, data } = await this.send(config.urls.start, 'POST');
            if (!ok) { this.gps.message = data.message || 'Could not start the shift. Try again.'; return; }
            this.onShift = true;
            this.startedAt = data.shift.started_at;
            await this.linkApp();
        } catch { this.gps.message = 'No connection. Check your data and try again.'; }
        finally { this.busy = false; }
    },

    async linkApp() {
        const { ok, data } = await this.send(config.urls.trackerCode, 'POST');
        if (!ok || !data.code) { this.gps.message = data.message || 'Could not set up tracking on this phone. Try again.'; return; }
        try {
            this.app = { ...this.app, ...(await nativeTracker().start({ url: data.url, code: data.code, interval: 60 })) };
            this.gps = { ...this.gps, status: 'ok', message: '' };
        } catch (e) {
            this.gps = { ...this.gps, status: 'error', message: e?.code === 'DENIED'
                ? 'Location is blocked. Open the phone Settings, find this app, allow Location, then tap Start shift again.'
                : 'Could not start location sharing on this phone.' };
        }
    },

    /** App opened or brought back: make the native tracker match the shift on the server. */
    async syncApp() {
        await this.refreshApp();
        if (this.onShift && !this.app.running && !this.busy) await this.linkApp();
        else if (!this.onShift && this.app.running) { await nativeTracker().stop().catch(() => {}); this.app.running = false; }
    },

    async refreshApp() {
        try { this.app = { ...this.app, ...(await nativeTracker().status()) }; } catch { /* plugin unavailable */ }
    },

    batterySettings() { nativeTracker()?.openBatterySettings?.().catch(() => {}); },

    get appLastSent() {
        if (!this.app.lastSent) return 'not yet';
        const mins = Math.floor((Date.now() - this.app.lastSent) / 60000);
        return mins < 1 ? 'just now' : `${mins} min ago`;
    },

    startTracking() {
        if (this.watchId !== null || !('geolocation' in navigator)) return;
        this.gps = { ...this.gps, status: 'searching', message: 'Finding your location…' };
        this.watchId = navigator.geolocation.watchPosition(
            (pos) => this.onFix(pos),
            (err) => {
                this.gps = { ...this.gps, status: 'error', message: err.code === 1
                    ? 'Location is blocked. Allow location for this site in your browser settings, then reload.'
                    : 'Cannot get a GPS fix right now. Move to an open space.' };
            },
            { enableHighAccuracy: true, maximumAge: 10_000, timeout: 30_000 },
        );
        this.timer = setInterval(() => this.flush(), FLUSH_MS);
        this.keepAwake();
    },

    stopTracking() {
        if (this.watchId !== null) navigator.geolocation.clearWatch(this.watchId);
        this.watchId = null;
        clearInterval(this.timer);
        this.wakeLock?.release?.().catch(() => {});
        this.wakeLock = null;
    },

    async keepAwake() {
        // Phones stop GPS when the screen locks; ask to keep it on during a shift.
        try { if ('wakeLock' in navigator && !this.wakeLock) this.wakeLock = await navigator.wakeLock.request('screen'); } catch { /* not allowed */ }
    },

    onFix(pos) {
        const fix = {
            latitude: Number(pos.coords.latitude.toFixed(6)),
            longitude: Number(pos.coords.longitude.toFixed(6)),
            accuracy: Math.round(pos.coords.accuracy),
            at: pos.timestamp || Date.now(),
        };
        this.lastFix = fix;
        this.gps = { status: 'ok', accuracy: fix.accuracy, at: fix.at, message: '' };
        const keep = !this.lastKept || metres(this.lastKept, fix) >= MIN_MOVE_M || fix.at - this.lastKept.at >= MAX_GAP_MS;
        if (!keep) return;
        this.lastKept = fix;
        this.queue.push({ uuid: uuid(), latitude: fix.latitude, longitude: fix.longitude, accuracy: fix.accuracy, recorded_at: new Date(fix.at).toISOString() });
        this.save();
        if (this.queue.length >= FLUSH_AT) this.flush();
    },

    save() { try { localStorage.setItem(QUEUE_KEY, JSON.stringify(this.queue.slice(-2000))); } catch { /* storage full */ } },

    async flush(beacon = false) {
        if (!this.queue.length || this.flushing) return;
        const batch = this.queue.slice(0, 200);
        if (beacon && navigator.sendBeacon) {
            const blob = new Blob([JSON.stringify({ points: batch, _token: config.csrf })], { type: 'application/json' });
            if (navigator.sendBeacon(config.urls.locations, blob)) { this.queue.splice(0, batch.length); this.save(); }
            return;
        }
        this.flushing = true;
        try {
            const { ok, status } = await this.send(config.urls.locations, 'POST', { points: batch });
            // 200 = stored (or duplicates); 409/422 = the server will never take these, so drop them.
            if (ok || status === 409 || status === 422) { this.queue.splice(0, batch.length); this.sent += batch.length; this.save(); }
        } catch { /* offline: keep the queue */ }
        finally { this.flushing = false; }
    },

    currentPosition() {
        // A fresh fix for an activity; the last tracking fix if it is under two minutes old.
        if (this.lastFix && Date.now() - this.lastFix.at < 120_000) return Promise.resolve(this.lastFix);
        return new Promise((resolve, reject) => navigator.geolocation.getCurrentPosition(
            (p) => resolve({ latitude: p.coords.latitude, longitude: p.coords.longitude, accuracy: Math.round(p.coords.accuracy) }),
            reject, { enableHighAccuracy: true, timeout: 20_000, maximumAge: 30_000 },
        ));
    },

    pickPhoto(e) { this.photo = e.target.files[0] || null; },

    /** The outbox and anything the server turned down, kept on the phone for this person only. */
    saveOutbox() {
        try { localStorage.setItem(OUTBOX_KEY(config.userId), JSON.stringify({ outbox: this.outbox, failed: this.failed })); } catch { /* storage full */ }
    },

    /** Send what was saved without signal, oldest first. Stops at the first sign there is still no signal. */
    async sendOutbox() {
        if (this.sending || !this.outbox.length || !navigator.onLine) return;
        this.sending = true;
        try {
            while (this.outbox.length) {
                const item = this.outbox[0];
                let res;
                try {
                    res = await this.send(item.type === 'register' ? config.urls.register : config.urls.activities, 'POST', item.body);
                } catch { break; } // still no signal
                if (res.status === 419 && !sessionStorage.getItem('field-refreshed')) {
                    // The page was opened from the phone's saved copy and its security token is old: reload it
                    // fresh (nothing is lost, the outbox stays on the phone) and sending carries on.
                    sessionStorage.setItem('field-refreshed', '1');
                    window.location.reload();
                    return;
                }
                if (res.status === 401 || res.status === 419) { this.signedOut = true; break; } // sign in again, then it sends
                sessionStorage.removeItem('field-refreshed');
                this.outbox.shift();
                if (res.ok) {
                    this.done(item, res.data);
                } else {
                    const why = res.data.errors ? Object.values(res.data.errors)[0]?.[0] : res.data.message;
                    this.failed.unshift({ ...item, why: why || 'The server could not save this.' });
                }
                this.saveOutbox();
            }
        } finally { this.sending = false; }
    },

    /** Something reached the server: show it in today's lists. */
    done(item, data) {
        if (item.type === 'register') {
            if (!data.duplicate) { this.registered.unshift(data.member); this.registeredToday++; }
        } else if (data.activity && !this.activities.some((a) => a.uuid === data.activity.uuid)) {
            this.activities.unshift(data.activity);
        }
    },

    dismissFailed(i) { this.failed.splice(i, 1); this.saveOutbox(); },

    keep(type, body, label) {
        this.outbox.push({ id: uuid(), type, body: { ...body, recorded_at: new Date().toISOString() }, label, saved: new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }) });
        this.saveOutbox();
    },

    async logActivity() {
        if (this.busy) return;
        this.busy = true; this.errors = {}; this.formMessage = 'Getting your location…';
        try {
            const at = await this.currentPosition().catch(() => null);
            if (!at) { this.formMessage = 'We could not get your location. Turn on location and try again.'; return; }
            const fields = { uuid: uuid(), recorded_at: new Date().toISOString(), latitude: at.latitude, longitude: at.longitude, ...(at.accuracy != null ? { accuracy: at.accuracy } : {}) };
            Object.entries(this.form).forEach(([k, v]) => { if (v !== '' && v !== null) fields[k] = v; });
            const label = { door_to_door: 'Door-to-door visit', event_check_in: 'Event check-in', report: 'Report' }[this.form.kind] || 'Activity';
            const reset = () => {
                this.form = { ...this.form, households: '', outcome: '', event_id: '', note: '' };
                this.photo = null;
                this.$refs.photo && (this.$refs.photo.value = '');
            };
            const body = new FormData();
            Object.entries(fields).forEach(([k, v]) => body.append(k, v));
            if (this.photo) body.append('photo', this.photo);
            this.formMessage = 'Saving…';
            let res;
            try {
                res = await this.send(config.urls.activities, 'POST', body, true);
            } catch (e) {
                if (!offline(e)) throw e;
                // No signal: keep it on the phone (photos need signal, so it goes without one).
                const hadPhoto = !!this.photo;
                this.keep('activity', fields, label);
                reset();
                this.formMessage = `No signal. Saved on your phone; it will send by itself when you have signal.${hadPhoto ? ' The photo could not be kept.' : ''}`;
                return;
            }
            const { ok, status, data } = res;
            if (status === 422) { this.errors = data.errors || {}; this.formMessage = 'Please check the highlighted answers.'; return; }
            if (!ok) { this.formMessage = data.message || 'Could not save. Try again.'; return; }
            this.activities.unshift(data.activity);
            reset();
            this.formMessage = 'Saved.';
            setTimeout(() => (this.formMessage = ''), 3000);
        } catch { this.formMessage = 'Could not save. Try again.'; }
        finally { this.busy = false; }
    },

    /** Keep every LGA's wards on the phone while there is signal, so registering works without it. */
    async cacheWards() {
        if (!navigator.onLine) return;
        for (const id of config.lgaIds || []) {
            if (localStorage.getItem(WARDS_KEY(id))) continue;
            try { localStorage.setItem(WARDS_KEY(id), JSON.stringify(await this.regGet(config.urls.wards.replace('__ID__', id)))); } catch { return; }
        }
    },

    err(field) { return this.errors[field]?.[0] || ''; },

    regErr(field) { return this.regErrors[field]?.[0] || ''; },

    async regGet(url) {
        const res = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!res.ok) throw new Error('lookup failed');
        return (await res.json()).data || [];
    },

    async regLoadWards() {
        this.reg.ward_id = ''; this.reg.polling_unit_id = ''; this.regWards = []; this.regUnits = [];
        if (!this.reg.lga_id) return;
        this.regLoading = true;
        try {
            this.regWards = await this.regGet(config.urls.wards.replace('__ID__', this.reg.lga_id));
            try { localStorage.setItem(WARDS_KEY(this.reg.lga_id), JSON.stringify(this.regWards)); } catch { /* storage full */ }
        } catch {
            try { this.regWards = JSON.parse(localStorage.getItem(WARDS_KEY(this.reg.lga_id)) || '[]'); } catch { this.regWards = []; }
            if (!this.regWards.length) this.regMessage = 'Could not load the wards. Check your signal and choose the LGA again.';
        }
        finally { this.regLoading = false; }
    },

    async regLoadUnits() {
        this.reg.polling_unit_id = ''; this.regUnits = [];
        if (!this.reg.ward_id) return;
        this.regLoading = true;
        try { this.regUnits = await this.regGet(config.urls.units.replace('__ID__', this.reg.ward_id)); } catch { /* optional: they can type it */ }
        finally { this.regLoading = false; }
    },

    /** The checks the server would make, so a registration saved without signal is very unlikely to bounce later. */
    regCheck() {
        const e = {};
        const digits = String(this.reg.phone).replace(/\D/g, '');
        if (!/\S+\s+\S+/.test(this.reg.name.trim())) e.name = ['Enter their first name and surname.'];
        if (!/^(0[789][01]\d{8}|234[789][01]\d{8})$/.test(digits)) e.phone = ['Enter a Nigerian mobile number, like 0803 000 0000.'];
        if (!this.reg.gender) e.gender = ['Choose their gender.'];
        if (!this.reg.age_range) e.age_range = ['Choose their age range.'];
        if (!this.reg.lga_id) e.lga_id = ['Choose their LGA.'];
        if (this.regWards.length && !this.reg.ward_id) e.ward_id = ['Choose their ward.'];
        if (this.reg.has_pvc === null) e.has_pvc = ['Do they have a PVC?'];
        const nin = String(this.reg.nin || '').replace(/[\s-]+/g, '');
        if (nin && !/^\d{11}$/.test(nin)) e.nin = ['A NIN is 11 digits.'];
        else if (!nin && config.ninRequired) e.nin = ['Enter their NIN: the 11 digits on their NIN slip or ID card.'];
        if (!this.reg.consent) e.consent = ['Read them the notice and tick the box once they agree.'];
        return e;
    },

    async registerMember() {
        if (this.regBusy) return;
        this.regBusy = true; this.regErrors = {}; this.regMessage = 'Getting your location…';
        try {
            const at = await this.currentPosition().catch(() => null);
            if (!at) { this.regMessage = 'We could not get your location. Turn on location and try again.'; return; }
            const body = { ...this.reg, uuid: uuid(), recorded_at: new Date().toISOString(), latitude: at.latitude, longitude: at.longitude };
            const clearPerson = () => (this.reg = { ...this.reg, name: '', phone: '', gender: '', age_range: '', has_pvc: null, nin: '', consent: false });
            this.regMessage = 'Saving…';
            let res;
            try {
                res = await this.send(config.urls.register, 'POST', body);
            } catch (e) {
                if (!offline(e)) throw e;
                const problems = this.regCheck();
                if (Object.keys(problems).length) { this.regErrors = problems; this.regMessage = 'Please check the highlighted answers.'; return; }
                this.keep('register', body, `Registration: ${this.reg.name.trim()}`);
                this.regMessage = `No signal. ${this.reg.name.trim()} is saved on your phone and will be registered by itself when you have signal.`;
                clearPerson();
                this.$refs.regName?.focus();
                return;
            }
            const { ok, status, data } = res;
            if (status === 422) { this.regErrors = data.errors || {}; this.regMessage = 'Please check the highlighted answers.'; return; }
            if (!ok) { this.regMessage = data.message || 'Could not save. Try again.'; return; }
            this.registered.unshift(data.member);
            this.registeredToday++;
            // Keep the area: the next door is usually in the same ward.
            this.reg = { ...this.reg, name: '', phone: '', gender: '', age_range: '', has_pvc: null, nin: '', consent: false };
            this.regMessage = `${data.member.name} is registered: ${data.member.member_number}.`;
            this.$refs.regName?.focus();
        } catch { this.regMessage = 'Could not save. Try again.'; }
        finally { this.regBusy = false; }
    },
});
