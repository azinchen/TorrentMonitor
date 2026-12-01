// TorrentMonitor web interface. A single page; data comes from the server via POST /ui/<action> requests.
// Uses Alpine.js (assets/vendor/alpine.min.js); the markup is in src/Web/page.html.

const QUALITY = { sd: 'SD', 720: '720p', 1080: '1080p' };
const PAGES = [
    { id: 'topics', title: 'Торренты' },
    { id: 'users', title: 'Пользователи' },
    { id: 'trackers', title: 'Трекеры' },
    { id: 'settings', title: 'Настройки' },
    { id: 'status', title: 'Состояние' },
    { id: 'log', title: 'Журнал' },
];

document.addEventListener('alpine:init', () => {
    Alpine.data('app', () => ({
        // ---- state
        loading: true,          // first load
        busy: '',               // the action currently running (to disable buttons)
        fatal: '',              // the server cannot work (corrupted data, etc.)
        restore: null,          // the damaged data file that can be brought back from a copy: { file, time, copies }
        restoreCopy: '',        // which copy of it is chosen ('' - the newest)
        dataCopies: [],         // the copies of the data files, for the page «Состояние»: { file, copy, time, timeUtc, topics }
        csrf: '',
        mode: 'app',            // setup | login | app
        page: 'topics',
        pages: PAGES,
        theme: localStorage.getItem('tm-theme') || 'auto',
        advanced: localStorage.getItem('tm-advanced') === '1',  // settings: show the ones that rarely need changing
        sort: ['new', 'old', 'az', 'za', 'client', 'added', 'tracker', 'errors'].includes(localStorage.getItem('tm-sort')) ? localStorage.getItem('tm-sort') : 'new',   // order of the topics list
        pageSize: ['50', '100', '200', 'all'].includes(localStorage.getItem('tm-page-size')) ? localStorage.getItem('tm-page-size') : '50',   // topics on one page
        pageNo: 0,              // page of the topics list being shown, from 0
        journalKind: '',        // kind of events the journal shows ('' - all)
        compact: localStorage.getItem('tm-compact') === '1',   // topics list: one line per topic
        expanded: null,         // topic shown in full while the list is compact
        toasts: [],

        // data from the server
        topics: [], users: [], trackers: [], settings: {}, warnings: [], categories: [], sonarrTitles: [], clients: [], clientTypes: [], notifiers: [], services: [], timezones: [],
        status: { version: '', lastRun: '', running: false, client: null, update: null, authRequired: true, wiki: '' },

        // forms
        login: { password: '', remember: true },
        setup: { password: '', password2: '', noPassword: false, serverAddress: '', torrentClient: '', torrentAddress: '', torrentLogin: '', torrentPassword: '', pathToDownload: '' },
        filter: { text: '', tracker: '', state: '' },
        topicForm: null,        // topic being added or edited
        deleteForm: null,       // topic deletion confirmation
        userForm: { tracker: '', name: '' },
        openTracker: '',        // tracker expanded for editing
        trackerForm: {},
        settingsForm: {},
        passwordForm: { current: '', password: '', password2: '' },
        apiKey: '',
        health: null,
        clientStatus: {},       // what each torrent client says about the torrents of its topics: client id => { supported, answered, error, client, time, timeUtc, torrents }
        openClient: null,       // the torrent client being edited (its id; 0 - a new one; null - none)
        clientForm: {},
        openNotifier: null,     // the notifier being edited (its id; 0 - a new one; null - none)
        notifierForm: {},
        logLines: [],           // the log: [time on the server's clock, kind, text with marks of private values], the oldest first
        logOffset: 0,           // seconds the server's clock is ahead of UTC
        logCut: false,          // the oldest detailed lines are left out
        logDetailed: false,     // detailed lines of check runs are among the events
        logKnown: [],           // private values that lines written before the marks existed may name: [kind, value]
        logSearch: '',          // text the shown lines must contain
        hidePrivate: localStorage.getItem('tm-hide-private') === '1',   // the log is shown with private values replaced
        logTimer: null,
        autoTimer: null,
        logStamp: '',           // the state of the log the page has: the server answers "unchanged" to it
        logAuto: localStorage.getItem('tm-log-auto') !== '0',   // the open page of the log follows what is written

        // ---- startup
        async init() {
            this.applyTheme();
            // another search, filter, order or page size: the list starts from its first page again
            for (const what of ['filter.text', 'filter.tracker', 'filter.state', 'sort', 'pageSize'])
                this.$watch(what, () => { this.pageNo = 0; });
            this.$watch('sort', value => localStorage.setItem('tm-sort', value));
            this.$watch('pageSize', value => localStorage.setItem('tm-page-size', value));
            const fromHash = location.hash.slice(1);
            if (PAGES.some(p => p.id === fromHash)) this.page = fromHash;
            window.addEventListener('hashchange', () => {
                const id = location.hash.slice(1);
                if (PAGES.some(p => p.id === id)) this.open(id);
            });
            const data = await this.call('boot', {}, { silent: true });
            this.loading = false;
            if (!data) return;
            this.csrf = data.csrf;
            if (data.setup) {
                this.mode = 'setup';
                this.setup.serverAddress = data.suggestedAddress;
            } else if (!data.in) {
                this.mode = 'login';
            } else {
                this.enter(data);
            }
        },

        enter(data) {
            this.mode = 'app';
            this.apply(data);
            this.open(this.page);
            if (this.status.running) this.watchRun();
            //the open page of the log asks for news; a check that is running is followed by watchRun
            if (!this.autoTimer) this.autoTimer = setInterval(() => {
                if (this.mode === 'app' && this.page === 'log' && this.logAuto && !document.hidden && !this.logTimer) this.loadLog();
            }, 3000);
        },

        // distributes the server response into fields
        apply(data) {
            for (const key of ['topics', 'users', 'trackers', 'warnings', 'categories', 'sonarrTitles', 'clients', 'clientTypes', 'notifiers', 'services', 'timezones', 'status']) {
                if (data[key] !== undefined) this[key] = data[key];
            }
            if (data.settings !== undefined) {
                this.settings = data.settings;
                this.settingsForm = this.editableSettings(data.settings);
            }
            if (this.openTracker) {
                const tracker = this.trackers.find(t => t.name === this.openTracker);
                if (tracker) this.trackerForm = this.editableTracker(tracker);
            }
        },

        // how a copy of a data file is named for the user
        copyTitle(c) { return this.local(c.timeUtc || '', c.time) + (c.topics !== null && c.topics !== undefined ? ' · тем: ' + c.topics : '') + (c.copy === 'bak' ? ' · перед последним сохранением' : ''); },
        // brings a damaged data file back from a copy the program keeps, then starts the page again
        async restoreData() {
            const chosen = (this.restore.copies || []).find(c => c.copy === this.restoreCopy) || (this.restore.copies || [])[0] || this.restore;
            if (!confirm('Вернуть ' + this.restore.file + ' из копии от ' + this.local('', chosen.time) + '? Изменения, сделанные после неё, будут потеряны. Повреждённый файл сохранится как ' + this.restore.file + '.broken.')) return;
            const response = await fetch('ui/data.restore', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ copy: chosen.copy || '' }), credentials: 'same-origin' });
            let data = null;
            try { data = await response.json(); } catch (e) { /* not JSON */ }
            if (data && data.ok) location.reload();
            else this.fatal = (data && data.message ? data.message + ' ' : '') + this.fatal;
        },
        async loadDataCopies() {
            const data = await this.call('data.copies', {}, { silent: true });
            if (data) this.dataCopies = data.copies || [];
        },
        // brings a healthy data file back to what it was: a mistake noticed later
        async restoreCopyOf(c) {
            if (!confirm('Вернуть ' + c.file + ' к состоянию на ' + this.local(c.timeUtc, c.time) + '? Всё, что изменено после, будет потеряно. Нынешний файл сохранится как ' + c.file + '.replaced.')) return;
            const data = await this.call('data.restore', { file: c.file, copy: c.copy });
            if (data) setTimeout(() => location.reload(), 1200);
        },

        // ---- server requests
        async call(action, body = {}, options = {}) {
            if (!options.silent) this.busy = action;
            try {
                const response = await fetch('ui/' + action, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.csrf },
                    body: JSON.stringify(body),
                    credentials: 'same-origin',
                });
                let data = null;
                try { data = await response.json(); } catch (e) { /* not JSON: server error */ }
                if (response.status === 401) { this.mode = 'login'; return null; }
                if (response.status === 503 && data) { this.fatal = data.message; this.restore = data.restore || null; return null; }
                //the page cannot start without its first answer: said in full, not in a passing note
                if (action === 'boot' && (!data || !data.ok)) { this.fatal = data && data.message ? data.message : 'Сервер ответил ошибкой (' + response.status + '). Подробности — в журнале ошибок PHP.'; return null; }
                if (!data) { this.toast('Сервер ответил ошибкой (' + response.status + ').', true); return null; }
                if (!data.ok) { this.toast(data.message, true); return null; }
                if (data.message && !options.quiet) this.toast(data.message);
                return data;
            } catch (e) {
                this.toast('Нет связи с сервером.', true);
                return null;
            } finally {
                if (!options.silent) this.busy = '';
            }
        },

        // an action after which the server returns fresh data
        async act(action, body = {}, options = {}) {
            const data = await this.call(action, body, options);
            if (data) this.apply(data);
            return data;
        },

        toast(text, error = false) {
            const item = { id: Date.now() + Math.random(), text, error };
            this.toasts.push(item);
            setTimeout(() => { this.toasts = this.toasts.filter(t => t.id !== item.id); }, error ? 8000 : 4000);
        },

        // ---- appearance and navigation
        applyTheme() {
            const dark = this.theme === 'dark' || (this.theme === 'auto' && matchMedia('(prefers-color-scheme: dark)').matches);
            document.documentElement.dataset.theme = dark ? 'dark' : 'light';
        },
        nextTheme() {
            this.theme = { auto: 'light', light: 'dark', dark: 'auto' }[this.theme];
            localStorage.setItem('tm-theme', this.theme);
            this.applyTheme();
        },
        saveAdvanced() { localStorage.setItem('tm-advanced', this.advanced ? '1' : '0'); },
        saveCompact() { localStorage.setItem('tm-compact', this.compact ? '1' : '0'); this.expanded = null; },
        themeTitle() { return { auto: 'Тема: как в системе', light: 'Тема: светлая', dark: 'Тема: тёмная' }[this.theme]; },

        open(id) {
            this.page = id;
            if (location.hash.slice(1) !== id) history.replaceState(null, '', '#' + id);
            if (id === 'status' && !this.health) this.checkHealth();
            if (id === 'status') this.loadDataCopies();
            if (id === 'log') this.loadLog(true);
            if (id === 'topics') this.loadClientStatus();
        },
        badge(id) {
            if (id === 'status') return this.status.update ? 1 : 0;
            if (id === 'users') return this.users.reduce((n, u) => n + u.found.length, 0);
            if (id === 'trackers') return this.trackers.filter(t => t.needsAccount && !t.ready && this.topics.some(x => x.tracker === t.name)).length;
            return 0;
        },

        // ---- login and initial setup
        async doLogin() {
            const data = await this.call('login', this.login);
            this.login.password = '';
            if (data) this.enter(data);
        },
        async doLogout() {
            await this.call('logout');
            location.reload();
        },
        async doSetup() {
            if (!this.setup.noPassword && this.setup.password !== this.setup.password2) {
                this.toast('Пароли не совпадают.', true);
                return;
            }
            const data = await this.call('setup', this.setup);
            if (data) {
                this.enter(data);
                this.toast('Готово. Теперь укажите учётные данные трекеров.');
                this.open('trackers');
            }
        },

        // ---- topics
        // the topics that pass the search and the filters, in the chosen order
        get foundTopics() {
            const text = this.filter.text.trim().toLowerCase();
            const when = t => t.updatedAtUtc || t.addedAtUtc || t.updatedAt || t.addedAt || '';
            const byName = (a, b) => (a.name || '').localeCompare(b.name || '', 'ru', { numeric: true, sensitivity: 'base' }) || a.id - b.id;
            const order = {
                new: (a, b) => when(b).localeCompare(when(a)) || b.id - a.id,
                old: (a, b) => when(a).localeCompare(when(b)) || a.id - b.id,
                az: byName,
                za: (a, b) => byName(b, a),
                //what the torrent client is doing: downloading first (the nearest to the end first), seeding last;
                //without an answer of the client it is the order of the newest first
                client: (a, b) => this.clientRank(a) - this.clientRank(b) || when(b).localeCompare(when(a)) || b.id - a.id,
                added: (a, b) => (b.addedAtUtc || b.addedAt || '').localeCompare(a.addedAtUtc || a.addedAt || '') || b.id - a.id,
                tracker: (a, b) => a.tracker.localeCompare(b.tracker) || byName(a, b),
                //what needs attention first: errors, then what is not being checked
                errors: (a, b) => this.troubleRank(a) - this.troubleRank(b) || when(b).localeCompare(when(a)) || b.id - a.id,
            }[this.sort];
            return this.topics
                .filter(t => !this.filter.tracker || t.tracker === this.filter.tracker)
                .filter(t => !text || (t.name + ' ' + t.tracker + ' ' + t.category).toLowerCase().includes(text))
                .filter(t => {
                    switch (this.filter.state) {
                        case 'error': return t.error;
                        case 'paused': return t.paused;
                        case 'stopped': return t.stopped;
                        default: return true;
                    }
                })
                .sort(order);
        },
        // ---- what the torrent client says about the torrents
        // asked once when the page of topics is opened: a client that is down must not hold the list back
        async loadClientStatus() {
            //every client is asked in a request of its own, all at once: one that is down does not hold back the others
            await Promise.all(this.clients.filter(c => c.statuses && c.topics).map(async c => {
                const data = await this.call('client.status', { id: c.id }, { silent: true });
                if (data) this.clientStatus = { ...this.clientStatus, [c.id]: { ...data, torrents: data.torrents || {} } };
            }));
        },
        // the answer of the client a topic is passed to
        answerFor(topic) { return topic.clientId !== null ? this.clientStatus[topic.clientId] : null; },
        clientOf(topic) { const a = this.answerFor(topic); return a && a.answered ? a.torrents[topic.id] : null; },
        // the clients that were asked and did not answer: said once each, above the list
        get clientsDown() { return Object.values(this.clientStatus).filter(a => a.supported && !a.answered); },
        get clientsAnswered() { return Object.values(this.clientStatus).some(a => a.answered); },
        get defaultClient() { return this.clients.find(c => c.default) || null; },
        get defaultNotifier() { return this.notifiers.find(n => n.default) || null; },
        // the tag of a topic: { text, kind, title } or null when there is nothing to say
        clientTag(topic) {
            const s = this.clientOf(topic);
            if (!s) return null;
            const percent = s.progress >= 100 ? '' : ' ' + Math.floor(s.progress) + ' %';
            const answer = this.answerFor(topic);
            const asOf = 'по ответу «' + answer.client + '» на ' + this.local(answer.timeUtc, answer.time);
            const details = [s.size ? this.bytes(s.size) : '', s.speed ? this.bytes(s.speed) + '/с' : '', s.ratio ? 'рейтинг ' + s.ratio : '', s.message || '', asOf].filter(Boolean).join(' · ');
            //short - what the compact list shows: a sign and the percent, in a column of one width
            const short = (sign, done) => sign + (s.progress >= 100 && done ? '' : ' ' + Math.floor(s.progress || 0) + ' %');
            const tag = (text, shortText, kind, more) => ({ text, short: shortText, kind, title: text + ' · ' + (more || details) });
            switch (s.state) {
                case 'downloading': return tag('загружается' + percent, short('↓'), 'good');
                case 'seeding': return tag('раздаётся', short('↑', true), 'good');
                case 'stopped': return tag('остановлен' + percent, short('■', true), '');
                case 'queued': return tag('в очереди' + percent, short('…'), '');
                case 'checking': return tag('проверка' + percent, short('⟳'), '');
                case 'error': return tag('ошибка в клиенте', '! клиент', 'bad');
                case 'missing': return tag('нет в клиенте', '✕ нет', 'warn', 'Тема была передана в «' + answer.client + '», но такой раздачи там больше нет · ' + asOf);
                default: return null;
            }
        },
        clientRank(topic) {
            const s = this.clientOf(topic);
            if (!s) return 9;
            const rank = { error: 0, downloading: 1, checking: 2, queued: 3, stopped: 4, missing: 5, seeding: 6 }[s.state];
            //of those that download, the nearest to the end first
            return (rank === undefined ? 8 : rank) + (s.state === 'downloading' ? (100 - (s.progress || 0)) / 1000 : 0);
        },
        troubleRank(topic) {
            if (!topic.supported || topic.error) return 0;
            const s = this.clientOf(topic);
            if (s && (s.state === 'error' || s.state === 'missing')) return 1;
            if (topic.waiting) return 2;
            if (topic.stopped) return 3;
            return topic.paused ? 4 : 5;
        },
        bytes(n) {
            const units = ['Б', 'КБ', 'МБ', 'ГБ', 'ТБ'];
            let i = 0;
            while (n >= 1024 && i < units.length - 1) { n /= 1024; i++; }
            return (i ? n.toFixed(n < 10 ? 1 : 0) : n) + ' ' + units[i];
        },

        // how many topics one page holds (0 - all of them) and how many pages there are
        get perPage() { return this.pageSize === 'all' ? 0 : Number(this.pageSize); },
        get pageCount() { return this.perPage ? Math.max(1, Math.ceil(this.foundTopics.length / this.perPage)) : 1; },
        // the page being shown: a list that got shorter may no longer have the page that was open
        get currentPage() { return Math.min(this.pageNo, this.pageCount - 1); },
        // only the topics of the current page are drawn
        get shownTopics() {
            if (!this.perPage) return this.foundTopics;
            return this.foundTopics.slice(this.currentPage * this.perPage, (this.currentPage + 1) * this.perPage);
        },
        // "1–50 из 1 234"
        get pageText() {
            const total = this.foundTopics.length;
            const from = this.currentPage * this.perPage + 1;
            return from + '–' + Math.min(total, from + this.perPage - 1) + ' из ' + total.toLocaleString('ru');
        },
        turnPage(step) {
            this.pageNo = Math.max(0, Math.min(this.pageCount - 1, this.currentPage + step));
            document.querySelector('section .filters')?.scrollIntoView({ block: 'nearest' });
        },
        get usedTrackers() { return [...new Set(this.topics.map(t => t.tracker))].sort(); },
        get topicTrackers() { return this.trackers.filter(t => t.kind === 'topic'); },
        get seriesTrackers() { return this.trackers.filter(t => t.kind === 'series'); },
        get userTrackers() { return this.trackers.filter(t => t.watchesUsers); },
        quality(q) { return QUALITY[q] || q; },
        topicWarnings(topic) { return this.warnings.filter(w => w.topic === topic.id); },

        newTopic(kind) {
            this.topicForm = {
                id: 0, kind, url: '', tracker: this.seriesTrackers.length ? this.seriesTrackers[0].name : '', name: '', quality: 'sd',
                autoRename: true, path: '', category: '', script: '', stopAfterDays: '', paused: false, reset: false, more: false,
                sonarrTitle: '', sonarrSeasons: '', notifier: '', client: '', wasClientId: null, inClient: false, moveRemove: false, moveDeleteData: false,
            };
        },
        editTopic(topic) {
            this.topicForm = {
                id: topic.id, kind: topic.kind === 'series' ? 'series' : 'topic', url: topic.url, tracker: topic.tracker, name: topic.name,
                quality: topic.quality, autoRename: topic.autoRename, path: topic.path, category: topic.category, script: topic.script,
                stopAfterDays: topic.stopAfterDays === null ? '' : topic.stopAfterDays, paused: topic.paused, reset: false,
                sonarrTitle: topic.sonarrTitle || '', sonarrSeasons: (topic.sonarrSeasons || []).join(', '),
                //'' - the default client; wasClientId - the client the topic is passed to now
                client: topic.client === null ? '' : String(topic.client), wasClientId: topic.clientId, inClient: topic.inClient,
                moveRemove: false, moveDeleteData: this.settings.deleteFilesOnRemove === '1',
                //'' - the default notifier, 'none' - nobody is told
                notifier: topic.notifier === null ? '' : (topic.notifier === 0 ? 'none' : String(topic.notifier)),
                more: !!(topic.path || topic.category || topic.script || topic.stopAfterDays !== null || topic.sonarrTitle || topic.client !== null || topic.notifier !== null),
            };
        },
        // the client the topic in the form would be passed to
        get topicClient() {
            if (!this.topicForm) return null;
            return this.topicForm.client === '' ? this.defaultClient : (this.clients.find(c => String(c.id) === this.topicForm.client) || null);
        },
        // the form sends a topic that is in one client to another one
        get topicMoves() {
            const f = this.topicForm;
            return !!(f && f.id && f.inClient && f.wasClientId !== null && this.topicClient && this.topicClient.id !== f.wasClientId);
        },
        async saveTopic() {
            const data = await this.act(this.topicForm.id ? 'topic.save' : 'topic.add', this.topicForm);
            if (data) this.topicForm = null;
        },
        togglePause(topic) { this.act('topic.pause', { id: topic.id, paused: !topic.paused }); },
        async checkTopic(topic) {
            const data = await this.call('topic.check', { id: topic.id });
            if (data) this.afterRunStarted(data);
        },
        askDelete(topic) {
            this.deleteForm = { id: topic.id, name: topic.name, inClient: topic.inClient && !!this.status.client, removeFromClient: false,
                deleteData: this.settings.deleteFilesOnRemove === '1' };
        },
        async deleteTopic() {
            const data = await this.act('topic.delete', this.deleteForm);
            if (data) this.deleteForm = null;
        },

        // ---- users
        async addUser() {
            if (!this.userForm.tracker && this.userTrackers.length) this.userForm.tracker = this.userTrackers[0].name;
            const data = await this.act('user.add', this.userForm);
            if (data) this.userForm.name = '';
        },
        deleteUser(user) {
            if (confirm('Перестать следить за пользователем ' + user.name + '?')) this.act('user.delete', { id: user.id });
        },

        // ---- trackers
        editableTracker(t) {
            return { name: t.name, login: t.login, password: '', passkey: t.passkey, address: t.address, timezone: t.timezone || '', cookie: '', clearCookie: false,
                proxy: t.proxy, proxyAddress: t.proxyAddress, proxyType: t.proxyType || 'SOCKS5', showCookie: false };
        },
        toggleTracker(t) {
            this.openTracker = this.openTracker === t.name ? '' : t.name;
            if (this.openTracker) this.trackerForm = this.editableTracker(t);
        },
        trackerState(t) {
            if (t.warnings) return { text: 'ошибки: ' + t.warnings, kind: 'bad' };
            if (!t.needsAccount) return { text: 'вход не нужен', kind: 'muted' };
            if (t.accountOptional && !t.login && !t.hasCookie) return { text: 'без входа', kind: 'muted' };
            if (t.ready) return { text: t.login ? 'учётная запись задана' : 'вход по cookie', kind: 'good' };
            return { text: 'не настроен', kind: 'muted' };
        },
        topicCount(t) { return this.topics.filter(x => x.tracker === t.name).length; },
        saveTracker() { return this.act('tracker.save', this.trackerForm); },
        async testTracker() {
            if (await this.saveTracker()) await this.act('tracker.test', { name: this.trackerForm.name });
        },

        forgetTracker(t) {
            const used = this.topicCount(t);
            const note = used ? ' Тем на этом трекере: ' + used + ' — они перестанут проверяться.' : '';
            if (confirm('Удалить логин, пароль и сохранённую сессию ' + t.name + '?' + note)) this.act('tracker.forget', { name: t.name });
        },

        // ---- settings
        editableSettings(s) {
            const form = Object.assign({}, s);
            for (const key of ['auth', 'rss', 'debug', 'autoUpdate', 'proxy', 'useTorrent', 'deleteDistribution', 'deleteOldFiles',
                'deleteFilesOnRemove', 'removeOnSeriesDelete', 'sonarrReplaceTopic', 'sonarrReplaceTorrent', 'send', 'notifyTopics', 'notifyErrors', 'notifyVersions', 'notifyStart']) {
                form[key] = s[key] === '1';
            }
            return form;
        },
        saveSettings() { return this.act('settings.save', this.settingsForm); },
        async testNetwork() {
            if (await this.saveSettings()) await this.call('network.test');
        },
        // ---- torrent clients
        newClient() {
            const type = this.clientTypes[0] || 'qBittorrent';
            this.openClient = 0;
            this.clientForm = { id: null, was: '', type, name: this.suggestClientName(type), named: false, address: '', login: '', password: '', hasPassword: false,
                clearPassword: false, path: '', category: '', default: false, makeDefault: false };
        },
        editClient(c) {
            this.openClient = c.id;
            this.clientForm = { id: c.id, was: c.name, type: c.type, name: c.name, named: true, address: c.address, login: c.login, password: '', hasPassword: c.hasPassword,
                clearPassword: false, path: c.path, category: c.category, default: c.default, makeDefault: false };
        },
        // a name no client has yet: "qBittorrent", "qBittorrent 2", ...
        suggestClientName(type) {
            const base = type === 'SynologyDS' ? 'Synology' : type;
            const taken = this.clients.map(c => c.name.toLowerCase());
            for (let n = 1; ; n++) {
                const name = base + (n > 1 ? ' ' + n : '');
                if (!taken.includes(name.toLowerCase())) return name;
            }
        },
        //the proposed name follows the kind until the user writes one of their own
        clientTypeChanged() { if (!this.clientForm.named) this.clientForm.name = this.suggestClientName(this.clientForm.type); },
        async saveClient(check) {
            const f = this.clientForm;
            const data = await this.act('client.save', { id: f.id, name: f.name, type: f.type, address: f.address, login: f.login, password: f.password,
                clearPassword: f.clearPassword, path: f.path, category: f.category, default: f.makeDefault, check: !!check });
            if (!data) return;
            if (data.failed) this.editClient(this.clients.find(c => c.id === data.saved) || f);
            else this.openClient = null;
        },
        async deleteClient() {
            const c = this.clients.find(x => x.id === this.clientForm.id);
            if (!c) return;
            const others = this.clients.filter(x => x.id !== c.id);
            let moveTo = '';
            if (c.own) {
                //topics name this client as their own: they are given to another one first
                if (!others.length) { this.toast('К клиенту «' + c.name + '» привязаны темы (' + c.own + '), а другого клиента нет. Сначала добавьте клиент или удалите темы.', true); return; }
                const names = others.map((x, i) => (i + 1) + ' — ' + x.name).join('\n');
                const answer = prompt('К клиенту «' + c.name + '» привязаны темы: ' + c.own + '. Какому клиенту их передать? Введите номер:\n' + names, '1');
                if (answer === null) return;
                const chosen = others[Number(answer) - 1];
                if (!chosen) { this.toast('Нет клиента с таким номером.', true); return; }
                moveTo = chosen.id;
            } else if (!confirm('Удалить torrent-клиент «' + c.name + '»? Раздачи в самом клиенте останутся.')) return;
            const data = await this.act('client.delete', { id: c.id, moveTo });
            if (data) this.openClient = null;
        },
        // ---- notifiers
        newNotifier() {
            const service = this.services.includes('Telegram') ? 'Telegram' : (this.services[0] || '');
            this.openNotifier = 0;
            this.notifierForm = { id: null, was: '', service, name: this.suggestNotifierName(service), named: false, address: '', default: false, system: false,
                makeDefault: false, makeSystem: false };
        },
        editNotifier(n) {
            this.openNotifier = n.id;
            this.notifierForm = { id: n.id, was: n.name, service: n.service, name: n.name, named: true, address: n.address, default: n.default, system: n.system,
                makeDefault: false, makeSystem: false };
        },
        // a name no notifier has yet: "Telegram", "Telegram 2", ...
        suggestNotifierName(service) {
            const taken = this.notifiers.map(n => n.name.toLowerCase());
            for (let i = 1; ; i++) {
                const name = service + (i > 1 ? ' ' + i : '');
                if (!taken.includes(name.toLowerCase())) return name;
            }
        },
        //the proposed name follows the service until the user writes one of their own
        notifierServiceChanged() { if (!this.notifierForm.named) this.notifierForm.name = this.suggestNotifierName(this.notifierForm.service); },
        async saveNotifier(check) {
            const f = this.notifierForm;
            const data = await this.act('notifier.save', { id: f.id, name: f.name, service: f.service, address: f.address, default: f.makeDefault, system: f.makeSystem, check: !!check });
            if (!data) return;
            if (data.failed) this.editNotifier(this.notifiers.find(n => n.id === data.saved) || f);
            else this.openNotifier = null;
        },
        async deleteNotifier() {
            const n = this.notifiers.find(x => x.id === this.notifierForm.id);
            if (!n) return;
            const note = (n.own ? ' Тем с этим получателем: ' + n.own + ' — о них будет узнавать основной.' : '')
                + ((n.default || n.system) && this.notifiers.length > 1 ? ' Его роль перейдёт к другому получателю.' : '');
            if (!confirm('Удалить получателя уведомлений «' + n.name + '»?' + note)) return;
            const data = await this.act('notifier.delete', { id: n.id });
            if (data) this.openNotifier = null;
        },
        async changePassword() {
            if (this.passwordForm.password !== this.passwordForm.password2) {
                this.toast('Пароли не совпадают.', true);
                return;
            }
            const data = await this.act('settings.password', this.passwordForm);
            if (data) this.passwordForm = { current: '', password: '', password2: '' };
        },
        async showApiKey() {
            const data = await this.call('settings.showkey');
            if (data) this.apiKey = data.key;
        },
        async newApiKey() {
            if (this.settings.hasApiKey && !confirm('Создать новый ключ API? Прежний перестанет действовать, его нужно будет заменить в Sonarr и скриптах.')) return;
            const data = await this.act('settings.apikey');
            if (data) this.apiKey = data.key;
        },
        get webhookUrl() {
            return (this.settings.serverAddress || location.origin + '/') + 'api/sonarr?token=' + (this.apiKey || '<ключ API>');
        },
        async copy(text) {
            try { await navigator.clipboard.writeText(text); this.toast('Скопировано.'); } catch (e) { this.toast('Не удалось скопировать.', true); }
        },
        addressHint(service) {
            return {
                'E-mail': 'адрес почты',
                'Telegram': 'токен бота;id чата (несколько чатов через ;, тема чата — id:тема)',
                'Pushover': 'ключ пользователя;токен приложения',
                'Pushall': 'id;ключ',
                'Gotify': 'адрес сервера;токен приложения',
                'Prowl': 'ключ API',
                'Pushbullet': 'токен доступа',
            }[service] || '';
        },

        // ---- status
        async run() {
            const data = await this.call('run');
            if (data) this.afterRunStarted(data);
        },
        afterRunStarted(data) {
            if (data.running) {
                this.status.running = true;
                this.watchRun();
            } else {
                this.apply(data);
                if (this.page === 'log') this.loadLog();
            }
        },
        // while a check is running, refreshes the log; when it finishes, reloads the data
        watchRun() {
            clearInterval(this.logTimer);
            this.logTimer = setInterval(async () => {
                const data = await this.call('journal', { known: this.logStamp }, { silent: true });
                if (!data) return;
                this.showLog(data);
                if (!data.running) {
                    clearInterval(this.logTimer);
                    this.logTimer = null;
                    this.status.running = false;
                    await this.act('overview', {}, { silent: true });
                    this.toast('Проверка завершена.');
                }
            }, 2000);
        },
        // $bottom - show the newest lines, whatever was looked at before
        async loadLog(bottom) {
            const data = await this.call('journal', { known: this.logStamp }, { silent: true });
            if (!data) return;
            this.showLog(data, bottom);
            //a check started elsewhere (the schedule, the API): followed to its end like one started here
            if (data.running && !this.logTimer) {
                this.status.running = true;
                this.watchRun();
            }
        },
        showLog(data, bottom) {
            if (data.unchanged) return;
            this.logStamp = data.stamp || '';
            const box = this.$refs.logbox;
            //new lines are followed only while the reader is at the end of the log
            const atEnd = !box || box.scrollHeight - box.scrollTop - box.clientHeight < 40;
            this.logLines = data.lines || [];
            this.logOffset = data.offset;
            this.logCut = !!data.cut;
            this.logDetailed = !!data.detailed;
            this.logKnown = data.known || [];
            if (!this.logDetailed && this.journalKind === 'detail') this.journalKind = '';
            if (bottom || atEnd) this.$nextTick(() => { if (this.$refs.logbox) this.$refs.logbox.scrollTop = this.$refs.logbox.scrollHeight; });
        },
        saveHidePrivate() { localStorage.setItem('tm-hide-private', this.hidePrivate ? '1' : '0'); },
        saveLogAuto() {
            localStorage.setItem('tm-log-auto', this.logAuto ? '1' : '0');
            if (this.logAuto) this.loadLog();
        },
        async clearLog() {
            if (!confirm('Очистить журнал? Будут удалены все события и подробные журналы проверок. Вернуть их будет нельзя.')) return;
            const data = await this.act('journal.clear');
            if (data) this.showLog(data, true);
        },
        // the detailed log is switched right on the page of the log: it is the setting of the settings page
        async saveDebug() {
            await this.act('settings.save', { debug: !!this.settingsForm.debug });
            this.loadLog();
        },

        // ---- private values in the log (see Privacy in the program): {{a:value}} marks an address,
        // d - a folder, u - a user of a tracker, i - an IP address, h - a host name in an error
        privateText(text, seen) {
            const names = { a: 'адрес', d: 'каталог', u: 'пользователь', i: 'IP-адрес', h: 'узел' };
            const mark = /\{\{([adiuh]):(.*?)\}\}/g;
            if (!this.hidePrivate) return text.indexOf('{{') < 0 ? text : text.replace(mark, '$2');
            const standIn = (kind, value) => {
                const known = seen[kind] = seen[kind] || {};
                if (!(value in known)) known[value] = Object.keys(known).length + 1;
                return names[kind] + ' ' + known[value];
            };
            let out = text.indexOf('{{') < 0 ? text : text.replace(mark, (all, kind, value) => standIn(kind, value));
            //lines written before the marks existed name the values as they are
            for (const [kind, value] of this.logKnown) {
                if (value && out.indexOf(value) >= 0) out = out.split(value).join(standIn(kind, value));
            }
            return out;
        },
        // the lines of the log as they are shown now: the chosen kind, the text searched for, private values shown or not
        get shownLog() {
            const seen = {};
            const search = this.logSearch.trim().toLowerCase();
            const lines = [];
            for (const [time, kind, raw] of this.logLines) {
                //every line is read, shown or not: one value keeps one number whatever is filtered
                const text = this.privateText(raw, seen);
                if (this.journalKind && kind !== this.journalKind) continue;
                if (search && text.toLowerCase().indexOf(search) < 0) continue;
                lines.push({ time: this.logLocal('[' + time + ']', this.logOffset).slice(1, -1), kind, text });
            }
            return lines;
        },
        get logHtml() {
            const esc = text => String(text).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
            return this.shownLog.map(l => '<div class="logline logline--' + l.kind + '"><span class="logline__time">' + l.time + '</span>'
                + (l.kind === 'detail' ? '' : '<span class="tag' + (l.kind === 'error' ? ' tag--bad' : '') + '">' + esc(this.journalTitle(l.kind)) + '</span> ')
                + '<span class="logline__text">' + esc(l.text) + '</span></div>').join('');
        },
        // saves what is shown: the same lines, with private values shown or not, as text
        downloadLog() {
            const text = this.shownLog.map(l => '[' + l.time + '] ' + (l.kind === 'detail' ? '    ' : this.journalTitle(l.kind) + ': ') + l.text).join('\n') + '\n';
            const pad = n => String(n).padStart(2, '0');
            const now = new Date();
            const link = document.createElement('a');
            link.href = URL.createObjectURL(new Blob([text], { type: 'text/plain;charset=utf-8' }));
            link.download = 'torrentmonitor-' + now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate()) + '-' + pad(now.getHours()) + pad(now.getMinutes()) + '.log';
            link.click();
            URL.revokeObjectURL(link.href);
        },
        // The log is stamped on the clock of the server ("[2026-11-24 00:04:42] ..."): the stamps are
        // shown on the clock of this browser. $offset - seconds the server's clock is ahead of UTC.
        logLocal(log, offset) {
            if (typeof offset !== 'number') return log;
            const pad = n => String(n).padStart(2, '0');
            return String(log || '').replace(/^\[(\d{4})-(\d\d)-(\d\d) (\d\d):(\d\d):(\d\d)\]/gm, (all, y, mo, d, h, mi, s) => {
                const t = new Date(Date.UTC(+y, mo - 1, +d, +h, +mi, +s) - offset * 1000);
                return '[' + t.getFullYear() + '-' + pad(t.getMonth() + 1) + '-' + pad(t.getDate()) + ' ' + pad(t.getHours()) + ':' + pad(t.getMinutes()) + ':' + pad(t.getSeconds()) + ']';
            });
        },
        // ---- journal of events
        journalKinds: [
            { id: 'run', title: 'Проверки' }, { id: 'error', title: 'Ошибки' }, { id: 'update', title: 'Обновления' }, { id: 'settings', title: 'Настройки' },
            { id: 'tracker', title: 'Трекеры' }, { id: 'topic', title: 'Темы' }, { id: 'access', title: 'Вход' },
            { id: 'service', title: 'Подключения' }, { id: 'data', title: 'Данные' }, { id: 'detail', title: 'Подробно' },
        ],
        journalTitle(kind) { return (this.journalKinds.find(k => k.id === kind) || { title: kind }).title; },
        // what TorrentMonitor runs with, to the clipboard: for a bug report
        async copyAbout() {
            const data = await this.call('about', {}, { silent: true });
            if (!data) return;
            //private values are copied as the log shows them: hidden when the log hides them
            data.text = this.privateText(data.text, {});
            try {
                await navigator.clipboard.writeText(data.text);
                this.toast('Сведения скопированы.');
            } catch (e) {
                // no access to the clipboard (a page opened without https): the text is shown to be copied by hand
                window.prompt('Скопируйте сведения:', data.text);
            }
        },
        async checkHealth() {
            const data = await this.call('health', {}, { silent: true });
            if (data) this.health = data.groups;
        },
        checkUpdate() { return this.act('update.check'); },
        async installUpdate() {
            if (!confirm('Установить версию ' + this.status.update.version + '?')) return;
            const data = await this.call('update.install');
            if (data && data.reload) setTimeout(() => location.reload(), 1500);
        },

        // ---- helpers
        date(value) {
            if (!value) return '';
            const m = value.match(/^(\d{4})-(\d\d)-(\d\d)(?: (\d\d):(\d\d))?/);
            if (!m) return value;
            const months = ['янв', 'фев', 'мар', 'апр', 'мая', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'];
            const year = Number(m[1]) === new Date().getFullYear() ? '' : ' ' + m[1];
            return Number(m[3]) + ' ' + months[Number(m[2]) - 1] + year + (m[4] ? ', ' + m[4] + ':' + m[5] : '');
        },
        // A release description as HTML. Only a small part of Markdown is understood: headings,
        // "-" lists, **bold**, `code` and [text](https://address). The text is escaped first, so
        // whatever else a description holds is shown as it is written and never becomes markup.
        // $repository - address of the repository on GitHub: "(#15)" and "(1a2b3c4)" at the end of an
        // item become links to that pull request or commit
        markdown(text, repository) {
            const escape = s => s.replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const inline = s => escape(s)
                .replace(/`([^`]+)`/g, '<code>$1</code>')
                .replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>')
                .replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" target="_blank" rel="noopener">$1</a>')
                .replace(/\(((?:#\d+|[0-9a-f]{7,40})(?:,\s*(?:#\d+|[0-9a-f]{7,40}))*)\)/g, (all, refs) => !repository ? all
                    : '(' + refs.split(/,\s*/).map(ref => '<a href="' + repository + (ref[0] === '#' ? '/pull/' + ref.slice(1) : '/commit/' + ref)
                        + '" target="_blank" rel="noopener">' + ref + '</a>').join(', ') + ')');
            const out = [];
            let list = false, paragraph = [];
            const flush = () => {
                if (paragraph.length) out.push('<p>' + paragraph.join(' ') + '</p>');
                paragraph = [];
                if (list) out.push('</ul>');
                list = false;
            };
            for (const raw of String(text || '').replace(/\r/g, '').split('\n')) {
                const line = raw.trim();
                const heading = line.match(/^(#{1,4})\s+(.+)$/);
                const item = line.match(/^[-*]\s+(.+)$/);
                if (heading) {
                    flush();
                    out.push('<h' + (heading[1].length <= 2 ? 3 : 4) + '>' + inline(heading[2]) + '</h' + (heading[1].length <= 2 ? 3 : 4) + '>');
                } else if (item) {
                    if (paragraph.length) { out.push('<p>' + paragraph.join(' ') + '</p>'); paragraph = []; }
                    if (!list) { out.push('<ul>'); list = true; }
                    out.push('<li>' + inline(item[1]) + '</li>');
                } else if (line === '') {
                    flush();
                } else if (list && /^\s+\S/.test(raw)) {
                    // a wrapped line of a list item
                    out[out.length - 1] = out[out.length - 1].replace(/<\/li>$/, ' ' + inline(line) + '</li>');
                } else {
                    if (list) flush();
                    paragraph.push(inline(line));
                }
            }
            flush();
            return out.join('');
        },
        // a moment (UTC, 2026-11-23T11:23:00Z) on the clock of this browser; $fallback - the stored text, if there is no moment
        local(utc, fallback) {
            const time = utc ? new Date(utc) : null;
            if (!time || isNaN(time)) return this.date(fallback);
            const pad = n => String(n).padStart(2, '0');
            return this.date(time.getFullYear() + '-' + pad(time.getMonth() + 1) + '-' + pad(time.getDate()) + ' ' + pad(time.getHours()) + ':' + pad(time.getMinutes()));
        },
        // the release date as the tracker shows it, when that differs from the browser's clock
        trackerTime(t) {
            if (!t.updatedAt || !t.updatedAtUtc) return '';
            const own = this.date(t.updatedAt);
            return own === this.local(t.updatedAtUtc, t.updatedAt) ? '' : 'на трекере ' + own + ' ' + t.zone;
        },
        // address of the repository a version comes from: https://github.com/owner/name
        repository() {
            const m = this.status.update && String(this.status.update.url || '').match(/^https:\/\/github\.com\/[^\/]+\/[^\/]+/);
            return m ? m[0] : '';
        },
        icon(tracker) { return 'img/' + tracker + '.ico'; },
    }));
});
