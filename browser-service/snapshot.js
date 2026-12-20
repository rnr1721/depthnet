/**
 * Page snapshot — runs inside the page (page.evaluate).
 *
 * Each interactive element (input, button, link) is tagged in the live DOM
 * with data-dn-ref="N" and shown to the agent under that number. Tagging in
 * the DOM means the mapping survives reflows and never desyncs from a
 * separately stored index; Playwright's CSS engine pierces open shadow roots,
 * so [data-dn-ref="N"] finds elements inside web components too.
 *
 * Text:
 *   - read from the live, rendered DOM (innerText of a detached clone loses
 *     line breaks between blocks and includes hidden text);
 *   - from <main>/[role=main] when the page has one, otherwise from <body>
 *     with navigation, header, footer and asides left out;
 *   - a window of `textLimit` chars. By default the window starts at the
 *     first text visible in the viewport, so scrolling reads on. `textOffset`
 *     picks an explicit position (the read action).
 *
 * Images (img, role=img, canvas, video posters of at least 40×40) get numbers
 * after the links, so `look N` can show one to the model.
 *
 * Elements: those in or just below the viewport come first, so a scrolled
 * page numbers what the agent is looking at; totals are reported so the
 * agent knows there are more.
 *
 * @param {{ textLimit: number, linksLimit: number, buttonsLimit: number,
 *           inputsLimit: number, textOffset: number|null, textOnly: boolean }} opts
 */
export function pageSnapshot(opts) {
    const { textLimit, linksLimit, buttonsLimit, inputsLimit, imagesLimit, textOffset, textOnly } = opts;

    // ── Roots: document + open shadow roots ─────────────────────────────────
    const roots = [document];
    {
        const stack = [document];
        let guard = 0;
        while (stack.length && guard < 500) {
            const r = stack.pop();
            for (const el of r.querySelectorAll('*')) {
                if (el.shadowRoot) {
                    roots.push(el.shadowRoot);
                    stack.push(el.shadowRoot);
                    guard++;
                }
            }
        }
    }
    const deepAll = (selector) => {
        const out = [];
        for (const r of roots) out.push(...r.querySelectorAll(selector));
        return out;
    };

    deepAll('[data-dn-ref]').forEach(el => el.removeAttribute('data-dn-ref'));

    const vh = window.innerHeight;
    const vw = window.innerWidth;

    const isVisible = (el) => {
        const rect = el.getBoundingClientRect();
        if (rect.width === 0 && rect.height === 0) return false;
        if (typeof el.checkVisibility === 'function') {
            return el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true });
        }
        const style = window.getComputedStyle(el);
        return style.visibility !== 'hidden' && style.display !== 'none' && style.opacity !== '0';
    };

    // 0 = in the viewport, 1 = within one screen below, 2 = elsewhere
    const proximity = (el) => {
        const r = el.getBoundingClientRect();
        if (r.bottom > 0 && r.top < vh && r.right > 0 && r.left < vw) return 0;
        if (r.top >= vh && r.top < vh * 2) return 1;
        return 2;
    };

    /** Keep `limit` items, nearest to the view first, then back in page order. */
    const pick = (items, limit) => {
        const scored = items.map((it, i) => ({ it, i, p: proximity(it.el) }));
        scored.sort((a, b) => a.p - b.p || a.i - b.i);
        return scored.slice(0, limit).sort((a, b) => a.i - b.i).map(s => s.it);
    };

    const clean = (s, n) => String(s || '').replace(/\s+/g, ' ').trim().slice(0, n);

    const textById = (ids) => ids.split(/\s+/)
        .map(id => document.getElementById(id))
        .filter(Boolean)
        .map(n => n.innerText || n.textContent || '')
        .join(' ');

    const labelOf = (el) => {
        const aria = el.getAttribute('aria-label');
        if (aria) return clean(aria, 80);
        const by = el.getAttribute('aria-labelledby');
        if (by) {
            const t = clean(textById(by), 80);
            if (t) return t;
        }
        if (el.labels && el.labels.length) {
            const t = clean(el.labels[0].innerText || el.labels[0].textContent, 80);
            if (t) return t;
        }
        const title = el.getAttribute('title');
        if (title) return clean(title, 80);
        return clean(el.getAttribute('name') || el.getAttribute('id') || '', 80);
    };

    // ── Modal detection ──────────────────────────────────────────────────────
    // A large fixed element covering the centre = a dialog/overlay is open.
    // Surfaced as a flag; nothing underneath is hidden — what's reachable is
    // the agent's judgement.
    const modalOpen = (() => {
        let node = document.elementFromPoint(vw / 2, vh / 2);
        while (node && node !== document.body) {
            const style = window.getComputedStyle(node);
            if (style.position === 'fixed') {
                const rect = node.getBoundingClientRect();
                if (rect.width >= vw * 0.6 && rect.height >= vh * 0.6) return true;
            }
            node = node.parentElement;
        }
        return !!document.querySelector('dialog[open][aria-modal="true"], dialog[open]:modal');
    })();

    // ── Text ─────────────────────────────────────────────────────────────────
    const mains = Array.from(document.querySelectorAll('main, [role=main]')).filter(isVisible);
    const textRoot = mains.length === 1 ? mains[0] : document.body;

    const readText = () => {
        if (textRoot !== document.body) return textRoot.innerText || '';

        // Hide chrome-of-the-site for one synchronous read. No frame is
        // painted in between; the scroll position is put back exactly.
        const sx = window.scrollX, sy = window.scrollY;
        const noise = document.querySelectorAll(
            'header:not(article header, main header, section header), '
            + 'footer:not(article footer, main footer, section footer), '
            + 'nav, aside, [role=navigation], [role=banner], [role=contentinfo], [role=complementary]'
        );
        noise.forEach(el => el.setAttribute('data-dn-noise', ''));
        const style = document.createElement('style');
        style.textContent = '[data-dn-noise]{display:none!important}';
        document.documentElement.appendChild(style);
        let t = '';
        try {
            t = document.body.innerText || '';
        } finally {
            style.remove();
            noise.forEach(el => el.removeAttribute('data-dn-noise'));
            if (window.scrollX !== sx || window.scrollY !== sy) {
                window.scrollTo({ left: sx, top: sy, behavior: 'instant' });
            }
        }
        // Nothing left (a page that is all header/nav): take everything.
        return t.trim() ? t : (document.body.innerText || '');
    };

    const fullText = readText()
        .replace(/[ \t\u00a0]+\n/g, '\n')
        .replace(/\n{3,}/g, '\n\n')
        .trim();

    /** Where in fullText does the visible part of the page begin? */
    const viewportAnchor = () => {
        if (window.scrollY < 40) return 0;
        const walker = document.createTreeWalker(textRoot, NodeFilter.SHOW_TEXT);
        const range = document.createRange();
        let node, n = 0;
        while ((node = walker.nextNode()) && n++ < 30000) {
            const raw = node.nodeValue;
            if (!raw || raw.trim().length < 12) continue;
            range.selectNodeContents(node);
            const r = range.getBoundingClientRect();
            if (r.height === 0 || r.bottom <= 0) continue;
            if (r.top >= vh) break;
            const snippet = raw.replace(/\s+/g, ' ').trim();
            for (const len of [60, 30, 15]) {
                const idx = fullText.indexOf(snippet.slice(0, len));
                if (idx >= 0) return fullText.lastIndexOf('\n', idx) + 1;
            }
        }
        // Fallback: proportional to the scroll position.
        const h = document.documentElement.scrollHeight || 1;
        const approx = Math.floor(fullText.length * (window.scrollY / h));
        return fullText.lastIndexOf('\n', approx) + 1;
    };

    let start = textOffset !== null && textOffset !== undefined
        ? Math.max(0, Math.min(textOffset, fullText.length))
        : viewportAnchor();
    // Reading past the end: say so instead of repeating the last part.
    const pastEnd = start >= fullText.length && fullText.length > 0 && textOffset !== null && textOffset !== undefined;
    if (start >= fullText.length && !pastEnd) start = Math.max(0, fullText.length - textLimit);

    let end = Math.min(fullText.length, start + textLimit);
    if (end < fullText.length) {
        // Don't cut mid-word: back up to the last line break / space.
        const nl = fullText.lastIndexOf('\n', end);
        const sp = fullText.lastIndexOf(' ', end);
        const cut = nl > start + textLimit * 0.6 ? nl : (sp > start + textLimit * 0.6 ? sp : end);
        end = cut;
    }
    const text = pastEnd ? '' : fullText.slice(start, end).trim();

    const base = {
        text,
        textStart: start,
        textEnd: end,
        textTotal: fullText.length,
        textTruncated: start > 0 || end < fullText.length,
        textPastEnd: pastEnd,
        modalOpen,
        scrollY: Math.round(window.scrollY),
        scrollHeight: Math.round(document.documentElement.scrollHeight),
        viewportHeight: Math.round(vh),
    };

    if (textOnly) {
        return { ...base, textOnly: true, links: [], inputs: [], buttons: [], images: [] };
    }

    // ── Inputs ───────────────────────────────────────────────────────────────
    const taken = new Set();
    const NON_TEXT = ['hidden', 'submit', 'button', 'reset', 'image'];
    const inputCandidates = deepAll(
        'input, textarea, select, [contenteditable=""], [contenteditable="true"], '
        + '[contenteditable="plaintext-only"], [role=textbox], [role=searchbox], [role=combobox], '
        + '[role=checkbox], [role=switch], [role=radio]'
    ).filter(el => {
        if (el.tagName === 'INPUT' && NON_TEXT.includes((el.getAttribute('type') || '').toLowerCase())) return false;
        // Nested editables: only the outermost one is an input.
        if (el.isContentEditable && el.parentElement && el.parentElement.isContentEditable) return false;
        // role=combobox wrapping a real input: the input itself is listed.
        if (el.matches('[role]') && el.querySelector('input, textarea, select')) return false;
        if (isVisible(el)) return true;
        // Custom-styled checkboxes hide the real input and show its label.
        const t = (el.getAttribute('type') || '').toLowerCase();
        return el.tagName === 'INPUT' && (t === 'checkbox' || t === 'radio')
            && el.labels && el.labels.length > 0 && isVisible(el.labels[0]);
    });

    const inputItems = inputCandidates.map(el => ({ el }));
    const chosenInputs = pick(inputItems, inputsLimit);

    // ── Buttons ──────────────────────────────────────────────────────────────
    const buttonItems = deepAll('button, input[type=submit], input[type=button], input[type=reset], input[type=image], [role=button], summary')
        .filter(el => !inputCandidates.includes(el) && isVisible(el))
        .map(el => ({
            el,
            text: clean(el.innerText || el.textContent || el.getAttribute('value')
                || el.getAttribute('aria-label') || el.getAttribute('title') || el.getAttribute('alt'), 60),
        }))
        .filter(b => b.text.length > 0);
    const chosenButtons = pick(buttonItems, buttonsLimit);

    // ── Links ────────────────────────────────────────────────────────────────
    const seenLinks = new Set();
    const linkItems = [];
    for (const a of deepAll('a[href]')) {
        const href = a.getAttribute('href');
        if (!href || href.startsWith('#') || href.startsWith('javascript:')) continue;
        if (a.matches('[role=button]')) continue; // already a button
        const label = clean(a.innerText || a.textContent || a.getAttribute('aria-label')
            || a.getAttribute('title') || a.querySelector('img[alt]')?.getAttribute('alt'), 80);
        if (!label || !isVisible(a)) continue;
        let abs;
        try { abs = new URL(href, location.href).href; } catch (_) { abs = href; }
        const key = abs + '|' + label;
        if (seenLinks.has(key)) continue;
        seenLinks.add(key);
        linkItems.push({ el: a, text: label, url: abs });
    }
    const chosenLinks = pick(linkItems, linksLimit);

    // ── Images: pictures big enough to matter, to look at with `look N` ──────
    const imageItems = [];
    for (const el of deepAll('img, [role=img], canvas, video[poster]')) {
        const r = el.getBoundingClientRect();
        if (r.width < 40 || r.height < 40 || !isVisible(el)) continue;
        let label = clean(el.getAttribute('alt') || el.getAttribute('aria-label') || el.getAttribute('title'), 80);
        if (!label && el.tagName === 'IMG') {
            try {
                label = decodeURIComponent(new URL(el.currentSrc || el.src, location.href).pathname.split('/').pop() || '');
            } catch (_) { }
            label = clean(label, 60);
        }
        if (!label) label = el.tagName === 'CANVAS' ? '(canvas)' : el.tagName === 'VIDEO' ? '(video)' : '(image)';
        imageItems.push({ el, text: label, size: `${Math.round(r.width)}×${Math.round(r.height)}` });
    }
    const chosenImages = pick(imageItems, imagesLimit ?? 10);

    // ── Number them: inputs → buttons → links, gap-free ──────────────────────
    let refCounter = 0;
    const assignRef = (el) => {
        const ref = String(++refCounter);
        el.setAttribute('data-dn-ref', ref);
        taken.add(el);
        return ref;
    };

    const inputs = chosenInputs.map(({ el }) => {
        const tag = el.tagName.toLowerCase();
        const role = (el.getAttribute('role') || '').toLowerCase();
        let type, value = '', checked = null, options = null;

        if (tag === 'select') {
            type = el.multiple ? 'multiselect' : 'select';
            value = clean(Array.from(el.selectedOptions).map(o => o.text).join(', '), 60);
            const all = Array.from(el.options).map(o => clean(o.text, 40)).filter(Boolean);
            options = all.slice(0, 12);
            if (all.length > 12) options.push(`… ${all.length - 12} more`);
        } else if (tag === 'textarea') {
            type = 'textarea';
            value = el.value || '';
        } else if (tag === 'input') {
            type = (el.getAttribute('type') || 'text').toLowerCase();
            if (type === 'checkbox' || type === 'radio') {
                checked = !!el.checked;
            } else if (type === 'password') {
                // Never echo secrets into the agent's context (and from there
                // into the DB and logs): show only that something is entered.
                value = el.value ? '••••••' : '';
            } else {
                value = el.value || '';
            }
        } else if (['checkbox', 'switch', 'radio'].includes(role)) {
            type = role;
            checked = el.getAttribute('aria-checked') === 'true';
        } else {
            type = el.isContentEditable ? 'editable' : (role || 'textbox');
            value = el.innerText || el.textContent || '';
        }

        return {
            ref: assignRef(el),
            type,
            name: labelOf(el),
            placeholder: clean(el.getAttribute('placeholder') || el.getAttribute('aria-placeholder')
                || el.dataset?.placeholder, 60),
            value: clean(value, 60),
            checked,
            options,
            disabled: !!(el.disabled || el.getAttribute('aria-disabled') === 'true'),
        };
    });

    const buttons = chosenButtons.map(b => ({
        ref: assignRef(b.el),
        text: b.text,
        disabled: !!(b.el.disabled || b.el.getAttribute('aria-disabled') === 'true'),
    }));

    const links = chosenLinks.map(l => ({ ref: assignRef(l.el), text: l.text, url: l.url }));

    const images = chosenImages.map(im => ({ ref: assignRef(im.el), text: im.text, size: im.size }));

    return {
        ...base,
        inputs,
        buttons,
        links,
        images,
        imagesTotal: imageItems.length,
        inputsTotal: inputItems.length,
        buttonsTotal: buttonItems.length,
        linksTotal: linkItems.length,
    };
}

/**
 * Find text on the page like Ctrl+F: scroll the nth match into view.
 * Runs inside the page.
 *
 * @returns {{ total: number, found: boolean, snippets: string[] }}
 */
export function pageFind({ query, nth }) {
    const q = String(query);
    const hay = (document.body.innerText || '');
    const lower = hay.toLowerCase();
    const needle = q.toLowerCase();

    const positions = [];
    let i = lower.indexOf(needle);
    while (i >= 0 && positions.length < 500) {
        positions.push(i);
        i = lower.indexOf(needle, i + Math.max(1, needle.length));
    }

    const snippets = positions.slice(0, 5).map(p => {
        const a = Math.max(0, p - 80), b = Math.min(hay.length, p + needle.length + 80);
        return (a > 0 ? '…' : '') + hay.slice(a, b).replace(/\s+/g, ' ').trim() + (b < hay.length ? '…' : '');
    });

    let found = false;
    const sel = window.getSelection();
    if (positions.length && sel && typeof window.find === 'function') {
        sel.removeAllRanges();
        const r = document.createRange();
        r.setStart(document.body, 0);
        r.collapse(true);
        sel.addRange(r);
        for (let k = 0; k < nth; k++) {
            // (string, caseSensitive, backwards, wrapAround, wholeWord, searchInFrames)
            found = window.find(q, false, false, false, false, false);
            if (!found) break;
        }
        if (found && sel.rangeCount) {
            const node = sel.getRangeAt(0).startContainer;
            const el = node.nodeType === 1 ? node : node.parentElement;
            el?.scrollIntoView({ block: 'center', behavior: 'instant' });
        }
        sel.removeAllRanges();
    }

    return { total: positions.length, found, snippets };
}

/**
 * Draw the snapshot numbers onto the page for a screenshot ("set of marks"):
 * an outline and a label per numbered element, so the model can match what
 * it sees to the numbers it acts on. Uses the refs of the latest snapshot.
 * Runs inside the page; removeMarks() takes it all away again.
 *
 * @returns {number} how many marks were drawn
 */
export function drawMarks({ fullPage }) {
    document.getElementById('__dn_marks')?.remove();

    const roots = [document];
    for (let i = 0; i < roots.length && i < 500; i++) {
        for (const el of roots[i].querySelectorAll('*')) if (el.shadowRoot) roots.push(el.shadowRoot);
    }
    const els = [];
    for (const r of roots) els.push(...r.querySelectorAll('[data-dn-ref]'));

    const layer = document.createElement('div');
    layer.id = '__dn_marks';
    layer.style.cssText = 'position:absolute;left:0;top:0;width:0;height:0;z-index:2147483647;pointer-events:none;';

    const vh = window.innerHeight, vw = window.innerWidth;
    let n = 0;
    for (const el of els) {
        const r = el.getBoundingClientRect();
        if (r.width === 0 && r.height === 0) continue;
        if (!fullPage && (r.bottom < 0 || r.top > vh || r.right < 0 || r.left > vw)) continue;
        const top = r.top + window.scrollY, left = r.left + window.scrollX;

        const box = document.createElement('div');
        box.style.cssText = `position:absolute;left:${left}px;top:${top}px;width:${r.width}px;height:${r.height}px;`
            + 'outline:2px solid #e8178a;outline-offset:0;box-sizing:border-box;';
        const tag = document.createElement('div');
        tag.textContent = el.getAttribute('data-dn-ref');
        tag.style.cssText = `position:absolute;left:${Math.max(0, left - 2)}px;top:${Math.max(0, top - 16)}px;`
            + 'background:#e8178a;color:#fff;font:bold 12px/14px monospace;padding:1px 4px;border-radius:3px;'
            + 'white-space:nowrap;';
        layer.append(box, tag);
        n++;
    }
    document.documentElement.appendChild(layer);
    return n;
}

export function removeMarks() {
    document.getElementById('__dn_marks')?.remove();
}
