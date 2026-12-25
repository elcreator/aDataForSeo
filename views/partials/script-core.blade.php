@verbatim
    // ------------------------------------------------------------------
    // Core: strings, DOM, transport, dialogs, tabs, polling
    // ------------------------------------------------------------------

    var CFG = window.ADATAFORSEO || {};
    var L = CFG.lang || {};
    var BASE = String(CFG.baseUrl || '').replace(/\/$/, '');
    var LANG = document.documentElement.getAttribute('lang') || 'en';
    var POLL_MS = 3000;

    var S = { boot: null, site: storedSite(), tab: 'home', jobs: [], cards: [], timer: null, wizard: null, data: {}, gatewayKey: { of: '', rejected: false, at: 0, request: 0 } };
    var R = {}; // tab renderers

    /** The sMultisite domain the page is about, remembered in this browser; '' is the main site. */
    function storedSite() { try { return localStorage.getItem('adfs.site') || ''; } catch (e) { return ''; } }
    function storeSite(key) {
        S.site = key;
        try { if (key) { localStorage.setItem('adfs.site', key); } else { localStorage.removeItem('adfs.site'); } } catch (e) { /* storage is off: the choice lasts until the page is left */ }
    }
    /** An address of this module for the chosen site. */
    function url(path) { return BASE + path + (S.site ? (path.indexOf('?') < 0 ? '?' : '&') + 'site=' + encodeURIComponent(S.site) : ''); }

    function t(key, rep) {
        var s = Object.prototype.hasOwnProperty.call(L, key) ? String(L[key]) : String(key);
        if (rep) { s = s.replace(/:([a-z_]+)/g, function (m, k) { return Object.prototype.hasOwnProperty.call(rep, k) ? String(rep[k]) : m; }); }
        return s;
    }
    function tOr(key, fallback, rep) { return Object.prototype.hasOwnProperty.call(L, key) ? t(key, rep) : fallback; }
    function $(id) { return document.getElementById(id); }

    function h(tag, attrs, kids) {
        var el = document.createElement(tag);
        var a = attrs || {};
        Object.keys(a).forEach(function (k) {
            var v = a[k];
            if (v === false || v === null || v === undefined) { return; }
            if (k === 'class') { el.className = v; }
            else if (k === 'text') { el.textContent = v; }
            else if (k.indexOf('on') === 0 && typeof v === 'function') { el.addEventListener(k.slice(2), v); }
            else if (v === true) { el.setAttribute(k, ''); }
            else { el.setAttribute(k, String(v)); }
        });
        add(el, kids);
        return el;
    }
    function add(el, kids) {
        if (kids === null || kids === undefined || kids === false) { return el; }
        if (Array.isArray(kids)) { kids.forEach(function (k) { add(el, k); }); return el; }
        el.appendChild(typeof kids === 'object' && kids.nodeType ? kids : document.createTextNode(String(kids)));
        return el;
    }
    function clear(el) { while (el.firstChild) { el.removeChild(el.firstChild); } return el; }
    var ICONS = CFG.icons || {};
    var SVG_CACHE = {};
    /** A Tabler SVG from the server (3.6+), parsed as XML rather than HTML; else a Font Awesome class (3.5). */
    function icon(name) {
        if (Object.prototype.hasOwnProperty.call(ICONS, name)) {
            if (SVG_CACHE[name] === undefined) {
                var parser = new DOMParser();
                var doc = parser.parseFromString(String(ICONS[name]), 'image/svg+xml');
                var root = doc.documentElement;
                // Strict XML refuses sloppy markup (repeated attributes); an inert HTML document forgives it.
                if (!root || root.nodeName.toLowerCase() !== 'svg' || doc.getElementsByTagName('parsererror').length) {
                    root = parser.parseFromString(String(ICONS[name]), 'text/html').querySelector('svg');
                }
                SVG_CACHE[name] = root || null;
            }
            if (SVG_CACHE[name]) {
                var svg = document.importNode(SVG_CACHE[name], true);
                svg.setAttribute('class', 'sx-icon');
                svg.setAttribute('aria-hidden', 'true');
                svg.setAttribute('focusable', 'false');
                return svg;
            }
        }
        return h('i', { 'class': 'fa fa-' + name, 'aria-hidden': 'true' });
    }
    function btn(label, o) {
        o = o || {};
        var b = h('button', {
            type: 'button', title: o.title, disabled: !!o.disabled,
            'class': 'sx-btn' + (o.primary ? ' sx-btn-primary' : '') + (o.danger ? ' sx-btn-danger' : '') + (o.small ? ' sx-btn-small' : '') + (o.cls ? ' ' + o.cls : '')
        }, [o.icon ? icon(o.icon) : null, label ? h('span', { text: label }) : null]);
        if (o.onclick) { b.addEventListener('click', function () { o.onclick(b); }); }
        return b;
    }
    /** A document opens in the manager's editor (a manager tab when tabs are on); an address without one is plain text. */
    function pageLink(url, documentId) {
        if (documentId) { return h('a', { href: CFG.editUrl + encodeURIComponent(documentId), target: 'main', title: t('ui_edit_document', { id: documentId }), text: url || '#' + documentId }); }
        return h('span', { text: url || '—' });
    }
    /** For a redirecting or missing address: where to link instead, and the pages that hold the link. */
    var TRACED = ['internal_redirect', 'soft_404', 'broken_page', 'slash_redirect', 'host_redirect'];
    function linkedFrom(issue) {
        var d = issue.details || {}, sources = Array.isArray(d.sources) ? d.sources : [];
        if (TRACED.indexOf(issue.code) < 0) { return null; }
        var note = function (key) { return h('div', { 'class': 'sx-small sx-muted', text: t(key) }); };
        return h('div', null, [
            d.correct ? h('div', { 'class': 'sx-small' }, [h('span', { 'class': 'sx-muted', text: t('ui_correct_address') + ' ' }), h('code', { text: d.correct })]) : null,
            sources.length ? h('div', { 'class': 'sx-small' }, [h('span', { 'class': 'sx-muted', text: t('ui_linked_from') + ' ' })].concat(sources.map(function (s, n) {
                return h('span', null, [n ? ', ' : null, pageLink(s.url, s.id), s.id ? h('span', { 'class': 'sx-muted', text: ' #' + s.id }) : null]);
            }))) : note(!d.traced ? 'ui_linked_from_pending' : Array.isArray(d.sources) ? 'ui_linked_from_none' : 'ui_linked_from_unknown')
        ]);
    }
    function badge(text, kind) { return h('span', { 'class': 'sx-badge' + (kind ? ' is-' + kind : ''), text: text }); }
    function num(n) { if (n === null || n === undefined) { return '—'; } try { return new Intl.NumberFormat(LANG).format(Number(n)); } catch (e) { return String(n); } }
    /** US dollars with a DataForSEO account, euros through ai.artur.work: a figure is shown in the currency it was booked in. */
    function currencySymbol(currency) { return currency === 'EUR' ? '€' : '$'; }
    function money(n, unknownText, currency) {
        if (n === null || n === undefined) { return unknownText || t('ui_price_unknown'); }
        n = Number(n);
        return currencySymbol(currency || (S.boot && S.boot.currency) || 'USD') + n.toFixed(n > 0 && n < 0.1 ? 4 : 2);
    }
    /** A crawl: the price of the pages the site has, and the most it can cost if the crawl finds more. */
    function pagesPrice(amount, high, currency) {
        return '≈ ' + money(amount, null, currency) + (Number(high) > Number(amount) + 1e-9 ? ' ' + t('ui_at_most', { price: money(high, null, currency) }) : '');
    }
    function estimateText(e, currency) {
        if (!e || e.amount === null || e.unknown) { return t('ui_price_unknown'); }
        if (e.basis === 'pages' || e.pages) { return pagesPrice(e.amount, e.high, currency); }
        if (e.high !== null && e.high !== undefined && Number(e.high) > Number(e.amount) + 1e-9) { return money(e.low, null, currency) + ' – ' + money(e.high, null, currency); }
        return (e.exact ? '' : '≈ ') + money(e.amount, null, currency);
    }
    function isGateway() { return !!(S.boot && S.boot.billing === 'gateway'); }
    /** A link from the gateway is followed only when it is a web address; a relative one is the gateway's own page. */
    function gatewayLink(url, base) {
        url = String(url || '');
        if (/^https?:\/\//i.test(url)) { return url; }
        return url.charAt(0) === '/' && /^https?:\/\//i.test(String(base || '')) ? String(base).replace(/\/$/, '') + url : '';
    }
    function when(iso) { if (!iso) { return ''; } var d = new Date(iso); return isNaN(d.getTime()) ? '' : d.toLocaleString(LANG); }
    function live(msg) { var el = $('sx-live'); if (el) { el.textContent = msg; } }

    function api(method, path, body) {
        var opts = { method: method, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } };
        if (method !== 'GET') {
            opts.headers['Content-Type'] = 'application/json';
            opts.headers['X-CSRF-TOKEN'] = CFG.csrf || '';
            opts.body = JSON.stringify(body || {});
        }
        return fetch(url(path), opts).then(function (r) {
            var failed = { ok: false, error: 'http', message: t('error_http_page', { status: r.status }) };
            return r.json().then(function (data) {
                // A proxy or the CMS can answer an error status with JSON that is not ours.
                if (r.ok) { return data; }
                return data && data.ok === false ? data : Object.assign({}, failed, data && data.message ? { message: String(data.message) } : null, { ok: false });
            }, function () { return failed; });
        }).catch(function () { return { ok: false, error: 'network', message: t('error_network') }; });
    }
    function errMsg(r) {
        if (!r) { return t('error_network'); }
        var m = r.message || t('error_unknown');
        if (r.errors) { m += ' ' + Object.keys(r.errors).map(function (k) { return r.errors[k]; }).join(' '); }
        return m;
    }
    function notice(target, kind, text) { clear(target); if (text) { add(target, h('div', { 'class': 'sx-alert sx-alert-' + kind, role: kind === 'error' ? 'alert' : 'status' }, kind === 'error' ? accountText(text) : text)); } }
    function errorBox(r) { return h('div', { 'class': 'sx-alert sx-alert-error' }, accountText(errMsg(r))); }

    function openAccount() {
        clear($('sx-modal-root'));
        if (!$('sx-wizard').hidden) { S.wizard = 'closed'; $('sx-wizard').hidden = true; }
        go('account');
    }
    /** A sentence that names the Account tab, with the name opening that tab; text nodes only. */
    function accountText(text) {
        var name = t('ui_tab_account');
        var at = text.lastIndexOf(name);
        if (at < 0) { return h('span', { text: text }); }
        return h('span', null, [text.slice(0, at), h('a', { href: '#', text: name, onclick: function (e) { e.preventDefault(); openAccount(); } }), text.slice(at + name.length)]);
    }

    function modal(title, body, actions) {
        var root = $('sx-modal-root');
        var close = function () { clear(root); document.removeEventListener('keydown', esc); };
        var esc = function (e) { if (e.key === 'Escape') { close(); } };
        var footer = h('footer');
        (actions || []).forEach(function (a) { add(footer, a); });
        add(footer, btn(t('ui_close'), { onclick: close }));
        var dialog = h('div', { 'class': 'sx-modal', role: 'dialog', 'aria-modal': 'true', 'aria-label': title }, [
            h('header', null, [h('h2', { text: title }), btn('', { icon: 'times', small: true, title: t('ui_close'), onclick: close })]),
            h('div', { 'class': 'sx-body' }, body), footer
        ]);
        clear(root);
        add(root, h('div', { 'class': 'sx-modal-back', onclick: function (e) { if (e.target === e.currentTarget) { close(); } } }, dialog));
        document.addEventListener('keydown', esc);
        var first = dialog.querySelector('input, select, textarea, button.sx-btn-primary');
        if (first) { first.focus(); }
        return { close: close, body: dialog.querySelector('.sx-body') };
    }

    function field(label, input, help, err) {
        return h('div', { 'class': 'sx-field' }, [h('label', null, [label, input]), help ? h('span', { 'class': 'sx-help', text: help }) : null, err ? h('span', { 'class': 'sx-err', text: err }) : null]);
    }
    function input(type, value, attrs) { var a = attrs || {}; a.type = type; a.value = value === null || value === undefined ? '' : String(value); return h('input', a); }
    function select(options, value) {
        var s = h('select');
        options.forEach(function (o) { var opt = h('option', { value: o[0], text: o[1] }); if (String(o[0]) === String(value)) { opt.selected = true; } add(s, opt); });
        return s;
    }
    /** "DE" → "Germany", "cs" → "Czech", in the manager's language; the code itself where the browser cannot say. */
    function nameOf(type, code) {
        try { return new Intl.DisplayNames([LANG], { type: type }).of(code) || code; } catch (e) { return code; }
    }
    function byName(a, b) { return a[1].localeCompare(b[1], LANG); }
    /** Countries the server knows the location of, plus the one saved. */
    function countrySelect(value) {
        var codes = Object.keys(S.boot.countries || {}).map(function (c) { return c.toUpperCase(); });
        value = String(value || '').toUpperCase();
        if (value && codes.indexOf(value) < 0) { codes.push(value); }
        return select(codes.map(function (c) { return [c, nameOf('region', c)]; }).sort(byName), value);
    }
    /**
     * Languages in an order that matters (the first is the main one): what is chosen as chips, the
     * rest in a dropdown. `.value` is a list of codes; a saved code the list does not know is kept.
     * Not a <label>: a click on it would press the first chip's remove button.
     */
    function languagePicker(label, value, help) {
        var chosen = (value || []).slice();
        var chips = h('div', { 'class': 'sx-chips' });
        var more = h('select', { 'aria-label': label + ': ' + t('ui_language_add') });
        var paint = function () {
            clear(chips);
            chosen.forEach(function (code) {
                var name = nameOf('language', code);
                add(chips, h('span', { 'class': 'sx-chip' }, [name, h('button', { type: 'button', title: t('ui_language_remove', { name: name }), 'aria-label': t('ui_language_remove', { name: name }), onclick: function () {
                    chosen = chosen.filter(function (c) { return c !== code; });
                    paint();
                    more.focus();
                } }, icon('times'))]));
            });
            clear(more);
            add(more, h('option', { value: '', text: t('ui_language_add') }));
            (S.boot.languages || []).filter(function (c) { return chosen.indexOf(c) < 0; }).map(function (c) { return [c, nameOf('language', c)]; }).sort(byName)
                .forEach(function (o) { add(more, h('option', { value: o[0], text: o[1] })); });
        };
        more.addEventListener('change', function () { if (more.value) { chosen.push(more.value); paint(); } });
        paint();
        var group = h('div', { 'class': 'sx-field', role: 'group', 'aria-label': label }, [h('span', { 'class': 'sx-label', text: label }), chips, more, help ? h('span', { 'class': 'sx-help', text: help }) : null]);
        Object.defineProperty(group, 'value', { get: function () { return chosen.slice(); }, set: function (v) { chosen = (v || []).slice(); paint(); } });
        return group;
    }
    /**
     * A radio group as a fieldset with a legend; `.value` reads and sets the
     * checked option, so it stands in wherever a select did.
     */
    var RADIO_SEQ = 0;
    function radios(legend, options, value, help) {
        var name = 'sx-radio-' + (++RADIO_SEQ);
        var group = h('div', { 'class': 'sx-radios', role: 'presentation' });
        options.forEach(function (o) {
            var input = h('input', { type: 'radio', name: name, value: o[0] });
            if (String(o[0]) === String(value)) { input.checked = true; }
            add(group, h('label', { 'class': 'sx-radio' }, [input, h('span', null, [h('b', { text: o[1] }), o[2] ? h('small', { text: o[2] }) : null])]));
        });
        if (!group.querySelector('input:checked') && group.querySelector('input')) { group.querySelector('input').checked = true; }
        var set = h('fieldset', { 'class': 'sx-field sx-fieldset' }, [h('legend', { text: legend }), group, help ? h('span', { 'class': 'sx-help', text: help }) : null]);
        Object.defineProperty(set, 'value', {
            get: function () { var c = group.querySelector('input:checked'); return c ? c.value : ''; },
            set: function (v) { group.querySelectorAll('input').forEach(function (i) { i.checked = i.value === String(v); }); }
        });
        return set;
    }

    function table(head, rows) {
        return h('div', { 'class': 'sx-scroll' }, h('table', { 'class': 'sx-table' }, [
            h('thead', null, h('tr', null, head.map(function (c) { return h('th', { 'class': c.num ? 'num' : null, text: c.label || c }); }))),
            h('tbody', null, rows)
        ]));
    }
    function empty(iconName, text) { return h('div', { 'class': 'sx-empty' }, [icon(iconName), h('p', { text: text })]); }

    /** "Install sSeo …" with the words linking to sSeo's repository in a new tab; text nodes only. */
    function sseoMissing() {
        var parts = t('ui_sseo_missing').split(':link');
        var link = h('a', { href: CFG.sseoUrl, target: '_blank', rel: 'noopener noreferrer', text: t('ui_sseo_install') });
        return h('div', { 'class': 'sx-alert sx-alert-warn' }, h('span', null, [parts[0], link, parts.slice(1).join(':link')]));
    }

    /**
     * "Suggest with AI" under a title/description fix: the first click asks the price (free),
     * the second pays for the variants; "Use this" only fills the inputs, Apply still saves.
     * `subject` is {issue: id} or {target: id}.
     */
    function writerBox(subject, inputs) {
        if (!S.boot.flags.writer_ai || (!inputs.meta_title && !inputs.meta_description)) { return null; }
        var box = h('div', { 'class': 'sx-writer' });
        var out = h('div');
        var quoted = null;
        var b = btn(t('ui_writer_suggest'), { small: true, icon: 'magic', onclick: function () {
            b.disabled = true;
            if (!quoted) {
                api('POST', '/writer/quote', subject).then(function (r) {
                    b.disabled = false;
                    if (!r || r.ok === false) { notice(out, 'error', errMsg(r)); return; }
                    quoted = r;
                    b.lastChild.textContent = t('ui_writer_price', { count: 3, price: estimateText(r.estimate, r.currency) });
                });
                return;
            }
            b.lastChild.textContent = t('ui_writer_writing');
            api('POST', '/writer/meta', Object.assign({ confirm: true }, subject)).then(function (r) {
                b.disabled = false;
                quoted = null;
                b.lastChild.textContent = t('ui_writer_suggest');
                clear(out);
                if (!r || r.ok === false) { notice(out, 'error', errMsg(r)); return; }
                add(out, h('p', { 'class': 'sx-small sx-muted', text: t('ui_writer_note') + ' ' + t('ui_writer_cost', { cost: money(r.cost, null, r.currency) }) }));
                (r.warnings || []).forEach(function (w) { add(out, h('div', { 'class': 'sx-alert sx-alert-warn sx-small', text: w.code === 'language_not_evaluated' ? t('ui_writer_language') : w.message })); });
                if (!(r.variants || []).length) { add(out, h('p', { 'class': 'sx-muted', text: t('ui_writer_none') })); }
                (r.variants || []).forEach(function (v) {
                    var keys = [];
                    (v.claims || []).forEach(function (c) { (c.keys || []).forEach(function (k) { if (keys.indexOf(k) < 0) { keys.push(k); } }); });
                    add(out, h('div', { 'class': 'sx-variant' }, [
                        h('div', null, [h('b', { text: v.title }), h('span', { 'class': 'sx-muted sx-small', text: ' · ' + v.title_chars })]),
                        v.description ? h('div', { 'class': 'sx-small' }, [v.description, h('span', { 'class': 'sx-muted', text: ' · ' + v.description_chars })]) : null,
                        keys.length ? h('div', { 'class': 'sx-small sx-muted', text: t('ui_writer_sources', { keys: keys.join(', ') }) }) : null,
                        btn(t('ui_writer_use'), { small: true, icon: 'check', onclick: function () {
                            if (inputs.meta_title) { inputs.meta_title.value = v.title; }
                            if (inputs.meta_description && v.description) { inputs.meta_description.value = v.description; }
                            live(t('ui_writer_use'));
                        } })
                    ]));
                });
            });
        } });
        add(box, b);
        add(box, out);
        return box;
    }

    /** The DataForSEO sign-up: an affiliate link, marked as an ad and disclosed, opened in a new tab. */
    function tryButton() {
        if (!CFG.signup) { return null; }
        return h('span', { 'class': 'sx-try' }, [
            h('span', { 'class': 'sx-try-row' }, [
                h('span', { 'class': 'sx-try-lead', text: t('ui_need_login') }),
                tryLink()
            ]),
            h('span', { 'class': 'sx-help sx-small', text: t('ui_affiliate_disclosure') })
        ]);
    }
    function tryLink() {
        return h('a', { 'class': 'sx-btn sx-btn-try', href: CFG.signup, target: '_blank', rel: 'sponsored noopener noreferrer' },
            [icon('rocket'), ' ', t('ui_try_free'), ' ', h('span', { 'class': 'sx-ad', text: t('ui_ad') })]);
    }
    /** Refusals that a DataForSEO account would solve. */
    var NEEDS_ACCOUNT = ['error_gateway_unsupported', 'error_no_key'];
    /**
     * A popup that says a DataForSEO account is needed gets the sign-up as its action button,
     * with the disclosure in its text; not for someone who already has a real account.
     * Returns [body, actions] to pass on to modal().
     */
    function withTry(body, actions) {
        var own = S.boot && S.boot.keys && S.boot.keys.own;
        if (!CFG.signup || (own && own.present && own.env === 'prod')) { return [body, actions || []]; }
        return [body.concat([h('p', { 'class': 'sx-help sx-small', text: t('ui_affiliate_disclosure') })]), (actions || []).concat([tryLink()])];
    }
    function needsAccount(r) { return !!r && NEEDS_ACCOUNT.indexOf(r.error) >= 0; }
    function accountModal(title, body, actions) {
        var parts = withTry(body, actions);
        return modal(title, parts[0], parts[1]);
    }

    // ------------------------------------------------------------------
    // Tabs and polling
    // ------------------------------------------------------------------

    function tabs() {
        var pro = S.boot && S.boot.mode === 'pro';
        var list = [['home', 'lightbulb-o', t('ui_tab_home')], ['jobs', 'tasks', t('ui_tab_jobs')]];
        if (pro) {
            list = list.concat([['matrix', 'th', t('ui_tab_matrix')], ['keywords', 'key', t('ui_tab_keywords')], ['rankings', 'line-chart', t('ui_tab_rankings')]]);
        }
        // Everyone: applied changes are listed and undone here.
        list.push(['issues', 'exclamation-triangle', t('ui_tab_issues')]);
        if (pro) {
            list = list.concat([['ledger', 'money', t('ui_tab_ledger')], ['explorer', 'terminal', t('ui_tab_explorer')]]);
        }
        list.push(['account', 'user', t('ui_tab_account')]);
        list.push(['settings', 'cog', t('ui_tab_settings')]);
        return list;
    }

    /** An ai.artur.work key is saved but this server cannot read it. The site's one concerns whoever pays from it or may replace it. */
    function unreadableKey(key) {
        var u = (key && key.unreadable) || {};
        return !!u.own || (!!u.site && (!key.present || S.boot.flags.may_manage));
    }

    /**
     * Whose ai.artur.work key a new one replaces: the one in use, or it would keep winning over
     * (own) or be shadowed by (site) the key just connected. An unreadable one comes first.
     */
    function gatewayScope(key) {
        var lost = (key && key.unreadable) || {};
        var manage = S.boot.flags.may_manage;
        if (lost.own) { return 'user'; }
        if (lost.site && manage) { return 'site'; }
        return (key && key.present && key.scope === 'user') || !manage ? 'user' : 'site';
    }
    function gatewayRejected() { return S.gatewayKey.rejected; }

    function gatewayKeyIdentity(key) { return key && key.present ? [key.scope, key.login, key.verified_at].join('|') : ''; }

    /** The key can be deleted or rotated on ai.artur.work at any time; only asking there tells. */
    function checkGatewayKey(now) {
        var key = S.boot && S.boot.keys && S.boot.keys.gateway;
        var g = S.gatewayKey;
        var of = gatewayKeyIdentity(key);
        if (of !== g.of) { g.of = of; g.rejected = false; g.at = 0; g.request++; }
        paintGatewayKey();
        // Reloading the page's state happens after every action; coming back to the window always asks.
        if (!of || (!now && Date.now() - g.at < 15000)) { return; }
        g.at = Date.now();
        var request = ++g.request;
        api('GET', '/gateway/state').then(function (r) {
            // An answer about a key replaced meanwhile says nothing about the new one.
            if (request !== g.request || !r || r.ok === false) { return; }
            // Replaced or removed in another tab: load the page's state again, then ask about that key.
            if (gatewayKeyIdentity(r.key) !== g.of) { reloadBoot(); return; }
            if (r.rejected !== null) { g.rejected = r.rejected; }
            S.boot.keys.gateway.balance = r.key.balance;
            if (S.boot.key && S.boot.key.env === 'gateway') { S.boot.key.balance = r.key.balance; }
            paintHeader();
            paintGatewayKey();
        });
    }

    function paintGatewayKey() {
        var box = clear($('sx-gateway-key'));
        // A saved key that pays for nothing now matters only where it is managed.
        if (!gatewayRejected() || !(isGateway() || S.boot.flags.writer_ai || S.tab === 'account')) { return; }
        var own = S.boot.keys.gateway.scope === 'user';
        var may = own ? S.boot.flags.may_spend : S.boot.flags.may_manage;
        add(box, h('div', { 'class': 'sx-alert sx-alert-error', role: 'alert' }, [
            h('p', null, accountText(t(own ? 'ui_gateway_rejected_own' : (may ? 'ui_gateway_rejected_site' : 'ui_gateway_rejected_ask')))),
            may ? h('div', null, h('a', { 'class': 'sx-btn sx-btn-primary', href: url('/gateway/connect?scope=' + (own ? 'user' : 'site')), target: '_top' }, [icon('key'), ' ', t('ui_gateway_reconnect')])) : null
        ]));
    }

    /** The account wants attention while the module runs on demo data. */
    function accountNeedsAttention() {
        var key = (S.boot && S.boot.key) || {};
        return !!key.present && key.env === 'demo';
    }

    /** A red notification dot, with its meaning for screen readers. */
    function attentionDot() {
        if (!accountNeedsAttention()) { return null; }
        return h('span', { 'class': 'sx-dot', title: t('ui_account_attention') }, h('span', { 'class': 'sx-sr', text: t('ui_account_attention') }));
    }

    function paintTabs() {
        var bar = clear($('sx-tabs'));
        var active = S.jobs.filter(function (j) { return j.active || j.status === 'awaiting_approval'; }).length;
        tabs().forEach(function (tab) {
            add(bar, h('button', { type: 'button', role: 'tab', 'class': 'sx-tab', 'aria-selected': S.tab === tab[0] ? 'true' : 'false', onclick: function () { go(tab[0]); } },
                [icon(tab[1]), ' ', tab[2], tab[0] === 'jobs' && active ? h('span', { 'class': 'sx-count', text: String(active) }) : null,
                    tab[0] === 'account' ? attentionDot() : null]));
        });
    }

    function go(tab) {
        if (!tabs().some(function (x) { return x[0] === tab; })) { tab = 'home'; }
        S.tab = tab;
        try { history.replaceState(null, '', '#' + tab); } catch (e) { /* framed */ }
        paintTabs();
        paintGatewayKey();
        var main = clear($('sx-main'));
        (R[tab] || R.home)(main);
    }

    /** The domain; with several sMultisite sites, the choice of one. Another site starts from a clean page: nothing of the first may stay on it. */
    function paintSite(box) {
        var b = S.boot;
        if (!(b.sites || []).length) { add(box, b.project.domain); return; }
        var choice = select(b.sites.map(function (s) { return [s.key, (s.key === b.project.domain_key ? b.project.domain : s.domain) + (s.name ? ' · ' + s.name : '')]; }), b.project.domain_key);
        choice.setAttribute('aria-label', t('ui_site'));
        choice.addEventListener('change', function () {
            storeSite(choice.value === 'default' ? '' : choice.value);
            choice.disabled = true;
            location.reload();
        });
        add(box, choice);
    }

    function paintHeader() {
        var b = S.boot;
        paintSite(clear($('sx-domain')));
        var s = clear($('sx-summary'));
        var key = b.key || {};
        var accountBtn = btn(t('ui_tab_account'), { small: true, icon: 'user', cls: 'sx-open-account', title: t('ui_key_title'), onclick: openAccount });
        add(accountBtn, attentionDot());
        // The data-source label opens the Account tab too: a button dressed as the label.
        var label = key.present ? (key.env === 'demo' ? t('ui_env_demo') : (key.env === 'sandbox' ? t('ui_env_sandbox') : (key.env === 'gateway' ? t('ui_env_gateway') : t('ui_env_prod')))) : (unreadableKey(key) ? t('ui_gateway_unreadable_badge') : t('ui_no_key'));
        var refused = key.env === 'gateway' && gatewayRejected();
        if (refused) { label = t('ui_gateway_rejected_badge'); }
        var kind = !key.present || refused ? 'high' : (key.env === 'prod' ? 'done' : 'medium');
        add(s, h('span', { 'class': 'sx-account' }, [
            accountBtn,
            h('button', { type: 'button', 'class': 'sx-badge sx-badge-link is-' + kind, title: t('ui_key_title'), text: label, onclick: openAccount })
        ]));
        if (!refused && key.balance !== null && key.balance !== undefined && (key.env === 'prod' || key.env === 'gateway')) { add(s, h('span', null, [t('ui_balance') + ': ', h('b', { text: money(key.balance, null, key.env === 'gateway' ? 'EUR' : 'USD') })])); }
        add(s, h('span', null, [t('ui_spent_month') + ': ', h('b', { 'class': 'sx-money', text: money(b.budget.spent_month) }), ' / ' + money(b.budget.monthly_cap)]));
    }

    function paintQueue() {
        var q = S.boot.queue || {};
        var box = clear($('sx-queue'));
        var stuck = S.jobs.some(function (j) { return j.status === 'queued' && j.created_at && (Date.now() - new Date(j.created_at).getTime()) > 120000; });
        if (!q.error && !stuck) { return; }
        var alert = h('div', { 'class': 'sx-alert sx-alert-warn' }, [h('b', { text: q.error || t('ui_queue_stuck') })]);
        (q.hints || []).forEach(function (hint) { add(alert, h('div', null, [hint.message + ' ', h('code', { text: hint.command })])); });
        add(box, alert);
    }

    function refreshJobs() {
        return api('GET', '/jobs').then(function (r) {
            if (!r || r.ok === false) { return; }
            var before = {};
            S.jobs.forEach(function (j) { before[j.uuid] = j.status; });
            S.jobs = r.jobs || [];
            var finished = S.jobs.some(function (j) { return before[j.uuid] && before[j.uuid] !== j.status && j.finished; });
            paintTabs();
            paintQueue();
            paintCrawl();
            if (finished) { live(t('ui_job_finished')); reloadBoot(); }
            else if (S.tab === 'jobs') { go('jobs'); }
            kick();
        });
    }

    function kick() {
        if (S.timer) { clearTimeout(S.timer); S.timer = null; }
        var busy = S.jobs.some(function (j) { return j.active; });
        if (busy) { S.timer = setTimeout(refreshJobs, POLL_MS); }
    }

    function reloadBoot() {
        return api('GET', '/bootstrap').then(function (r) {
            // The remembered site was switched off or removed in sMultisite.
            if (r && r.error === 'site_unknown' && S.site) { storeSite(''); return reloadBoot(); }
            if (!r || r.ok === false) { notice($('sx-page-error'), 'error', errMsg(r)); return; }
            S.boot = r;
            S.jobs = r.jobs || [];
            if (r.csrf_token) { CFG.csrf = r.csrf_token; }
            checkGatewayKey();
            paintHeader();
            paintQueue();
            if (needsWizard()) { R.wizard(); } else { $('sx-wizard').hidden = true; go(S.tab); }
            kick();
        });
    }

    function needsWizard() {
        var b = S.boot;
        return S.wizard !== 'closed' && (!b.key.present || (!b.state.ever_ran && !S.jobs.length));
    }

    /** Price a job, show the price, and start it on a click. */
    function runJob(kind, options, after) {
        options = options || {};
        api('POST', '/jobs/estimate', { kind: kind, options: options }).then(function (r) {
            if (!r || r.ok === false) { (needsAccount(r) ? accountModal : modal)(t('kind_' + kind), [errorBox(r)]); return; }
            var e = r.estimate;
            var cur = r.currency;
            var m;
            if (r.pages) { e.pages = r.pages; }
            var part = r.pages && r.pages.part;
            var size = r.pages ? { known: num(r.pages.known), limit: num(r.pages.limit), value: num(r.pages.value) } : {};
            var sizeKey = 'ui_' + (kind === 'coverage' ? 'results' : 'pages') + '_';
            var body = [
                h('p', { text: t('ui_kind_help_' + kind) }),
                r.pages ? h('div', { 'class': 'sx-alert sx-alert-info' }, [
                    h('p', { text: t(sizeKey + (part ? 'part' : 'whole'), size) }),
                    part && r.pages.value > r.pages.limit ? btn(t(sizeKey + 'all', Object.assign({ price: r.pages.all === null ? t('ui_price_unknown') : '≈ ' + money(r.pages.all, null, cur) }, size)), { small: true, onclick: function () {
                        m.close();
                        var more = {};
                        more[r.pages.option] = r.pages.value;
                        runJob(kind, Object.assign({}, options, more), after);
                    } }) : null
                ]) : null,
                h('p', null, [t('ui_estimate') + ': ', h('b', { text: estimateText(e, cur) })]),
                e.unknown ? h('div', { 'class': 'sx-alert sx-alert-warn', text: t('ui_estimate_unknown_help') }) : null,
                r.steps && r.steps.length ? table([t('ui_step'), t('ui_endpoint'), { label: t('ui_estimate'), num: true }], r.steps.map(function (s) {
                    return h('tr', null, [h('td', { text: s.name }), h('td', null, h('code', { text: s.endpoint })), h('td', { 'class': 'num', text: estimateText(s.estimate, cur) })]);
                })) : null
            ];
            var start = btn(t('ui_start'), { primary: true, icon: 'play', disabled: !S.boot.flags.may_spend, onclick: function (b) {
                b.disabled = true;
                api('POST', '/jobs', { kind: kind, options: options }).then(function (res) {
                    if (!res || res.ok === false) { add(m.body, errorBox(res)); if (needsAccount(res)) { add(m.body, tryButton()); } b.disabled = false; return; }
                    m.close();
                    live(t('ui_job_started'));
                    refreshJobs().then(function () { if (after) { after(res.job); } else { go('jobs'); } });
                });
            } });
            m = modal(t('kind_' + kind), body, [start]);
        });
    }

    function jobAction(job, action) {
        return api('POST', '/jobs/' + encodeURIComponent(job.uuid) + '/' + action, {}).then(function (r) {
            if (!r || r.ok === false) { notice($('sx-page-error'), 'error', errMsg(r)); }
            return refreshJobs();
        });
    }

    /** Back from the gateway's consent page: `?gateway=connected|failed&message=`, shown once and removed from the address. */
    function connectFlash() {
        var query;
        try { query = new URLSearchParams(location.search); } catch (e) { return; }
        var flag = query.get('gateway');
        if (!flag) { return; }
        var msg = query.get('message') || '';
        try { history.replaceState(null, '', location.pathname + location.hash); } catch (e) { /* framed */ }
        setTimeout(function () { notice($('sx-page-error'), flag === 'connected' ? 'ok' : 'error', msg || (flag === 'connected' ? t('ui_gateway_connected') : t('error_unknown'))); }, 0);
    }

    function start() {
        var hash = String(location.hash || '').replace('#', '');
        if (hash) { S.tab = hash; }
        connectFlash();
        reloadBoot();
        // Back from ai.artur.work's tab, where the key may just have been deleted or the balance topped up.
        window.addEventListener('focus', function () { if (S.boot) { checkGatewayKey(true); } });
    }
@endverbatim
