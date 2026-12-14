/**
 * Shoutbox toolbar, edit/delete, reactions and SSE live-updates.
 */

var SHOUT_LANG_DATA = window.SHOUT_LANG || {};

function shoutboxT(key, fallback) {
    return SHOUT_LANG_DATA[key] || fallback;
}

function shoutboxLayer() {
    if (window.layer) { return window.layer; }
    try {
        if (window.parent && window.parent !== window && window.parent.layer) {
            return window.parent.layer;
        }
    } catch (e) {}
    return null;
}

function shoutboxAlert(msg) {
    var l = shoutboxLayer();
    if (l && typeof l.alert === 'function') {
        l.alert(msg);
        return;
    }
    var dlg = document.createElement('dialog');
    dlg.className = 'nx-modal';
    var box = document.createElement('div');
    box.className = 'nx-modal__box';
    var body = document.createElement('div');
    body.className = 'nx-modal__body';
    body.textContent = msg;
    var btns = document.createElement('div');
    btns.className = 'nx-modal__btns nx-modal__btns--right';
    var ok = document.createElement('button');
    ok.type = 'button';
    ok.className = 'nx-modal__btn';
    ok.textContent = 'OK';
    ok.addEventListener('click', function () { dlg.close(); });
    btns.appendChild(ok);
    box.appendChild(body);
    box.appendChild(btns);
    dlg.appendChild(box);
    dlg.addEventListener('close', function () { dlg.remove(); });
    document.body.appendChild(dlg);
    dlg.showModal();
}

function shoutboxPrompt(opts, onOk, onCancel) {
    var l = shoutboxLayer();
    if (l && typeof l.prompt === 'function') {
        l.prompt(opts, onOk, onCancel);
        return;
    }
    var multi = Array.isArray(opts.fields) && opts.fields.length > 0;
    var specs = multi ? opts.fields : [{
        name: 'value',
        label: opts.label || '',
        value: opts.value || '',
        required: !!opts.required,
        type: opts.type || 'text'
    }];
    var dlg = document.createElement('dialog');
    dlg.className = 'nx-modal';
    var box = document.createElement('div');
    box.className = 'nx-modal__box';
    var header = document.createElement('div');
    header.className = 'nx-modal__header';
    var h2 = document.createElement('h2');
    h2.className = 'nx-modal__title';
    h2.textContent = opts.title || 'Input';
    header.appendChild(h2);
    box.appendChild(header);
    var body = document.createElement('div');
    body.className = 'nx-modal__body';
    var form = document.createElement('form');
    form.className = 'nx-modal__form';
    var inputs = [];
    var idPrefix = 'nx-shout-prompt-' + Date.now() + '-';
    specs.forEach(function (spec, i) {
        var field = document.createElement('div');
        field.className = 'nx-field';
        var id = idPrefix + i;
        if (spec.label) {
            var lbl = document.createElement('label');
            lbl.className = 'nx-field__label';
            lbl.setAttribute('for', id);
            lbl.textContent = spec.label;
            field.appendChild(lbl);
        }
        var inp = document.createElement('input');
        inp.id = id;
        inp.type = spec.type || 'text';
        inp.className = 'nx-field__input';
        inp.value = spec.value || '';
        if (spec.placeholder) { inp.placeholder = spec.placeholder; }
        if (spec.required) { inp.required = true; }
        field.appendChild(inp);
        form.appendChild(field);
        inputs.push({ el: inp, spec: spec });
    });
    body.appendChild(form);
    box.appendChild(body);
    var btns = document.createElement('div');
    btns.className = 'nx-modal__btns nx-modal__btns--right';
    var settled = false;
    function submit() {
        var values = {};
        for (var i = 0; i < inputs.length; i++) {
            var item = inputs[i];
            var val = item.el.value.trim();
            var empty = val === '' || (item.spec.disallowBareScheme && /^https?:\/\/$/i.test(val));
            if (item.spec.required && empty) {
                item.el.focus();
                return;
            }
            values[item.spec.name] = item.el.value;
        }
        settled = true;
        dlg.close();
        if (onOk) { onOk(multi ? values : inputs[0].el.value); }
    }
    var okBtn = document.createElement('button');
    okBtn.type = 'button';
    okBtn.className = 'nx-modal__btn';
    okBtn.textContent = 'OK';
    okBtn.addEventListener('click', submit);
    var cancelBtn = document.createElement('button');
    cancelBtn.type = 'button';
    cancelBtn.className = 'nx-modal__btn';
    cancelBtn.textContent = 'Cancel';
    cancelBtn.addEventListener('click', function () { dlg.close(); });
    form.addEventListener('submit', function (e) { e.preventDefault(); submit(); });
    form.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.isComposing && e.keyCode !== 229 && e.target && e.target.tagName === 'INPUT') {
            e.preventDefault();
            submit();
        }
    });
    btns.appendChild(okBtn);
    btns.appendChild(cancelBtn);
    box.appendChild(btns);
    dlg.appendChild(box);
    dlg.addEventListener('close', function () {
        dlg.remove();
        if (!settled && onCancel) { onCancel(); }
    });
    document.body.appendChild(dlg);
    dlg.showModal();
    if (inputs.length > 0) {
        inputs[0].el.focus();
        if (inputs[0].el.value) { inputs[0].el.select(); }
    }
}

function shoutboxSerialize(obj, prefix) {
    var str = [];
    for (var p in obj) {
        if (!obj.hasOwnProperty(p)) { continue; }
        var k = prefix ? prefix + '[' + encodeURIComponent(p) + ']' : encodeURIComponent(p);
        var v = obj[p];
        if (v === null || v === undefined) {
            str.push(k + '=');
        } else if (typeof v === 'object') {
            str.push(shoutboxSerialize(v, k));
        } else {
            str.push(k + '=' + encodeURIComponent(v));
        }
    }
    return str.join('&');
}

function shoutboxPost(action, params, onSuccess) {
    if (typeof params === 'object' && params !== null && typeof SHOUT_CSRF !== 'undefined') {
        params.csrf = SHOUT_CSRF;
    }
    var cb = function (response) {
        if (response && response.ret === 0) {
            if (typeof onSuccess === 'function') { onSuccess(response); }
            else if (onSuccess === true) { shoutboxRefresh(); }
        } else {
            shoutboxAlert(response && response.msg ? response.msg : shoutboxT('requestFailed', 'Request failed'));
        }
    };

    var xhr = new XMLHttpRequest();
    xhr.open('POST', '/ajax', true);
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    if (csrfMeta) {
        xhr.setRequestHeader('X-CSRF-TOKEN', csrfMeta.getAttribute('content'));
    }
    xhr.onreadystatechange = function () {
        if (xhr.readyState !== 4) { return; }
        if (xhr.status >= 200 && xhr.status < 300) {
            try {
                cb(JSON.parse(xhr.responseText));
            } catch (e) {
                shoutboxAlert(shoutboxT('invalidResponse', 'Invalid response'));
            }
        } else {
            shoutboxAlert(shoutboxT('requestFailed', 'Request failed'));
        }
    };
    var data = { action: action, params: params || {} };
    xhr.send(shoutboxSerialize(data));
}

function shoutboxWrap(tag, form, field) {
    var ta = document.forms[form].elements[field];
    if (!ta) { return; }
    var start = '[' + tag + ']';
    var end = '[/' + tag + ']';
    shoutboxInsertAt(ta, start, end);
    ta.focus();
}

function shoutboxSpoiler(form, field) {
    var ta = document.forms[form].elements[field];
    if (!ta) { return; }
    shoutboxPrompt({
        title: 'Spoiler',
        label: shoutboxT('spoilerTitle', 'Spoiler title (optional):')
    }, function (title) {
        var trimmed = (title || '').trim();
        var start = trimmed ? '[spoiler=' + trimmed + ']' : '[spoiler]';
        shoutboxInsertAt(ta, start, '[/spoiler]');
        ta.focus();
    }, function () { ta.focus(); });
}

function shoutboxQuote(form, field) {
    var ta = document.forms[form].elements[field];
    if (!ta) { return; }
    shoutboxPrompt({
        title: 'Quote',
        label: shoutboxT('quoteAuthor', 'Quote author (optional):')
    }, function (author) {
        var trimmed = (author || '').trim();
        var start = trimmed ? '[quote=' + trimmed + ']' : '[quote]';
        shoutboxInsertAt(ta, start, '[/quote]');
        ta.focus();
    }, function () { ta.focus(); });
}

function shoutboxLink(form, field) {
    var ta = document.forms[form].elements[field];
    if (!ta) { return; }
    var sel = typeof ta.selectionStart === 'number' ? ta.value.slice(ta.selectionStart, ta.selectionEnd) : '';
    shoutboxPrompt({
        title: 'URL',
        fields: [
            { name: 'url', label: shoutboxT('url', 'URL:'), value: '', placeholder: 'https://', required: true, disallowBareScheme: true, type: 'url' },
            { name: 'text', label: shoutboxT('linkText', 'Link text (optional):'), value: sel }
        ]
    }, function (vals) {
        var url = (vals.url || '').trim();
        if (!url) { return; }
        var text = (vals.text || '').trim() || url;
        var ins = '[url=' + url + ']' + text + '[/url]';
        if (typeof ta.selectionStart !== 'undefined') {
            var ss = ta.selectionStart;
            var se = ta.selectionEnd;
            ta.value = ta.value.substring(0, ss) + ins + ta.value.substring(se);
            ta.setSelectionRange(ss + ins.length, ss + ins.length);
        } else {
            ta.value += ins;
        }
        shoutboxNotify(ta);
        ta.focus();
    }, function () { ta.focus(); });
}

function shoutboxNotify(ta) {
    // wire:model only syncs on a real input event — DOM-level writes must re-fire it.
    ta.dispatchEvent(new Event('input', { bubbles: true }));
}

function shoutboxInsertAt(ta, before, after) {
    if (typeof ta.selectionStart !== 'undefined') {
        var ss = ta.selectionStart;
        var se = ta.selectionEnd;
        var sel = ta.value.substring(ss, se);
        var ins = before + sel + after;
        ta.value = ta.value.substring(0, ss) + ins + ta.value.substring(se);
        if (sel === '') {
            ta.setSelectionRange(ss + before.length, ss + before.length);
        } else {
            ta.setSelectionRange(ss, ss + ins.length);
        }
    } else {
        ta.value += before + after;
    }
    shoutboxNotify(ta);
}

function shoutReply(nick) {
    try {
        var input = document.forms && document.forms['shbox'] && document.forms['shbox'].shbox_text;
        if (!input) { return false; }
        var prefix = '@' + nick + ', ';
        var val = input.value || '';
        if (val.indexOf(prefix) !== 0) {
            input.value = prefix + val;
            shoutboxNotify(input);
        }
        input.focus();
        try { input.setSelectionRange(input.value.length, input.value.length); } catch (e) {}
    } catch (e) {}
    return false;
}

function shoutboxToggleEmoji(form, field) {
    var panel = document.getElementById('shoutbox-emoji-panel');
    if (!panel) { return; }
    panel.style.display = (panel.style.display === 'none' || panel.style.display === '') ? 'block' : 'none';
}

function shoutboxEdit(id) {
    var row = document.getElementById('shout-msg-' + id);
    if (!row) { return; }
    if (row.getAttribute('data-editing') === '1') { return; }
    row.setAttribute('data-editing', '1');
    row.setAttribute('data-original', row.innerHTML);

    var raw = row.getAttribute('data-raw');
    var text = (raw !== null && raw !== '') ? raw : '';
    if (text === '') {
        var tmp = document.createElement('div');
        tmp.innerHTML = row.innerHTML;
        text = tmp.textContent || tmp.innerText || '';
    }

    var html = '<span class="shoutbox-editing">' +
        '<input type="text" id="shout-edit-text-' + id + '" value="' + shoutboxEscapeHtml(text) + '" />' +
        '<button type="button" class="nx-btn nx-btn--primary" data-shout-save="' + id + '">Save</button>' +
        '<button type="button" class="nx-btn nx-btn--primary" data-shout-cancel="' + id + '">Cancel</button>' +
        '</span>';
    row.innerHTML = html;
    var input = document.getElementById('shout-edit-text-' + id);
    if (input) { input.focus(); input.setSelectionRange(input.value.length, input.value.length); }
}

function shoutboxEscapeHtml(text) {
    return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function shoutboxCancelEdit(id) {
    var row = document.getElementById('shout-msg-' + id);
    if (!row) { return; }
    row.innerHTML = row.getAttribute('data-original') || '';
    row.removeAttribute('data-editing');
    row.removeAttribute('data-original');
}

function shoutboxSaveEdit(id) {
    var input = document.getElementById('shout-edit-text-' + id);
    if (!input) { return; }
    var text = input.value.replace(/^\s+|\s+$/g, '');
    if (text === '') { return; }
    shoutboxPost('shoutboxEdit', { id: id, text: text }, true);
}

function shoutboxDelete(id) {
    var msg = shoutboxT('confirmDelete', 'Delete this shout?');
    var lyr = (window.layer && typeof window.layer.confirm === 'function') ? window.layer
        : (window.parent && window.parent.layer && typeof window.parent.layer.confirm === 'function') ? window.parent.layer
        : null;
    if (lyr) {
        lyr.confirm(msg, {title: 'Info', btn: ['Yes', 'Cancel'], btnAlign: 'c'}, function () {
            shoutboxPost('shoutboxDelete', { id: id }, true);
        });
    } else if (confirm(msg)) {
        shoutboxPost('shoutboxDelete', { id: id }, true);
    }
}

function shoutboxReact(id, emoji) {
    shoutboxPost('shoutboxReact', { id: id, reaction: emoji }, true);
}

function shoutboxToggleReactionPicker(id) {
    var picker = document.getElementById('shout-reaction-picker-' + id);
    if (!picker) { return; }
    var isHidden = picker.style.display === 'none' || picker.style.display === '';
    if (isHidden) {
        // Close any other open picker first.
        var openPickers = document.querySelectorAll('.shout-reaction-picker');
        for (var i = 0; i < openPickers.length; i++) {
            openPickers[i].style.display = 'none';
        }
        picker.style.display = 'inline-flex';
    } else {
        picker.style.display = 'none';
    }
    var toggle = document.querySelector('button[data-shout-picker="' + id + '"]');
    if (toggle) {
        toggle.setAttribute('aria-expanded', isHidden ? 'true' : 'false');
    }
    // Other pickers closed above need their toggles reset too.
    var otherToggles = document.querySelectorAll('button[data-shout-picker]:not([data-shout-picker="' + id + '"])');
    if (isHidden) {
        for (var j = 0; j < otherToggles.length; j++) {
            otherToggles[j].setAttribute('aria-expanded', 'false');
        }
    }
}

function shoutboxRefresh() {
    var c = document.getElementById('shoutbox-content');
    if (c && typeof shoutPoll === 'function') {
        shoutPoll();
        return;
    }
    window.location.reload();
}

var shoutboxEventSource = null;
var shoutSseFails = 0;
var shoutReconnectTimer = null;
var shoutLastId = 0;
var shoutType = 'shoutbox';
var shoutBus = null;
var shoutIsLeader = false;
var shoutHbTimer = null;
var SHOUT_TAB_ID = 's' + Math.random().toString(36).slice(2) + Date.now().toString(36);
var SHOUT_LEADER_TTL = 12000;
var SHOUT_SSE_MAX_FAILURES = 5;

function shoutLeaderKey() {
    return 'nx_shout_leader_' + shoutType;
}

function shoutReadLeader() {
    try {
        return JSON.parse(localStorage.getItem(shoutLeaderKey()) || 'null');
    } catch (e) {
        return null;
    }
}

function shoutClaim() {
    var now = Date.now();
    var l = shoutReadLeader();
    if (!l || (now - (l.ts || 0)) > SHOUT_LEADER_TTL || l.id === SHOUT_TAB_ID) {
        try {
            localStorage.setItem(shoutLeaderKey(), JSON.stringify({ id: SHOUT_TAB_ID, ts: now }));
        } catch (e) {}
        l = shoutReadLeader();
    }
    return !!(l && l.id === SHOUT_TAB_ID);
}

function shoutRelease() {
    var l = shoutReadLeader();
    if (l && l.id === SHOUT_TAB_ID) {
        try { localStorage.removeItem(shoutLeaderKey()); } catch (e) {}
    }
}

function shoutHeartbeat() {
    var was = shoutIsLeader;
    if (!shoutBus) {
        shoutIsLeader = true;
    } else if (document.hidden) {
        shoutIsLeader = false;
    } else {
        shoutIsLeader = shoutClaim();
    }
    if (shoutIsLeader && !was) {
        shoutSseFails = 0;
        shoutConnect();
    } else if (!shoutIsLeader && was) {
        shoutClose();
        if (shoutReconnectTimer) { clearTimeout(shoutReconnectTimer); shoutReconnectTimer = null; }
    }
}

function shoutClose() {
    if (shoutboxEventSource) {
        try { shoutboxEventSource.close(); } catch (e) {}
        shoutboxEventSource = null;
    }
}

function shoutScheduleReconnect() {
    if (shoutReconnectTimer || !shoutIsLeader || document.hidden) { return; }
    var delay = Math.min(60000, 1000 * Math.pow(2, shoutSseFails));
    delay = Math.floor(delay * (0.5 + Math.random()));
    shoutReconnectTimer = setTimeout(function () {
        shoutReconnectTimer = null;
        shoutConnect();
    }, delay);
}

function shoutConnect() {
    if (!shoutIsLeader || document.hidden) { return; }
    var url = '/web/shoutbox_sse?type=' + encodeURIComponent(shoutType) + '&last_id=' + encodeURIComponent(shoutLastId);
    try {
        shoutboxEventSource = new EventSource(url);
        shoutboxEventSource.onopen = function () { shoutSseFails = 0; };
        shoutboxEventSource.addEventListener('refresh', function (e) {
            // The event id is the newest delivered shout id — keep it as
            // the resume cursor for manual reconnects.
            if (e.lastEventId && /^\d+$/.test(e.lastEventId)) {
                shoutLastId = parseInt(e.lastEventId, 10);
            }
            if (shoutBus) { try { shoutBus.postMessage('refresh'); } catch (err) {} }
            if (typeof shoutPoll === 'function') { shoutPoll(); }
            if (typeof startcountdown === 'function') { try { startcountdown(SHOUT_REFRESH); } catch (err) {} }
        });
        shoutboxEventSource.addEventListener('ping', function () {});
        shoutboxEventSource.onerror = function () {
            shoutClose();
            shoutSseFails++;
            if (shoutSseFails >= SHOUT_SSE_MAX_FAILURES) {
                if (typeof schedulePoll === 'function') { schedulePoll(); }
                return;
            }
            shoutScheduleReconnect();
        };
    } catch (err) {
        shoutSseFails++;
        if (shoutSseFails >= SHOUT_SSE_MAX_FAILURES) {
            if (typeof schedulePoll === 'function') { schedulePoll(); }
            return;
        }
        shoutScheduleReconnect();
    }
}

function shoutboxInitSSE(type, lastId) {
    shoutType = type || 'shoutbox';
    shoutLastId = lastId || 0;
    if (typeof EventSource === 'undefined' || !shoutLastId) {
        if (typeof schedulePoll === 'function') { schedulePoll(); }
        return;
    }
    if (typeof BroadcastChannel !== 'undefined') {
        try {
            shoutBus = new BroadcastChannel('nx-shout-' + shoutType);
            shoutBus.onmessage = function (e) {
                if (e && e.data === 'refresh' && typeof shoutPoll === 'function') {
                    shoutPoll();
                }
            };
        } catch (err) {
            shoutBus = null;
        }
    }
    shoutHeartbeat();
    shoutHbTimer = setInterval(shoutHeartbeat, 4000);
    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            shoutRelease();
            shoutClose();
            if (shoutReconnectTimer) { clearTimeout(shoutReconnectTimer); shoutReconnectTimer = null; }
        } else {
            shoutHeartbeat();
        }
    });
    window.addEventListener('pagehide', shoutRelease);
}

// Init (replaces CSP-blocked <body onload>) + delegated handlers for
// nick-reply links and avatar fallbacks (replacing inline on*=).
document.addEventListener('DOMContentLoaded', function () {
    if (typeof SHOUT_TYPE !== 'undefined') {
        try { if (typeof startcountdown === 'function') { startcountdown(SHOUT_REFRESH); } } catch (e) {}
        try { if (typeof shoutboxInitSSE === 'function') { shoutboxInitSSE(SHOUT_TYPE, SHOUT_LASTID); } } catch (e) {}
        try { if (typeof shoutAttachToggleHandler === 'function') { shoutAttachToggleHandler(); } } catch (e) {}
    }
});

function shoutHasReplyInput() {
    try {
        if (document.forms && document.forms['shbox'] && document.forms['shbox'].shbox_text) { return true; }
        if (window.parent && window.parent !== window && window.parent.document
            && window.parent.document.forms && window.parent.document.forms['shbox']
            && window.parent.document.forms['shbox'].shbox_text) { return true; }
    } catch (err) {}
    return false;
}

document.addEventListener('click', function (e) {
    var link = e.target && e.target.closest ? e.target.closest('a[data-nick]') : null;
    if (link) {
        // Only intercept when a reply input actually exists — on pages
        // without one (history) the nick links are plain profile links.
        if (typeof shoutReply === 'function' && shoutHasReplyInput()) {
            shoutReply(link.getAttribute('data-nick') || '');
            e.preventDefault();
        }
        return;
    }

    // The standalone view binds its own toggle handler on #shoutbox-content
    // which preventDefaults the click — without this guard the document-level
    // binding toggles a second time and the message never expands.
    var toggle = !e.defaultPrevented && e.target && e.target.closest ? e.target.closest('.shout-msg-toggle') : null;
    if (toggle) {
        var msg = toggle.previousSibling;
        while (msg && msg.nodeType === 3) { msg = msg.previousSibling; }
        if (msg) {
            var clamped = msg.classList.toggle('shout-msg-clamped');
            toggle.textContent = clamped ? toggle.getAttribute('data-off') : toggle.getAttribute('data-on');
        }
        e.preventDefault();
    }
});

document.addEventListener('error', function (e) {
    var img = e.target;
    if (img && img.tagName === 'IMG' && img.classList && img.classList.contains('shout-avatar')) {
        var fb = img.getAttribute('data-fallback');
        if (fb && img.src.indexOf(fb) === -1) { img.src = fb; }
    }
}, true);

// Toolbar + reaction delegated bindings (CSP-safe replacements for the
// inline onclick handlers previously emitted by Shoutbox::toolbar()
// and renderReactions()).
document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) { return; }

    var tool = t.closest('button[data-shout-tool]');
    if (tool) {
        var kind = tool.getAttribute('data-shout-tool');
        var form = tool.getAttribute('data-form');
        var field = tool.getAttribute('data-field');
        if (kind === 'wrap' && typeof shoutboxWrap === 'function') {
            shoutboxWrap(tool.getAttribute('data-tag'), form, field);
        } else if (kind === 'spoiler' && typeof shoutboxSpoiler === 'function') {
            shoutboxSpoiler(form, field);
        } else if (kind === 'quote' && typeof shoutboxQuote === 'function') {
            shoutboxQuote(form, field);
        } else if (kind === 'link' && typeof shoutboxLink === 'function') {
            shoutboxLink(form, field);
        } else if (kind === 'emoji' && typeof shoutboxToggleEmoji === 'function') {
            shoutboxToggleEmoji(form, field);
        }
        e.preventDefault();
        return;
    }

    var react = t.closest('button[data-shout-react]');
    if (react) {
        if (typeof shoutboxReact === 'function') {
            shoutboxReact(parseInt(react.getAttribute('data-shout-react'), 10), react.getAttribute('data-emoji'));
        }
        var closePicker = react.getAttribute('data-close-picker');
        if (closePicker && typeof shoutboxToggleReactionPicker === 'function') {
            shoutboxToggleReactionPicker(parseInt(closePicker, 10));
        }
        e.preventDefault();
        return;
    }

    var picker = t.closest('button[data-shout-picker]');
    if (picker && typeof shoutboxToggleReactionPicker === 'function') {
        shoutboxToggleReactionPicker(parseInt(picker.getAttribute('data-shout-picker'), 10));
        e.preventDefault();
        return;
    }
});

// Shout edit/delete action links (were onclick= attributes).
document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) { return; }
    var editLink = t.closest('[data-shout-edit]');
    if (editLink) {
        if (typeof shoutboxEdit === 'function') { shoutboxEdit(parseInt(editLink.getAttribute('data-shout-edit'), 10)); }
        e.preventDefault();
        return;
    }
    var delLink = t.closest('[data-shout-del]');
    if (delLink) {
        if (typeof shoutboxDelete === 'function') { shoutboxDelete(parseInt(delLink.getAttribute('data-shout-del'), 10)); }
        e.preventDefault();
        return;
    }

    var saveBtn = t.closest('button[data-shout-save]');
    if (saveBtn) {
        if (typeof shoutboxSaveEdit === 'function') { shoutboxSaveEdit(parseInt(saveBtn.getAttribute('data-shout-save'), 10)); }
        e.preventDefault();
        return;
    }
    var cancelBtn = t.closest('button[data-shout-cancel]');
    if (cancelBtn) {
        if (typeof shoutboxCancelEdit === 'function') { shoutboxCancelEdit(parseInt(cancelBtn.getAttribute('data-shout-cancel'), 10)); }
        e.preventDefault();
        return;
    }
});

// The index page runs the Livewire shoutbox card instead — its remaining
// DOM-only helpers live in public/js/shoutbox-index.js. This file backs
// the standalone /web/shoutbox document and /web/shoutbox_history only.
