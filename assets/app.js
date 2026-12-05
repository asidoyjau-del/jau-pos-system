            // ── YIELD & ON-DEMAND SCRIPT LOADER ──
            function yieldToMain() {
                if ('scheduler' in window && 'yield' in window.scheduler) {
                    return window.scheduler.yield();
                }
                return new Promise(resolve => setTimeout(resolve, 0));
            }

            const _lazyScripts = new Map();
            function loadExternalScript(src) {
                if (!src) return Promise.reject(new Error('Missing script src'));
                if (_lazyScripts.has(src)) return _lazyScripts.get(src);
                const p = new Promise((resolve, reject) => {
                    const s = document.createElement('script');
                    s.src = src;
                    s.async = true;
                    s.onload = () => resolve();
                    s.onerror = () => {
                        _lazyScripts.delete(src);
                        reject(new Error('Failed to load ' + src));
                    };
                    document.head.appendChild(s);
                });
                _lazyScripts.set(src, p);
                return p;
            }

            function ensureJsBarcodeLoaded() {
                if (typeof JsBarcode !== 'undefined') return Promise.resolve();
                const src = (typeof window.JSBARCODE_URL === 'string' && window.JSBARCODE_URL)
                    ? window.JSBARCODE_URL
                    : (typeof JSBARCODE_URL === 'string' && JSBARCODE_URL ? JSBARCODE_URL : 'assets/jsbarcode.all.min.js');
                return loadExternalScript(src);
            }

            function ensureXlsxLoaded() {
                if (typeof XLSX !== 'undefined') return Promise.resolve();
                return loadExternalScript('https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js');
            }

            function ensureScanLibsLoaded() {
                const tasks = [];
                if (typeof ZXing === 'undefined') {
                    tasks.push(loadExternalScript('https://cdn.jsdelivr.net/npm/@zxing/library@0.19.1/umd/index.min.js'));
                }
                if (typeof jsQR === 'undefined') {
                    tasks.push(loadExternalScript('https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.min.js'));
                }
                return Promise.all(tasks);
            }

            function ensureQzLoaded() {
                if (typeof qz !== 'undefined') return Promise.resolve();
                return loadExternalScript('https://cdn.jsdelivr.net/npm/qz-tray@2.2.6/qz-tray.js');
            }

            // ── API ──
            const API_TIMEOUT_MS = 45000; // generous for slow/free hosting (waking Render containers), finite — requests never hang forever

            // A raw network failure (offline / DNS / connection reset) never reached the
            // server at all, so it's safe to silently retry once — nothing could have
            // been double-processed server-side either way. Our OWN timeout (AbortError)
            // is deliberately NOT retried — surface it right away instead of making the
            // cashier wait twice as long for the same likely outcome.
            async function apiFetch(url, opts = {}, _retried = false) {
                const ctrl = new AbortController();
                const timer = setTimeout(() => ctrl.abort(), API_TIMEOUT_MS);
                try {
                    // cache:'no-store' — belt-and-suspenders alongside the server's
                    // Cache-Control:no-store header, so a phone's browser cache can never
                    // hand back a stale API response (e.g. a deleted category reappearing)
                    // after a hard refresh.
                    const r = await fetch(url, {
                        ...opts,
                        cache: 'no-store',
                        signal: ctrl.signal
                    });
                    clearTimeout(timer);
                    return r;
                } catch (e) {
                    clearTimeout(timer);
                    if (!_retried && e.name !== 'AbortError' && navigator.onLine !== false) {
                        await new Promise(res => setTimeout(res, 1200));
                        return apiFetch(url, opts, true);
                    }
                    throw e;
                }
            }

            function apiErrorMessage(e) {
                if (e && e.name === 'AbortError') return 'Server is taking too long to respond — please try again.';
                if (navigator.onLine === false) return 'You appear to be offline — check your connection and try again.';
                return 'Could not reach the server — check your connection and try again.';
            }
            // ── FAST SESSION CACHE FOR STATIC/NEAR-STATIC LOOKUPS ──
            // Caches get_settings and get_categories in sessionStorage for 60 seconds
            // so page transitions don't make redundant HTTP round-trips.
            const _FAST_CACHE = {
                'get_settings': { key: 'pos_cache_settings', ttl: 60000 },
                'get_categories': { key: 'pos_cache_categories', ttl: 60000 }
            };

            function _readFastCache(action) {
                const conf = _FAST_CACHE[action];
                if (!conf) return null;
                try {
                    const raw = sessionStorage.getItem(conf.key);
                    if (raw) {
                        const parsed = JSON.parse(raw);
                        if (parsed && parsed.data && (Date.now() - (parsed.ts || 0)) < conf.ttl) {
                            return parsed.data;
                        }
                    }
                } catch (e) {}
                return null;
            }

            function _writeFastCache(action, data) {
                const conf = _FAST_CACHE[action];
                if (!conf || !data?.success) return;
                try {
                    sessionStorage.setItem(conf.key, JSON.stringify({ data, ts: Date.now() }));
                } catch (e) {}
            }

            function invalidateFastCache(action) {
                const conf = _FAST_CACHE[action];
                if (conf) {
                    try { sessionStorage.removeItem(conf.key); } catch (e) {}
                }
            }

            // Seed settings cache immediately from server-bootstrapped JSON so initial page
            // views skip a redundant ?api=get_settings round-trip.
            if (window.__BOOT_SETTINGS && window.__BOOT_SETTINGS.success) {
                _writeFastCache('get_settings', window.__BOOT_SETTINGS);
            }

            async function apiGet(action, params = {}) {
                const noParams = !params || Object.keys(params).length === 0;
                if (noParams) {
                    const cached = _readFastCache(action);
                    if (cached) return cached;
                }
                const qs = new URLSearchParams(params).toString();
                const url = API_BASE + action + (qs ? '&' + qs : '');
                try {
                    const r = await apiFetch(url);
                    if (r.status === 401) {
                        location.href = '?page=login';
                        return null;
                    }
                    if (!r.ok) {
                        toast('Server error (' + r.status + ') — please try again', 'error');
                        return null;
                    }
                    const json = await r.json(); // must await inside try/catch, or a malformed response silently fails with no toast at all
                    if (noParams && json?.success) {
                        _writeFastCache(action, json);
                    }
                    return json;
                } catch (e) {
                    toast(apiErrorMessage(e), 'error');
                    return null;
                }
            }

            // ── get_products PERSISTENT CACHE (sessionStorage + Stale-While-Revalidate) ──
            // Stored in sessionStorage so page navigations (?page=dashboard -> ?page=products -> ?page=warehouse)
            // load products INSTANTLY (0 ms) from local cache instead of hitting the database on every page click.
            // When stale (> 30s), it returns the cached data immediately so the page is responsive with zero delay,
            // while silently revalidating with the server in the background.
            const _prodCache = { data: null, ts: 0 };
            const _PROD_CACHE_TTL = 30000; // 30 seconds fresh

            function _readProdSessionCache() {
                try {
                    const raw = sessionStorage.getItem('pos_cache_prods');
                    if (raw) {
                        const parsed = JSON.parse(raw);
                        if (parsed && parsed.data && Array.isArray(parsed.data.data)) {
                            _prodCache.data = parsed.data;
                            _prodCache.ts = parsed.ts || 0;
                            return _prodCache.data;
                        }
                    }
                } catch (e) {}
                return null;
            }

            function _writeProdSessionCache(data, ts) {
                try {
                    sessionStorage.setItem('pos_cache_prods', JSON.stringify({ data, ts }));
                } catch (e) {}
            }

            async function apiGetProducts(force = false, onBackgroundUpdate = null) {
                const now = Date.now();
                if (!_prodCache.data) {
                    _readProdSessionCache();
                }

                // If we have cached data and force is false:
                if (!force && _prodCache.data) {
                    const age = now - _prodCache.ts;
                    if (age < _PROD_CACHE_TTL) {
                        return _prodCache.data; // Fully fresh, return immediately
                    }
                    // Stale-While-Revalidate: return stale data immediately so UI doesn't hang!
                    // Then quietly fetch fresh data in background.
                    setTimeout(async () => {
                        try {
                            const fresh = await apiGet('get_products');
                            if (fresh?.success && Array.isArray(fresh.data)) {
                                _prodCache.data = fresh;
                                _prodCache.ts = Date.now();
                                _writeProdSessionCache(fresh, _prodCache.ts);
                                if (typeof onBackgroundUpdate === 'function') {
                                    onBackgroundUpdate(fresh);
                                }
                            }
                        } catch (e) {}
                    }, 50);
                    return _prodCache.data;
                }

                const result = await apiGet('get_products');
                if (result?.success) {
                    _prodCache.data = result;
                    _prodCache.ts   = now;
                    _writeProdSessionCache(result, now);
                }
                return result;
            }

            function invalidateProdCache() {
                _prodCache.data = null;
                _prodCache.ts   = 0;
                try {
                    sessionStorage.removeItem('pos_cache_prods');
                } catch (e) {}
            }

            async function apiPost(action, body = {}) {
                try {
                    const r = await apiFetch(API_BASE + action, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-Token': CSRF_TOKEN
                        },
                        body: JSON.stringify(body)
                    });
                    if (r.status === 401) {
                        location.href = '?page=login';
                        return null;
                    }
                    if (!r.ok) {
                        toast('Server error (' + r.status + ') — please try again', 'error');
                        return null;
                    }
                    const json = await r.json();
                    if (json?.success) {
                        const PROD_MUTATIONS = [
                            'add_product', 'update_product', 'delete_product', 
                            'add_transaction', 'void_order_items', 'delete_transaction', 'delete_all_transactions',
                            'quick_restock', 'adjust_stock_pullout', 'add_warehouse_movement', 'add_delivery', 'transfer_to_store'
                        ];
                        const SETTINGS_MUTATIONS = ['save_settings', 'upload_shop_logo', 'remove_shop_logo'];
                        const CATEGORY_MUTATIONS = ['add_category', 'delete_category'];

                        if (PROD_MUTATIONS.includes(action)) invalidateProdCache();
                        if (SETTINGS_MUTATIONS.includes(action)) invalidateFastCache('get_settings');
                        if (CATEGORY_MUTATIONS.includes(action)) invalidateFastCache('get_categories');
                    }
                    return json;
                } catch (e) {
                    toast(apiErrorMessage(e), 'error');
                    return null;
                }
            }

            
            // ── MODALS ──


            function openModal(id) {
                const e = document.getElementById(id);
                if (e) {
                    e.classList.add('open');
                    if (id === 'cart-modal') {
                        if (cart.length > 0) {
                            focusCartCashTendered(false);
                            setTimeout(() => focusCartCashTendered(false), 80);
                            setTimeout(() => focusCartCashTendered(false), 290);
                        } else {
                            e.querySelector('.modal')?.scrollTo(0, 0);
                        }
                    } else {
                        e.querySelector('.modal')?.scrollTo(0, 0);
                        enableEnterNav(id);
                        // Keyboard-only navigation: whenever a non-Cart modal opens, focus
                        // jumps straight to its first field so typing/Enter can drive the
                        // whole form without ever touching the mouse. A tiny delay lets
                        // display:flex/open transitions finish first — focusing mid-
                        // transition on some browsers silently fails.
                        setTimeout(() => focusFirstField(e), 60);
                    }
                }
            }

            function closeModal(id) {
                if (id === 'success-modal') cancelSuccessModalTimer();
                if (id === 'cart-modal') {
                    if (typeof closeCartCameraScanner === 'function') closeCartCameraScanner();
                }
                const e = document.getElementById(id);
                if (e) e.classList.remove('open');
                if (id === 'cart-modal' && cur_page === 'cashier') {
                    renderGrid(false);
                }
            }

            // Auto-closing timer for the checkout Payment Receipt modal
            let _successModalTimer = null;
            let _successCountdownInterval = null;

            function showSuccessModal() {
                openModal('success-modal');
                cancelSuccessModalTimer();
                let remaining = 4;
                const countEl = document.getElementById('success-countdown-num');
                const hintEl = document.getElementById('success-auto-close-hint');
                if (countEl) countEl.textContent = remaining;
                if (hintEl) hintEl.style.display = 'flex';

                _successCountdownInterval = setInterval(() => {
                    remaining--;
                    if (countEl) countEl.textContent = Math.max(0, remaining);
                    if (remaining <= 0) {
                        clearInterval(_successCountdownInterval);
                        _successCountdownInterval = null;
                    }
                }, 1000);

                _successModalTimer = setTimeout(() => {
                    dismissSuccessModal();
                }, 4000);
            }

            function cancelSuccessModalTimer() {
                if (_successModalTimer) {
                    clearTimeout(_successModalTimer);
                    _successModalTimer = null;
                }
                if (_successCountdownInterval) {
                    clearInterval(_successCountdownInterval);
                    _successCountdownInterval = null;
                }
                const hintEl = document.getElementById('success-auto-close-hint');
                if (hintEl) hintEl.style.display = 'none';
            }

            function dismissSuccessModal() {
                cancelSuccessModalTimer();
                closeModal('success-modal');
                if (cur_page === 'cashier') {
                    renderGrid(true);
                }
            }

            // Focuses the first visible, enabled, non-hidden input/select/textarea inside
            // a modal (or any container). "Visible" is required because many modals keep
            // later steps in the DOM with display:none until earlier steps are done.
            function focusFirstField(container) {
                const field = Array.from(container.querySelectorAll(
                    'input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled])'
                )).find(f => f.offsetParent !== null);
                if (field) {
                    field.focus();
                    if (field.select) field.select();
                }
            }

            // Generic "Enter behaves like Tab" navigation for keyboard-only use: press
            // Enter in any field to jump to the next visible field, all the way down to
            // the submit button, with no mouse required. Skips textareas (Enter should
            // insert a newline there) and any field that already defines its own
            // onkeydown behavior (e.g. barcode fields that verify on Enter) so this
            // never overrides more specific existing logic.
            function enableEnterNav(modalId) {
                const modal = document.getElementById(modalId);
                if (!modal || modal.dataset.enterNavBound) return;
                modal.dataset.enterNavBound = '1';
                modal.addEventListener('keydown', function(e) {
                    if (e.key !== 'Enter') return;
                    const el = e.target;
                    if (el.tagName === 'TEXTAREA' || el.tagName === 'BUTTON') return;
                    if (el.type === 'checkbox' || el.type === 'radio') return;
                    if (el.hasAttribute('onkeydown')) return;
                    const focusables = Array.from(modal.querySelectorAll(
                        'input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])'
                    )).filter(f => f.offsetParent !== null);
                    const idx = focusables.indexOf(el);
                    if (idx === -1) return;
                    e.preventDefault();
                    if (idx < focusables.length - 1) {
                        const next = focusables[idx + 1];
                        next.focus();
                        if (next.select) next.select();
                    } else {
                        el.blur(); // last field — nothing further to advance to
                    }
                });
            }
            // NOTE: tapping the dark backdrop outside a modal deliberately does
            // NOTHING. On phones an accidental tap while scrolling used to throw
            // away whatever the user was doing (a half-filled Add Product form,
            // the open Cart). Every modal is closed ONLY by its own buttons —
            // Cancel / ✕ / Save — never by the backdrop.

            // Global keyboard shortcuts for mouse-free / keyboard-only operation:
            // - Ctrl+Enter is the Add/Edit Product modal's "Save Product" shortcut,
            //   so the cashier/admin never has to reach for the mouse to finish a
            //   long form. (Esc no longer closes modals — same reason as the
            //   backdrop above: popups close only via their own buttons.)
            document.addEventListener('keydown', e => {
                if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
                    const prodModal = document.getElementById('prod-modal');
                    if (prodModal && prodModal.classList.contains('open')) {
                        e.preventDefault();
                        saveProduct();
                    }
                }
                // Payment Receipt shortcuts — Enter = Done, P = Print. Skipped while
                // typing in a field (there aren't any on this modal, but this keeps
                // the pattern safe if one's ever added) and while a modifier key is
                // held, so Ctrl/Cmd+P still opens the browser's own print shortcut.
                const successModal = document.getElementById('success-modal');
                if (successModal && successModal.classList.contains('open') && !e.ctrlKey && !e.metaKey && !e.altKey) {
                    const tag = (e.target.tagName || '').toLowerCase();
                    if (tag === 'input' || tag === 'textarea') return;
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        dismissSuccessModal();
                    } else if (e.key === 'p' || e.key === 'P') {
                        e.preventDefault();
                        printSaleReceipt(true);
                    }
                }
            });

            // ── TOAST ──
            function toast(msg, type = 'default') {
                const wrap = document.getElementById('toast-wrap');
                const el = document.createElement('div');
                el.className = 'toast ' + type;
                const icons = {
                    success: '✓',
                    error: '✗',
                    warning: '⚠',
                    default: 'ℹ'
                };
                el.innerHTML = '<span>' + (icons[type] || 'ℹ') + '</span> ' + msg;
                wrap.appendChild(el);
                setTimeout(() => el.remove(), type === 'error' ? 5000 : 3200);
            }

            // ── FORMATTING ──
            let CUR = '₱';
            let VAT_RATE = 0;
            let TAX_RATE = 0;

            function fmt(n) {
                return CUR + parseFloat(n || 0).toFixed(2);
            }

            // A product photo's DB record can outlive the actual file on disk (e.g. an
            // upload that predates a server restart without a properly persisted disk
            // — see get_product_image's disk-then-DB-blob fallback). Rather than the
            // browser's ugly native "broken image" icon, swap in the same default
            // product photo (DEFAULT_PRODUCT_IMG) used for products with no photo
            // at all. The product id is passed as a data attribute, not interpolated
            // into an onerror string (which would fight HTML-attribute quoting).
            function imgFallback(el) {
                const kind = el.dataset.fallback || 'emoji';
                if (kind === 'div') {
                    const div = document.createElement('div');
                    div.className = 'product-card-ph';
                    div.innerHTML = '<img src="' + DEFAULT_PRODUCT_IMG + '" class="default-prod-img" alt="">';
                    el.replaceWith(div);
                } else if (kind === 'cart') {
                    const div = document.createElement('div');
                    div.className = 'cart-line-img';
                    div.innerHTML = '<img src="' + DEFAULT_PRODUCT_IMG + '" class="default-prod-img" alt="">';
                    el.replaceWith(div);
                } else if (kind === 'blank') {
                    el.remove();
                } else {
                    const ph = document.createElement('img');
                    ph.src = DEFAULT_PRODUCT_IMG;
                    ph.className = 'default-prod-img';
                    ph.alt = '';
                    el.replaceWith(ph);
                }
            }

            function escapeHtml(s) {
                return String(s ?? '').replace(/[&<>"']/g, c => ({
                    '&': '&amp;',
                    '<': '&lt;',
                    '>': '&gt;',
                    '"': '&quot;',
                    "'": '&#39;'
                } [c]));
            }

            // JSON.stringify a value for embedding as an ARGUMENT inside an inline
            // on* handler that itself sits inside a double-quoted HTML attribute —
            // e.g. onmousedown="selectThing(VALUE)". JSON.stringify on its own wraps
            // strings in double quotes, which collide with the attribute's own
            // double-quote delimiters: the browser's HTML parser ends the attribute
            // at that first embedded ", leaving everything after it as broken
            // markup and the handler itself as truncated, invalid JavaScript that
            // silently does nothing when clicked. Escaping those quotes to &quot;
            // keeps the attribute well-formed; the browser un-escapes &quot; back to
            // a literal " before the JS ever runs, so the value still parses
            // correctly on the other end.
            function jsAttr(value) {
                return JSON.stringify(value).replace(/"/g, '&quot;');
            }

            // "230 (ml)", "XXL – 15kg & up (size)" — a single consistent rendering of
            // unit_type + unit_size for the product-detail summaries in Cart, the
            // Dashboard product cards, and Sales History, matching the format already
            // used in the Warehouse product-details modal.
            function formatUnitSizeLabel(unitType, unitSize) {
                if (!unitType) return '';
                if (unitType === 'size') return unitSize ? String(unitSize) : '';
                const uomLabels = {
                    'pcs': 'pcs',
                    'pair': 'pair',
                    'dozen': 'dozen',
                    'pack': 'pack',
                    'booklet': 'booklet',
                    'kg': 'kg',
                    'g': 'g',
                    'mg': 'mg',
                    'lb': 'lb',
                    'oz': 'oz',
                    'ton': 't',
                    'ml': 'ml',
                    'L': 'L',
                    'gal': 'gal',
                    'qt': 'qt',
                    'pt': 'pt',
                    'fl_oz': 'fl oz',
                    'mm': 'mm',
                    'cm': 'cm',
                    'm': 'm',
                    'yd': 'yd',
                    'in': 'in',
                    'sq_m': 'sq m',
                    'sq_ft': 'sq ft',
                    'cu_m': 'cu m',
                    'cu_ft': 'cu ft',
                    'case': 'case',
                    'box': 'box',
                    'roll': 'roll',
                    'pallet': 'pallet',
                    'bundle': 'bundle',
                    'bottle': 'bottle',
                    'tube': 'tube',
                    'sachet': 'sachet',
                    'blister': 'blister'
                };
                const label = uomLabels[unitType] || unitType;
                return unitSize ? (unitSize + ' ' + label) : label;
            }

            // Ranks autocomplete matches so the most relevant ones lead: entries
            // whose text STARTS WITH what was typed come first (alphabetical among
            // themselves), then entries that merely CONTAIN it elsewhere (also
            // alphabetical) — instead of raw list order, which could put an
            // unrelated match (e.g. "555 SARDINES", matching only because the word
            // "Sardines" happens to contain the letter typed) ahead of an obviously
            // closer one (e.g. "Alaska").
            function rankAutocompleteMatches(items, query, getText) {
                const q = (query || '').toLowerCase();
                const starts = [],
                    contains = [];
                for (const item of items) {
                    const text = getText(item).toLowerCase();
                    if (!q || text.startsWith(q)) starts.push(item);
                    else if (text.includes(q)) contains.push(item);
                }
                const byText = (a, b) => getText(a).localeCompare(getText(b));
                starts.sort(byText);
                contains.sort(byText);
                return [...starts, ...contains];
            }

            function cartTotals() {
                const subtotal = cart.reduce((s, c) => s + computeUnitBreakdown(c).subtotal, 0);
                const vat = subtotal * VAT_RATE / 100;
                const tax = subtotal * TAX_RATE / 100;
                return { subtotal, vat, tax, total: subtotal + vat + tax };
            }

            function fmtDate(iso) {
                return new Date(iso).toLocaleString('en', {
                    month: 'short',
                    day: 'numeric',
                    year: 'numeric',
                    hour: '2-digit',
                    minute: '2-digit'
                });
            }

            // ════════════════════════════════════════════════
            // SHIFT LIFECYCLE — "No Count, No Transaction"
            // Handles: mandatory opening float count (clock-in lock),
            // live active-shift tracking, and mandatory closing count
            // (clock-out lock) with variance + Z-Read receipt.
            // ════════════════════════════════════════════════
            const SHIFT_DENOMS = [{
                    key: 'b1000',
                    label: '₱1,000',
                    value: 1000
                },
                {
                    key: 'b500',
                    label: '₱500',
                    value: 500
                },
                {
                    key: 'b200',
                    label: '₱200',
                    value: 200
                },
                {
                    key: 'b100',
                    label: '₱100',
                    value: 100
                },
                {
                    key: 'b50',
                    label: '₱50',
                    value: 50
                },
                {
                    key: 'b20',
                    label: '₱20',
                    value: 20
                },
                {
                    key: 'c20',
                    label: '₱20 (coin)',
                    value: 20
                },
                {
                    key: 'c10',
                    label: '₱10 (coin)',
                    value: 10
                },
                {
                    key: 'c5',
                    label: '₱5 (coin)',
                    value: 5
                },
                {
                    key: 'c1',
                    label: '₱1 (coin)',
                    value: 1
                },
                {
                    key: 'c025',
                    label: '25¢ (coin)',
                    value: 0.25
                },
            ];
            let shiftMode = null; // 'open' | 'close'
            let shiftLoggingOut = false; // true when the close-count was triggered by a logout attempt

            function renderShiftDenomGrid() {
                const wrap = document.getElementById('shift-denom-grid');
                if (!wrap) return;
                wrap.innerHTML = SHIFT_DENOMS.map(d =>
                    '<div class="shift-denom-row">' +
                    '<span class="shift-denom-label">' + d.label + '</span>' +
                    '<input type="number" inputmode="numeric" min="0" step="1" class="shift-denom-input" data-value="' + d.value + '" oninput="updateShiftTotal()" placeholder="0"/>' +
                    '<span class="shift-denom-total" id="sdt-' + d.key + '">' + fmt(0) + '</span>' +
                    '</div>'
                ).join('');
            }

            function updateShiftTotal() {
                let total = 0;
                const inputs = document.querySelectorAll('.shift-denom-input');
                inputs.forEach((inp, idx) => {
                    const val = parseFloat(inp.dataset.value);
                    const qty = parseInt(inp.value) || 0;
                    const sub = val * qty;
                    total += sub;
                    const d = SHIFT_DENOMS[idx];
                    const totEl = document.getElementById('sdt-' + d.key);
                    if (totEl) totEl.textContent = fmt(sub);
                });
                const curEl = document.getElementById('shift-current-total');
                if (curEl) curEl.textContent = fmt(total);
                const btn = document.getElementById('shift-save-btn');
                if (btn) btn.disabled = total <= 0;
                // NOTE: no expected-cash or variance calculation happens here on purpose —
                // BLIND COUNT ENFORCEMENT means the cashier only ever sees their own physical
                // count while counting, both at open and close. Variance is computed
                // server-side in close_shift and only surfaces afterward on the printed receipt.
                return total;
            }

            // ── CASH DRAWER SHIFT KICK DEBOUNCER ──
            let lastShiftDrawerKick = 0;
            async function triggerShiftDrawerKick() {
                const now = Date.now();
                if (now - lastShiftDrawerKick < 2000) return false;
                lastShiftDrawerKick = now;
                try {
                    return await openCashDrawer(true);
                } catch (e) {
                    return false;
                }
            }

            // Runs on every protected page load — the "No Count, No Transaction" gate.
            // ADMIN/OWNER BYPASS: owners never see this, regardless of any shift data.
            function checkShiftLock() {
                if (cur_page === 'login' || USER_ROLE === 'owner') {
                    document.body.classList.remove('shift-locked');
                    return;
                }
                // Server already determined on render that this cashier has no open shift —
                // paint the modal immediately so there's zero flash of the unlocked POS.
                if (SHOW_SHIFT_LOCK_ON_LOAD) openShiftOpenModal();
                if (window.__BOOT_SHIFT && window.__BOOT_SHIFT.checked) {
                    if (window.__BOOT_SHIFT.initialized) {
                        document.body.classList.remove('shift-locked');
                        closeModal('shift-modal');
                    }
                    return;
                }

                apiGet('check_cash_float').then(r => {
                    if (!r?.success) return;
                    const d = r.data;
                    if (!d.initialized) {
                        const shiftModal = document.getElementById('shift-modal');
                        if (!shiftModal || !shiftModal.classList.contains('open') || shiftMode !== 'open') {
                            openShiftOpenModal();
                        }
                    } else {
                        document.body.classList.remove('shift-locked');
                        closeModal('shift-modal');
                    }
                });
            }

            function openShiftOpenModal() {
                const shiftModal = document.getElementById('shift-modal');
                if (shiftModal && shiftModal.classList.contains('open') && shiftMode === 'open') {
                    // Avoid duplicate open / input reset / drawer kick if already presented
                    return;
                }
                shiftMode = 'open';
                shiftLoggingOut = false;
                document.body.classList.add('shift-locked');
                const titleEl = document.getElementById('shift-modal-title');
                if (titleEl) titleEl.textContent = 'Start of Shift — Cash Float Count';
                const subEl = document.getElementById('shift-modal-sub');
                if (subEl) subEl.textContent = 'Cash drawer released. Count your physical starting cash float in the till and enter each denomination below before starting transactions.';
                const drawerStatus = document.getElementById('shift-drawer-status');
                if (drawerStatus) drawerStatus.textContent = 'Cash drawer opened — count starting float';
                const cancelWrap = document.getElementById('shift-cancel-wrap');
                if (cancelWrap) cancelWrap.style.display = 'none';
                const saveBtn = document.getElementById('shift-save-btn');
                if (saveBtn) saveBtn.textContent = 'Save & Open Shift';
                renderShiftDenomGrid();
                updateShiftTotal();
                openModal('shift-modal');
                // 7-Eleven flow: Cash drawer kicks open automatically upon cashier login
                triggerShiftDrawerKick();
                toast('Cash drawer released — count your starting float', 'default');
            }

            // BLIND COUNT ENFORCEMENT: the expected cash and any live variance are
            // intentionally never fetched or rendered here — only the physical count
            // the cashier enters is shown, to prevent them reverse-engineering the
            // expected total and covering up a shortage. Variance is only revealed
            // afterward, on the printed Z-Read receipt.
            async function performLogout() {
                try {
                    if (navigator.serviceWorker && navigator.serviceWorker.controller) {
                        navigator.serviceWorker.controller.postMessage('clearUserCache');
                    }
                    if ('caches' in window) {
                        const keys = await caches.keys();
                        for (const k of keys) {
                            if (k.startsWith('pos-shell')) {
                                await caches.delete(k);
                            }
                        }
                    }
                } catch (err) {}
                location.href = '?page=logout';
            }

            function openShiftCloseModal(loggingOut) {
                apiGet('check_cash_float').then(r => {
                    if (!r?.success || !r.data.initialized) {
                        if (loggingOut) {
                            performLogout();
                        } else toast('No active shift to close', 'warning');
                        return;
                    }
                    shiftMode = 'close';
                    shiftLoggingOut = !!loggingOut;
                    document.body.classList.add('shift-locked');
                    const titleEl = document.getElementById('shift-modal-title');
                    if (titleEl) titleEl.textContent = 'End of Shift — Blind Cash Count (Z-Read)';
                    const subEl = document.getElementById('shift-modal-sub');
                    if (subEl) subEl.textContent = 'The drawer has popped open. Count every bill and coin currently inside and enter it below — expected amount is hidden until your shift report prints.';
                    const drawerStatus = document.getElementById('shift-drawer-status');
                    if (drawerStatus) drawerStatus.textContent = 'Cash drawer opened — count closing cash';
                    const cancelWrap = document.getElementById('shift-cancel-wrap');
                    if (cancelWrap) cancelWrap.style.display = 'block';
                    const saveBtn = document.getElementById('shift-save-btn');
                    if (saveBtn) saveBtn.textContent = 'Submit & Close Shift';
                    renderShiftDenomGrid();
                    updateShiftTotal();
                    openModal('shift-modal');
                    // 7-Eleven flow: Cash drawer kicks open automatically for end of shift cash count
                    triggerShiftDrawerKick();
                    toast('Cash drawer released — begin your closing count', 'default');
                });
            }

            function cancelShiftModal(e) {
                if (e) e.preventDefault();
                if (shiftMode === 'open') return; // opening count can never be skipped
                closeModal('shift-modal');
                document.body.classList.remove('shift-locked');
                shiftMode = null;
            }

            // Nav End Shift button
            function requestEndShift() {
                openShiftCloseModal(false);
            }

            // Intercepts the Logout link — forces a closing cash count first if a shift is open
            function attemptLogout(e) {
                if (e) e.preventDefault();
                if (USER_ROLE === 'owner') {
                    performLogout();
                    return false;
                }
                apiGet('check_cash_float').then(r => {
                    if (r?.success && r.data.initialized) {
                        openShiftCloseModal(true);
                    } else {
                        performLogout();
                    }
                });
                return false;
            }

            // 7-Eleven Flow: Shift Start Cash Float Slip (Native Direct Print + HTML Fallback)
            async function printShiftStartSlip(d) {
                const esc = receiptEsc;
                const denoms = d.denoms || {};

                // 1. Try Native Print Agent first (silent thermal direct print)
                try {
                    const nativeOk = await tryNativePrintAgent({
                        type: 'shift_start',
                        shop_name: d.shop_name,
                        shop_address: d.shop_address,
                        shop_tin: d.shop_tin,
                        cashier: d.cashier,
                        role: d.role,
                        date_time: d.date_time,
                        total: d.total,
                        currency: d.currency || '₱',
                        denoms: denoms,
                        shift_id: d.shift_id
                    });
                    if (nativeOk) {
                        toast('Shift start float slip printed to thermal printer', 'success');
                        return;
                    }
                } catch (e) {}

                // 2. Fallback to single-run browser popup print if native agent is offline
                const denomRows = SHIFT_DENOMS.map(item => {
                    const qty = denoms[item.key] || 0;
                    if (qty <= 0) return '';
                    const sub = qty * item.value;
                    return '<div class="receipt-row"><span>' + item.label + ' &times; ' + qty + '</span><span>' + fmt(sub) + '</span></div>';
                }).filter(Boolean).join('');

                const slipHtml = '<!DOCTYPE html><html><head><style>' +
                    receiptBaseCSS() +
                    '</style></head><body>' +
                    '<div class="receipt-container">' +
                    receiptHeaderHTML('SHIFT START — CASH FLOAT SLIP') +
                    '<div class="divider"></div>' +
                    '<div class="receipt-row"><span>Cashier</span><span>' + esc(d.cashier) + '</span></div>' +
                    '<div class="receipt-row"><span>Role</span><span>' + esc(d.role) + '</span></div>' +
                    '<div class="receipt-row"><span>Start Time</span><span>' + esc(d.date_time) + '</span></div>' +
                    (d.shift_id ? '<div class="receipt-row"><span>Shift ID</span><span>#' + d.shift_id + '</span></div>' : '') +
                    '<div class="divider"></div>' +
                    '<h3>OPENING CASH FLOAT DENOMINATIONS</h3>' +
                    denomRows +
                    '<div class="divider"></div>' +
                    '<div class="total-band"><span>TOTAL STARTING FLOAT</span><span>' + fmt(d.total) + '</span></div>' +
                    '<div class="divider"></div>' +
                    '<div style="margin:16px 0 8px;font-size:11px;text-align:center;">' +
                    'Cashier Signature: _______________________<br><br>' +
                    'Drawer Verified &amp; Accepted' +
                    '</div>' +
                    receiptFooterHTML(['Initial drawer verification slip', 'Keep in till until shift close']) +
                    '</div>' +
                    receiptPrintScript() +
                    '</body></html>';

                const win = window.open('', '_blank', 'width=380,height=550');
                if (win) {
                    win.document.write(slipHtml);
                    win.document.close();
                }
            }

            function submitShiftModal() {
                const total = updateShiftTotal();
                if (total <= 0) {
                    toast('Enter a valid, non-zero cash count', 'warning');
                    return;
                }
                const denoms = {};
                document.querySelectorAll('.shift-denom-input').forEach((inp, idx) => {
                    denoms[SHIFT_DENOMS[idx].key] = parseInt(inp.value) || 0;
                });
                const btn = document.getElementById('shift-save-btn');
                setLoading(btn, true);

                if (shiftMode === 'open') {
                    apiPost('start_shift', {
                        denoms,
                        total
                    }).then(r => {
                        setLoading(btn, false);
                        if (!r?.success) {
                            toast(r?.error || 'Could not start shift', 'error');
                            return;
                        }
                        toast('Shift started! Opening float: ' + fmt(total), 'success');
                        document.body.classList.remove('shift-locked');
                        closeModal('shift-modal');
                        shiftMode = null;

                        // 7-Eleven flow: Print shift start float slip
                        const startSlipData = {
                            type: 'shift_start',
                            shop_name: (typeof SHOP_NAME !== 'undefined' && SHOP_NAME) ? SHOP_NAME : 'RE M STORE',
                            shop_address: (typeof SHOP_ADDRESS !== 'undefined' && SHOP_ADDRESS) ? SHOP_ADDRESS : '',
                            shop_tin: (typeof SHOP_TIN !== 'undefined' && SHOP_TIN) ? SHOP_TIN : '',
                            cashier: (typeof USER_FULL_NAME !== 'undefined' && USER_FULL_NAME) ? USER_FULL_NAME : (typeof USERNAME !== 'undefined' ? USERNAME : 'Cashier'),
                            role: typeof USER_ROLE !== 'undefined' ? USER_ROLE : 'cashier',
                            date_time: fmtDate(new Date().toISOString()),
                            total: total,
                            currency: '₱',
                            denoms: denoms,
                            shift_id: r.data?.id
                        };
                        printShiftStartSlip(startSlipData);
                    });
                } else {
                    apiPost('close_shift', {
                        denoms,
                        total
                    }).then(async r => {
                        setLoading(btn, false);
                        if (!r?.success) {
                            toast(r?.error || 'Could not close shift', 'error');
                            return;
                        }
                        // Pop drawer open again for cash drop/envelope
                        triggerShiftDrawerKick();
                        closeModal('shift-modal');

                        // 7-Eleven flow: Print End of Shift Z-Reading Summary
                        await printShiftReceipt(r.data);

                        // Wipe session only after the receipt has been handed to the printer
                        setTimeout(() => {
                            performLogout();
                        }, 1200);
                    });
                }
            }

            // ── SHARED RECEIPT STYLING (Payment / Z-Read / Void) ──
            // The Payment Receipt (printSaleReceipt, below) is the canonical design.
            // These helpers are pulled out so the SF Mono look, dashed dividers, and
            // the shop address/TIN header are IDENTICAL across all three printed
            // documents — one CSS block, one header builder, one footer builder,
            // instead of three copies slowly drifting apart from each other.
            // ── SHARED RECEIPT STYLING (Payment / Z-Read / Void) ──
            // Universal thermal printer support: auto-adapts to 58mm & 80mm rolls
            function receiptBaseCSS() {
                return '*{box-sizing:border-box;margin:0;padding:0;}' +
                    'body{background:#fff;font-family:"SF Mono","Menlo","Consolas","Courier New",monospace;font-size:13.5px;line-height:1.35;color:#000;}' +
                    '.receipt-container{width:100%;max-width:310px;background:#fff;padding:12px 10px;margin:0 auto;}' +
                    '.receipt-header{text-align:center;margin-bottom:6px;}' +
                    '.receipt-header h1{font-size:22px;font-weight:900;margin:0 0 3px 0;letter-spacing:1px;word-break:break-word;}' +
                    '.receipt-header p{margin:1px 0;font-size:12px;word-break:break-word;}' +
                    '.receipt-header .doc-type{font-size:11.5px;font-weight:900;letter-spacing:.06em;color:#222;margin-top:4px;}' +
                    '.divider{border-top:1px dashed #000;margin:7px 0;}' +
                    '.receipt-row{display:flex;justify-content:space-between;width:100%;margin:2.5px 0;gap:4px;font-size:13px;}' +
                    '.receipt-row.b{font-weight:800;font-size:13.5px;}' +
                    '.receipt-row.void{color:#C0392B;font-weight:800;font-size:13.5px;}' +
                    'table.items{width:100%;border-collapse:collapse;table-layout:fixed;margin:3px 0;}' +
                    'table.items th{font-size:11.5px;font-weight:900;text-align:left;padding:3px 1px;border-bottom:1px dashed #000;}' +
                    'table.items td{font-size:13.5px;font-weight:700;padding:3.5px 1px;vertical-align:top;word-break:break-word;}' +
                    'table.items th.right, table.items td.right{text-align:right;white-space:nowrap;}' +
                    'table.items col.qty{width:16%;} table.items col.desc{width:42%;} table.items col.price{width:21%;} table.items col.total{width:21%;}' +
                    '.total-band{background:#e4e4e4;font-weight:900;font-size:16px;padding:7px 5px;margin:6px 0;display:flex;justify-content:space-between;border-radius:2px;}' +
                    '.void-band{background:#fbe4e1;color:#C0392B;font-weight:900;font-size:14px;padding:6px 5px;margin:6px 0;display:flex;justify-content:space-between;border-radius:2px;}' +
                    'tr.voided-row td{color:#e5484d;font-weight:700;font-size:13.5px;text-decoration:line-through;text-decoration-color:#e5484d;text-decoration-thickness:2.5px;}' +
                    'tr.voided-row .void-tag{font-size:10px;font-weight:800;letter-spacing:.04em;background:#fee2e2;color:#ef4444;padding:1px 5px;border-radius:3px;text-decoration:none;display:inline-block;margin-left:4px;}' +
                    '.void-tag{font-size:9.5px;font-weight:800;letter-spacing:.04em;text-decoration:none;}' +
                    'h3{font-size:10.5px;letter-spacing:.06em;color:#333;margin:8px 0 3px;}' +
                    '.receipt-footer{text-align:center;margin-top:10px;font-size:11px;}' +
                    '.receipt-footer .bold{font-weight:800;font-size:12px;}' +
                    '@media print{' +
                    '  @page{margin:0;size:auto;}' +
                    '  html,body{width:100%!important;margin:0!important;padding:0!important;background:#fff!important;}' +
                    '  body *{visibility:hidden;}' +
                    '  .receipt-container,.receipt-container *{visibility:visible;}' +
                    '  .receipt-container{position:absolute;left:0;top:0;width:100%!important;max-width:100%!important;padding:3mm 2mm!important;margin:0!important;font-size:11.5px!important;-webkit-print-color-adjust:exact;print-color-adjust:exact;}' +
                    '  .total-band,.void-band{-webkit-print-color-adjust:exact;print-color-adjust:exact;}' +
                    '  tr.voided-row td{-webkit-print-color-adjust:exact;print-color-adjust:exact;color:#e5484d!important;text-decoration:line-through!important;text-decoration-color:#e5484d!important;text-decoration-thickness:2px!important;}' +
                    '}';
            }

            function receiptPrintScript() {
                return '<script>' +
                    'var __didPrint = false;' +
                    'function doPrint(){' +
                    '  if (__didPrint) return;' +
                    '  __didPrint = true;' +
                    '  try{ window.focus(); window.print(); }catch(e){}' +
                    '  window.onafterprint = function(){ setTimeout(function(){ try{window.close();}catch(e){} }, 300); };' +
                    '}' +
                    'if (document.readyState === "complete") { setTimeout(doPrint, 100); }' +
                    'else { window.addEventListener("load", function(){ setTimeout(doPrint, 100); }); }' +
                    '<\/script>';
            }

            function receiptEsc(s) {
                return String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            }
            // docType e.g. "SHIFT SUMMARY — Z-READ RECEIPT" / "VOID RECEIPT" — omitted on the sale receipt.
            function receiptHeaderHTML(docType) {
                const addressLine = SHOP_ADDRESS ? '<p>' + receiptEsc(SHOP_ADDRESS) + '</p>' : '';
                const tinLine = SHOP_TIN ? '<p>TIN: ' + receiptEsc(SHOP_TIN) + '</p>' : '';
                return '<div class="receipt-header"><h1>' + receiptEsc(SHOP_NAME) + '</h1>' + addressLine + tinLine +
                    (docType ? '<div class="doc-type">' + receiptEsc(docType) + '</div>' : '') + '</div>';
            }

            function receiptFooterHTML(lines) {
                return '<div class="receipt-footer">' + (lines || []).map((l, i) => '<p' + (i === 0 ? ' class="bold"' : '') + '>' + receiptEsc(l) + '</p>').join('') + '</div>';
            }

            async function printShiftReceipt(d) {
                const txList = d.transactions || [];
                const topItems = d.top_items || [];
                const voidLogs = d.void_logs || [];
                const voidCount = d.void_count || 0;
                const voidValue = d.void_value || 0;

                // 1. Try Native Direct ESC/POS Print first
                try {
                    const nativePayload = {
                        type: 'shift_summary',
                        shop_name: (typeof SHOP_NAME !== 'undefined' && SHOP_NAME) ? SHOP_NAME : 'RE M STORE',
                        shop_address: (typeof SHOP_ADDRESS !== 'undefined' && SHOP_ADDRESS) ? SHOP_ADDRESS : '',
                        shop_tin: (typeof SHOP_TIN !== 'undefined' && SHOP_TIN) ? SHOP_TIN : '',
                        cashier: d.cashier_name || (typeof USER_FULL_NAME !== 'undefined' ? USER_FULL_NAME : (typeof USERNAME !== 'undefined' ? USERNAME : 'Cashier')),
                        login_time: fmtDate(d.login_time),
                        logout_time: fmtDate(d.logout_time),
                        opening_float: d.opening_float,
                        cash_sales: d.cash_sales,
                        void_count: voidCount,
                        void_value: voidValue,
                        expected_cash: d.expected_cash,
                        closing_cash: d.closing_cash,
                        variance: d.variance,
                        transaction_count: d.transaction_count ?? txList.length,
                        items_sold: d.items_sold ?? 0,
                        top_items: topItems.map(i => ({ name: i.product_name, qty: i.qty, total: i.revenue })),
                        transactions: txList.map(t => ({ ref: t.order_ref, total: t.total, time: t.created_at }))
                    };
                    const nativeOk = await tryNativePrintAgent(nativePayload);
                    if (nativeOk) {
                        toast('Shift summary Z-Read printed directly to thermal printer', 'success');
                        return;
                    }
                } catch (e) {}

                // 2. Fallback to browser popup if native agent is offline
                const win = window.open('', '_blank', 'width=380,height=650');
                if (!win) {
                    toast('Pop-up blocked — allow pop-ups to print the Z-Read receipt', 'warning');
                    return;
                }
                const label = d.variance < 0 ? 'SHORT' : (d.variance > 0 ? 'OVER' : 'EXACT');
                const varColor = d.variance < 0 ? '#e5484d' : (d.variance > 0 ? '#3ba55c' : '#1A1208');
                const esc = receiptEsc;
                const fmtTime = iso => new Date(iso).toLocaleTimeString('en', {
                    hour: '2-digit',
                    minute: '2-digit'
                });

                const txRows = txList.length ?
                    txList.map(t =>
                        '<div class="receipt-row" style="font-size:10.5px;"><span style="flex:0 0 42px;color:#666;">' + esc(fmtTime(t.created_at)) + '</span>' +
                        '<span style="flex:1;text-align:left;padding-left:4px;">#' + esc(t.order_ref) + '</span>' +
                        '<span>' + fmt(t.total) + '</span></div>'
                    ).join('') :
                    '<p style="text-align:center;font-size:10.5px;color:#777;padding:6px 0;">No transactions this shift</p>';

                const topRows = topItems.length ?
                    topItems.map((it, i) =>
                        '<div class="receipt-row"><span>' + (i + 1) + '. ' + esc(it.product_name) + ' &times;' + it.qty + '</span><span>' + fmt(it.revenue) + '</span></div>'
                    ).join('') :
                    '<p style="text-align:center;font-size:10.5px;color:#777;padding:6px 0;">No items sold this shift</p>';

                // PART 4 — post-sale voids & paybacks section, only shown when there were any this shift
                const voidSection = voidCount > 0 ?
                    '<div class="divider"></div>' +
                    '<h3>POST-SALE VOIDS &amp; PAYBACKS</h3>' +
                    '<div class="receipt-row"><span>Voided Items</span><span>' + voidCount + '</span></div>' +
                    '<div class="void-band"><span>TOTAL CASH PAID BACK</span><span>-' + fmt(voidValue) + '</span></div>' :
                    '';

                const voidAuditRows = voidLogs.length ?
                    voidLogs.map(v =>
                        '<div class="receipt-row"><span>Void #' + v.id + ' — ' + v.qty_voided + '&times; ' + esc(v.product_name) + '</span><span>-' + fmt(v.amount_voided) + '</span></div>' +
                        (v.reason ? '<div style="font-size:9.5px;color:#777;padding:0 0 3px 4px;">(' + esc(v.reason) + ')</div>' : '')
                    ).join('') :
                    '';

                const voidAuditSection = voidLogs.length ?
                    '<div class="divider"></div>' +
                    '<h3>SHIFT VOID AUDIT TRAIL</h3>' +
                    voidAuditRows :
                    '';

                win.document.write(
                    '<!DOCTYPE html><html><head><style>' +
                    receiptBaseCSS() +
                    '.var-row{font-weight:800;color:' + varColor + ';font-size:13px;}' +
                    '</style></head><body>' +
                    '<div class="receipt-container">' +
                    receiptHeaderHTML('SHIFT SUMMARY — Z-READ RECEIPT') +
                    '<div class="divider"></div>' +
                    '<div class="receipt-row"><span>Cashier</span><span>' + esc(d.cashier_name) + '</span></div>' +
                    '<div class="receipt-row"><span>Login Time</span><span>' + esc(fmtDate(d.login_time)) + '</span></div>' +
                    '<div class="receipt-row"><span>Logout Time</span><span>' + esc(fmtDate(d.logout_time)) + '</span></div>' +
                    '<div class="divider"></div>' +
                    '<div class="receipt-row"><span>Opening Float</span><span>' + fmt(d.opening_float) + '</span></div>' +
                    '<div class="receipt-row"><span>Gross Cash Sales</span><span>' + fmt(d.cash_sales) + '</span></div>' +
                    voidSection +
                    '<div class="receipt-row b"><span>Expected Cash in Drawer</span><span>' + fmt(d.expected_cash) + '</span></div>' +
                    '<div class="receipt-row b"><span>Actual Cash Counted</span><span>' + fmt(d.closing_cash) + '</span></div>' +
                    '<div class="divider"></div>' +
                    '<div class="receipt-row var-row"><span>VARIANCE</span><span>' + (d.variance > 0 ? '+' : '') + fmt(d.variance) + ' (' + label + ')</span></div>' +
                    '<div class="divider"></div>' +
                    '<h3>TRANSACTION SUMMARY</h3>' +
                    '<div class="receipt-row"><span>Transactions</span><span>' + (d.transaction_count ?? txList.length) + '</span></div>' +
                    '<div class="receipt-row"><span>Items Sold</span><span>' + (d.items_sold ?? '—') + '</span></div>' +
                    '<div class="divider"></div>' +
                    '<h3>TOP ITEMS THIS SHIFT</h3>' +
                    topRows +
                    '<div class="divider"></div>' +
                    '<h3>TRANSACTION LOG</h3>' +
                    txRows +
                    voidAuditSection +
                    '<div class="divider"></div>' +
                    receiptFooterHTML(['Generated ' + fmtDate(new Date().toISOString()), 'Thank you — session closed.']) +
                    '</div>' +
                    receiptPrintScript() +
                    '</body></html>'
                );
                win.document.close();
            }

            // ── IMAGE HELPERS ──
            const fileToB64 = f => new Promise((res, rej) => {
                const r = new FileReader();
                r.onload = e => res(e.target.result);
                r.onerror = () => rej('Read error');
                r.readAsDataURL(f);
            });

            function compressImg(b64, maxW = 480, q = 0.82) {
                return new Promise(res => {
                    const img = new Image();
                    img.onload = () => {
                        const c = document.createElement('canvas');
                        let w = img.width,
                            h = img.height;
                        if (w > maxW) {
                            h = Math.round(h * maxW / w);
                            w = maxW;
                        }
                        c.width = w;
                        c.height = h;
                        c.getContext('2d').drawImage(img, 0, 0, w, h);
                        res(c.toDataURL('image/jpeg', q));
                    };
                    img.src = b64;
                });
            }

            // ── LOADING BUTTON ──
            function setLoading(btn, on) {
                if (!btn) return;
                clearTimeout(btn._slowTimer);
                if (on) {
                    btn.dataset.orig = btn.innerHTML;
                    btn.innerHTML = '<span class="spinner"></span>';
                    btn.disabled = true;
                    // If a save is still going after 6s, say so — a bare spinner with no
                    // change for that long reads as "frozen" on slow/free hosting, which is
                    // exactly what prompted people to tap Save again or give up.
                    btn._slowTimer = setTimeout(() => {
                        if (btn.disabled) btn.innerHTML = '<span class="spinner"></span> <span style="font-size:.72rem;">still working…</span>';
                    }, 6000);
                } else {
                    btn.innerHTML = btn.dataset.orig || btn.innerHTML;
                    btn.disabled = false;
                }
            }

            // ════════════════════════════════
            // IMAGE UPLOAD (used on products page)
            // ════════════════════════════════
            let imgB64 = null;

            function previewImg(e) {
                const file = e.target.files[0];
                if (!file) return;
                fileToB64(file).then(b64 => compressImg(b64)).then(b64 => {
                    imgB64 = b64;
                    const preview = document.getElementById('img-preview');
                    const placeholder = document.getElementById('img-placeholder');
                    const removeBtn = document.getElementById('img-remove-btn');
                    if (preview) {
                        preview.src = b64;
                        preview.style.display = 'block';
                    }
                    if (placeholder) placeholder.style.display = 'none';
                    if (removeBtn) removeBtn.style.display = '';
                }).catch(() => toast('Failed to load image', 'error'));
            }

            function removeImg() {
                imgB64 = null;
                const preview = document.getElementById('img-preview');
                const placeholder = document.getElementById('img-placeholder');
                const removeBtn = document.getElementById('img-remove-btn');
                const gallery = document.getElementById('img-input-gallery');
                const camera = document.getElementById('img-input-camera');
                if (preview) {
                    preview.src = '';
                    preview.style.display = 'none';
                }
                if (placeholder) placeholder.style.display = 'block';
                if (removeBtn) removeBtn.style.display = 'none';
                if (gallery) gallery.value = '';
                if (camera) camera.value = '';
            }

            // ════════════════════════════════
            // DASHBOARD
            // ════════════════════════════════
            let cart = [],
                allProds = [],
                allCats = [],
                activeCat = 'All';
            // Keyboard-nav: index of the cart row currently highlighted via ↑/↓.
            let focusedCartIdx = -1;
            // Held Carts: transactions parked mid-sale so the cashier can start a fresh
            // one and come back later. Kept in memory only (cleared on page reload) —
            // there's no backend table for this since a shift's held carts are meant to
            // be resolved before close-out anyway.
            let heldCarts = [];

            // ══════════════════════════════════════════════════════════════════
            // OFFLINE / POWER-LOSS RESILIENCE
            // Two separate protections:
            //  1. CART AUTOSAVE — the in-progress cart + cash tendered is mirrored to
            //     localStorage on every change (see updateCartUI/calcChange above). If
            //     the PC loses power or the tab closes mid-sale, reopening the Cashier
            //     page offers to restore exactly what was there.
            //  2. PENDING SALE QUEUE — if "Process Payment" is clicked while offline (or
            //     the request to the server fails to reach it at all), the sale is NOT
            //     lost or blocked: it's saved locally, the receipt still prints with a
            //     clearly-marked local reference, and it auto-syncs to the server the
            //     moment connectivity returns (via the browser's 'online' event, a
            //     periodic retry timer, and a check on every page load).
            // ══════════════════════════════════════════════════════════════════
            const CART_AUTOSAVE_KEY = 'pangga_cart_autosave_v1';
            const PENDING_SALES_KEY = 'pangga_pending_sales_v1';

            // A connectivity failure can surface two different ways here:
            //  - apiPost/apiGet return null (fetch itself threw — no service worker,
            //    or the request wasn't intercepted).
            //  - the inline service worker (see bottom of file) intercepts 'action='
            //    requests while offline and resolves them with a normal 200 response
            //    body of {success:false,error:'Offline'} instead of letting fetch
            //    reject — so a plain `!r.success` check alone would misread this as a
            //    real server-side rejection instead of "can't reach the server".
            function isOfflineResult(r) {
                return r === null || (r && r.success === false && r.error === 'Offline');
            }

            function saveCartAutosave() {
                try {
                    const cashVal = document.getElementById('cash-input')?.value || '';
                    if (!cart.length) {
                        localStorage.removeItem(CART_AUTOSAVE_KEY);
                        return;
                    }
                    localStorage.setItem(CART_AUTOSAVE_KEY, JSON.stringify({
                        cart,
                        cash: cashVal,
                        savedAt: Date.now()
                    }));
                } catch (e) {
                    /* localStorage unavailable/full — autosave is best-effort, never blocks the sale */ }
            }

            function clearCartAutosave() {
                try {
                    localStorage.removeItem(CART_AUTOSAVE_KEY);
                } catch (e) {}
            }

            // Called once from dashInit(). If a previous session left an unfinished
            // cart behind (crash, power loss, accidental tab close), offer to bring it
            // back instead of silently discarding it.
            function restoreCartIfAny() {
                let saved = null;
                try {
                    saved = JSON.parse(localStorage.getItem(CART_AUTOSAVE_KEY) || 'null');
                } catch (e) {
                    saved = null;
                }
                if (!saved || !Array.isArray(saved.cart) || !saved.cart.length) return;
                if (cart.length) return; // don't clobber a cart already in progress this session

                const ageMin = Math.round((Date.now() - (saved.savedAt || 0)) / 60000);
                const ok = confirm(
                    'An unfinished sale was found (from ' + (ageMin <= 1 ? 'less than a minute ago' : ageMin + ' minute(s) ago') + '), ' +
                    'likely left over from a power loss, crash, or closed tab.\n\n' +
                    'Restore it (' + saved.cart.length + ' item line(s)) and continue the sale?'
                );
                if (!ok) {
                    clearCartAutosave();
                    return;
                }
                cart = saved.cart;
                updateCartUI();
                renderGrid();
                const cashInp = document.getElementById('cash-input');
                if (cashInp && saved.cash) {
                    cashInp.value = saved.cash;
                    calcChange();
                }
                openModal('cart-modal');
                toast('Previous cart restored', 'success');
            }

            function pendingSalesList() {
                try {
                    return JSON.parse(localStorage.getItem(PENDING_SALES_KEY) || '[]');
                } catch (e) {
                    return [];
                }
            }

            function savePendingSalesList(list) {
                try {
                    localStorage.setItem(PENDING_SALES_KEY, JSON.stringify(list));
                } catch (e) {}
            }

            // Queues a completed sale locally when the server can't be reached right
            // now (offline / mid power-blip). Returns the local pending reference used
            // on the receipt in the meantime — e.g. "PEND-8F3K2A".
            function queuePendingSale(payload) {
                const localRef = 'PEND-' + Date.now().toString(36).toUpperCase().slice(-6) + Math.random().toString(36).slice(2, 4).toUpperCase();
                const list = pendingSalesList();
                list.push({
                    localRef,
                    payload,
                    createdAt: Date.now()
                });
                savePendingSalesList(list);
                renderPendingSyncBadge();
                return localRef;
            }

            // Retries every queued offline sale against the server. Safe to call
            // repeatedly/aggressively — each entry is only removed from the queue once
            // the server confirms it was actually recorded, so a sale can never be lost
            // even if this fires several times back-to-back (e.g. 'online' event AND
            // the periodic timer both firing around the same moment).
            let _flushingPendingSales = false;
            async function flushPendingSales() {
                if (_flushingPendingSales) return;
                const list = pendingSalesList();
                if (!list.length) {
                    renderPendingSyncBadge();
                    return;
                }
                if (navigator.onLine === false) {
                    renderPendingSyncBadge();
                    return;
                }
                _flushingPendingSales = true;
                let syncedCount = 0;
                const remaining = [];
                for (const entry of list) {
                    const r = await apiPost('add_transaction', entry.payload);
                    if (r?.success) {
                        syncedCount++;
                    } else if (isOfflineResult(r)) {
                        // Still can't reach the server — keep this and every entry after it
                        // queued, and stop trying for now rather than hammering repeatedly.
                        remaining.push(entry);
                        const idx = list.indexOf(entry);
                        remaining.push(...list.slice(idx + 1));
                        break;
                    } else {
                        // Server reachable but rejected it (e.g. stock validation) — surface
                        // it instead of retrying forever on a sale that will never succeed.
                        toast('Offline sale ' + entry.localRef + ' failed to sync: ' + (r?.error || 'unknown error') + ' — please review manually', 'error');
                    }
                }
                savePendingSalesList(remaining);
                _flushingPendingSales = false;
                renderPendingSyncBadge();
                if (syncedCount > 0) {
                    toast('Synced ' + syncedCount + ' offline sale(s) to the server', 'success');
                    loadStats();
                    invalidateProdCache();
                    loadAllProds(true);
                    loadTopSellers();
                }
            }

            // Small persistent badge (auto-injected, no HTML markup needed) showing how
            // many sales are still waiting to sync — tap it to retry immediately.
            function renderPendingSyncBadge() {
                const list = pendingSalesList();
                let badge = document.getElementById('pending-sync-badge');
                if (!list.length) {
                    if (badge) badge.remove();
                    return;
                }
                if (!badge) {
                    badge = document.createElement('div');
                    badge.id = 'pending-sync-badge';
                    badge.style.cssText = 'position:fixed;bottom:90px;right:20px;z-index:500;background:#e67e22;color:#fff;font-weight:700;font-size:.82rem;padding:10px 16px;border-radius:99px;box-shadow:var(--shadow-lg);cursor:pointer;display:flex;align-items:center;gap:8px;';
                    badge.onclick = () => {
                        toast('Retrying sync…', 'default');
                        flushPendingSales();
                    };
                    document.body.appendChild(badge);
                }
                badge.innerHTML = list.length + ' sale(s) pending sync — tap to retry';
            }

            // Retry whenever the browser regains connectivity, plus a periodic sweep
            // every 20s in case the 'online' event doesn't fire reliably on this
            // device, and once immediately on page load in case sales were queued
            // during a previous, now-closed session.
            window.addEventListener('online', flushPendingSales);
            setInterval(flushPendingSales, 20000);



            function dashInit() {
                if (cur_page !== 'dashboard') return;
                const h = new Date().getHours();
                document.getElementById('greet').textContent = h < 12 ? 'Morning' : h < 17 ? 'Afternoon' : 'Evening';
                apiGet('get_settings').then(s => {
                    CUR = s?.data?.currency || '₱';
                    VAT_RATE = Math.max(0, parseFloat(s?.data?.vat_rate || 0));
                    TAX_RATE = Math.max(0, parseFloat(s?.data?.tax_rate || 0));
                    const rawName = s?.data?.shop_name;
                    const finalShopName = rawName && rawName !== 'PANGGA STORE' && rawName !== 'PANGGA POS' && rawName !== 'POS SYSTEM' ? rawName : 'ProCast';
                    document.getElementById('shop-name').textContent = finalShopName;
                    updateCartUI();
                });
                loadStats();
                loadAllProds();
                loadTopSellers();
                if (USER_ROLE !== 'staff') {
                    const scheduleAI = () => loadAIHighlights();
                    if ('requestIdleCallback' in window) requestIdleCallback(scheduleAI, { timeout: 1500 });
                    else setTimeout(scheduleAI, 800);
                }
                // Offline/power-loss protections: offer to restore any cart left over
                // from a crash/power loss, and try syncing any sales that were queued
                // locally while the server was unreachable.
                restoreCartIfAny();
                renderPendingSyncBadge();
                flushPendingSales();
            }

            // Lightweight preview pull for the dashboard highlight cards —
            // reuses the same endpoints as the Forecast page but only reads
            // counts, so it stays fast even on a slow connection.
            function loadAIHighlights() {
                apiGet('get_all_forecasts', {
                    period: 'daily'
                }).then(r => {
                    const cntEl = document.getElementById('dash-fc-count');
                    const rstEl = document.getElementById('dash-fc-restock');
                    if (!r?.success) {
                        if (cntEl) cntEl.textContent = '—';
                        if (rstEl) rstEl.textContent = '—';
                        return;
                    }
                    const forecasts = r.data.forecasts || [];
                    const needRestock = forecasts.filter(f => (f.restock_suggest || 0) > 0).length;
                    if (cntEl) cntEl.textContent = forecasts.length;
                    if (rstEl) rstEl.textContent = needRestock;
                });
                apiGet('get_combo_recommendations', {
                    limit: 10
                }).then(r => {
                    const cEl = document.getElementById('dash-combo-count');
                    if (!r?.success) {
                        if (cEl) cEl.textContent = '—';
                        return;
                    }
                    const combos = (r.data.combos && r.data.combos.length) ? r.data.combos : (r.data.recommendations || []);
                    if (cEl) cEl.textContent = combos.length;
                });
            }

            // Which window the Revenue/Profit cards show — 'week' (7-day) to match
            // the dashboard's long-standing default, switchable to Today/30-Day/All
            // (All replaces what used to be a separate fixed "All-Time Revenue"
            // card). Both cards always read the SAME period so they describe one
            // window, and both render their own copy of the same toggle buttons —
            // clicking either copy moves both cards together.
            let dashStatsData = null;
            let dashPeriod = 'week';
            const DASH_PERIODS = [
                ['today', 'Today'],
                ['week', '7D'],
                ['month', '30D'],
                ['all', 'All']
            ];

            function renderDashPeriodButtons() {
                // Reuses the exact same .period-btn / .period-btn.active classes as
                // the Daily/Weekly/Monthly toggle on Sales History — light pill when
                // inactive, solid accent-blue pill when active — just sized down to
                // fit a compact stat-card header instead of a full toolbar.
                const html = DASH_PERIODS.map(([val, label]) =>
                    '<button type="button" class="btn period-btn dash-period-btn' + (val === dashPeriod ? ' active' : '') + '" ' +
                    'onclick="setDashPeriod(\'' + val + '\')">' + label + '</button>'
                ).join('');
                document.querySelectorAll('.stat-period-group').forEach(g => g.innerHTML = html);
            }

            function setDashPeriod(period) {
                dashPeriod = period;
                renderDashPeriodButtons();
                renderPeriodStats();
            }

            function renderPeriodStats() {
                if (!dashStatsData) return;
                const d = dashStatsData;
                const revKey = { today: 'today_revenue', week: 'week_revenue', month: 'month_revenue', all: 'total_revenue' }[dashPeriod];
                const profitKey = { today: 'today_profit', week: 'week_profit', month: 'month_profit', all: 'total_profit' }[dashPeriod];
                const txKey = { today: 'today_sales', week: 'week_sales', month: 'month_sales', all: 'total_tx' }[dashPeriod];
                const label = { today: "today's", week: '7-day', month: '30-day', all: 'all-time' }[dashPeriod];
                document.getElementById('s-week').textContent = fmt(d[revKey]);
                document.getElementById('s-week-label').textContent = label + ' revenue · ' + (d[txKey] || 0) + ' orders';
                document.getElementById('s-profit').textContent = fmt(d[profitKey]);
                document.getElementById('s-profit-label').textContent = label + ' profit';
            }

            function loadStats() {
                apiGet('get_stats').then(r => {
                    // Previously a silent return here — if this call ever failed, every
                    // dashboard card just sat on its "—" placeholder forever with no
                    // indication anything was wrong. Now it says so, so a real backend
                    // issue is visible instead of looking like the app is just slow.
                    if (!r?.success) {
                        toast(r?.error ? ('Dashboard stats: ' + r.error) : 'Could not load dashboard stats', 'error');
                        return;
                    }
                    const d = r.data;
                    dashStatsData = d;
                    document.getElementById('s-today-rev').textContent = fmt(d.today_revenue);
                    document.getElementById('s-today-cnt').textContent = d.today_sales + ' transactions';
                    document.getElementById('s-prods').textContent = d.product_count;
                    document.getElementById('s-lowstock').textContent = d.low_stock + ' low stock';
                    renderDashPeriodButtons();
                    renderPeriodStats();
                });
            }

            function loadAllProds(force = false) {
                if (force) invalidateProdCache();

                // Instant paint from memory or session cache!
                if (!force && _prodCache.data?.data && Array.isArray(_prodCache.data.data) && _prodCache.data.data.length > 0) {
                    allProds = _prodCache.data.data;
                    renderGrid(true);
                }

                let _loadingProdsFreshRendered = false;
                Promise.all([
                    apiGetProducts(force, (fresh) => {
                        if (fresh?.success && Array.isArray(fresh.data)) {
                            allProds = fresh.data;
                            const succModal = document.getElementById('success-modal');
                            if (!succModal || !succModal.classList.contains('open')) {
                                renderGrid();
                                _loadingProdsFreshRendered = true;
                            }
                        }
                    }),
                    apiGet('get_categories')
                ]).then(([pr, cr]) => {
                    if (pr?.success && Array.isArray(pr.data)) allProds = pr.data;
                    if (cr?.success && Array.isArray(cr.data)) allCats = cr.data;
                    renderCatPills();
                    const succModal = document.getElementById('success-modal');
                    if (!succModal || !succModal.classList.contains('open')) {
                        if (!_loadingProdsFreshRendered) {
                            renderGrid(true);
                        }
                    }
                }).catch(() => {
                    if (!allProds || !allProds.length) {
                        const pg = document.getElementById('prods-grid');
                        if (pg) pg.innerHTML = '<div style="grid-column:1/-1;text-align:center;padding:30px;"><div style="color:var(--text);font-weight:700;margin-bottom:6px;">Could not load products</div><button type="button" class="btn btn-primary btn-sm" onclick="loadAllProds(true)">Tap to Retry</button></div>';
                    }
                });
            }

            // ── PRODUCT AUTOCOMPLETE SUGGESTIONS (Based on first letters) ──
            function getProductSuggestions(prods, rawQuery, maxResults = 8) {
                if (!Array.isArray(prods) || !rawQuery) return [];
                const q = rawQuery.trim().toLowerCase();
                if (!q) return [];

                const startsWith = [];
                const wordStarts = [];
                const containsSub = [];
                const seen = new Set();

                for (let i = 0; i < prods.length; i++) {
                    const p = prods[i];
                    if (!p || !p.name) continue;
                    const name = p.name.toLowerCase();
                    if (name.startsWith(q)) {
                        startsWith.push(p);
                        seen.add(p.id);
                    }
                }
                startsWith.sort((a, b) => a.name.localeCompare(b.name));

                for (let i = 0; i < prods.length; i++) {
                    const p = prods[i];
                    if (!p || !p.name || seen.has(p.id)) continue;
                    const name = p.name.toLowerCase();
                    if (name.includes(' ' + q) || name.includes('-' + q) || name.includes('/' + q)) {
                        wordStarts.push(p);
                        seen.add(p.id);
                    }
                }
                wordStarts.sort((a, b) => a.name.localeCompare(b.name));

                for (let i = 0; i < prods.length; i++) {
                    const p = prods[i];
                    if (!p || !p.name || seen.has(p.id)) continue;
                    const name = p.name.toLowerCase();
                    const brand = (p.brand || '').toLowerCase();
                    const sup = (p.supplier || '').toLowerCase();
                    const cat = (p.category_name || '').toLowerCase();
                    const bar = (p.barcode || '').toLowerCase();
                    if (name.includes(q) || brand.includes(q) || sup.includes(q) || cat.includes(q) || bar.includes(q)) {
                        containsSub.push(p);
                        seen.add(p.id);
                    }
                }

                return [...startsWith, ...wordStarts, ...containsSub].slice(0, maxResults);
            }

            let _dashSuggestTimer = null;
            function hideDashSearchSuggestSoon() {
                clearTimeout(_dashSuggestTimer);
                _dashSuggestTimer = setTimeout(() => {
                    const box = document.getElementById('dash-search-suggest');
                    if (box) box.style.display = 'none';
                }, 220);
            }

            function selectDashSearchProduct(name) {
                const inp = document.getElementById('search-inp');
                if (inp) {
                    inp.value = name;
                }
                const box = document.getElementById('dash-search-suggest');
                if (box) {
                    box.style.display = 'none';
                    box.innerHTML = '';
                }
                filterProds();
            }

            function onDashSearchInput(el) {
                filterProds();
                const box = document.getElementById('dash-search-suggest');
                if (!box) return;
                const val = (el ? el.value : (document.getElementById('search-inp')?.value || '')).trim();
                if (!val) {
                    box.style.display = 'none';
                    box.innerHTML = '';
                    return;
                }
                const prods = Array.isArray(allProds) && allProds.length ? allProds : [];
                const matches = getProductSuggestions(prods, val, 8);
                if (!matches.length) {
                    box.style.display = 'none';
                    box.innerHTML = '';
                    return;
                }
                box.innerHTML = matches.map(p => {
                    const price = CUR + parseFloat(p.price || 0).toFixed(2);
                    const stock = p.quantity !== undefined ? p.quantity : (p.store_quantity ?? 0);
                    return '<div class="search-suggest-item" onmousedown="selectDashSearchProduct(' + jsAttr(p.name) + ')">' +
                        '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">' +
                            '<span style="font-weight:600;color:var(--text);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + escapeHtml(p.name) + '</span>' +
                            '<span style="font-size:.78rem;font-weight:700;color:var(--accent);white-space:nowrap;">' + price + '</span>' +
                        '</div>' +
                        '<div style="font-size:.74rem;color:var(--text3);margin-top:2px;display:flex;gap:8px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' +
                            (p.category_name ? '<span>' + escapeHtml(p.category_name) + '</span>' : '') +
                            '<span>Stock: ' + stock + '</span>' +
                            (p.barcode ? '<span>SKU: ' + escapeHtml(p.barcode) + '</span>' : '') +
                        '</div>' +
                    '</div>';
                }).join('');
                box.style.display = 'block';
            }

            document.addEventListener('click', function(e) {
                if (!e.target.closest('.search-wrap')) {
                    const d = document.getElementById('dash-search-suggest');
                    if (d) d.style.display = 'none';
                    const w = document.getElementById('wh-search-suggest');
                    if (w) w.style.display = 'none';
                }
            });

            function filterProds() {
                renderGrid();
            }

            function renderCatPills() {
                const el = document.getElementById('cat-pills');
                if (!el) return;
                const cats = ['All', ...allCats.map(c => c.name)];
                el.innerHTML = cats.map(c =>
                    '<button class="cat-pill ' + (c === activeCat ? 'active' : '') + '" onclick="setActiveCat(\'' + c + '\')">' + c + '</button>'
                ).join('');
            }

            function setActiveCat(c) {
                activeCat = c;
                renderCatPills();
                renderGrid();
            }

            // Resolves whether a product currently has an active promo/discount price —
            // valid only when promo_price is a positive number strictly lower than the
            // regular price. Used by the Sales grid, Products grid, Cart, and Receipt so
            // they all agree on what counts as "on promo".
            function getPromoInfo(p) {
                const price = parseFloat(p.price) || 0;
                const promo = (p.promo_price !== null && p.promo_price !== undefined && p.promo_price !== '') ? parseFloat(p.promo_price) : null;
                const active = promo !== null && !isNaN(promo) && promo > 0 && promo < price;
                return {
                    active,
                    price,
                    promo: active ? promo : null
                };
            }

            // ── VIRTUAL / CHUNKED GRID RENDERING ────────────────────────────────
            // Rendering 800+ cards into innerHTML freezes the main thread on lower-end
            // POS terminals and phones. This chunked renderer draws 30 cards first so
            // the interface appears instantly, then transparently appends subsequent
            // chunks of 30 as the cashier scrolls down using an IntersectionObserver.
            let _gridFilteredProds = [];
            let _gridRenderedCount = 0;
            const _GRID_CHUNK_SIZE = 30;
            let _gridObserver = null;

            let _dashStockSource = 'store'; // 'store', 'warehouse', 'all'

            function isOwnerOrAdmin() {
                return typeof USER_ROLE !== 'undefined' && (USER_ROLE === 'owner' || USER_ROLE === 'admin');
            }

            function setDashStockSource(src, btn) {
                _dashStockSource = src;
                document.querySelectorAll('.dash-src-btn').forEach(b => b.classList.remove('active'));
                if (btn) btn.classList.add('active');
                renderGrid();
            }

            function buildProductCardHtml(p) {
                const inCartQty = cart.filter(c => c.product_id === p.id).reduce((s, c) => s + c.qty, 0);
                const privileged = isOwnerOrAdmin();
                const threshold = p.low_stock_threshold ?? 5;

                let availStock = 0;
                let isOut = false;
                let isLow = false;
                let stockMeta = '';
                let clickHandler = '';

                if (privileged) {
                    const stQty = parseInt(p.quantity) || 0;
                    const whQty = parseInt(p.warehouse_quantity) || 0;
                    if (_dashStockSource === 'warehouse') {
                        availStock = whQty;
                        isOut = availStock <= 0;
                        isLow = availStock > 0 && availStock <= threshold;
                        stockMeta = (p.category_name || 'Uncategorized') + ' · Wh: ' + whQty;
                        clickHandler = isOut ? '' : 'onclick="addToCart(' + p.id + ', 1, \'warehouse\')"';
                    } else if (_dashStockSource === 'all') {
                        availStock = stQty + whQty;
                        isOut = availStock <= 0;
                        isLow = availStock > 0 && availStock <= threshold;
                        stockMeta = (p.category_name || 'Uncategorized') + ' · Store: ' + stQty + ' | Wh: ' + whQty;
                        clickHandler = isOut ? '' : 'onclick="addToCart(' + p.id + ')"';
                    } else { // 'store'
                        availStock = stQty;
                        isOut = availStock <= 0;
                        isLow = availStock > 0 && availStock <= threshold;
                        stockMeta = (p.category_name || 'Uncategorized') + ' · Store: ' + stQty;
                        clickHandler = isOut ? '' : 'onclick="addToCart(' + p.id + ', 1, \'store\')"';
                    }
                } else {
                    availStock = parseInt(p.quantity) || 0;
                    isOut = availStock <= 0;
                    isLow = availStock > 0 && availStock <= threshold;
                    stockMeta = (p.category_name || 'Uncategorized') + ' · Stock: ' + availStock;
                    clickHandler = isOut ? '' : 'onclick="addToCart(' + p.id + ')"';
                }

                const promoInfo = getPromoInfo(p);
                const img = p.has_image == 1 ?
                    '<img src="' + prodImgUrl(p.id, p.updated_at) + '" class="product-card-img" loading="lazy" data-fallback="div" onerror="imgFallback(this)"/>' :
                    '<div class="product-card-ph"><img src="' + DEFAULT_PRODUCT_IMG + '" class="default-prod-img" alt=""></div>';
                const priceHTML = promoInfo.active ?
                    '<span class="promo-strike">' + fmt(promoInfo.price) + '</span><span class="promo-now">' + fmt(promoInfo.promo) + '</span>' :
                    fmt(p.price);
                const descLine = p.description ?
                    '<div class="product-card-meta" style="opacity:.7;font-style:italic;">' + escapeHtml(p.description.length > 60 ? p.description.slice(0, 60) + '…' : p.description) + '</div>' : '';
                return '<div class="product-card" ' + clickHandler + (isOut ? ' style="opacity:.55;cursor:not-allowed;"' : '') + '>' +
                    img +
                    (isLow && !isOut ? '<span class="low-badge">Low</span>' : '') +
                    (isOut ? '<span class="low-badge">Out</span>' : '') +
                    (promoInfo.active && !isOut ? '<span class="sale-badge">SALE</span>' : '') +
                    (inCartQty > 0 ? '<span class="qty-badge">' + inCartQty + '</span>' : '') +
                    '<div class="product-card-body">' +
                    '<div class="product-card-name">' + escapeHtml(p.name) + '</div>' +
                    '<div class="product-card-price">' + priceHTML + '</div>' +
                    '<div class="product-card-meta">' + stockMeta + '</div>' +
                    descLine +
                    '</div></div>';
            }

            function renderNextGridChunk() {
                const grid = document.getElementById('prods-grid');
                if (!grid) return;
                const nextChunk = _gridFilteredProds.slice(_gridRenderedCount, _gridRenderedCount + _GRID_CHUNK_SIZE);
                if (!nextChunk.length) {
                    const sentinel = document.getElementById('prods-grid-sentinel');
                    if (sentinel) sentinel.remove();
                    return;
                }
                const sentinel = document.getElementById('prods-grid-sentinel');
                const html = nextChunk.map(buildProductCardHtml).join('');
                if (sentinel) {
                    sentinel.insertAdjacentHTML('beforebegin', html);
                } else {
                    grid.insertAdjacentHTML('beforeend', html);
                }
                _gridRenderedCount += nextChunk.length;
                if (_gridRenderedCount >= _gridFilteredProds.length) {
                    const s = document.getElementById('prods-grid-sentinel');
                    if (s) s.remove();
                }
            }

            function setupGridObserver() {
                if (_gridObserver) {
                    _gridObserver.disconnect();
                    _gridObserver = null;
                }
                const sentinel = document.getElementById('prods-grid-sentinel');
                if (!sentinel) return;
                if ('IntersectionObserver' in window) {
                    _gridObserver = new IntersectionObserver((entries) => {
                        if (entries[0] && entries[0].isIntersecting) {
                            renderNextGridChunk();
                        }
                    }, { root: null, rootMargin: '300px' });
                    _gridObserver.observe(sentinel);
                } else {
                    while (_gridRenderedCount < _gridFilteredProds.length) {
                        renderNextGridChunk();
                    }
                }
            }

            function renderGrid(reset = true) {
                const q = (document.getElementById('search-inp')?.value || '').toLowerCase();
                _gridFilteredProds = allProds.filter(p => {
                    const mc = activeCat === 'All' || p.category_name === activeCat;
                    const mq = !q || p.name.toLowerCase().includes(q) || (p.category_name || '').toLowerCase().includes(q);
                    return mc && mq;
                });
                const grid = document.getElementById('prods-grid');
                if (!grid) return;
                if (!_gridFilteredProds.length) {
                    if (_gridObserver) { _gridObserver.disconnect(); _gridObserver = null; }
                    grid.innerHTML = '<div style="grid-column:1/-1"><div class="empty-state"><div class="empty-icon" style="display:flex;justify-content:center;"><img src="' + DEFAULT_PRODUCT_IMG + '" class="default-prod-img" style="width:56px;height:56px;object-fit:cover;border-radius:10px;margin-bottom:8px;opacity:.7;" alt=""></div><div class="empty-text">No products found</div></div></div>';
                    return;
                }
                if (reset) {
                    _gridRenderedCount = Math.min(_GRID_CHUNK_SIZE, _gridFilteredProds.length);
                } else {
                    _gridRenderedCount = Math.min(Math.max(_GRID_CHUNK_SIZE, _gridRenderedCount), _gridFilteredProds.length);
                }
                grid.innerHTML = _gridFilteredProds.slice(0, _gridRenderedCount).map(buildProductCardHtml).join('');
                if (_gridRenderedCount < _gridFilteredProds.length) {
                    const sentinel = document.createElement('div');
                    sentinel.id = 'prods-grid-sentinel';
                    sentinel.style.cssText = 'grid-column:1/-1;height:40px;display:flex;align-items:center;justify-content:center;color:var(--text3);font-size:.82rem;';
                    sentinel.innerHTML = '<span>Loading more products…</span>';
                    grid.appendChild(sentinel);
                    setupGridObserver();
                }
            }

            function loadTopSellers() {
                apiGet('get_top_products', {
                    limit: 8
                }).then(r => {
                    if (!r?.success) return;
                    const tops = r.data;
                    const el = document.getElementById('top-sellers');
                    if (!el) return;
                    if (!tops.length) {
                        el.innerHTML = '<div style="text-align:center;padding:16px;color:var(--text3);font-size:.83rem;">No sales yet</div>';
                        return;
                    }
                    el.innerHTML = tops.map((p, i) => {
                        const rc = i === 0 ? 'gold' : i === 1 ? 'silver' : i === 2 ? 'bronze' : '';
                        const imgEl = p.has_image ? '<img src="' + prodImgUrl(p.id, p.updated_at) + '" loading="lazy" style="width:100%;height:100%;object-fit:cover;" onerror="imgFallback(this)"/>' : '<img src="' + DEFAULT_PRODUCT_IMG + '" class="default-prod-img" alt="">';
                        return '<div class="top-row">' +
                            '<div class="top-rank ' + rc + '">' + (i + 1) + '</div>' +
                            '<div class="top-img">' + imgEl + '</div>' +
                            '<div class="top-info"><div class="top-name">' + p.name + '</div><div class="top-sales">' + p.total_sold + ' sold</div></div>' +
                            '<div class="top-rev">' + fmt(p.total_revenue) + '</div>' +
                            '</div>';
                    }).join('');
                });
            }

            // ── CART FUNCTIONS ──
            // ── SMART BUNDLE/CASE-AWARE SALE PRICING ──
            // When a product has a Case and/or Bundle configured (Multi-Unit Configuration
            // in Add Product), selling more pieces than one of those thresholds should
            // price the covered portion at the Case/Bundle rate and only the leftover at
            // the piece rate — e.g. Bundle = 12 pcs @ ₱1,000; buyer takes 13 pcs → 1
            // bundle (₱1,000) + 1 loose piece at the piece price, not 13x piece price.
            // Greedy breakdown, largest unit first: Case, then Bundle, then Piece.
            function computeUnitBreakdown(item) {
                const price = +item.price || 0;
                const qty = +item.qty || 0;
                const caseQty = +item.case_qty || 0;
                const casePrice = +item.case_price || 0;
                const packQty = +item.pack_qty || 0;
                const packPrice = +item.pack_price || 0;

                let remaining = qty;
                let subtotal = 0;
                const parts = [];

                if (caseQty > 0 && casePrice > 0) {
                    const cases = Math.floor(remaining / caseQty);
                    if (cases > 0) {
                        subtotal += cases * casePrice;
                        remaining -= cases * caseQty;
                        parts.push({
                            unit: 'case',
                            count: cases
                        });
                    }
                }
                if (packQty > 0 && packPrice > 0) {
                    const bundles = Math.floor(remaining / packQty);
                    if (bundles > 0) {
                        subtotal += bundles * packPrice;
                        remaining -= bundles * packQty;
                        parts.push({
                            unit: 'bundle',
                            count: bundles
                        });
                    }
                }
                if (remaining > 0) {
                    if (item.manual_discount) {
                        const md = item.manual_discount;
                        const discQty = Math.min(remaining, Math.max(1, parseInt(md.qty) || remaining));
                        const basePrice = item.catalog_price ?? item.regular_price ?? price;
                        const discPrice = md.discounted_price ?? price;
                        const regularQty = remaining - discQty;

                        subtotal += (discQty * discPrice) + (regularQty * basePrice);

                        if (discQty < remaining) {
                            parts.push({
                                unit: 'piece',
                                count: discQty,
                                is_discount: true,
                                price: discPrice
                            });
                            parts.push({
                                unit: 'piece',
                                count: regularQty,
                                is_discount: false,
                                price: basePrice
                            });
                        } else {
                            parts.push({
                                unit: 'piece',
                                count: remaining,
                                is_discount: true,
                                price: discPrice
                            });
                        }
                    } else {
                        subtotal += remaining * price;
                        parts.push({
                            unit: 'piece',
                            count: remaining
                        });
                    }
                }

                const breakdownText = parts.length > 1 ?
                    parts.map(p => p.count + ' ' + (p.unit === 'piece' ? ('pc' + (p.count !== 1 ? 's' : '')) : (p.unit + (p.count !== 1 ? 's' : '')))).join(' + ') :
                    '';
                return {
                    subtotal,
                    parts,
                    breakdownText
                };
            }

            // A barcode lookup that matched a product's Bundle or Case barcode (instead
            // of its base Piece barcode) returns matched_unit='pack'/'case'. Scanning
            // that barcode should add the whole bundle/case worth of pieces at once.
            function scanUnitQty(p) {
                if (p?.matched_unit === 'case' && p.case_qty) return parseInt(p.case_qty) || 1;
                if (p?.matched_unit === 'pack' && p.pack_qty) return parseInt(p.pack_qty) || 1;
                return 1;
            }

            function addToCart(pid, qtyOverride, explicitSource) {
                const p = allProds.find(x => x.id == pid);
                if (!p) return;

                const privileged = isOwnerOrAdmin();
                let source = 'store';
                if (privileged) {
                    if (explicitSource) {
                        source = explicitSource;
                    } else if (_dashStockSource === 'warehouse') {
                        source = 'warehouse';
                    } else if (_dashStockSource === 'all') {
                        const stQty = parseInt(p.quantity) || 0;
                        const whQty = parseInt(p.warehouse_quantity) || 0;
                        if (stQty > 0) source = 'store';
                        else if (whQty > 0) source = 'warehouse';
                        else source = 'store';
                    }
                }

                const maxStock = (source === 'warehouse') ? (parseInt(p.warehouse_quantity) || 0) : (parseInt(p.quantity) || 0);
                if (maxStock <= 0) {
                    toast('Out of ' + (source === 'warehouse' ? 'warehouse' : 'store') + ' stock!', 'error');
                    return;
                }

                const addQty = Math.max(1, parseInt(qtyOverride) || 1);
                const ex = cart.find(c => c.product_id === pid && (c.stock_source || 'store') === source);
                if (ex) {
                    if (ex.qty + addQty > maxStock) {
                        toast('Not enough ' + (source === 'warehouse' ? 'warehouse' : 'store') + ' stock! (Max: ' + maxStock + ')', 'warning');
                        return;
                    }
                    ex.qty += addQty;
                } else {
                    if (addQty > maxStock) {
                        toast('Not enough ' + (source === 'warehouse' ? 'warehouse' : 'store') + ' stock! (Max: ' + maxStock + ')', 'warning');
                        return;
                    }
                    // Price chain per line item:
                    //   regular_price  → the shelf/catalog price, always kept as reference
                    //   catalog_price  → regular_price, or the catalog Promo Price if one is active
                    //   price          → what's actually charged (starts equal to catalog_price;
                    //                     a cashier-applied manual_discount, added later in the
                    //                     Cart via the discount button, can markdown it further for
                    //                     this sale only — it never touches the stored product)
                    const promoInfo = getPromoInfo(p);
                    const catalogPrice = promoInfo.active ? promoInfo.promo : parseFloat(p.price);
                    // Bundle/Case tiers each resolve their own promo independently, same rule
                    // as the piece tier: only active when promo < regular and > 0.
                    const packRegular = p.pack_price ? parseFloat(p.pack_price) : 0;
                    const packPromo = (p.promo_pack_price !== null && p.promo_pack_price !== undefined && p.promo_pack_price !== '') ? parseFloat(p.promo_pack_price) : null;
                    const packPromoActive = packPromo !== null && !isNaN(packPromo) && packPromo > 0 && packRegular > 0 && packPromo < packRegular;
                    const caseRegular = p.case_price ? parseFloat(p.case_price) : 0;
                    const casePromo = (p.promo_case_price !== null && p.promo_case_price !== undefined && p.promo_case_price !== '') ? parseFloat(p.promo_case_price) : null;
                    const casePromoActive = casePromo !== null && !isNaN(casePromo) && casePromo > 0 && caseRegular > 0 && casePromo < caseRegular;
                    cart.push({
                        product_id: pid,
                        stock_source: source,
                        name: p.name,
                        price: catalogPrice,
                        qty: addQty,
                        is_promo: promoInfo.active,
                        regular_price: parseFloat(p.price),
                        catalog_price: catalogPrice,
                        manual_discount: null,
                        has_image: p.has_image == 1,
                        img_v: p.updated_at || '',
                        category_name: p.category_name || '',
                        description: p.description || '',
                        barcode: p.barcode || '',
                        brand: p.brand || '',
                        supplier: p.supplier || '',
                        unit_type: p.unit_type || '',
                        unit_size: p.unit_size || '',
                        pack_qty: p.pack_qty ? parseInt(p.pack_qty) : 0,
                        pack_price: packPromoActive ? packPromo : packRegular,
                        pack_regular_price: packRegular,
                        is_pack_promo: packPromoActive,
                        case_qty: p.case_qty ? parseInt(p.case_qty) : 0,
                        case_price: casePromoActive ? casePromo : caseRegular,
                        case_regular_price: caseRegular,
                        is_case_promo: casePromoActive
                    });
                }
                const srcLabel = (privileged && source === 'warehouse') ? ' (Warehouse)' : '';
                toast(p.name + (addQty > 1 ? ' ×' + addQty : '') + srcLabel + ' added', 'success');
                updateCartUI();
                renderGrid(false);
                const cartModalEl = document.getElementById('cart-modal');
                if (cartModalEl && cartModalEl.classList.contains('open')) {
                    const active = document.activeElement;
                    if (!active || (!active.classList?.contains('cart-qty-input') && active.id !== 'search-inp')) {
                        setTimeout(() => focusCartCashTendered(false), 50);
                    }
                }
            }

            function removeFromCart(pid, stockSource) {
                cart = cart.filter(c => !(c.product_id === pid && (!stockSource || (c.stock_source || 'store') === stockSource)));
                updateCartUI();
                const cartModal = document.getElementById('cart-modal');
                if (!cartModal || !cartModal.classList.contains('open')) {
                    renderGrid(false);
                }
            }

            function changeQty(pid, d, stockSource) {
                const item = cart.find(c => c.product_id === pid && (!stockSource || (c.stock_source || 'store') === stockSource));
                const prod = allProds.find(p => p.id == pid);
                if (!item) return;
                const src = item.stock_source || 'store';
                const maxStock = (src === 'warehouse') ? (parseInt(prod?.warehouse_quantity) || 0) : (parseInt(prod?.quantity) || 0);
                const nextQty = item.qty + d;
                if (d > 0 && nextQty > maxStock) {
                    toast('Only ' + maxStock + ' available in ' + (src === 'warehouse' ? 'warehouse' : 'store'), 'warning');
                    return;
                }
                item.qty = Math.max(1, Math.min(nextQty, maxStock || 999));
                if (item.manual_discount && item.manual_discount.qty > item.qty) {
                    item.manual_discount.qty = item.qty;
                }
                updateCartUI();
                const cartModal = document.getElementById('cart-modal');
                if (!cartModal || !cartModal.classList.contains('open')) {
                    renderGrid(false);
                }
                focusCartQtyInput(pid, src);
            }

            // Called when a cart row's qty <input> is edited directly — either by typing
            // (keyboard nav "type a number to set qty") or by the browser's native number
            // spinner. Clamps to available stock and re-renders.
            function setQtyDirect(pid, val, stockSource) {
                const item = cart.find(c => c.product_id === pid && (!stockSource || (c.stock_source || 'store') === stockSource));
                const prod = allProds.find(p => p.id == pid);
                if (!item) return;
                let n = parseInt(val);
                if (isNaN(n) || n < 1) n = 1;
                const src = item.stock_source || 'store';
                const max = (src === 'warehouse') ? (parseInt(prod?.warehouse_quantity) || 0) : (parseInt(prod?.quantity) || 0);
                if (n > max) {
                    n = max;
                    toast('Only ' + max + ' in stock', 'warning');
                }
                item.qty = n;
                if (item.manual_discount && item.manual_discount.qty > item.qty) {
                    item.manual_discount.qty = item.qty;
                }
                updateCartUI();
                const cartModal = document.getElementById('cart-modal');
                if (!cartModal || !cartModal.classList.contains('open')) {
                    renderGrid(false);
                }
                focusCartQtyInput(pid, src);
            }

            function focusCartQtyInput(pid, stockSource) {
                // On mobile touchscreens, never force-focus numeric inputs when tapping +/- buttons
                // to prevent the mobile virtual keyboard from popping up/flashing and resizing viewport
                if (window.matchMedia && window.matchMedia('(hover: none) and (pointer: coarse)').matches) {
                    return;
                }
                const src = stockSource || 'store';
                const inp = document.getElementById('cart-qty-' + pid + '-' + src) || document.getElementById('cart-qty-' + pid);
                if (inp) {
                    inp.focus();
                    inp.select();
                }
            }

            function toggleCartItemSource(pid, currentSrc) {
                if (!isOwnerOrAdmin()) return;
                const prod = allProds.find(p => p.id == pid);
                if (!prod) return;
                const targetSrc = currentSrc === 'warehouse' ? 'store' : 'warehouse';
                const targetMax = targetSrc === 'warehouse' ? (parseInt(prod.warehouse_quantity) || 0) : (parseInt(prod.quantity) || 0);
                if (targetMax <= 0) {
                    toast('No stock available in ' + (targetSrc === 'warehouse' ? 'warehouse' : 'store') + ' to switch!', 'warning');
                    return;
                }
                const item = cart.find(c => c.product_id === pid && (c.stock_source || 'store') === currentSrc);
                if (!item) return;
                const existingTarget = cart.find(c => c.product_id === pid && (c.stock_source || 'store') === targetSrc);
                if (existingTarget) {
                    const combined = existingTarget.qty + item.qty;
                    if (combined > targetMax) {
                        toast('Exceeds available ' + targetSrc + ' stock (' + targetMax + ')', 'warning');
                        return;
                    }
                    existingTarget.qty = combined;
                    cart = cart.filter(c => c !== item);
                } else {
                    if (item.qty > targetMax) {
                        item.qty = targetMax;
                        toast('Adjusted qty to ' + targetMax + ' (' + targetSrc + ' limit)', 'info');
                    }
                    item.stock_source = targetSrc;
                }
                toast('Switched to ' + (targetSrc === 'warehouse' ? 'Warehouse' : 'Store') + ' stock', 'success');
                updateCartUI();
                renderGrid(false);
            }

            // Resolves what the cart line's "PRICE" column should show. Previously this
            // always showed the plain piece price (item.price), even when the qty sold
            // entirely at the Bundle or Case rate — e.g. a product with Bundle = 12 pcs
            // @₱1,000 sold at qty 12 would show "₱1,000 ÷ 12 = ₱83.33/pc" worth of
            // pieces but the column displayed the raw piece price instead, which didn't
            // match what was actually charged. Now: single-tier sales show that tier's
            // real unit price with a small "/bundle" or "/case" tag; mixed-tier sales
            // (see the bulk breakdown card below the row) show the piece price with a
            // "mixed" tag since one column can't show two different tier prices at once.
            function cartPriceColHTML(item, bd) {
                // Piece tier: strike through the regular price whenever the charged price
                // is lower than it — whether that's from a catalog Promo, a cashier's
                // manual Discount, or both stacked together.
                if (item.manual_discount && item.manual_discount.qty && item.manual_discount.qty < item.qty) {
                    const md = item.manual_discount;
                    const base = item.catalog_price ?? item.regular_price ?? item.price;
                    return '<div style="font-size:.78rem;font-weight:700;color:#e74c3c;">' + fmt(md.discounted_price) + ' <span style="font-size:.65rem;color:var(--text3);font-weight:normal;">(' + md.qty + ' pc' + (md.qty !== 1 ? 's' : '') + ')</span></div>' +
                           '<div style="font-size:.72rem;color:var(--text2);">' + fmt(base) + ' <span style="font-size:.65rem;color:var(--text3);font-weight:normal;">(' + (item.qty - md.qty) + ' pc' + ((item.qty - md.qty) !== 1 ? 's' : '') + ')</span></div>';
                }
                const pieceStrike = (item.regular_price && item.price < item.regular_price && bd.parts.length === 1 && bd.parts[0].unit === 'piece') ?
                    '<div style="font-size:.65rem;color:var(--text3);text-decoration:line-through;">' + fmt(item.regular_price) + '</div>' :
                    '';
                if (bd.parts.length === 1 && bd.parts[0].unit !== 'piece') {
                    const p = bd.parts[0];
                    const isCase = p.unit === 'case';
                    const unitPrice = isCase ? item.case_price : item.pack_price;
                    const regular = isCase ? item.case_regular_price : item.pack_regular_price;
                    const tierPromo = isCase ? item.is_case_promo : item.is_pack_promo;
                    const strike = (tierPromo && regular) ? '<div style="font-size:.62rem;color:var(--text3);text-decoration:line-through;">' + fmt(regular) + '</div>' : '';
                    return strike + fmt(unitPrice) + '<div style="font-size:.65rem;color:var(--text3);">/' + p.unit + '</div>';
                }
                if (bd.parts.length > 1) {
                    return fmt(item.price) + '<div style="font-size:.65rem;color:var(--text3);">mixed</div>';
                }
                return pieceStrike + fmt(item.price);
            }

            // ── CART LINE DISCOUNT (ad-hoc, cashier-applied) ──
            // For a product nobody set a Promo Price on ahead of time (e.g. it turns out
            // to expire tomorrow), the cashier/admin can mark it down right here in the
            // Cart for this sale only. This never edits the stored product — it just
            // adjusts item.price for this one line, on top of whatever price was
            // already showing (regular or catalog-promo).
            let cartDiscountTargetId = null;
            let cartDiscountType = 'percent';

            // productId is optional: when set (clicked from a specific cart line's discount button
            // button) that product is preselected; when omitted (clicked from the "Give
            // a Discount on a Product" button that appears once Cash Tendered is
            // entered) the cashier picks the product from the dropdown themselves.
            function openCartDiscountModal(productId) {
                if (!cart.length) {
                    toast('Cart is empty', 'warning');
                    return;
                }
                const select = document.getElementById('cd-product-select');
                if (select) {
                    select.innerHTML = cart.map(c => {
                        let discTag = '';
                        if (c.manual_discount) {
                            const md = c.manual_discount;
                            discTag = ' — Discounted (' + (md.qty && md.qty < c.qty ? (md.qty + '/' + c.qty + ' pcs') : 'All') + ')';
                        }
                        const curP = c.catalog_price ?? c.regular_price ?? c.price;
                        return '<option value="' + c.product_id + '">' + escapeHtml(c.name) + ' (' + c.qty + ' pc' + (c.qty !== 1 ? 's' : '') + ' @ ' + fmt(curP) + ')' + discTag + '</option>';
                    }).join('');
                    select.value = (productId != null && cart.some(c => c.product_id === productId)) ? productId : cart[0].product_id;
                }
                cartDiscountTargetId = select ? parseInt(select.value) : (productId ?? cart[0].product_id);
                loadCartDiscountFieldsForTarget();
                openModal('cart-discount-modal');
            }

            function onCartDiscountProductChange() {
                const select = document.getElementById('cd-product-select');
                if (!select) return;
                cartDiscountTargetId = parseInt(select.value);
                loadCartDiscountFieldsForTarget();
            }

            function setCartDiscountAllQty() {
                const item = cart.find(c => c.product_id === cartDiscountTargetId);
                if (!item) return;
                const qtyInp = document.getElementById('cd-qty');
                if (qtyInp) {
                    qtyInp.value = item.qty;
                    updateCartDiscountPreview();
                }
            }

            function loadCartDiscountFieldsForTarget() {
                const item = cart.find(c => c.product_id === cartDiscountTargetId);
                if (!item) return;
                const curPriceEl = document.getElementById('cd-current-price');
                const base = item.catalog_price ?? item.regular_price ?? item.price;
                if (curPriceEl) curPriceEl.textContent = fmt(base);

                const inCartQtyEl = document.getElementById('cd-in-cart-qty');
                const maxQtyEl = document.getElementById('cd-max-qty');
                const qtyInp = document.getElementById('cd-qty');
                if (inCartQtyEl) inCartQtyEl.textContent = item.qty;
                if (maxQtyEl) maxQtyEl.textContent = item.qty;
                if (qtyInp) {
                    qtyInp.max = item.qty;
                }

                const removeBtn = document.getElementById('cd-remove-btn');
                const valInp = document.getElementById('cd-value');
                const reasonInp = document.getElementById('cd-reason');
                if (item.manual_discount) {
                    cartDiscountType = item.manual_discount.type;
                    if (valInp) valInp.value = item.manual_discount.value;
                    if (qtyInp) qtyInp.value = Math.min(item.qty, Math.max(1, parseInt(item.manual_discount.qty) || item.qty));
                    if (reasonInp) reasonInp.value = item.manual_discount.reason || '';
                    if (removeBtn) removeBtn.style.display = '';
                } else {
                    cartDiscountType = 'percent';
                    if (valInp) valInp.value = '';
                    if (qtyInp) qtyInp.value = item.qty;
                    if (reasonInp) reasonInp.value = '';
                    if (removeBtn) removeBtn.style.display = 'none';
                }
                setCartDiscountType(cartDiscountType);
            }

            function setCartDiscountType(type) {
                cartDiscountType = type;
                const pctBtn = document.getElementById('cd-type-percent');
                const amtBtn = document.getElementById('cd-type-amount');
                const label = document.getElementById('cd-value-label');
                if (pctBtn) pctBtn.className = 'btn btn-sm ' + (type === 'percent' ? 'btn-primary' : 'btn-secondary');
                if (amtBtn) amtBtn.className = 'btn btn-sm ' + (type === 'amount' ? 'btn-primary' : 'btn-secondary');
                if (label) label.textContent = type === 'percent' ? 'Percent Off (%)' : 'Amount Off (₱)';
                updateCartDiscountPreview();
            }

            // Discounts stack from whatever price the line is *currently* charging
            // (item.catalog_price — the regular price, or a catalog Promo price if one
            // was already active) rather than from item.price, so re-opening this modal
            // to edit a discount doesn't compound on top of the previous discount.
            function updateCartDiscountPreview() {
                const preview = document.getElementById('cd-preview');
                if (!preview || cartDiscountTargetId === null) return;
                const item = cart.find(c => c.product_id === cartDiscountTargetId);
                if (!item) return;
                const base = item.catalog_price ?? item.regular_price ?? item.price;
                const val = parseFloat(document.getElementById('cd-value')?.value);
                if (isNaN(val) || val <= 0) {
                    preview.textContent = 'Enter a discount amount to see the new price.';
                    return;
                }
                let newPrice = cartDiscountType === 'percent' ? base * (1 - val / 100) : base - val;
                newPrice = Math.max(0, Math.round(newPrice * 100) / 100);
                if (newPrice >= base) {
                    preview.innerHTML = '<span style="color:var(--danger);">That doesn\'t lower the price below ' + fmt(base) + '.</span>';
                    return;
                }

                const inCartQty = item.qty || 1;
                let discQty = parseInt(document.getElementById('cd-qty')?.value);
                if (isNaN(discQty) || discQty < 1) discQty = inCartQty;
                discQty = Math.min(inCartQty, discQty);

                const regQty = inCartQty - discQty;
                const totalSubtotal = (discQty * newPrice) + (regQty * base);
                const regTotal = inCartQty * base;
                const savings = regTotal - totalSubtotal;

                if (discQty < inCartQty) {
                    preview.innerHTML = 
                        '<div style="font-size:.84rem;"><strong>' + discQty + ' pc' + (discQty !== 1 ? 's' : '') + '</strong> @ <strong style="color:#e74c3c;">' + fmt(newPrice) + '</strong> <span style="color:var(--text3);text-decoration:line-through;">' + fmt(base) + '</span></div>' +
                        '<div style="font-size:.78rem;color:var(--text3);margin-top:2px;">' + regQty + ' pc' + (regQty !== 1 ? 's' : '') + ' at regular ' + fmt(base) + '</div>' +
                        '<div style="margin-top:6px;padding-top:5px;border-top:1px dashed var(--border);font-weight:700;">' +
                        'Line Total: <strong style="color:var(--accent);">' + fmt(totalSubtotal) + '</strong> ' +
                        '<span style="font-size:.75rem;color:var(--text3);text-decoration:line-through;">' + fmt(regTotal) + '</span> ' +
                        '<span style="color:var(--green,#10b981);font-size:.78rem;">(Save ' + fmt(savings) + ')</span>' +
                        '</div>';
                } else {
                    preview.innerHTML = 
                        '<div style="font-size:.84rem;">All ' + inCartQty + ' pcs @ <strong style="color:#e74c3c;">' + fmt(newPrice) + '</strong> <span style="color:var(--text3);text-decoration:line-through;">' + fmt(base) + '</span> / pc</div>' +
                        '<div style="margin-top:6px;padding-top:5px;border-top:1px dashed var(--border);font-weight:700;">' +
                        'Line Total: <strong style="color:var(--accent);">' + fmt(totalSubtotal) + '</strong> ' +
                        '<span style="font-size:.75rem;color:var(--text3);text-decoration:line-through;">' + fmt(regTotal) + '</span> ' +
                        '<span style="color:var(--green,#10b981);font-size:.78rem;">(Save ' + fmt(savings) + ')</span>' +
                        '</div>';
                }
            }

            function applyCartDiscount() {
                if (cartDiscountTargetId === null) return;
                const item = cart.find(c => c.product_id === cartDiscountTargetId);
                if (!item) return;
                const val = parseFloat(document.getElementById('cd-value')?.value);
                if (isNaN(val) || val <= 0) {
                    toast('Enter a valid discount amount', 'error');
                    return;
                }
                const base = item.catalog_price ?? item.regular_price ?? item.price;
                let newPrice = cartDiscountType === 'percent' ? base * (1 - val / 100) : base - val;
                newPrice = Math.max(0, Math.round(newPrice * 100) / 100);
                if (newPrice >= base) {
                    toast('Discount must lower the price', 'error');
                    return;
                }

                const inCartQty = item.qty || 1;
                let discQty = parseInt(document.getElementById('cd-qty')?.value);
                if (isNaN(discQty) || discQty < 1) discQty = inCartQty;
                discQty = Math.min(inCartQty, discQty);

                const reason = document.getElementById('cd-reason')?.value.trim() || '';
                item.manual_discount = {
                    type: cartDiscountType,
                    value: val,
                    qty: discQty,
                    discounted_price: newPrice,
                    base_price: base,
                    reason
                };
                item.price = newPrice;
                closeModal('cart-discount-modal');
                updateCartUI();
                const qtyText = discQty < inCartQty ? (' on ' + discQty + ' of ' + inCartQty + ' pcs') : '';
                toast('Discount applied to ' + item.name + qtyText, 'success');
            }

            function removeCartDiscount() {
                if (cartDiscountTargetId === null) return;
                const item = cart.find(c => c.product_id === cartDiscountTargetId);
                if (!item) return;
                item.manual_discount = null;
                item.price = item.catalog_price ?? item.regular_price;
                closeModal('cart-discount-modal');
                updateCartUI();
                toast('Discount removed', 'success');
            }

            function clearCart() {
                cart = [];
                updateCartUI();
                renderGrid(false);
            }

            function setCash(v) {
                const el = document.getElementById('cash-input');
                if (el) {
                    el.value = v;
                    el.focus();
                    el.select();
                }
                calcChange();
            }

            function focusCartCashTendered(smooth = false) {
                const cartModal = document.getElementById('cart-modal');
                if (!cartModal || !cartModal.classList.contains('open')) return;
                if (!cart.length) return;

                const cashInp = document.getElementById('cash-input');
                if (!cashInp) return;

                // Put focus and selection on the Cash Tendered field so cashier can type immediately without mouse
                try {
                    cashInp.focus({ preventScroll: true });
                } catch (err) {
                    cashInp.focus();
                }
                cashInp.select();

                // Bring Cash Tendered, fixed value presets, and payment controls cleanly into view
                const wrap = document.getElementById('cash-tendered-wrap') || cashInp;
                const modalEl = cartModal.querySelector('.modal');
                if (wrap && modalEl) {
                    wrap.scrollIntoView({ behavior: smooth ? 'smooth' : 'auto', block: 'center' });
                }
            }

            function buildCartBulkCardHtml(item, bd) {
                const hasBulkTier = bd.parts.some(p => p.unit === 'case' || p.unit === 'bundle');
                if (!hasBulkTier) return '';
                const naive = item.qty * item.price;
                const savings = naive - bd.subtotal;
                const lines = bd.parts.map(p => {
                    if (p.unit === 'case') return '<div class="cart-bulk-line"><span>' + p.count + 'x Case (' + item.case_qty + ' Pcs)</span><span>' + fmt(item.case_price) + '</span></div>';
                    if (p.unit === 'bundle') return '<div class="cart-bulk-line"><span>' + p.count + 'x Bundle (' + item.pack_qty + ' Pcs)</span><span>' + fmt(item.pack_price) + '</span></div>';
                    return '<div class="cart-bulk-line"><span>' + p.count + 'x Pieces</span><span>' + fmt(item.price) + ' each</span></div>';
                }).join('');
                return '<div class="cart-bulk-card">' + lines +
                    (savings > 0.004 ? '<span class="cart-savings-badge">Auto-optimized (Saved ' + fmt(savings) + ')</span>' : '') +
                    '</div>';
            }

            function buildCartLineHtml(item, idx) {
                const bd = computeUnitBreakdown(item);
                const imgEl = item.has_image ?
                    '<img class="cart-line-img" src="' + prodImgUrl(item.product_id, item.img_v) + '" data-fallback="cart" onerror="imgFallback(this)"/>' :
                    '<div class="cart-line-img"><img src="' + DEFAULT_PRODUCT_IMG + '" class="default-prod-img" alt=""></div>';
                const metaParts = [];

                if (isOwnerOrAdmin()) {
                    const isWh = item.stock_source === 'warehouse';
                    const prod = allProds.find(p => p.id == item.product_id);
                    const stStock = parseInt(prod?.quantity) || 0;
                    const whStock = parseInt(prod?.warehouse_quantity) || 0;
                    const badgeColor = isWh ? 'background:rgba(59,130,246,0.18);color:#60a5fa;border:1px solid rgba(59,130,246,0.35);' : 'background:rgba(16,185,129,0.18);color:#34d399;border:1px solid rgba(16,185,129,0.35);';
                    const badgeLabel = isWh ? 'Warehouse Stock (' + whStock + ' avail)' : 'Store Stock (' + stStock + ' avail)';
                    const canSwitch = isWh ? stStock > 0 : whStock > 0;
                    const switchBtn = canSwitch ? ' <span style="text-decoration:underline;cursor:pointer;margin-left:5px;font-weight:700;" onclick="toggleCartItemSource(' + item.product_id + ', \'' + (item.stock_source || 'store') + '\')" title="Switch fulfillment source">⇄ Switch to ' + (isWh ? 'Store' : 'Wh') + '</span>' : '';
                    metaParts.push('<span style="' + badgeColor + 'font-size:.72rem;padding:2px 7px;border-radius:5px;font-weight:700;display:inline-flex;align-items:center;">' + badgeLabel + switchBtn + '</span>');
                }

                if (item.manual_discount) {
                    const md = item.manual_discount;
                    const tagLabel = md.type === 'percent' ? md.value + '% OFF' : fmt(md.value) + ' OFF';
                    const qtyLabel = (md.qty && md.qty < item.qty) ? ' on ' + md.qty + ' pc' + (md.qty !== 1 ? 's' : '') : '';
                    metaParts.push('<span style="color:#e74c3c;font-weight:700;">DISCOUNT (' + tagLabel + qtyLabel + ')' + (md.reason ? ' — ' + escapeHtml(md.reason) : '') + '</span>');
                } else if (item.is_promo) {
                    metaParts.push('<span style="color:#e74c3c;font-weight:700;">PROMO</span>');
                }
                if (item.category_name) metaParts.push('Category: ' + escapeHtml(item.category_name));
                if (item.brand) metaParts.push('Brand: ' + escapeHtml(item.brand));
                if (item.supplier) metaParts.push('Supplier: ' + escapeHtml(item.supplier));
                if (item.unit_type) metaParts.push('Size: ' + escapeHtml(formatUnitSizeLabel(item.unit_type, item.unit_size)));
                if (item.description) metaParts.push(escapeHtml(item.description.length > 42 ? item.description.slice(0, 42) + '…' : item.description));
                if (item.barcode) metaParts.push('SKU: ' + escapeHtml(item.barcode));
                const metaLine = metaParts.length ? '<div class="cart-line-meta">' + metaParts.join(' | ') + '</div>' : '';

                const bulkCard = buildCartBulkCardHtml(item, bd);
                const lineSrc = item.stock_source || 'store';
                return '<div class="cart-line' + (idx === focusedCartIdx ? ' kbd-focused' : '') + '" data-pid="' + item.product_id + '" data-src="' + lineSrc + '">' +
                    imgEl +
                    '<div><div class="cart-line-name">' + escapeHtml(item.name) + '</div></div>' +
                    '<div class="cart-qty-box">' +
                    '<button type="button" class="qty-btn" onclick="changeQty(' + item.product_id + ',-1,\'' + lineSrc + '\')">−</button>' +
                    '<input type="number" class="cart-qty-input" id="cart-qty-' + item.product_id + '-' + lineSrc + '" value="' + item.qty + '" min="1" ' +
                    'onfocus="focusedCartIdx=' + idx + ';renderCartFocusHighlight();" ' +
                    'onchange="setQtyDirect(' + item.product_id + ',this.value,\'' + lineSrc + '\')"/>' +
                    '<button type="button" class="qty-btn" onclick="changeQty(' + item.product_id + ',1,\'' + lineSrc + '\')">+</button>' +
                    '</div>' +
                    '<div class="cart-price-col">' + cartPriceColHTML(item, bd) + '</div>' +
                    '<div class="cart-sub-col">' + fmt(bd.subtotal) + '</div>' +
                    '<div style="display:flex;flex-direction:column;gap:4px;">' +
                    '<button type="button" class="cart-del-btn" onclick="removeFromCart(' + item.product_id + ',\'' + lineSrc + '\')" title="Remove">✕</button>' +
                    '<button type="button" class="cart-del-btn" style="color:#e74c3c;" onclick="openCartDiscountModal(' + item.product_id + ')" title="Discount this item">%</button>' +
                    '</div>' +
                    metaLine + bulkCard +
                    '</div>';
            }

            function updateCartUI() {
                // ── CART AUTOSAVE (crash/power-loss protection) ──
                // Persisted on every cart change, not just at checkout, so if the PC loses
                // power or the browser closes mid-sale, reopening the Cashier page can
                // restore exactly what was in the cart instead of losing it. See
                // restoreCartIfAny() (called from dashInit) for the recovery prompt.
                saveCartAutosave();

                const totals = cartTotals();
                const total = totals.total;
                const count = cart.reduce((s, c) => s + c.qty, 0);

                const badge = document.getElementById('cart-badge');
                const fabCnt = document.getElementById('cart-fab-cnt');
                const emptyEl = document.getElementById('cart-empty');
                const summaryEl = document.getElementById('cart-summary');
                const itemsEl = document.getElementById('cart-items');
                const colHeaderEl = document.getElementById('cart-col-header');

                if (badge) badge.textContent = count;
                if (fabCnt) {
                    fabCnt.textContent = count;
                    fabCnt.style.display = count > 0 ? 'flex' : 'none';
                }
                if (emptyEl) emptyEl.style.display = cart.length ? 'none' : 'block';
                if (summaryEl) summaryEl.style.display = cart.length ? 'block' : 'none';
                if (colHeaderEl) colHeaderEl.style.display = cart.length ? 'grid' : 'none';

                if (itemsEl) {
                    const existingRows = Array.from(itemsEl.children).filter(c => c.classList && c.classList.contains('cart-line'));
                    const matchesCurrentCart = existingRows.length === cart.length && cart.every((item, idx) => {
                        const row = existingRows[idx];
                        const lineSrc = item.stock_source || 'store';
                        return row && String(row.dataset.pid) === String(item.product_id) && row.dataset.src === lineSrc;
                    });

                    if (matchesCurrentCart && cart.length > 0) {
                        // Smooth in-place DOM update without tearing down img tags or losing input focus
                        cart.forEach((item, idx) => {
                            const row = existingRows[idx];
                            const bd = computeUnitBreakdown(item);

                            const qtyInp = row.querySelector('.cart-qty-input');
                            if (qtyInp && String(qtyInp.value) !== String(item.qty)) {
                                qtyInp.value = item.qty;
                            }
                            const priceCol = row.querySelector('.cart-price-col');
                            if (priceCol) {
                                priceCol.innerHTML = cartPriceColHTML(item, bd);
                            }
                            const subCol = row.querySelector('.cart-sub-col');
                            if (subCol) {
                                subCol.textContent = fmt(bd.subtotal);
                            }
                            const existingBulk = row.querySelector('.cart-bulk-card');
                            const newBulkHtml = buildCartBulkCardHtml(item, bd);
                            if (existingBulk) {
                                if (newBulkHtml) {
                                    existingBulk.outerHTML = newBulkHtml;
                                } else {
                                    existingBulk.remove();
                                }
                            } else if (newBulkHtml) {
                                row.insertAdjacentHTML('beforeend', newBulkHtml);
                            }
                            row.classList.toggle('kbd-focused', idx === focusedCartIdx);
                        });
                    } else {
                        // Full rebuild when items are added, removed, or empty
                        itemsEl.innerHTML = cart.map((item, idx) => buildCartLineHtml(item, idx)).join('');
                    }
                }

                const subEl = document.getElementById('cart-sub');
                const totalEl = document.getElementById('cart-total');
                const presetsEl = document.getElementById('presets');
                if (subEl) subEl.textContent = fmt(total);
                const vatEl = document.getElementById('cart-vat');
                const taxEl = document.getElementById('cart-tax');
                const vatRateEl = document.getElementById('cart-vat-rate');
                const taxRateEl = document.getElementById('cart-tax-rate');
                if (vatEl) vatEl.textContent = fmt(totals.vat);
                if (taxEl) taxEl.textContent = fmt(totals.tax);
                if (vatRateEl) vatRateEl.textContent = VAT_RATE.toFixed(2).replace(/\.00$/, '');
                if (taxRateEl) taxRateEl.textContent = TAX_RATE.toFixed(2).replace(/\.00$/, '');
                if (totalEl) totalEl.textContent = fmt(total);

                if (presetsEl) {
                    const exactVal = Math.round(total * 100) / 100;
                    const presets = [...new Set([
                        exactVal,
                        Math.ceil(total / 20) * 20,
                        Math.ceil(total / 50) * 50,
                        Math.ceil(total / 100) * 100,
                        Math.ceil(total / 500) * 500,
                        1000
                    ].filter(v => v >= total && v > 0))].slice(0, 5);
                    const currentCash = parseFloat(document.getElementById('cash-input')?.value) || 0;
                    presetsEl.innerHTML = presets.map(p => {
                        const isExact = Math.abs(p - exactVal) < 0.009;
                        const isAct = currentCash > 0 && Math.abs(p - currentCash) < 0.009;
                        const label = isExact ? (fmt(p) + ' (Exact)') : fmt(p);
                        return '<button type="button" class="preset-btn' + (isAct ? ' active' : '') + (isExact ? ' preset-exact' : '') + '" data-val="' + p + '" onclick="setCash(' + p + ')" title="' + (isExact ? 'Pay exact amount' : 'Tender ' + fmt(p)) + '">' + label + '</button>';
                    }).join('');
                }
                if (focusedCartIdx >= cart.length) focusedCartIdx = cart.length - 1;
                updateHeldCartsBadge();
                calcChange();
            }

            // Toggles the .kbd-focused outline onto whichever row matches focusedCartIdx
            // without rebuilding the row HTML — rebuilding on every focus event would
            // yank keyboard focus back out of the <input> the browser just focused.
            function renderCartFocusHighlight() {
                document.querySelectorAll('#cart-items .cart-line').forEach((row, idx) => {
                    row.classList.toggle('kbd-focused', idx === focusedCartIdx);
                });
            }

            // ── HELD CARTS ──
            function holdCurrentCart() {
                if (!cart.length) {
                    toast('Cart is empty — nothing to hold', 'warning');
                    return;
                }
                heldCarts.push({
                    id: Date.now(),
                    cart: cart.map(c => ({
                        ...c
                    })),
                    heldAt: new Date()
                });
                cart = [];
                focusedCartIdx = -1;
                updateCartUI();
                renderGrid(false);
                toast('Transaction held', 'success');
            }

            function resumeHeldCart(id) {
                const idx = heldCarts.findIndex(h => h.id === id);
                if (idx === -1) return;
                if (cart.length && !confirm('Resuming this held cart will replace your current cart items. Continue?')) return;
                cart = heldCarts[idx].cart.map(c => ({
                    ...c
                }));
                heldCarts.splice(idx, 1);
                focusedCartIdx = -1;
                document.getElementById('held-carts-menu').style.display = 'none';
                updateCartUI();
                renderGrid(false);
                toast('Held cart resumed', 'success');
            }

            function deleteHeldCart(id, evt) {
                if (evt) evt.stopPropagation();
                heldCarts = heldCarts.filter(h => h.id !== id);
                renderHeldCartsMenu();
                updateHeldCartsBadge();
            }

            function updateHeldCartsBadge() {
                const el = document.getElementById('held-carts-count');
                if (el) el.textContent = heldCarts.length;
            }

            function toggleHeldCartsMenu() {
                const menu = document.getElementById('held-carts-menu');
                if (!menu) return;
                const show = menu.style.display === 'none';
                if (show) {
                    renderHeldCartsMenu();
                    menu.style.display = 'block';
                } else {
                    menu.style.display = 'none';
                }
            }

            function renderHeldCartsMenu() {
                const menu = document.getElementById('held-carts-menu');
                if (!menu) return;
                if (!heldCarts.length) {
                    menu.innerHTML = '<div style="padding:14px;text-align:center;font-size:.78rem;color:var(--text3);">No held carts</div>';
                    return;
                }
                menu.innerHTML = heldCarts.map(h => {
                    const itemCount = h.cart.reduce((s, c) => s + c.qty, 0);
                    const total = h.cart.reduce((s, c) => s + computeUnitBreakdown(c).subtotal, 0);
                    return '<div class="held-cart-row" onclick="resumeHeldCart(' + h.id + ')">' +
                        '<div class="hc-info">' + itemCount + ' items · ' + fmt(total) + '<div class="hc-time">' + h.heldAt.toLocaleTimeString() + '</div></div>' +
                        '<button type="button" class="hc-del" onclick="deleteHeldCart(' + h.id + ',event)" title="Discard">✕</button>' +
                        '</div>';
                }).join('');
            }

            function calcChange() {
                const total = cartTotals().total;
                const cashInp = document.getElementById('cash-input');
                const box = document.getElementById('change-display');
                const btn = document.getElementById('pay-btn');
                if (!cashInp || !box || !btn) return;
                saveCartAutosave();
                const cash = parseFloat(cashInp.value) || 0;
                // Sync active highlight state on fix money preset buttons
                document.querySelectorAll('#presets .preset-btn').forEach(b => {
                    const bVal = parseFloat(b.getAttribute('data-val'));
                    b.classList.toggle('active', cash > 0 && Math.abs(bVal - cash) < 0.01);
                });
                // The "Give Discount" button only appears once the cashier has entered a
                // cash tendered amount — before that there's no active sale to discount.
                const discBtn = document.getElementById('cart-discount-trigger-btn');
                if (discBtn) discBtn.style.display = (cash > 0 && cart.length) ? 'flex' : 'none';
                const chg = cash - total;
                if (cash <= 0) {
                    box.innerHTML = '';
                    btn.disabled = true;
                    return;
                }
                if (chg < 0) {
                    box.innerHTML = '<div class="change-box neg"><div class="change-label">Amount Short</div><div class="change-amount" style="color:var(--danger);">' + fmt(Math.abs(chg)) + '</div></div>';
                    btn.disabled = true;
                } else {
                    box.innerHTML = '<div class="change-box"><div class="change-label">Change to Give</div><div class="change-amount">' + fmt(chg) + '</div></div>';
                    btn.disabled = false;
                }
            }

            function processPayment() {
                if (!cart.length) return;
                const btn = document.getElementById('pay-btn');
                const totals = cartTotals();
                const total = totals.total;
                const cash = parseFloat(document.getElementById('cash-input').value) || 0;
                const chg = cash - total;
                if (chg < 0) {
                    toast('Insufficient cash!', 'error');
                    return;
                }
                setLoading(btn, true);
                // The backend stores subtotal as price*qty, so we send the *effective*
                // blended unit price (smart subtotal ÷ qty) rather than the plain piece
                // price — that keeps recorded revenue correct even when part of the
                // line sold at the Bundle/Case rate.
                const txPayload = {
                    items: cart.map(c => {
                        const bd = computeUnitBreakdown(c);
                        const effPrice = c.qty > 0 ? bd.subtotal / c.qty : c.price;
                        return {
                            product_id: c.product_id,
                            name: c.name,
                            price: effPrice,
                            qty: c.qty,
                            category_name: c.category_name,
                            stock_source: c.stock_source || 'store'
                        };
                    }),
                    subtotal: totals.subtotal,
                    vat_rate: VAT_RATE,
                    vat_amount: totals.vat,
                    tax_rate: TAX_RATE,
                    tax_amount: totals.tax,
                    total,
                    cash,
                    change: chg
                };
                apiPost('add_transaction', txPayload).then(r => {
                    setLoading(btn, false);

                    // Real server-side rejection (e.g. stock validation) — NOT a connectivity
                    // issue, so the sale must not be queued or completed; let the cashier fix
                    // it and retry.
                    if (r && !r.success && !isOfflineResult(r)) {
                        toast(r.error || 'Payment failed', 'error');
                        return;
                    }

                    let ref, isOffline = false;
                    if (isOfflineResult(r)) {
                        // Server unreachable (offline / power blip) — don't block the sale.
                        // Queue it locally with a temporary reference; it auto-syncs to a real
                        // Order # the moment connectivity returns (see flushPendingSales).
                        ref = queuePendingSale(txPayload);
                        isOffline = true;
                        toast('No connection — sale saved offline, will sync automatically', 'warning');
                    } else {
                        ref = r.data.order_ref;
                    }

                    const now = new Date();
                    const refLabel = isOffline ? ref + ' (Offline — pending sync)' : ref;
                    let receipt = SHOP_NAME + '\n' + '─'.repeat(26) + '\n' + now.toLocaleString() + '\nOrder #' + refLabel + '\n' + '─'.repeat(26) + '\n';
                    cart.forEach(it => {
                        const bd = computeUnitBreakdown(it);
                        const tag = bd.breakdownText ? ' [' + bd.breakdownText + ']' : (' ' + it.qty + 'x' + CUR + it.price.toFixed(2));
                        receipt += it.name + '\n  ' + tag + ' = ' + CUR + bd.subtotal.toFixed(2) + '\n';
                    });
                    const receiptTotals = cartTotals();
                    receipt += '─'.repeat(26) + '\n' + 'SUBTOTAL'.padEnd(18) + (CUR + receiptTotals.subtotal.toFixed(2)).padStart(8) + '\n' + ('VAT ' + VAT_RATE.toFixed(2) + '%').padEnd(18) + (CUR + receiptTotals.vat.toFixed(2)).padStart(8) + '\n' + ('TAX ' + TAX_RATE.toFixed(2) + '%').padEnd(18) + (CUR + receiptTotals.tax.toFixed(2)).padStart(8) + '\n' + 'TOTAL'.padEnd(18) + (CUR + total.toFixed(2)).padStart(8) + '\n' + 'CASH'.padEnd(18) + (CUR + cash.toFixed(2)).padStart(8) + '\n' + 'CHANGE'.padEnd(18) + (CUR + chg.toFixed(2)).padStart(8) + '\n' + '─'.repeat(26) + '\n  Thank you! Come again!\n' + (isOffline ? '  (Offline sale — will sync automatically)\n' : '');
                    document.getElementById('receipt-display').textContent = receipt;
                    document.getElementById('final-change').textContent = fmt(chg);
                    // Saved separately from the plain-text preview above so the print
                    // window can render a proper itemized layout instead of a text dump.
                    lastReceiptData = {
                        ref: refLabel,
                        date: now.toISOString(),
                        items: cart.map(c => ({
                            ...c
                        })),
                        total,
                        subtotal: receiptTotals.subtotal,
                        vat_rate: VAT_RATE,
                        vat_amount: receiptTotals.vat,
                        tax_rate: TAX_RATE,
                        tax_amount: receiptTotals.tax,
                        cash,
                        change: chg
                    };
                    const soldItems = cart.map(c => ({ ...c }));
                    const netSaleTotal = Math.max(0, total - (totals.vat || 0) - (totals.tax || 0));

                    closeModal('cart-modal');
                    cart = [];
                    clearCartAutosave();
                    document.getElementById('cash-input').value = '';
                    document.getElementById('change-display').innerHTML = '';
                    showSuccessModal();
                    // Automatic print trigger (matches void_order_items and end-of-shift,
                    // which already auto-print their receipts) — non-blocking fire-and-forget.
                    printSaleReceipt();
                    // Best-effort only — see openCashDrawer()'s silent=true behavior.
                    openCashDrawer(true).catch(() => {});
                    if (!isOffline) {
                        // Update local product stock & stats immediately in memory instead of
                        // forcing a full catalog re-fetch on every single checkout.
                        const prodMap = new Map(allProds.map(p => [Number(p.id), p]));
                        soldItems.forEach(it => {
                            const p = prodMap.get(Number(it.product_id));
                            if (!p) return;
                            const qty = parseInt(it.qty) || 0;
                            const lineSub = computeUnitBreakdown(it).subtotal;
                            if ((it.stock_source || 'store') === 'warehouse') {
                                if (p.warehouse_quantity !== undefined) {
                                    p.warehouse_quantity = Math.max(0, (parseInt(p.warehouse_quantity) || 0) - qty);
                                }
                            } else {
                                if (p.store_quantity !== undefined) {
                                    p.store_quantity = Math.max(0, (parseInt(p.store_quantity) || 0) - qty);
                                }
                                if (p.quantity !== undefined) {
                                    p.quantity = Math.max(0, (parseInt(p.quantity) || 0) - qty);
                                }
                            }
                            p.total_sold = (parseInt(p.total_sold) || 0) + qty;
                            p.total_revenue = (parseFloat(p.total_revenue) || 0) + lineSub;
                        });
                        if (_prodCache.data && Array.isArray(_prodCache.data.data)) {
                            _prodCache.data.data = allProds;
                            _prodCache.ts = Date.now();
                            _writeProdSessionCache(_prodCache.data, _prodCache.ts);
                        }
                        if (dashStatsData) {
                            dashStatsData.today_sales = (dashStatsData.today_sales || 0) + 1;
                            dashStatsData.today_revenue = (dashStatsData.today_revenue || 0) + total;
                            dashStatsData.week_sales = (dashStatsData.week_sales || 0) + 1;
                            dashStatsData.week_revenue = (dashStatsData.week_revenue || 0) + total;
                            dashStatsData.month_sales = (dashStatsData.month_sales || 0) + 1;
                            dashStatsData.month_revenue = (dashStatsData.month_revenue || 0) + total;
                            dashStatsData.total_tx = (dashStatsData.total_tx || 0) + 1;
                            dashStatsData.total_revenue = (dashStatsData.total_revenue || 0) + total;
                            const tdRevEl = document.getElementById('s-today-rev');
                            const tdCntEl = document.getElementById('s-today-cnt');
                            if (tdRevEl) tdRevEl.textContent = fmt(dashStatsData.today_revenue);
                            if (tdCntEl) tdCntEl.textContent = dashStatsData.today_sales + ' transactions';
                            renderPeriodStats();
                        }
                        renderGrid(false);
                        // Coalesced background refresh for profit/top-sellers so consecutive sales stay instant
                        clearTimeout(window._postSaleRefreshTimer);
                        window._postSaleRefreshTimer = setTimeout(() => {
                            loadStats();
                            loadTopSellers();
                        }, 1800);
                    }
                    updateCartUI();
                });
            }

            // Holds the most recently completed sale so the Print button can rebuild a
            // full receipt in a dedicated window — see printSaleReceipt() below.
            let lastReceiptData = null;

            // ── NATIVE THERMAL PRINT AGENT & CASH DRAWER HELPERS ──
            let _nativeAgentDownUntil = 0;
            async function tryNativePrintAgent(payload, force = false) {
                if (!force && Date.now() < _nativeAgentDownUntil) return false;
                try {
                    const ctrl = new AbortController();
                    const timer = setTimeout(() => ctrl.abort(), 600);
                    const res = await fetch('http://127.0.0.1:9100/print', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify(payload),
                        signal: ctrl.signal
                    });
                    clearTimeout(timer);
                    if (!res.ok) return false;
                    const data = await res.json();
                    return !!(data && data.success);
                } catch (e) {
                    _nativeAgentDownUntil = Date.now() + 15000;
                    return false;
                }
            }

            async function tryNativeDrawerKick(force = false) {
                if (!force && Date.now() < _nativeAgentDownUntil) return false;
                try {
                    const ctrl = new AbortController();
                    const timer = setTimeout(() => ctrl.abort(), 500);
                    const res = await fetch('http://127.0.0.1:9100/drawer', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        signal: ctrl.signal
                    });
                    clearTimeout(timer);
                    if (!res.ok) return false;
                    const data = await res.json();
                    return !!(data && data.success);
                } catch (e) {
                    _nativeAgentDownUntil = Date.now() + 15000;
                    return false;
                }
            }

            // ── PRINT SALE RECEIPT ──
            async function printSaleReceipt(isManual = false) {
                // If cashier re-prints manually, pause auto-close so the modal doesn't vanish mid-interaction
                if (isManual) cancelSuccessModalTimer();
                if (!lastReceiptData) {
                    toast('No receipt to print yet', 'warning');
                    return;
                }
                const d = lastReceiptData;
                const esc = receiptEsc;

                const dt = new Date(d.date);
                const dateStr = String(dt.getMonth() + 1).padStart(2, '0') + '/' + String(dt.getDate()).padStart(2, '0') + '/' + dt.getFullYear();
                let hh = dt.getHours();
                const ampm = hh >= 12 ? 'PM' : 'AM';
                hh = hh % 12;
                if (hh === 0) hh = 12;
                const timeStr = String(hh).padStart(2, '0') + ':' + String(dt.getMinutes()).padStart(2, '0') + ' ' + ampm;

                const cleanRef = String(d.ref).split(' (')[0];
                const itemCount = d.items.reduce((s, it) => s + it.qty, 0);
                const receiptSubtotal = d.subtotal ?? d.items.reduce((s, it) => s + computeUnitBreakdown(it).subtotal, 0);
                const receiptVat = d.vat_amount ?? receiptSubtotal * (d.vat_rate || 0) / 100;
                const receiptTax = d.tax_amount ?? receiptSubtotal * (d.tax_rate || 0) / 100;

                // 1. Try POS Native Print Agent first (silent ESC/POS thermal printing + instant hardware drawer kick)
                const agentPayload = {
                    shop_name: SHOP_NAME || 'RE M STORE',
                    shop_address: SHOP_ADDRESS || '',
                    shop_tin: SHOP_TIN || '',
                    terminal_id: TERMINAL_ID || 'POS-01',
                    cashier: CASHIER_NAME || 'Cashier',
                    ref: cleanRef,
                    date_time: dateStr + ' ' + timeStr,
                    currency: '',
                    items: d.items.map(it => ({
                        name: it.name,
                        qty: it.qty,
                        price: it.price
                    })),
                    item_count: itemCount,
                    subtotal: receiptSubtotal,
                    vat_rate: d.vat_rate || 0,
                    vat: receiptVat,
                    tax_rate: d.tax_rate || 0,
                    tax: receiptTax,
                    total: d.total,
                    cash: d.cash,
                    change: d.change
                };

                const nativePrinted = await tryNativePrintAgent(agentPayload, isManual);
                if (nativePrinted) {
                    toast('Receipt printed silently via Native Thermal Print Agent', 'success');
                    return;
                }

                // If native print agent is unreachable (e.g. mobile phone, tablet, or browser client)
                // and this was an automatic checkout trigger (isManual === false),
                // DO NOT trigger the fallback browser window.print() iframe!
                // On mobile PWA / browsers, calling window.print() via hidden iframe triggers the OS print
                // spooler/preview, violently flickering the screen, causing webview reflows, and killing the auto-close timer.
                // The cashier can still tap the "Print" button manually if they want a browser print preview.
                if (!isManual) {
                    return;
                }

                // 2. Fallback to browser print preview if native agent is unreachable AND cashier manually clicked Print
                cancelSuccessModalTimer();

                const itemRows = d.items.map(it => {
                    const bd = computeUnitBreakdown(it);
                    // Multi-tier sale (e.g. 1 bundle + 1 loose pc): print one row per tier so
                    // the PRICE column always shows that tier's real price (bundle/case/pc)
                    // instead of a blended average across the whole line.
                    if (bd.parts.length > 1) {
                        return bd.parts.map((p, i) => {
                            const unitPrice = p.price !== undefined ? p.price : (p.unit === 'case' ? it.case_price : p.unit === 'bundle' ? it.pack_price : it.price);
                            const lineTotal = p.count * unitPrice;
                            const unitLabel = p.unit === 'piece' ? ('pc' + (p.count !== 1 ? 's' : '')) : (p.unit + (p.count !== 1 ? 's' : ''));
                            const discLabel = p.is_discount ? ' <span style="font-size:.78em;color:#a02515;font-weight:700;">DISCOUNT</span>' : '';
                            const nameCell = (i === 0 ? esc(it.name) : '<span style="color:#666;">&#8618; ' + esc(it.name) + '</span>') + discLabel;
                            return '<tr><td>' + p.count + ' ' + unitLabel + '</td><td>' + nameCell + '</td>' +
                                '<td class="right">' + CUR + unitPrice.toFixed(2) + '</td>' +
                                '<td class="right">' + CUR + lineTotal.toFixed(2) + '</td></tr>';
                        }).join('');
                    }
                    // Single tier — could be all loose pieces, or the whole qty exactly
                    // filling one Bundle/Case tier. Either way, show that tier's real price.
                    const soleUnit = bd.parts[0] ? bd.parts[0].unit : 'piece';
                    const unitPrice = soleUnit === 'case' ? it.case_price : soleUnit === 'bundle' ? it.pack_price : it.price;
                    const unitTag = soleUnit === 'piece' ? '' : ' <span style="font-size:.82em;color:#666;">/' + soleUnit + '</span>';
                    // Discounted sale — show the regular price struck through next to the
                    // name so whatever markdown was applied (catalog Promo, a cashier's
                    // manual Discount, or bundle/case promo) is visible on the printout.
                    let discountTag = '';
                    if (soleUnit === 'piece' && it.regular_price && unitPrice < it.regular_price) {
                        const label = it.manual_discount ? 'DISCOUNT' : 'PROMO';
                        discountTag = ' <span style="font-size:.78em;color:#666;text-decoration:line-through;">' + CUR + it.regular_price.toFixed(2) + '</span> <span style="font-size:.78em;color:#a02515;font-weight:700;">' + label + '</span>';
                    } else if (soleUnit === 'bundle' && it.is_pack_promo && it.pack_regular_price) {
                        discountTag = ' <span style="font-size:.78em;color:#666;text-decoration:line-through;">' + CUR + it.pack_regular_price.toFixed(2) + '</span> <span style="font-size:.78em;color:#a02515;font-weight:700;">PROMO</span>';
                    } else if (soleUnit === 'case' && it.is_case_promo && it.case_regular_price) {
                        discountTag = ' <span style="font-size:.78em;color:#666;text-decoration:line-through;">' + CUR + it.case_regular_price.toFixed(2) + '</span> <span style="font-size:.78em;color:#a02515;font-weight:700;">PROMO</span>';
                    }
                    return '<tr><td>' + it.qty + ' x</td><td>' + esc(it.name) + unitTag + discountTag + '</td>' +
                        '<td class="right">' + CUR + unitPrice.toFixed(2) + '</td>' +
                        '<td class="right">' + CUR + bd.subtotal.toFixed(2) + '</td></tr>';
                }).join('');

                const writeReceiptDoc = (barcodeImgHtml) => {
                    const fullReceiptHtml = '<!DOCTYPE html><html><head><style>' +
                        receiptBaseCSS() +
                        '</style></head><body>' +
                        '<div class="receipt-container">' +
                        receiptHeaderHTML() +
                        '<div class="receipt-row"><span>OR#: ' + esc(d.ref) + '</span></div>' +
                        '<div class="divider"></div>' +
                        '<div class="receipt-row"><span>CASHIER: ' + esc(CASHIER_NAME) + '</span></div>' +
                        '<div class="receipt-row"><span>TERM: ' + esc(TERMINAL_ID) + '</span><span>' + dateStr + ' ' + timeStr + '</span></div>' +
                        '<div class="divider"></div>' +
                        '<table class="items">' +
                        '<colgroup><col class="qty"><col class="desc"><col class="price"><col class="total"></colgroup>' +
                        '<thead><tr><th>QTY</th><th>ITEM DESCRIPTION</th><th class="right">PRICE</th><th class="right">TOTAL</th></tr></thead>' +
                        '<tbody>' + itemRows + '</tbody>' +
                        '</table>' +
                        '<div class="divider"></div>' +
                        '<div class="receipt-row"><span>SUBTOTAL:</span><span>' + CUR + receiptSubtotal.toFixed(2) + '</span></div>' +
                        '<div class="receipt-row"><span>VAT (' + (d.vat_rate || 0) + '%):</span><span>' + CUR + receiptVat.toFixed(2) + '</span></div>' +
                        '<div class="receipt-row"><span>TAX (' + (d.tax_rate || 0) + '%):</span><span>' + CUR + receiptTax.toFixed(2) + '</span></div>' +
                        '<div class="total-band"><span>TOTAL DUE:</span><span>' + CUR + d.total.toFixed(2) + '</span></div>' +
                        '<div class="divider"></div>' +
                        '<div class="receipt-row"><span>PAYMENT: CASH</span></div>' +
                        '<div class="receipt-row"><span>CASH TENDERED:</span><span>' + CUR + d.cash.toFixed(2) + '</span></div>' +
                        '<div class="receipt-row"><span>CHANGE DUE:</span><span>' + CUR + d.change.toFixed(2) + '</span></div>' +
                        '<div class="receipt-row"><span>ITEMS:</span><span>' + itemCount + '</span></div>' +
                        receiptFooterHTML(['Thank You for Shopping!', 'Please keep receipt for returns.']) +
                        barcodeImgHtml +
                        '</div>' +
                        receiptPrintScript() +
                        '</body></html>';

                    // Use hidden iframe to avoid popup blocker blocking automatic print on checkout
                    let printFrame = document.getElementById('receipt-print-frame');
                    if (!printFrame) {
                        printFrame = document.createElement('iframe');
                        printFrame.id = 'receipt-print-frame';
                        printFrame.style.position = 'fixed';
                        printFrame.style.right = '0';
                        printFrame.style.bottom = '0';
                        printFrame.style.width = '1px';
                        printFrame.style.height = '1px';
                        printFrame.style.opacity = '0.01';
                        printFrame.style.border = '0';
                        printFrame.style.pointerEvents = 'none';
                        document.body.appendChild(printFrame);
                    }

                    try {
                        const frameDoc = printFrame.contentWindow.document;
                        frameDoc.open();
                        frameDoc.write(fullReceiptHtml);
                        frameDoc.close();
                        // Note: receiptPrintScript inside fullReceiptHtml triggers window.print() once cleanly on load
                    } catch (e) {
                        // Fallback to popup window if iframe print fails
                        const win = window.open('', '_blank', 'width=380,height=650');
                        if (win) {
                            win.document.write(fullReceiptHtml);
                            win.document.close();
                        }
                    }
                };

                try {
                    await ensureJsBarcodeLoaded();
                } catch (e) {}

                if (typeof JsBarcode === 'undefined') {
                    writeReceiptDoc('');
                } else {
                    const tmpSvg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                    try {
                        JsBarcode(tmpSvg, cleanRef, {
                            format: 'CODE128',
                            width: 1.6,
                            height: 38,
                            displayValue: true,
                            fontSize: 10,
                            margin: 6,
                            background: '#ffffff',
                            lineColor: '#000000'
                        });
                        svgToCanvasPng(tmpSvg, (dataUrl) => {
                            writeReceiptDoc(dataUrl ?
                                '<div style="text-align:center;margin-top:8px;"><img src="' + dataUrl + '" style="max-width:100%;"/><div style="font-size:.68rem;color:#666;margin-top:2px;">Scan to void this order</div></div>' :
                                '');
                        });
                    } catch (e) {
                        writeReceiptDoc('');
                    }
                }
            }


            // ════════════════════════════════
            // PRODUCTS PAGE
            // ════════════════════════════════
            let invProds = [],
                invCats = [],
                activeProdCat = '';

            function prodsInit() {
                if (cur_page !== 'products') return;
                apiGet('get_settings').then(s => {
                    CUR = s?.data?.currency || '₱';
                });
                loadInvProds();
                loadInvCats();
            }

            function loadInvProds(force = false) {
                if (force) invalidateProdCache();
                const countEl = document.getElementById('prod-count');
                const grid = document.getElementById('prod-grid');

                // Instant Paint: check if we already have products in memory or session cache!
                if (!force && _prodCache.data?.data && Array.isArray(_prodCache.data.data) && _prodCache.data.data.length > 0) {
                    invProds = _prodCache.data.data;
                    renderProds();
                } else if (!invProds || !invProds.length) {
                    if (countEl) countEl.textContent = 'Loading products…';
                    if (grid) grid.innerHTML = '<div style="grid-column:1/-1;text-align:center;padding:50px;color:var(--text3);"><div class="spinner" style="margin:0 auto 12px;width:32px;height:32px;border-width:3px;border-top-color:var(--accent,#2563eb);"></div>Loading product catalog…</div>';
                }

                apiGetProducts(force, (fresh) => {
                    // Background sync callback if server had fresh updates
                    if (fresh?.success && Array.isArray(fresh.data)) {
                        invProds = fresh.data;
                        renderProds();
                    }
                }).then(r => {
                    if (r?.success && Array.isArray(r.data)) {
                        invProds = r.data;
                        renderProds();
                    } else if (!invProds || !invProds.length) {
                        if (countEl) countEl.textContent = 'Failed to load';
                        if (grid) grid.innerHTML = '<div style="grid-column:1/-1;text-align:center;padding:40px;"><div style="display:flex;justify-content:center;margin-bottom:8px;"><svg viewBox="0 0 24 24" width="36" height="36" fill="none" stroke="var(--warning,#F39C12)" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></div><div style="color:var(--text);font-weight:700;margin-bottom:6px;">Could not load products</div><div style="color:var(--text3);font-size:.85rem;margin-bottom:14px;">The server took too long to respond. Tap to retry.</div><button type="button" class="btn btn-primary btn-sm" onclick="loadInvProds(true)">Retry Now</button></div>';
                    }
                }).catch(err => {
                    if (!invProds || !invProds.length) {
                        if (countEl) countEl.textContent = 'Failed to load';
                        if (grid) grid.innerHTML = '<div style="grid-column:1/-1;text-align:center;padding:40px;"><div style="display:flex;justify-content:center;margin-bottom:8px;"><svg viewBox="0 0 24 24" width="36" height="36" fill="none" stroke="var(--warning,#F39C12)" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></div><div style="color:var(--text);font-weight:700;margin-bottom:6px;">Could not reach server</div><div style="color:var(--text3);font-size:.85rem;margin-bottom:14px;">' + (err?.message || 'Connection timeout') + '</div><button type="button" class="btn btn-primary btn-sm" onclick="loadInvProds(true)">Retry Now</button></div>';
                    }
                });
            }

            function loadInvCats() {
                // Returns the promise (instead of firing-and-forgetting) so callers like
                // deleteCat()/addCat() can wait for the REFRESHED list before re-rendering
                // the category modal — otherwise the modal redraws immediately using the
                // stale array, making a just-deleted category look like it's still there.
                return apiGet('get_categories').then(r => {
                    if (!r?.success) return;
                    invCats = r.data;
                    const sel = document.getElementById('cat-filter');
                    if (sel) sel.innerHTML = '<option value="">All Categories</option>' + invCats.map(c => '<option value="' + c.id + '">' + c.name + '</option>').join('');
                    renderProdCatPills();
                });
            }

            function renderProdCatPills() {
                const el = document.getElementById('prod-cat-pills');
                if (!el) return;
                el.innerHTML = ['All', ...invCats.map(c => c.name)].map(c =>
                    '<button class="cat-pill ' + ((activeProdCat === '' && c === 'All') || c === activeProdCat ? 'active' : '') + '" onclick="setProdCat(\'' + c + '\')">' + c + '</button>'
                ).join('');
            }

            function setProdCat(c) {
                activeProdCat = c === 'All' ? '' : c;
                renderProdCatPills();
                renderProds();
            }

            function renderProds() {
                const q = (document.getElementById('prod-search')?.value || '').toLowerCase();
                const catF = document.getElementById('cat-filter')?.value || '';
                const sort = document.getElementById('sort-sel')?.value || 'name';
                let list = invProds.filter(p => {
                    const mq = !q || p.name.toLowerCase().includes(q);
                    const mc = activeProdCat ? p.category_name === activeProdCat : (!catF || p.category_id == catF);
                    return mq && mc;
                });
                list.sort((a, b) =>
                    sort === 'price' ? a.price - b.price :
                    sort === 'qty' ? b.quantity - a.quantity :
                    sort === 'sold' ? b.total_sold - a.total_sold :
                    a.name.localeCompare(b.name)
                );
                const countEl = document.getElementById('prod-count');
                if (countEl) countEl.textContent = list.length + ' products';
                const grid = document.getElementById('prod-grid');
                if (!grid) return;
                if (!list.length) {
                    grid.innerHTML = '<div style="grid-column:1/-1"><div class="empty-state"><div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg></div><div class="empty-text">No products</div></div></div>';
                    return;
                }
                grid.innerHTML = list.map(p => {
                    const storeQ = p.store_quantity !== undefined ? p.store_quantity : p.quantity;
                    const stockColor = storeQ <= 0 ? 'var(--danger)' : storeQ <= 5 ? 'var(--accent2)' : 'var(--green)';
                    const img = p.has_image == 1 ? '<img src="' + prodImgUrl(p.id, p.updated_at) + '" class="product-card-img" loading="lazy" data-fallback="div" onerror="imgFallback(this)"/>' : '<div class="product-card-ph"><img src="' + DEFAULT_PRODUCT_IMG + '" class="default-prod-img" alt=""></div>';
                    const promoInfo = getPromoInfo(p);
                    const priceHTML = promoInfo.active ?
                        '<span class="promo-strike">' + CUR + promoInfo.price.toFixed(2) + '</span><span class="promo-now">' + CUR + promoInfo.promo.toFixed(2) + '</span>' :
                        CUR + parseFloat(p.price).toFixed(2);
                    return '<div class="product-card" onclick="openEditModal(' + p.id + ')">' +
                        img +
                        (promoInfo.active ? '<span class="sale-badge">SALE</span>' : '') +
                        '<div class="product-card-body">' +
                        '<div class="product-card-name">' + escapeHtml(p.name) + '</div>' +
                        '<div class="product-card-price">' + priceHTML + '</div>' +
                        '<div class="product-card-meta">' + escapeHtml(p.category_name || 'Uncategorized') + '</div>' +
                        '<div class="product-card-meta" style="color:' + stockColor + ';font-weight:600;margin-top:2px;">Store: ' + formatUnitBreakdown(storeQ, p) + '</div>' +
                        '<div class="product-card-meta" style="color:var(--text3);margin-top:2px;">Warehouse: ' + formatUnitBreakdown(p.warehouse_quantity || 0, p) + '</div>' +
                        '</div></div>';
                }).join('');
            }

            // Toggles the Unit of Measurement's #p-unit-size id between the visible
            // numeric input (for ml/L/g/kg/pcs/box/pack/case) and a visible, editable
            // text field (for a picked Diaper/Sleeper size). The text field starts
            // pre-filled with the picked size's own label, since a type="number" input
            // can never hold text like "Medium (M) – 6-11kg" — the browser just
            // silently blanks it — but it's left fully editable afterward so the actual
            // size/weight (e.g. "XXL – 16kg", or a specific number like "42" for
            // slippers) can be recorded instead of only the preset bracket. The person
            // only ever touches the ONE Unit Type dropdown; this just makes
            // #p-unit-size resolve to whichever element can actually hold what was
            // picked, so save, edit-population, reset, and barcode autofill all keep
            // working unchanged either way.
            function onUnitTypeChange() {
                const typeEl = document.getElementById('p-unit-type');
                const numEl = document.querySelector('[data-role="unit-size-number"]');
                const sizeEl = document.querySelector('[data-role="unit-size-size"]');
                if (!typeEl || !numEl || !sizeEl) return;
                if (typeEl.value.startsWith('size|')) {
                    numEl.removeAttribute('id');
                    numEl.style.display = 'none';
                    // Only overwrite what's there when the picked size actually changed
                    // (tracked via a data attribute) — so re-running this after the person
                    // has already typed their own actual size doesn't wipe it out.
                    const presetLabel = typeEl.value.slice(5); // everything after "size|"
                    if (sizeEl.dataset.lastPreset !== presetLabel) {
                        sizeEl.value = presetLabel === 'Custom' ? '' : presetLabel;
                        sizeEl.dataset.lastPreset = presetLabel;
                    }
                    sizeEl.style.display = '';
                    sizeEl.id = 'p-unit-size';
                    if (presetLabel === 'Custom') {
                        setTimeout(() => sizeEl.focus(), 50);
                    }
                } else {
                    sizeEl.removeAttribute('id');
                    sizeEl.style.display = 'none';
                    numEl.id = 'p-unit-size';
                    numEl.style.display = '';
                }
            }

            function openAddModal() {
                document.getElementById('edit-id').value = '';
                document.getElementById('prod-modal-title').textContent = 'Add Product';
                document.getElementById('p-name').value = '';
                document.getElementById('p-price').value = '';
                const pCostReset = document.getElementById('p-cost');
                if (pCostReset) pCostReset.value = '';
                document.getElementById('p-desc').value = '';
                setExpiryFromIso('');
                setDeliveryFromIso('');
                document.getElementById('p-barcode').value = '';
                _barcodeAutoGenerated = false;
                const pBcCheck = document.getElementById('p-barcode-check');
                if (pBcCheck) pBcCheck.textContent = '';
                ['p-qty-cases', 'p-qty-bundles', 'p-qty-loose', 'p-wh-qty-cases', 'p-wh-qty-bundles', 'p-wh-qty-loose'].forEach(fid => {
                    const el = document.getElementById(fid);
                    if (el) el.value = '';
                });
                document.getElementById('delete-prod-btn').style.display = 'none';
                const showQrBtn = document.getElementById('show-qr-btn');
                if (showQrBtn) showQrBtn.style.display = 'none';
                const qrWrap = document.getElementById('qr-preview-wrap');
                if (qrWrap) qrWrap.style.display = 'none';
                const bcCanvas = document.getElementById('barcode-canvas');
                if (bcCanvas) bcCanvas.dataset.barcodeValue = '';
                ensureJsBarcodeLoaded().catch(() => {});
                document.getElementById('p-cat-input').value = '';
                document.getElementById('p-cat').value = '';
                closeCatDropdown();
                const packQty = document.getElementById('p-pack-qty');
                if (packQty) packQty.value = '';
                const packBc = document.getElementById('p-pack-barcode');
                if (packBc) packBc.value = '';
                const packPrice = document.getElementById('p-pack-price');
                if (packPrice) packPrice.value = '';
                const caseQty = document.getElementById('p-case-qty');
                if (caseQty) caseQty.value = '';
                const caseBc = document.getElementById('p-case-barcode');
                if (caseBc) caseBc.value = '';
                const casePrice = document.getElementById('p-case-price');
                if (casePrice) casePrice.value = '';
                const autoConv = document.getElementById('p-auto-convert');
                if (autoConv) autoConv.checked = false;
                const lowStockThr = document.getElementById('p-low-stock-threshold');
                if (lowStockThr) lowStockThr.value = '';
                const pBrand = document.getElementById('p-brand');
                if (pBrand) pBrand.value = '';
                const pSupplier = document.getElementById('p-supplier');
                if (pSupplier) pSupplier.value = '';
                const pUnitType = document.getElementById('p-unit-type');
                if (pUnitType) pUnitType.value = 'pcs';
                onUnitTypeChange();
                const pUnitSize = document.getElementById('p-unit-size');
                if (pUnitSize) pUnitSize.value = '';
                const sizeHolderReset = document.querySelector('[data-role="unit-size-size"]');
                if (sizeHolderReset) delete sizeHolderReset.dataset.lastPreset;
                const promoEnabled = document.getElementById('p-promo-enabled');
                if (promoEnabled) promoEnabled.checked = false;
                const promoPrice = document.getElementById('p-promo-price');
                if (promoPrice) promoPrice.value = '';
                const promoPackEnabled = document.getElementById('p-promo-pack-enabled');
                if (promoPackEnabled) promoPackEnabled.checked = false;
                const promoPackPrice = document.getElementById('p-promo-pack-price');
                if (promoPackPrice) promoPackPrice.value = '';
                const promoCaseEnabled = document.getElementById('p-promo-case-enabled');
                if (promoCaseEnabled) promoCaseEnabled.checked = false;
                const promoCasePrice = document.getElementById('p-promo-case-price');
                if (promoCasePrice) promoCasePrice.value = '';
                onPromoToggle();
                onPromoToggle('pack');
                onPromoToggle('case');
                populateBrandSupplierDatalists();
                updatePackHints();
                removeImg();
                openModal('prod-modal');
            }

            // tier: 'piece' (default), 'pack' (Bundle), or 'case' — each tier has its own
            // enable checkbox + promo price field, following the p-promo(-TIER)-* naming.
            function onPromoToggle(tier) {
                const suffix = !tier || tier === 'piece' ? '' : '-' + tier;
                const enabled = document.getElementById('p-promo' + suffix + '-enabled')?.checked;
                const wrap = document.getElementById('p-promo' + suffix + '-wrap');
                if (wrap) wrap.style.display = enabled ? '' : 'none';
                updatePromoHint(tier);
            }

            function updatePromoHint(tier) {
                const suffix = !tier || tier === 'piece' ? '' : '-' + tier;
                const priceFieldId = tier === 'pack' ? 'p-pack-price' : tier === 'case' ? 'p-case-price' : 'p-price';
                const hint = document.getElementById('p-promo' + suffix + '-hint');
                if (!hint) return;
                const enabled = document.getElementById('p-promo' + suffix + '-enabled')?.checked;
                if (!enabled) {
                    hint.textContent = '';
                    return;
                }
                const price = parseFloat(document.getElementById(priceFieldId)?.value);
                const promo = parseFloat(document.getElementById('p-promo' + suffix + '-price')?.value);
                if (isNaN(promo) || promo <= 0) {
                    hint.textContent = 'Enter a promo price lower than the Selling Price.';
                    hint.style.color = 'var(--text3)';
                    return;
                }
                if (isNaN(price) || promo >= price) {
                    hint.textContent = 'Promo price must be lower than the Selling Price (₱' + (isNaN(price) ? '0.00' : price.toFixed(2)) + ') to take effect.';
                    hint.style.color = 'var(--danger)';
                    return;
                }
                const pct = Math.round((1 - promo / price) * 100);
                hint.textContent = pct + '% off — will show as ₱' + promo.toFixed(2) + ' (was ₱' + price.toFixed(2) + ') in Sales, Cart, and Receipt.';
                hint.style.color = 'var(--green)';
            }

            function populateBrandSupplierDatalists() {
                const allProds = (invProds && invProds.length ? invProds : whProds) || [];
                const brands = [...new Set(allProds.map(p => p.brand).filter(Boolean))].sort();
                const suppliers = [...new Set(allProds.map(p => p.supplier).filter(Boolean))].sort();
                const brandDl = document.getElementById('p-brand-datalist');
                const supDl = document.getElementById('p-supplier-datalist');
                if (brandDl) brandDl.innerHTML = brands.map(b => '<option value="' + escapeHtml(b) + '">').join('');
                if (supDl) supDl.innerHTML = suppliers.map(s => '<option value="' + escapeHtml(s) + '">').join('');
            }

            function openEditModal(id) {
                const p = (typeof invProds !== 'undefined' && invProds.find(x => x.id == id)) ||
                          (typeof whProds !== 'undefined' && whProds.find(x => x.id == id)) ||
                          (typeof allProds !== 'undefined' && allProds.find(x => x.id == id)) ||
                          (typeof window._alertBannerProds !== 'undefined' && window._alertBannerProds.find(x => x.id == id)) || null;
                if (!p) return;
                const editIdEl = document.getElementById('edit-id');
                if (!editIdEl) return;
                editIdEl.value = p.id;
                document.getElementById('prod-modal-title').textContent = 'Edit Product';
                document.getElementById('p-name').value = p.name;
                document.getElementById('p-price').value = p.price;
                const pCostEdit = document.getElementById('p-cost');
                if (pCostEdit) pCostEdit.value = (p.cost_price ?? '');
                document.getElementById('p-desc').value = p.description || '';
                setExpiryFromIso(p.expiry_date || p.next_batch_expiry || '');
                setDeliveryFromIso(p.delivery_date || '');
                document.getElementById('p-barcode').value = p.barcode || '';
                _barcodeAutoGenerated = false; // editing an existing real barcode — never silently swap it
                const pBcCheck2 = document.getElementById('p-barcode-check');
                if (pBcCheck2) pBcCheck2.textContent = '';
                // Decompose the saved totals back into Cases/Bundles/Loose Pcs using this
                // product's own Case/Bundle sizes — e.g. a saved total of 2880 pcs on a
                // 120-pcs case re-opens as "24 Cases", not "0 Cases, 2880 Loose Pcs".
                // (Previously this just dumped the whole total into Loose Pcs on every
                // edit, silently discarding whatever Cases/Bundles split was entered.)
                const storeTotal = p.store_quantity !== undefined ? p.store_quantity : p.quantity;
                const storeSplit = splitQtyIntoUnits(storeTotal, p);
                const qtyLoose = document.getElementById('p-qty-loose');
                if (qtyLoose) qtyLoose.value = storeSplit.pcs;
                const qtyCases = document.getElementById('p-qty-cases');
                if (qtyCases) qtyCases.value = storeSplit.cases || '';
                const qtyBundles = document.getElementById('p-qty-bundles');
                if (qtyBundles) qtyBundles.value = storeSplit.bundles || '';
                const whSplit = splitQtyIntoUnits(p.warehouse_quantity ?? 0, p);
                const whLoose = document.getElementById('p-wh-qty-loose');
                if (whLoose) whLoose.value = whSplit.pcs;
                const whCases = document.getElementById('p-wh-qty-cases');
                if (whCases) whCases.value = whSplit.cases || '';
                const whBundles = document.getElementById('p-wh-qty-bundles');
                if (whBundles) whBundles.value = whSplit.bundles || '';
                document.getElementById('delete-prod-btn').style.display = '';
                const showQrBtn = document.getElementById('show-qr-btn');
                if (showQrBtn) showQrBtn.style.display = p.barcode ? '' : 'none';
                // invCats may not be loaded yet if this modal was opened from a page other
                // than Products (e.g. Warehouse) — fetch it on demand so the dropdown
                // still has options to show/filter against.
                if (!invCats.length) loadInvCats();
                // category_name is always returned by get_products, so use it directly
                // rather than depending on invCats being loaded/matched.
                document.getElementById('p-cat-input').value = p.category_name || '';
                document.getElementById('p-cat').value = p.category_id || '';
                const packQty = document.getElementById('p-pack-qty');
                if (packQty) packQty.value = p.pack_qty || '';
                const packBc = document.getElementById('p-pack-barcode');
                if (packBc) packBc.value = p.pack_barcode || '';
                const packPrice = document.getElementById('p-pack-price');
                if (packPrice) packPrice.value = p.pack_price || '';
                const caseQty = document.getElementById('p-case-qty');
                if (caseQty) caseQty.value = p.case_qty || '';
                const caseBc = document.getElementById('p-case-barcode');
                if (caseBc) caseBc.value = p.case_barcode || '';
                const casePrice = document.getElementById('p-case-price');
                if (casePrice) casePrice.value = p.case_price || '';
                const autoConv = document.getElementById('p-auto-convert');
                if (autoConv) autoConv.checked = !!p.auto_convert;
                const lowStockThr = document.getElementById('p-low-stock-threshold');
                if (lowStockThr) lowStockThr.value = (p.low_stock_threshold ?? 5);
                const pBrand = document.getElementById('p-brand');
                if (pBrand) pBrand.value = p.brand || '';
                const pSupplier = document.getElementById('p-supplier');
                if (pSupplier) pSupplier.value = p.supplier || '';
                const pUnitType = document.getElementById('p-unit-type');
                if (pUnitType) {
                    if (p.unit_type === 'size' && p.unit_size) {
                        // The stored size may be an exact preset ("size|XXL – 15kg & up") or
                        // a since-edited actual size ("size|XXL – 16kg") that no longer matches
                        // any option verbatim — the dropdown's own value only needs to land on
                        // ANY "size|…" option to switch the field into size/text mode; the real
                        // value the person sees and can keep editing is set from p.unit_size
                        // itself just below, not from what the dropdown resolves to.
                        const exactValue = 'size|' + p.unit_size;
                        const hasExactOption = [...pUnitType.options].some(o => o.value === exactValue);
                        pUnitType.value = hasExactOption ? exactValue :
                            ([...pUnitType.options].find(o => o.value.startsWith('size|'))?.value || 'pcs');
                    } else {
                        pUnitType.value = p.unit_type || 'pcs';
                    }
                }
                onUnitTypeChange(); // resolve #p-unit-size to the right element BEFORE setting the value below
                const pUnitSize = document.getElementById('p-unit-size');
                if (pUnitSize) pUnitSize.value = p.unit_size ?? '';
                const hasPromo = p.promo_price !== null && p.promo_price !== undefined && p.promo_price !== '';
                const promoEnabled = document.getElementById('p-promo-enabled');
                if (promoEnabled) promoEnabled.checked = hasPromo;
                const promoPrice = document.getElementById('p-promo-price');
                if (promoPrice) promoPrice.value = hasPromo ? p.promo_price : '';
                const hasPackPromo = p.promo_pack_price !== null && p.promo_pack_price !== undefined && p.promo_pack_price !== '';
                const promoPackEnabled = document.getElementById('p-promo-pack-enabled');
                if (promoPackEnabled) promoPackEnabled.checked = hasPackPromo;
                const promoPackPrice = document.getElementById('p-promo-pack-price');
                if (promoPackPrice) promoPackPrice.value = hasPackPromo ? p.promo_pack_price : '';
                const hasCasePromo = p.promo_case_price !== null && p.promo_case_price !== undefined && p.promo_case_price !== '';
                const promoCaseEnabled = document.getElementById('p-promo-case-enabled');
                if (promoCaseEnabled) promoCaseEnabled.checked = hasCasePromo;
                const promoCasePrice = document.getElementById('p-promo-case-price');
                if (promoCasePrice) promoCasePrice.value = hasCasePromo ? p.promo_case_price : '';
                onPromoToggle();
                onPromoToggle('pack');
                onPromoToggle('case');
                populateBrandSupplierDatalists();
                updatePackHints();
                imgB64 = null;
                const preview = document.getElementById('img-preview');
                const placeholder = document.getElementById('img-placeholder');
                const removeBtn = document.getElementById('img-remove-btn');
                const qrWrap = document.getElementById('qr-preview-wrap');
                if (qrWrap) qrWrap.style.display = 'none';
                const bcCanvas = document.getElementById('barcode-canvas');
                if (bcCanvas) bcCanvas.dataset.barcodeValue = '';
                ensureJsBarcodeLoaded().catch(() => {});
                if (p.has_image == 1) {
                    if (preview) {
                        preview.src = prodImgUrl(p.id, p.updated_at);
                        preview.style.display = 'block';
                        // If the DB record says there's a photo but the actual file is
                        // gone (e.g. lost on a restart without a persisted uploads disk),
                        // fall back to the same placeholder shown for "no photo at all"
                        // instead of the browser's broken-image icon.
                        preview.onerror = function() {
                            this.style.display = 'none';
                            this.onerror = null;
                            if (placeholder) placeholder.style.display = 'block';
                            if (removeBtn) removeBtn.style.display = 'none';
                        };
                    }
                    if (placeholder) placeholder.style.display = 'none';
                    if (removeBtn) removeBtn.style.display = '';
                } else {
                    if (preview) {
                        preview.src = '';
                        preview.style.display = 'none';
                    }
                    if (placeholder) placeholder.style.display = 'block';
                    if (removeBtn) removeBtn.style.display = 'none';
                }
                openModal('prod-modal');
            }

            async function saveProduct() {
                const id = document.getElementById('edit-id').value;
                const name = document.getElementById('p-name').value.trim();
                const price = parseFloat(document.getElementById('p-price').value);
                const costRaw = document.getElementById('p-cost')?.value;
                const cost = (costRaw !== '' && costRaw !== undefined) ? parseFloat(costRaw) : null;
                const qty = parseInt(document.getElementById('p-qty').value);
                const desc = document.getElementById('p-desc').value.trim();
                const expiry = document.getElementById('p-expiry')?.value || parseAnyDateToIso(document.getElementById('p-expiry-display')?.value) || null;
                const deliveryDate = document.getElementById('p-delivery')?.value || parseAnyDateToIso(document.getElementById('p-delivery-display')?.value) || null;
                const barcode = document.getElementById('p-barcode').value.trim() || null;
                if (!name) {
                    toast('Product name is required', 'error');
                    return;
                }
                if (isNaN(price) || price < 0) {
                    toast('Enter a valid price', 'error');
                    return;
                }
                if (isNaN(qty) || qty < 0) {
                    toast('Enter a valid quantity', 'error');
                    return;
                }
                const btn = document.getElementById('save-prod-btn');
                setLoading(btn, true);
                const catId = await resolveCategoryId();
                const whQtyEl = document.getElementById('p-wh-qty');
                const whQty = whQtyEl ? (parseInt(whQtyEl.value) || 0) : 0;
                // Multi-unit packaging (Bundle/Case) — optional, blank means "not configured".
                const packQtyVal = document.getElementById('p-pack-qty')?.value;
                const packBarcodeVal = document.getElementById('p-pack-barcode')?.value.trim();
                const packPriceVal = document.getElementById('p-pack-price')?.value;
                const caseQtyVal = document.getElementById('p-case-qty')?.value;
                const caseBarcodeVal = document.getElementById('p-case-barcode')?.value.trim();
                const casePriceVal = document.getElementById('p-case-price')?.value;
                const autoConvert = document.getElementById('p-auto-convert')?.checked ? 1 : 0;
                const lowStockThresholdVal = document.getElementById('p-low-stock-threshold')?.value;
                const brandVal = document.getElementById('p-brand')?.value.trim();
                const supplierVal = document.getElementById('p-supplier')?.value.trim();
                // "size|<label>" is the dropdown's own composite value for a
                // directly-picked Diaper/Sleeper size — split back into the plain
                // unit_type='size' + unit_size=<label> the backend actually expects.
                const rawUnitType = document.getElementById('p-unit-type')?.value || 'pcs';
                const unitTypeVal = rawUnitType.startsWith('size|') ? 'size' : rawUnitType;
                // #p-unit-size always resolves (via onUnitTypeChange's id-swap) to whichever
                // element currently holds the real value — the number input, or the
                // editable size/text field, which may have been customized past its
                // preset label (e.g. "XXL – 15kg & up" edited to "XXL – 16kg"). Reading
                // that field directly, rather than re-deriving it from the dropdown's own
                // option value, is what makes that edit actually get saved.
                const unitSizeVal = document.getElementById('p-unit-size')?.value;
                const promoEnabledVal = document.getElementById('p-promo-enabled')?.checked;
                const promoPriceRaw = document.getElementById('p-promo-price')?.value;
                let promoPriceVal = null;
                if (promoEnabledVal && promoPriceRaw !== '' && promoPriceRaw !== undefined) {
                    const pp = parseFloat(promoPriceRaw);
                    if (isNaN(pp) || pp <= 0 || pp >= price) {
                        setLoading(btn, false);
                        toast('Promo price must be a positive number lower than the Selling Price', 'error');
                        return;
                    }
                    promoPriceVal = pp;
                }
                const promoPackEnabledVal = document.getElementById('p-promo-pack-enabled')?.checked;
                const promoPackPriceRaw = document.getElementById('p-promo-pack-price')?.value;
                let promoPackPriceVal = null;
                if (promoPackEnabledVal && promoPackPriceRaw !== '' && promoPackPriceRaw !== undefined) {
                    const pp = parseFloat(promoPackPriceRaw);
                    const packP = parseFloat(packPriceVal);
                    if (isNaN(pp) || pp <= 0 || isNaN(packP) || pp >= packP) {
                        setLoading(btn, false);
                        toast('Bundle promo price must be a positive number lower than the Bundle Selling Price', 'error');
                        return;
                    }
                    promoPackPriceVal = pp;
                }
                const promoCaseEnabledVal = document.getElementById('p-promo-case-enabled')?.checked;
                const promoCasePriceRaw = document.getElementById('p-promo-case-price')?.value;
                let promoCasePriceVal = null;
                if (promoCaseEnabledVal && promoCasePriceRaw !== '' && promoCasePriceRaw !== undefined) {
                    const pp = parseFloat(promoCasePriceRaw);
                    const caseP = parseFloat(casePriceVal);
                    if (isNaN(pp) || pp <= 0 || isNaN(caseP) || pp >= caseP) {
                        setLoading(btn, false);
                        toast('Case promo price must be a positive number lower than the Case Selling Price', 'error');
                        return;
                    }
                    promoCasePriceVal = pp;
                }
                const payload = {
                    name,
                    price,
                    cost_price: (cost !== null && !isNaN(cost) && cost >= 0) ? cost : null,
                    quantity: qty,
                    store_quantity: qty,
                    warehouse_quantity: whQty,
                    category_id: catId || null,
                    description: desc,
                    image: imgB64 || null,
                    expiry_date: expiry,
                    delivery_date: deliveryDate,
                    barcode: barcode,
                    pack_qty: packQtyVal || null,
                    pack_barcode: packBarcodeVal || null,
                    pack_price: packPriceVal || null,
                    case_qty: caseQtyVal || null,
                    case_barcode: caseBarcodeVal || null,
                    case_price: casePriceVal || null,
                    auto_convert: autoConvert,
                    low_stock_threshold: lowStockThresholdVal || null,
                    brand: brandVal || null,
                    supplier: supplierVal || null,
                    unit_type: unitTypeVal,
                    unit_size: unitSizeVal || null,
                    promo_price: promoPriceVal,
                    promo_pack_price: promoPackPriceVal,
                    promo_case_price: promoCasePriceVal
                };
                let req;
                if (id) {
                    payload.id = parseInt(id);
                    req = apiPost('update_product', payload);
                } else {
                    req = apiPost('add_product', payload);
                }
                let r = await req;
                // SELF-HEALING BARCODE RETRY: if the code currently in the field came
                // from the Auto-Generate button and it happened to collide with an
                // existing one, silently mint a fresh code and retry — the user never
                // typed or scanned this value on purpose, so there's nothing for them
                // to "fix" manually. A real typed/scanned duplicate still surfaces the
                // error below, since that's a genuine conflict they need to resolve.
                let barcodeRetries = 0;
                while (!r?.success && _barcodeAutoGenerated && /barcode already exists/i.test(r?.error || '') && barcodeRetries < 5) {
                    barcodeRetries++;
                    const freshBarcode = 'BC-' + generateBarcodeSuffix();
                    payload.barcode = freshBarcode;
                    document.getElementById('p-barcode').value = freshBarcode;
                    r = id ? await apiPost('update_product', payload) : await apiPost('add_product', payload);
                }
                setLoading(btn, false);
                if (!r?.success) {
                    toast(r?.error || 'Error saving product', 'error');
                    return;
                }
                // If new product, show the generated barcode
                if (!id && r.data?.barcode) {
                    document.getElementById('p-barcode').value = r.data.barcode;
                    const showQrBtn = document.getElementById('show-qr-btn');
                    if (showQrBtn) showQrBtn.style.display = '';
                }
                toast(id ? 'Product updated!' : 'Product added!', 'success');
                closeModal('prod-modal');
                invalidateProdCache();
                loadInvProds(true);
                if (typeof loadWhProds === 'function') loadWhProds();
            }

            function deleteProduct() {
                const id = document.getElementById('edit-id').value;
                if (!id) return;
                if (!confirm('Delete this product? This cannot be undone.')) return;
                apiPost('delete_product', {
                    id: parseInt(id)
                }).then(r => {
                    if (!r?.success) {
                        toast('Error deleting', 'error');
                        return;
                    }
                    toast('Product deleted', 'success');
                    closeModal('prod-modal');
                    invalidateProdCache();
                    loadInvProds(true);
                });
            }

            function openCatModal() {
                renderCatList();
                openModal('cat-modal');
            }

            function renderCatList() {
                const el = document.getElementById('cat-list');
                if (!el) return;
                el.innerHTML = invCats.map(c =>
                    '<div class="cat-manage-row"><span>' + c.name + '</span><button type="button" class="btn btn-danger btn-sm" onclick="deleteCat(' + c.id + ')">Delete</button></div>'
                ).join('');
            }

            function addCat() {
                const name = document.getElementById('new-cat-input').value.trim();
                if (!name) {
                    toast('Enter a category name', 'error');
                    return;
                }
                apiPost('add_category', {
                    name
                }).then(r => {
                    if (!r?.success) {
                        toast(r?.error || 'Error adding category', 'error');
                        return;
                    }
                    toast('Category added', 'success');
                    document.getElementById('new-cat-input').value = '';
                    loadInvCats().then(renderCatList); // wait for the fresh list before redrawing
                });
            }

            function deleteCat(id) {
                if (!confirm('Delete this category? Products will become uncategorized.')) return;
                apiPost('delete_category', {
                    id
                }).then(r => {
                    if (!r?.success) {
                        toast('Error deleting category', 'error');
                        return;
                    }
                    toast('Category deleted', 'success');
                    loadInvCats().then(renderCatList); // wait for the fresh list before redrawing —
                    // redrawing immediately (before this resolves) is what made deleted categories
                    // appear to "stick" in the modal even though they were already gone server-side.
                });
            }

            // ════════════════════════════════
            // SALES PAGE
            // ════════════════════════════════
            let txData = [];

            function clearDateFilter() {
                const df = document.getElementById('date-from-filter');
                const dt = document.getElementById('date-to-filter');
                if (df) df.value = '';
                if (dt) dt.value = '';
                closeDateRangePopover();
                loadTx();
            }

            function applyDateRange() {
                closeDateRangePopover();
                loadTx();
            }

            // Toggle the date-range popover open/closed. stopPropagation so the same
            // click that opens it doesn't immediately trigger the document-level
            // click-outside handler below and close it again.
            function toggleDateRangePopover(evt) {
                evt?.stopPropagation();
                const pop = document.getElementById('date-range-popover');
                if (!pop) return;
                pop.style.display = pop.style.display === 'block' ? 'none' : 'block';
            }

            function closeDateRangePopover() {
                const pop = document.getElementById('date-range-popover');
                if (pop) pop.style.display = 'none';
            }
            document.addEventListener('click', e => {
                const wrap = document.getElementById('date-range-wrap');
                if (wrap && !wrap.contains(e.target)) closeDateRangePopover();
            });

            function salesInit() {
                if (cur_page !== 'sales') return;
                // Fetch settings in parallel without blocking chart & transaction loading
                apiGet('get_settings').then(s => {
                    if (s?.data?.currency) CUR = s.data.currency;
                });
                loadTx();
                loadSalesCharts();
            }

            function loadSalesCharts() {
                loadSalesTopProducts(currentSalesChartPeriod);
                loadCategoryChart(currentSalesChartPeriod);
                loadDailyChart(currentSalesChartPeriod);
            }

            // Tracks which period the 7-Day/Weekly/Monthly sales chart is currently
            // showing, so re-renders (e.g. after a sale) keep whatever the cashier/owner
            // last selected instead of silently resetting back to Daily.
            let currentSalesChartPeriod = 'daily';

            function loadDailyChart(period) {
                period = period || 'daily';
                const params = {
                    period
                };
                if (period === 'daily') params.days = 7;
                apiGet('get_daily_sales', params).then(daily => {
                    if (!daily?.success) return;
                    const rows = daily.data;
                    const max = Math.max(...rows.map(r => r.revenue), 1);
                    const el = document.getElementById('daily-chart');
                    if (el) el.innerHTML = rows.map(r =>
                        '<div class="bar-row">' +
                        '<div class="bar-label">' + r.short + '</div>' +
                        '<div class="bar-track"><div class="bar-fill" style="width:' + (r.revenue / max * 100).toFixed(1) + '%"></div></div>' +
                        '<div class="bar-val">' + CUR + parseFloat(r.revenue).toFixed(0) + '</div>' +
                        '</div>'
                    ).join('');
                });
            }

            function loadCategoryChart(period) {
                const params = period ? {
                    period
                } : {};
                apiGet('get_category_stats', params).then(catStats => {
                    if (!catStats?.success) return;
                    const rows = catStats.data;
                    const max = Math.max(...rows.map(r => r.total_revenue), 1);
                    const el = document.getElementById('cat-chart');
                    if (el) el.innerHTML = rows.length ? rows.map(r =>
                        '<div class="bar-row">' +
                        '<div class="bar-label" style="font-size:.7rem;">' + r.category + '</div>' +
                        '<div class="bar-track"><div class="bar-fill" style="width:' + (r.total_revenue / max * 100).toFixed(1) + '%"></div></div>' +
                        '<div class="bar-val">' + CUR + parseFloat(r.total_revenue).toFixed(0) + '</div>' +
                        '</div>'
                    ).join('') : '<div style="text-align:center;padding:20px;color:var(--text3);font-size:.83rem;">No data yet</div>';
                });
            }

            // Shared Daily/Weekly/Monthly toggle (positioned just below Sales History) —
            // re-scopes Top Products, Sales by Category, AND the trend chart all at once:
            // Daily = today only, Weekly = last 7 days, Monthly = last 30 days. Replaces
            // the old per-card toggle that only affected the 7-Day Sales chart.
            function periodLabel(period) {
                return period === 'weekly' ? 'This Week' : period === 'monthly' ? 'This Month' : 'Today';
            }

            function setSharedSalesPeriod(period, btnEl) {
                currentSalesChartPeriod = period;
                const wrap = btnEl.closest('.period-toggle');
                if (wrap) wrap.querySelectorAll('.period-btn').forEach(b => b.classList.toggle('active', b === btnEl));

                const topTitleEl = document.getElementById('top-list-title');
                if (topTitleEl) topTitleEl.textContent = 'Top Products — ' + periodLabel(period);
                const catTitleEl = document.getElementById('cat-chart-title');
                if (catTitleEl) catTitleEl.textContent = 'Sales by Category — ' + periodLabel(period);
                const dailyTitleEl = document.getElementById('daily-chart-title');
                if (dailyTitleEl) dailyTitleEl.textContent = period === 'weekly' ? 'Weekly Sales' : period === 'monthly' ? 'Monthly Sales' : '7-Day Sales';

                const topEl = document.getElementById('top-list');
                if (topEl) topEl.innerHTML = '<div style="text-align:center;padding:16px;color:var(--text3);font-size:.83rem;">Loading…</div>';
                const catEl = document.getElementById('cat-chart');
                if (catEl) catEl.innerHTML = '<div style="color:var(--text3);font-size:.83rem;text-align:center;padding:20px;">Loading…</div>';
                const chartEl = document.getElementById('daily-chart');
                if (chartEl) chartEl.innerHTML = '<div style="color:var(--text3);font-size:.83rem;text-align:center;padding:20px;">Loading…</div>';

                loadSalesTopProducts(period);
                loadCategoryChart(period);
                loadDailyChart(period);
            }

            // Generic accordion toggle for the Sales-page summary cards (Top Products,
            // Sales by Category, 7-Day Sales). Closed by default on page load; first
            // click opens, second click closes — clicking the title toggles, nothing
            // auto-loads or re-fetches on toggle since the data is already loaded
            // underneath regardless of visibility.
            function toggleCollapseCard(bodyId, headerEl) {
                const body = document.getElementById(bodyId);
                if (!body) return;
                const isHidden = body.style.display === 'none' || (body.style.display === '' && window.getComputedStyle(body).display === 'none');
                body.style.display = isHidden ? 'block' : 'none';
                if (headerEl) headerEl.classList.toggle('is-open', isHidden);
            }

            function loadSalesTopProducts(period) {
                const params = period ? {
                    limit: 10,
                    period
                } : {
                    limit: 10
                };
                apiGet('get_top_products', params).then(top => {
                    const el = document.getElementById('top-list');
                    if (!el) return;
                    if (!top?.success) {
                        el.innerHTML = '<div class="empty-state"><div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg></div><div class="empty-text">' + escapeHtml(top?.error || 'No sales yet') + '</div></div>';
                        return;
                    }
                    const tops = top.data || [];
                    el.innerHTML = tops.length ? tops.map((p, i) => {
                        const rc = i === 0 ? 'gold' : i === 1 ? 'silver' : i === 2 ? 'bronze' : '';
                        const imgEl = p.has_image ? '<img src="' + prodImgUrl(p.id, p.updated_at) + '" loading="lazy" style="width:100%;height:100%;object-fit:cover;" onerror="imgFallback(this)"/>' : '<img src="' + DEFAULT_PRODUCT_IMG + '" class="default-prod-img" alt="">';
                        return '<div class="top-row">' +
                            '<div class="top-rank ' + rc + '">' + (i + 1) + '</div>' +
                            '<div class="top-img">' + imgEl + '</div>' +
                            '<div class="top-info"><div class="top-name">' + p.name + '</div><div class="top-sales">' + (p.category_name || '') + ' · ' + p.total_sold + ' sold</div></div>' +
                            '<div class="top-rev">' + CUR + parseFloat(p.total_revenue).toFixed(2) + '</div>' +
                            '</div>';
                    }).join('') : '<div class="empty-state"><div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg></div><div class="empty-text">No sales yet</div></div>';
                }).catch(() => {
                    const el = document.getElementById('top-list');
                    if (el) el.innerHTML = '<div class="empty-state"><div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></div><div class="empty-text">Could not load top products</div></div>';
                });
            }

            function loadTx() {
                const dateFrom = document.getElementById('date-from-filter')?.value || '';
                const dateTo = document.getElementById('date-to-filter')?.value || '';
                // If neither bound is set, fetch ALL transactions (no filter params)
                const params = {};
                if (dateFrom) params.date_from = dateFrom;
                if (dateTo) params.date_to = dateTo;
                apiGet('get_transactions', params).then(r => {
                    const labelEl = document.getElementById('tx-label');
                    const body = document.getElementById('tx-body');
                    const emptyEl = document.getElementById('tx-empty');
                    if (!r?.success) {
                        if (labelEl) labelEl.textContent = 'Failed to load transactions';
                        if (body) body.innerHTML = '';
                        if (emptyEl) {
                            emptyEl.style.display = 'block';
                            const emptyTxt = emptyEl.querySelector('.empty-text');
                            if (emptyTxt) emptyTxt.textContent = r?.error || 'Failed to load transactions';
                        }
                        return;
                    }
                    txData = r.data || [];
                    let rangeLabel = ' (all time)';
                    if (dateFrom && dateTo) rangeLabel = dateFrom === dateTo ? ' on ' + dateFrom : ' from ' + dateFrom + ' to ' + dateTo;
                    else if (dateFrom) rangeLabel = ' from ' + dateFrom;
                    else if (dateTo) rangeLabel = ' up to ' + dateTo;
                    if (labelEl) labelEl.textContent = txData.length + ' transaction(s)' + rangeLabel;
                    // Reflect the active range on the dropdown button itself
                    const rangeBtnLabel = document.getElementById('date-range-label');
                    if (rangeBtnLabel) rangeBtnLabel.textContent = (dateFrom || dateTo) ? rangeLabel.trim() : 'Filter by Date';
                    if (!txData.length) {
                        if (body) body.innerHTML = '';
                        if (emptyEl) {
                            emptyEl.style.display = 'block';
                            const emptyTxt = emptyEl.querySelector('.empty-text');
                            if (emptyTxt) emptyTxt.textContent = 'No transactions yet';
                        }
                        return;
                    }
                    if (emptyEl) emptyEl.style.display = 'none';
                    if (body) {
                        body.innerHTML = txData.map((tx, i) => {
                            const voided = parseFloat(tx.voided_total || 0);
                            const netTotal = tx.net_total != null ? parseFloat(tx.net_total) : parseFloat(tx.total);
                            // Whole-order void (Sales History "Void Order" button) takes
                            // priority over the partial-line-void display below — the spec
                            // wants the ENTIRE cell replaced with "₱0.00 VOIDED" and the
                            // original price struck through, not a running net total.
                            const totalCell = tx.status === 'VOIDED' ?
                                '<span style="text-decoration:line-through;color:var(--text3);font-size:.78rem;">' + CUR + parseFloat(tx.total).toFixed(2) + '</span><br>' +
                                '<span style="color:var(--danger);font-weight:800;">' + CUR + '0.00 VOIDED</span>' :
                                voided > 0 ?
                                '<span style="text-decoration:line-through;color:var(--text3);font-size:.75rem;">' + CUR + parseFloat(tx.total).toFixed(2) + '</span><br>' +
                                '<span style="color:var(--accent);font-weight:700;">' + CUR + netTotal.toFixed(2) + '</span> ' +
                                '<span style="color:var(--danger);font-size:.68rem;font-weight:700;">VOIDED ' + CUR + voided.toFixed(2) + '</span>' :
                                '<span style="color:var(--accent);font-weight:700;">' + CUR + parseFloat(tx.total).toFixed(2) + '</span>';
                            return '<tr>' +
                                '<td>' + (txData.length - i) + '</td>' +
                                '<td style="font-weight:700;">' + tx.order_ref + '</td>' +
                                '<td>' + (tx.items || []).length + ' item(s)</td>' +
                                '<td>' + totalCell + '</td>' +
                                '<td>' + CUR + parseFloat(tx.cash).toFixed(2) + '</td>' +
                                '<td style="color:var(--green);font-weight:600;">' + CUR + parseFloat(tx.change).toFixed(2) + '</td>' +
                                '<td>' + (tx.cashier || '—') + '</td>' +
                                '<td style="color:var(--text3);font-size:.78rem;">' + fmtDate(tx.created_at) + '</td>' +
                                '<td style="display:flex;gap:5px;">' + '<button type="button" class="btn btn-secondary btn-sm" onclick="viewTx(' + tx.id + ')">View</button>' + '<button type="button" class="btn btn-danger btn-sm" onclick="deleteTx(' + tx.id + ',' + jsAttr(tx.order_ref) + ')">Delete</button>' + '</td>' +
                                '</tr>';
                        }).join('');
                    }
                });
            }

            function viewTx(id) {
                const tx = txData.find(t => t.id === id);
                if (!tx) return;
                const items = tx.items || [];
                const netTotal = tx.net_total != null ? parseFloat(tx.net_total) : parseFloat(tx.total);
                const voided = parseFloat(tx.voided_total || 0);
                const hasVoidableItems = items.some(it => (it.quantity - (it.voided_qty || 0)) > 0);
                document.getElementById('tx-modal-title').textContent = 'Order #' + tx.order_ref;
                document.getElementById('tx-modal-body').innerHTML =
                    '<div style="font-size:.8rem;color:var(--text3);margin-bottom:14px;">' + fmtDate(tx.created_at) + ' · Cashier: ' + (tx.cashier || '—') + '</div>' +
                    '<table style="width:100%;border-collapse:collapse;font-size:.85rem;margin-bottom:14px;">' +
                    '<thead><tr style="border-bottom:2px solid var(--border);"><th style="padding:6px;text-align:left;">Item</th><th style="padding:6px;text-align:center;">Qty</th><th style="padding:6px;text-align:right;">Subtotal</th></tr></thead>' +
                    '<tbody>' + items.map(it => {
                        const voidedQty = it.voided_qty || 0;
                        // Full product detail set (Category, Brand, Supplier, Barcode,
                        // Unit Size, Description) isn't stored per-sale in transaction_items,
                        // so it's looked up here from the current product record by
                        // product_id — reflects the product's details as they stand now,
                        // not necessarily exactly as they were at sale time. Falls back to
                        // just the item name (as already recorded on the sale) if the
                        // product was since deleted.
                        const prod = allProds.find(p => p.id === it.product_id);
                        const detailParts = [];
                        // "Sold at" comes straight from the transaction line itself (it.price)
                        // — that IS the actual historical price charged on this sale, unlike
                        // everything else here which is looked up from the current product
                        // record. Cost Price and current Selling Price aren't stored per-sale
                        // at all, so those two carry the same "as of today" caveat as the
                        // rest of this block.
                        detailParts.push('Sold at: ' + CUR + parseFloat(it.price).toFixed(2));
                        if (prod) {
                            const curPrice = parseFloat(prod.price || 0);
                            if (!isNaN(curPrice) && Math.abs(curPrice - parseFloat(it.price)) > 0.004) {
                                detailParts.push('Current Price: ' + CUR + curPrice.toFixed(2));
                            }
                            if (prod.cost_price !== null && prod.cost_price !== undefined && prod.cost_price !== '') {
                                detailParts.push('Cost Price: ' + CUR + parseFloat(prod.cost_price).toFixed(2));
                            }
                            if (prod.category_name) detailParts.push('Category: ' + escapeHtml(prod.category_name));
                            if (prod.brand) detailParts.push('Brand: ' + escapeHtml(prod.brand));
                            if (prod.supplier) detailParts.push('Supplier: ' + escapeHtml(prod.supplier));
                            if (prod.unit_type) detailParts.push(escapeHtml(formatUnitSizeLabel(prod.unit_type, prod.unit_size)));
                            if (prod.barcode) detailParts.push('SKU: ' + escapeHtml(prod.barcode));
                            if (prod.description) detailParts.push(escapeHtml(prod.description.length > 42 ? prod.description.slice(0, 42) + '…' : prod.description));
                        }
                        const detailLine = detailParts.length ?
                            '<div style="font-size:.72rem;color:var(--text3);margin-top:2px;">' + detailParts.join(' · ') + '</div>' :
                            (!prod ? '<div style="font-size:.72rem;color:var(--text3);margin-top:2px;font-style:italic;">Product details unavailable (deleted since this sale)</div>' : '');
                        const nameCell = it.product_name + (voidedQty > 0 ? ' <span style="color:var(--danger);font-size:.7rem;font-weight:700;">(' + voidedQty + ' voided)</span>' : '') + detailLine;
                        const line = voidedQty > 0 ?
                            '<td style="padding:6px;">' + nameCell + '</td>' +
                            '<td style="padding:6px;text-align:center;">' + (it.quantity - voidedQty) + ' / ' + it.quantity + '</td>' +
                            '<td style="padding:6px;text-align:right;text-decoration:' + (it.quantity - voidedQty === 0 ? 'line-through' : 'none') + ';">' + CUR + parseFloat(it.subtotal).toFixed(2) + '</td>' :
                            '<td style="padding:6px;">' + nameCell + '</td>' +
                            '<td style="padding:6px;text-align:center;">' + it.quantity + '</td>' +
                            '<td style="padding:6px;text-align:right;">' + CUR + parseFloat(it.subtotal).toFixed(2) + '</td>';
                        return '<tr style="border-bottom:1px solid var(--border);">' + line + '</tr>';
                    }).join('') + '</tbody>' +
                    '</table>' +
                    (voided > 0 ?
                        '<div style="display:flex;justify-content:space-between;padding:4px 0;font-size:.8rem;text-decoration:line-through;color:var(--text3);"><span>Original Total</span><span>' + CUR + parseFloat(tx.total).toFixed(2) + '</span></div>' +
                        '<div style="display:flex;justify-content:space-between;padding:4px 0;font-size:.8rem;color:var(--danger);font-weight:700;"><span>Voided</span><span>-' + CUR + voided.toFixed(2) + '</span></div>' :
                        '') +
                    '<div style="display:flex;justify-content:space-between;padding:6px 0;font-weight:700;border-top:2px solid var(--border);"><span>' + (voided > 0 ? 'Net Total' : 'Total') + '</span><span>' + CUR + netTotal.toFixed(2) + '</span></div>' +
                    '<div style="display:flex;justify-content:space-between;padding:4px 0;font-size:.86rem;"><span>Cash</span><span>' + CUR + parseFloat(tx.cash).toFixed(2) + '</span></div>' +
                    '<div style="display:flex;justify-content:space-between;padding:4px 0;font-size:.86rem;color:var(--green);font-weight:600;"><span>Change</span><span>' + CUR + parseFloat(tx.change).toFixed(2) + '</span></div>' +
                    (tx.voids && tx.voids.length ?
                        '<div style="margin-top:12px;padding-top:10px;border-top:1px dashed var(--border);">' +
                        '<div style="font-size:.72rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--text3);margin-bottom:6px;">Void Audit Trail</div>' +
                        tx.voids.map(v =>
                            '<div style="font-size:.76rem;color:var(--text2);padding:2px 0;">Void #' + v.id + ' — ' + v.qty_voided + '× ' + escapeHtml(v.product_name) +
                            ' (' + CUR + parseFloat(v.amount_voided).toFixed(2) + ') · ' + escapeHtml(v.reason || '') + ' · ' + escapeHtml(v.voided_by_name || '—') + ' · ' + fmtDate(v.created_at) + '</div>'
                        ).join('') + '</div>' :
                        '') +
                    (hasVoidableItems ?
                        '<button type="button" class="btn btn-secondary btn-full" style="margin-top:14px;" onclick="openVoidOrderModal(\'' + tx.order_ref + '\')">Modify / Void Item</button>' :
                        '');
                openModal('tx-modal');
            }

            // PART 1 STEP 6 — print an updated receipt showing the remaining items,
            // recalculated total, and the voided line + amount returned.
            async function printVoidReceipt(tx, voidData) {
                const esc = receiptEsc;
                const items = (tx.items || []);
                const isFullVoid = tx.status === 'VOIDED';
                const reason = (voidData && voidData.reason) ? voidData.reason : 'Customer Return / Exchange';
                const voidAmt = parseFloat(voidData?.voided_amount) || 0;
                const netTot = parseFloat(tx.net_total) || 0;

                // 1. Try Native Direct ESC/POS Print first (thermal printer on port 9100)
                try {
                    const nativePayload = {
                        type: 'void_receipt',
                        shop_name: (typeof SHOP_NAME !== 'undefined' && SHOP_NAME) ? SHOP_NAME : 'ProCast',
                        shop_address: (typeof SHOP_ADDRESS !== 'undefined' && SHOP_ADDRESS) ? SHOP_ADDRESS : '',
                        shop_tin: (typeof SHOP_TIN !== 'undefined' && SHOP_TIN) ? SHOP_TIN : '',
                        order_ref: tx.order_ref,
                        cashier: (typeof CASHIER_NAME !== 'undefined' && CASHIER_NAME) ? CASHIER_NAME : 'Cashier',
                        date_time: fmtDate(new Date().toISOString()),
                        reason: reason,
                        is_full_void: isFullVoid,
                        items: items.map(it => ({
                            product_name: it.product_name,
                            price: parseFloat(it.price) || 0,
                            quantity: parseInt(it.quantity) || 0,
                            voided_qty: parseInt(it.voided_qty) || 0
                        })),
                        voided_amount: voidAmt,
                        net_total: netTot,
                        currency: ''
                    };
                    const nativeOk = await tryNativePrintAgent(nativePayload);
                    if (nativeOk) {
                        toast('Void receipt printed directly to thermal printer', 'success');
                        return;
                    }
                } catch (e) {}

                // 2. Fallback to clean browser popup if native agent is offline
                const win = window.open('', '_blank', 'width=380,height=650');
                if (!win) {
                    toast('Pop-up blocked — allow pop-ups to print the void receipt', 'warning');
                    return;
                }
                const dt = new Date();
                const dateStr = String(dt.getMonth() + 1).padStart(2, '0') + '/' + String(dt.getDate()).padStart(2, '0') + '/' + dt.getFullYear();
                let hh = dt.getHours();
                const ampm = hh >= 12 ? 'PM' : 'AM';
                hh = hh % 12;
                if (hh === 0) hh = 12;
                const timeStr = String(hh).padStart(2, '0') + ':' + String(dt.getMinutes()).padStart(2, '0') + ' ' + ampm;

                const itemRows = items.map(it => {
                    const voidedQty = it.voided_qty || 0;
                    const remaining = it.quantity - voidedQty;
                    let html = '';
                    if (remaining > 0) {
                        html += '<tr><td>' + remaining + ' x</td><td>' + esc(it.product_name) + '</td>' +
                            '<td class="right">' + parseFloat(it.price).toFixed(2) + '</td>' +
                            '<td class="right">' + (remaining * it.price).toFixed(2) + '</td></tr>';
                    }
                    if (voidedQty > 0) {
                        html += '<tr class="voided-row" style="text-decoration:line-through;text-decoration-color:#e5484d;text-decoration-thickness:2px;color:#e5484d;font-weight:700;"><td style="font-size:1.15em;">' + voidedQty + ' x</td><td style="font-size:1.3em;font-weight:800;letter-spacing:0.02em;">' + esc(it.product_name) + ' <span class="void-tag" style="text-decoration:none;display:inline-block;background:#fee2e2;color:#ef4444;padding:1px 5px;border-radius:3px;font-size:10px;font-weight:700;vertical-align:middle;">VOIDED</span></td>' +
                            '<td class="right" style="font-size:1.1em;">' + parseFloat(it.price).toFixed(2) + '</td>' +
                            '<td class="right" style="font-size:1.1em;">-' + (voidedQty * it.price).toFixed(2) + '</td></tr>';
                    }
                    return html;
                }).join('');

                win.document.write(
                    '<!DOCTYPE html><html><head><style>' +
                    receiptBaseCSS() +
                    '</style></head><body>' +
                    '<div class="receipt-container">' +
                    receiptHeaderHTML(isFullVoid ? 'VOID RECEIPT — ORDER VOIDED' : 'VOID RECEIPT — ITEM(S) VOIDED') +
                    '<div class="receipt-row"><span>OR#: ' + esc(tx.order_ref) + '</span></div>' +
                    '<div class="divider"></div>' +
                    '<div class="receipt-row"><span>CASHIER: ' + esc(CASHIER_NAME) + '</span></div>' +
                    '<div class="receipt-row"><span>TERM: ' + esc(TERMINAL_ID) + '</span><span>' + dateStr + ' ' + timeStr + '</span></div>' +
                    (reason ? '<div class="receipt-row" style="font-size:10.5px;color:#555;"><span>REASON: ' + esc(reason) + '</span></div>' : '') +
                    '<div class="divider"></div>' +
                    '<table class="items">' +
                    '<colgroup><col class="qty"><col class="desc"><col class="price"><col class="total"></colgroup>' +
                    '<thead><tr><th>QTY</th><th>ITEM DESCRIPTION</th><th class="right">PRICE</th><th class="right">TOTAL</th></tr></thead>' +
                    '<tbody>' + itemRows + '</tbody>' +
                    '</table>' +
                    '<div class="divider"></div>' +
                    '<div class="void-band"><span>VOIDED — REFUNDED (THIS ACTION)</span><span>-' + parseFloat(voidAmt).toFixed(2) + '</span></div>' +
                    '<div class="total-band"><span>' + (isFullVoid ? 'NEW TOTAL' : 'UPDATED TOTAL') + '</span><span>' + parseFloat(netTot).toFixed(2) + '</span></div>' +
                    '<div class="divider"></div>' +
                    '<div style="margin:12px 0 6px;font-size:10.5px;text-align:center;">' +
                    'Customer Signature: _______________________<br><br>' +
                    'Manager / Owner Auth: _______________________' +
                    '</div>' +
                    receiptFooterHTML(['TRANSACTION VOID AUDIT SLIP', 'Please keep receipt for refund audit.']) +
                    '</div>' +
                    receiptPrintScript() +
                    '</body></html>'
                );
                win.document.close();
            }

            // ── VOID ORDER WORKFLOW ("Void Order" toolbar button + Sales History "view" modal) ──
            let voOrderData = null;
            let voSelections = {};

            function openVoidOrderModal(prefillRef) {
                voOrderData = null;
                voSelections = {};
                const codeInput = document.getElementById('vo-order-code');
                const pwInput = document.getElementById('vo-password');
                const errEl = document.getElementById('vo-lookup-error');
                const summaryWrap = document.getElementById('vo-summary-wrap');
                const confirmBtn = document.getElementById('vo-confirm-btn');
                const itemsList = document.getElementById('vo-items-list');
                const authLabel = document.getElementById('vo-auth-label');
                const refundEl = document.getElementById('vo-refund-total');
                const reasonSelect = document.getElementById('vo-reason');

                if (codeInput) codeInput.value = prefillRef || '';
                if (pwInput) pwInput.value = '';
                if (errEl) {
                    errEl.style.display = 'none';
                    errEl.textContent = '';
                }
                if (summaryWrap) summaryWrap.style.display = 'none';
                if (confirmBtn) {
                    confirmBtn.disabled = true;
                    confirmBtn.innerHTML = 'Authorize Void &amp; Release Cash Refund';
                }
                if (itemsList) itemsList.innerHTML = '';
                if (refundEl) refundEl.textContent = fmt(0);
                if (reasonSelect) reasonSelect.selectedIndex = 0;

                if (authLabel) {
                    if (typeof USER_ROLE !== 'undefined' && USER_ROLE === 'owner') {
                        authLabel.innerHTML = 'Owner Authorization <span style="color:var(--text3);font-weight:400;">(Enter your password to authorize refund &amp; pop drawer)</span>';
                    } else {
                        authLabel.innerHTML = 'Manager / Owner Authorization <span style="color:var(--text3);font-weight:400;">(Owner must enter password to authorize refund)</span>';
                    }
                }

                document.querySelectorAll('.modal-overlay.open').forEach(m => {
                    if (m.id !== 'void-order-modal') m.classList.remove('open');
                });
                openModal('void-order-modal');
                if (prefillRef) {
                    verifyVoidOrderCode();
                } else {
                    setTimeout(() => codeInput?.focus(), 100);
                }
            }

            function closeVoidOrderModal() {
                voOrderData = null;
                voSelections = {};
                closeModal('void-order-modal');
            }

            function verifyVoidOrderCode() {
                const codeInput = document.getElementById('vo-order-code');
                const errEl = document.getElementById('vo-lookup-error');
                const summaryWrap = document.getElementById('vo-summary-wrap');
                const confirmBtn = document.getElementById('vo-confirm-btn');
                const verifyBtn = document.getElementById('vo-verify-btn');
                const code = (codeInput?.value || '').trim().toUpperCase();

                if (errEl) {
                    errEl.style.display = 'none';
                    errEl.textContent = '';
                }
                if (summaryWrap) summaryWrap.style.display = 'none';
                if (confirmBtn) confirmBtn.disabled = true;
                voOrderData = null;
                voSelections = {};

                if (!code) {
                    if (errEl) {
                        errEl.textContent = 'Enter an order code first';
                        errEl.style.display = 'block';
                    }
                    return;
                }

                setLoading(verifyBtn, true);
                apiGet('find_order_by_ref', {
                    order_ref: code
                }).then(r => {
                    setLoading(verifyBtn, false);
                    if (!r?.success) {
                        if (errEl) {
                            errEl.textContent = r?.error || 'Order not found';
                            errEl.style.display = 'block';
                        }
                        return;
                    }
                    voOrderData = r.data;
                    document.getElementById('vo-sum-ref').textContent = voOrderData.order_ref;
                    document.getElementById('vo-sum-cashier').textContent = voOrderData.cashier || '—';
                    document.getElementById('vo-sum-items').textContent = voOrderData.item_count + ' item(s)';
                    document.getElementById('vo-sum-total').textContent = fmt(voOrderData.total);
                    voRenderItemsList();
                    if (summaryWrap) summaryWrap.style.display = 'block';
                    updateVoidOrderConfirmState();
                    setTimeout(() => document.getElementById('vo-password')?.focus(), 100);
                });
            }

            function voRenderItemsList() {
                const list = document.getElementById('vo-items-list');
                if (!list || !voOrderData) return;
                const items = (voOrderData.items || []).filter(it => (it.quantity - (it.voided_qty || 0)) > 0);
                if (!items.length) {
                    list.innerHTML = '<div style="padding:12px;text-align:center;color:var(--text3);font-size:.8rem;">No voidable items remain on this order.</div>';
                    return;
                }
                list.innerHTML = items.map(it => {
                    const remaining = it.quantity - (it.voided_qty || 0);
                    return '<div style="display:flex;align-items:center;gap:8px;padding:8px 10px;border-bottom:1px solid var(--border);">' +
                        '<input type="checkbox" id="vo-chk-' + it.id + '" onchange="voToggleItem(' + it.id + ',' + remaining + ',this.checked)" style="width:18px;height:18px;flex:none;"/>' +
                        '<div style="flex:1;min-width:0;">' +
                        '<div style="font-size:.84rem;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + escapeHtml(it.product_name) + '</div>' +
                        '<div style="font-size:.72rem;color:var(--text3);">' + fmt(it.price) + ' × ' + remaining + ' remaining</div>' +
                        '</div>' +
                        '<input type="number" id="vo-qty-' + it.id + '" min="1" max="' + remaining + '" value="' + remaining + '" disabled ' +
                        'onchange="voUpdateQty(' + it.id + ',' + remaining + ',this.value)" style="width:56px;padding:5px;border:1px solid var(--border);border-radius:6px;text-align:center;"/>' +
                        '</div>';
                }).join('');
            }

            function voToggleItem(itemId, remaining, checked) {
                const qtyInput = document.getElementById('vo-qty-' + itemId);
                if (checked) {
                    if (qtyInput) {
                        qtyInput.disabled = false;
                        qtyInput.value = remaining;
                    }
                    voSelections[itemId] = remaining;
                } else {
                    if (qtyInput) qtyInput.disabled = true;
                    delete voSelections[itemId];
                }
                updateVoidOrderConfirmState();
            }

            function voUpdateQty(itemId, remaining, value) {
                let qty = parseInt(value, 10) || 1;
                qty = Math.max(1, Math.min(remaining, qty));
                const qtyInput = document.getElementById('vo-qty-' + itemId);
                if (qtyInput) qtyInput.value = qty;
                if (voSelections[itemId] !== undefined) voSelections[itemId] = qty;
                updateVoidOrderConfirmState();
            }

            function voSelectAll() {
                if (!voOrderData) return;
                const items = (voOrderData.items || []).filter(it => (it.quantity - (it.voided_qty || 0)) > 0);
                items.forEach(it => {
                    const remaining = it.quantity - (it.voided_qty || 0);
                    const chk = document.getElementById('vo-chk-' + it.id);
                    const qtyInput = document.getElementById('vo-qty-' + it.id);
                    if (chk) chk.checked = true;
                    if (qtyInput) {
                        qtyInput.disabled = false;
                        qtyInput.value = remaining;
                    }
                    voSelections[it.id] = remaining;
                });
                updateVoidOrderConfirmState();
            }

            function updateVoidOrderConfirmState() {
                const confirmBtn = document.getElementById('vo-confirm-btn');
                const pw = document.getElementById('vo-password')?.value || '';
                const hasSelection = Object.keys(voSelections).length > 0;

                let refundTotal = 0;
                if (voOrderData && voOrderData.items) {
                    const itemMap = {};
                    voOrderData.items.forEach(it => { itemMap[it.id] = it; });
                    Object.entries(voSelections).forEach(([itemId, qty]) => {
                        const it = itemMap[itemId];
                        if (it) refundTotal += (parseFloat(it.price) || 0) * qty;
                    });
                }
                const refundEl = document.getElementById('vo-refund-total');
                if (refundEl) refundEl.textContent = fmt(refundTotal);

                if (confirmBtn) {
                    confirmBtn.disabled = !(voOrderData && hasSelection && pw.trim().length > 0);
                    if (hasSelection && refundTotal > 0) {
                        confirmBtn.innerHTML = 'Authorize Refund (' + fmt(refundTotal) + ') &amp; Pop Drawer';
                    } else {
                        confirmBtn.innerHTML = 'Authorize Void &amp; Release Cash Refund';
                    }
                }
            }

            function confirmVoidOrder() {
                if (!voOrderData) return;
                const pw = document.getElementById('vo-password')?.value || '';
                const reason = document.getElementById('vo-reason')?.value || 'Customer Return / Exchange';
                const items = Object.entries(voSelections).map(([itemId, qty]) => ({
                    item_id: parseInt(itemId, 10),
                    qty
                }));
                if (!pw.trim() || !items.length) return;

                const confirmBtn = document.getElementById('vo-confirm-btn');
                setLoading(confirmBtn, true);
                apiPost('void_order_items', {
                    transaction_id: voOrderData.id,
                    password: pw,
                    reason: reason,
                    items
                }).then(async r => {
                    setLoading(confirmBtn, false);
                    if (!r?.success) {
                        toast(r?.error || 'Void failed', 'error');
                        return;
                    }
                    const cashBack = r.data.cash_due_to_customer;
                    toast('Order ' + r.data.order_ref + ' updated — ' + fmt(cashBack) + ' refunded (Drawer opened)', 'success');
                    closeVoidOrderModal();
                    if (typeof loadTx === 'function') {
                        loadTx();
                    }

                    // 7-Eleven flow: Cash drawer kicks open automatically so cashier/owner can refund customer!
                    triggerShiftDrawerKick();

                    // Automatic print trigger: re-issue the void receipt to thermal printer
                    const txForPrint = {
                        order_ref: r.data.order_ref,
                        status: r.data.status,
                        items: r.data.items,
                        net_total: r.data.net_total,
                    };
                    await printVoidReceipt(txForPrint, {
                        voided_amount: r.data.voided_amount,
                        reason: reason
                    });
                });
            }


            function deleteTx(id, orderRef) {
                if (!confirm('Delete order #' + orderRef + '?\nThis cannot be undone.')) return;
                apiPost('delete_transaction', {
                    id
                }).then(r => {
                    if (!r?.success) {
                        toast(r?.error || 'Error deleting transaction', 'error');
                        return;
                    }
                    toast('Order #' + orderRef + ' deleted', 'success');
                    loadTx();
                });
            }

            function deleteAllTx() {
                // Only owner can do this — show confirm modal
                openModal('del-all-modal');
            }

            function confirmDeleteAll() {
                const btn = document.getElementById('confirm-del-all-btn');
                setLoading(btn, true);
                apiPost('delete_all_transactions', {}).then(r => {
                    setLoading(btn, false);
                    if (!r?.success) {
                        toast(r?.error || 'Error deleting transactions', 'error');
                        return;
                    }
                    toast('All transaction history cleared', 'success');
                    closeModal('del-all-modal');
                    loadTx();
                });
            }

            function exportCSV() {
                if (!txData.length) {
                    // Try fetching all transactions for export if current view is empty
                    toast('Fetching all data for export…', 'default');
                    apiGet('get_transactions', {}).then(r => {
                        if (!r?.success || !r.data.length) {
                            toast('No transactions found in database', 'error');
                            return;
                        }
                        doExportCSV(r.data);
                    });
                    return;
                }
                doExportCSV(txData);
            }

            function doExportCSV(data) {
                const rows = [
                    ['Order Ref', 'Date', 'Product', 'Category', 'Qty', 'Voided Qty', 'Price', 'Subtotal', 'Order Total', 'Voided Amount', 'Net Total', 'Cash', 'Change', 'Day', 'Hour']
                ];
                data.forEach(tx => {
                    (tx.items || []).forEach(it => {
                        const d = new Date(tx.created_at);
                        rows.push([tx.order_ref, tx.created_at, it.product_name, it.category_name, it.quantity, it.voided_qty || 0, it.price, it.subtotal, tx.total, tx.voided_total || 0, tx.net_total != null ? tx.net_total : tx.total, tx.cash, tx.change, d.toLocaleDateString('en', {
                            weekday: 'long'
                        }), d.getHours()]);
                    });
                });
                const csv = rows.map(r => r.map(v => '"' + v + '"').join(',')).join('\n');
                const a = document.createElement('a');
                a.href = URL.createObjectURL(new Blob([csv], {
                    type: 'text/csv'
                }));
                a.download = 'canteen_data_' + new Date().toISOString().slice(0, 10) + '.csv';
                a.click();
                toast('CSV exported! ' + data.length + ' transactions', 'success');
            }

            function exportJSON() {
                if (!txData.length) {
                    toast('Fetching all data for export…', 'default');
                    apiGet('get_transactions', {}).then(r => {
                        if (!r?.success || !r.data.length) {
                            toast('No transactions found in database', 'error');
                            return;
                        }
                        doExportJSON(r.data);
                    });
                    return;
                }
                doExportJSON(txData);
            }

            function doExportJSON(data) {
                const a = document.createElement('a');
                a.href = URL.createObjectURL(new Blob([JSON.stringify(data, null, 2)], {
                    type: 'application/json'
                }));
                a.download = 'canteen_data_' + new Date().toISOString().slice(0, 10) + '.json';
                a.click();
                toast('JSON exported! ' + data.length + ' transactions', 'success');
            }

            // ════════════════════════════════
            // ANALYTICS PAGE
            // ════════════════════════════════
            // ════════════════════════════════════════════════════════
            // FORECAST PAGE
            // ════════════════════════════════════════════════════════
            let _fcPeriod = 'daily';
            let _fcStoresLoaded = false;

            // Fetches the real list of trained store models from the ML API (via the
            // get_ml_stores PHP action) and fills the dropdown with it, instead of the
            // old hardcoded BAR-01..BAR-04 pills that didn't reflect what was actually
            // trained.
            async function loadStoreDropdown(forceRefresh) {
                const sel = document.getElementById('fc-store-select');
                const btn = document.getElementById('fc-store-refresh-btn');
                if (!sel) return;
                if (btn && forceRefresh) {
                    btn.disabled = true;
                    btn.textContent = '...';
                }

                const params = forceRefresh ? {
                    refresh: 1
                } : {};
                const r = await apiGet('get_ml_stores', params);
                const stores = (r?.success && Array.isArray(r.data?.stores)) ? r.data.stores : [];

                if (btn) {
                    btn.disabled = false;
                    btn.textContent = 'Refresh';
                }

                if (!stores.length) {
                    sel.innerHTML = '<option value="BAR-01">BAR-01 (default)</option>';
                } else {
                    sel.innerHTML = stores.map(s => {
                        const mape = (s.mape !== null && s.mape !== undefined) ? ' — MAPE ' + s.mape + '%' : '';
                        return '<option value="' + s.store_id + '">' + s.store_id + mape + '</option>';
                    }).join('');
                }

                const countEl = document.getElementById('fc-store-count');
                if (countEl) countEl.textContent = stores.length ? '(' + stores.length + ' stores available)' : '';

                // Keep whatever was previously selected (e.g. across period tab switches),
                // otherwise default to the first store in the list.
                const prev = document.getElementById('fc-store-id')?.value;
                const toSelect = (prev && stores.some(s => s.store_id === prev)) ? prev : sel.options[0]?.value;
                if (toSelect) {
                    sel.value = toSelect;
                    onFcStoreChange(toSelect, /*skipReload=*/ true);
                }

                if (r?.data?.source === 'local' && r.data.message) {
                    toast(''+ r.data.message, 'warning');
                } else if (forceRefresh && stores.length > 1) {
                    toast('Loaded '+ stores.length + ' stores', 'success');
                }

                _fcStoresLoaded = true;
                if (forceRefresh) runAllForecasts();
            }

            function onFcStoreChange(id, skipReload) {
                if (!id) return;
                document.getElementById('fc-store-id').value = id;
                const disp = document.getElementById('fc-store-display');
                if (disp) disp.textContent = id;
                if (!skipReload && _fcStoresLoaded) runAllForecasts();
            }

            let _fcResults = [];
            let _fcFiltered = [];


            function forecastInit() {
                if (cur_page !== 'forecast') return;
                // Load the real store list first, THEN run forecasts for whichever store
                // ends up selected (loadStoreDropdown sets fc-store-id but doesn't
                // auto-run, to avoid a double fetch on page load).
                loadStoreDropdown().then(runAllForecasts);
            }

            function setFcPeriod(period) {
                _fcPeriod = period;
                ['daily', 'weekly', 'monthly'].forEach(p => {
                    const btn = document.getElementById('fc-tab-' + p);
                    if (btn) btn.className = p === period ? 'btn btn-primary' : 'btn btn-secondary';
                });
                const lbl = document.getElementById('fc-table-period-label');
                if (lbl) lbl.textContent = '(' + period.charAt(0).toUpperCase() + period.slice(1) + ')';
                const periodLbl = document.getElementById('fc-period-label');
                if (periodLbl) periodLbl.textContent = period.charAt(0).toUpperCase() + period.slice(1);
                // Re-render existing results with new period if already loaded
                if (_fcResults.length) renderFcTable(_fcResults);
                else runAllForecasts();
            }

            async function runAllForecasts() {
                const btn = document.getElementById('fc-run-btn');
                const wrap = document.getElementById('fc-table-wrap');
                const storeId = document.getElementById('fc-store-id')?.value.trim() || 'BAR-01';
                if (btn) {
                    btn.disabled = true;
                    btn.textContent = 'Forecasting…';
                }
                if (wrap) wrap.innerHTML = '<div class="fc-loading">Loading forecast… (cached results load instantly; a cold API falls back to your sales history in a few seconds)</div>';

                const r = await apiGet('get_all_forecasts', {
                    period: _fcPeriod,
                    store_id: storeId
                });

                if (btn) {
                    btn.disabled = false;
                    btn.textContent = 'Run Forecast';
                }

                if (!r?.success) {
                    if (wrap) wrap.innerHTML = '<div class="empty-state"><div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></div><div class="empty-text">' + (r?.error || 'Could not reach forecast API. Check your internet connection.') + '</div></div>';
                    return;
                }

                _fcResults = r.data.forecasts || [];
                _fcFiltered = [..._fcResults];

                // Show a friendly banner if we're running on the local offline fallback
                const existingBanner = document.getElementById('fc-offline-banner');
                if (existingBanner) existingBanner.remove();
                if (r.data.source === 'local' && wrap) {
                    const banner = document.createElement('div');
                    banner.id = 'fc-offline-banner';
                    banner.style.cssText = 'background:rgba(244,160,36,.12);border:1.5px solid rgba(244,160,36,.4);border-radius:10px;padding:10px 14px;margin-bottom:12px;font-size:.83rem;color:#7a5500;';
                    banner.innerHTML = '<strong>Offline mode:</strong> ' + (r.data.message || 'ML API unreachable — showing estimates from your own sales history.');
                    wrap.parentElement?.insertBefore(banner, wrap);
                }

                // Update summary cards
                const totalPred = _fcResults.reduce((s, f) => s + (f.predicted_qty || 0), 0);
                const totalRestock = _fcResults.reduce((s, f) => s + (f.restock_suggest || 0), 0);
                const totalSales = r.data.total_predicted_sales || 0;
                document.getElementById('fc-count').textContent = _fcResults.length;
                document.getElementById('fc-total-pred').textContent = totalPred + ' units';
                document.getElementById('fc-total-restock').textContent = totalRestock + ' units';
                const lbl = document.getElementById('fc-period-label');
                if (lbl) lbl.textContent = _fcPeriod.charAt(0).toUpperCase() + _fcPeriod.slice(1);
                const summary = document.getElementById('fc-summary');
                if (summary) summary.style.display = 'grid';

                // Show ML sales forecast mini-chart if data available
                const mlRaw = r.data.ml_forecast_raw || [];
                if (mlRaw.length) renderFcSalesChart(mlRaw, r.data.store_id || 'BAR-01', totalSales, !!r.data.no_period_transactions);

                renderFcTable(_fcResults);
                renderRestockPanel(_fcResults);
            }

            function renderFcSalesChart(forecast, storeId, totalSales, noPeriodTx) {
                let chartEl = document.getElementById('fc-ml-chart');
                if (!chartEl) {
                    const card = document.createElement('div');
                    card.className = 'card';
                    card.style.cssText = 'margin-bottom:20px;';
                    card.innerHTML = '<div class="card-title">ML Sales Forecast — Store: <span id="fc-chart-store"></span></div>' +
                        '<div style="font-size:.82rem;color:var(--text2);margin-bottom:10px;">Predicted revenue from <strong>pos-ml-api-johv.onrender.com</strong></div>' +
                        '<div id="fc-ml-zero-note" style="display:none;font-size:.8rem;color:var(--text3);background:var(--surface2);border-radius:8px;padding:8px 12px;margin-bottom:10px;"></div>' +
                        '<div id="fc-ml-chart" style="overflow-x:auto;"></div>' +
                        '<div style="margin-top:8px;font-size:.82rem;color:var(--text3);">Total predicted: <strong id="fc-total-sales-val" style="color:var(--green);"></strong></div>';
                    const tbl = document.getElementById('fc-table-wrap')?.closest('.card');
                    if (tbl) tbl.parentNode.insertBefore(card, tbl);
                    chartEl = document.getElementById('fc-ml-chart');
                }
                document.getElementById('fc-chart-store').textContent = storeId;
                document.getElementById('fc-total-sales-val').textContent = '₱' + parseFloat(totalSales).toLocaleString('en-PH', {
                    minimumFractionDigits: 2
                });

                // No sales logged yet for the period currently being viewed (Daily/Weekly/
                // Monthly) — the chart shows a flat zero line instead of the ML model's
                // number, since that model has no idea whether THIS store made any sales
                // in that window. Per-product restock suggestions below are unaffected.
                const noteEl = document.getElementById('fc-ml-zero-note');
                if (noteEl) {
                    if (noPeriodTx) {
                        noteEl.style.display = 'block';
                        noteEl.textContent = 'No transactions logged yet for this period — showing ₱0 instead of a forecast until there\'s real sales data to predict from.';
                    } else {
                        noteEl.style.display = 'none';
                    }
                }

                chartEl.innerHTML = buildLineChartSVG(
                    forecast.map(d => ({
                        x: (d.date || '').slice(5),
                        y: parseFloat(d.predicted_sales) || 0,
                        full: d.date || ''
                    }))
                );
            }

            // Builds a responsive SVG line chart: smooth-ish polyline, gradient fill
            // under the curve, dots at each point, and a native <title> tooltip on
            // hover (no extra JS libraries needed). Replaces the old flex/div bar chart.
            function buildLineChartSVG(points, opts = {}) {
                if (!points.length) return '<div class="empty-state" style="padding:20px;"><div class="empty-text">No forecast data yet.</div></div>';

                const W = Math.max(320, points.length * 56); // width grows with point count, scrolls on small screens
                const H = opts.height || 160;
                const padL = 44,
                    padR = 14,
                    padT = 16,
                    padB = 26;
                const plotW = W - padL - padR;
                const plotH = H - padT - padB;

                const vals = points.map(p => p.y);
                const maxVal = Math.max(...vals, 0);
                const minVal = Math.min(...vals, 0);
                const range = (maxVal - minVal) || 1;

                const xAt = i => padL + (points.length === 1 ? plotW / 2 : (i / (points.length - 1)) * plotW);
                const yAt = v => padT + plotH - ((v - minVal) / range) * plotH;

                const coords = points.map((p, i) => [xAt(i), yAt(p.y)]);
                const linePath = coords.map((c, i) => (i === 0 ? 'M' : 'L') + c[0].toFixed(1) + ',' + c[1].toFixed(1)).join(' ');
                const areaPath = linePath +
                    ' L' + coords[coords.length - 1][0].toFixed(1) + ',' + (padT + plotH) +
                    ' L' + coords[0][0].toFixed(1) + ',' + (padT + plotH) + ' Z';

                // Light horizontal gridlines (0%, 50%, 100% of range)
                const gridLines = [0, 0.5, 1].map(t => {
                    const y = padT + plotH * t;
                    const label = (maxVal - range * t);
                    const labelStr = label >= 1000 ? (label / 1000).toFixed(1) + 'k' : label.toFixed(0);
                    return '<line x1="' + padL + '" y1="' + y.toFixed(1) + '" x2="' + (W - padR) + '" y2="' + y.toFixed(1) + '" stroke="var(--border)" stroke-width="1" stroke-dasharray="3,3"/>' +
                        '<text x="' + (padL - 8) + '" y="' + (y + 3).toFixed(1) + '" font-size="9" fill="var(--text3)" text-anchor="end">₱' + labelStr + '</text>';
                }).join('');

                const dotsAndLabels = points.map((p, i) => {
                    const [x, y] = coords[i];
                    const val = p.y >= 1000 ? (p.y / 1000).toFixed(1) + 'k' : p.y.toFixed(0);
                    return '<circle cx="' + x.toFixed(1) + '" cy="' + y.toFixed(1) + '" r="3.5" fill="var(--accent)" stroke="#fff" stroke-width="1.5">' +
                        '<title>' + (p.full || p.x) + ': ₱' + p.y.toFixed(2) + '</title>' +
                        '</circle>' +
                        '<text x="' + x.toFixed(1) + '" y="' + (y - 9).toFixed(1) + '" font-size="9" font-weight="700" fill="var(--text2)" text-anchor="middle">₱' + val + '</text>' +
                        '<text x="' + x.toFixed(1) + '" y="' + (H - 8) + '" font-size="9" fill="var(--text3)" text-anchor="middle">' + p.x + '</text>';
                }).join('');

                return '<svg viewBox="0 0 ' + W + ' ' + H + '" width="' + W + '" height="' + H + '" style="min-width:' + W + 'px;display:block;">' +
                    '<defs><linearGradient id="fcLineFill" x1="0" y1="0" x2="0" y2="1">' +
                    '<stop offset="0%" stop-color="var(--accent)" stop-opacity="0.28"/>' +
                    '<stop offset="100%" stop-color="var(--accent)" stop-opacity="0"/>' +
                    '</linearGradient></defs>' +
                    gridLines +
                    '<path d="' + areaPath + '" fill="url(#fcLineFill)" stroke="none"/>' +
                    '<path d="' + linePath + '" fill="none" stroke="var(--accent)" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"/>' +
                    dotsAndLabels +
                    '</svg>';
            }


            function renderFcTable(rows) {
                const wrap = document.getElementById('fc-table-wrap');
                if (!wrap) return;
                if (!rows.length) {
                    wrap.innerHTML = '<div class="empty-state"><div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg></div><div class="empty-text">No products with sales history found. Add products and make some sales first.</div></div>';
                    return;
                }

                const periodLabel = _fcPeriod.charAt(0).toUpperCase() + _fcPeriod.slice(1);
                const tbl = document.createElement('table');
                tbl.innerHTML =
                    '<thead><tr>' +
                    '<th>Product</th>' +
                    '<th>Category</th>' +
                    '<th>Price</th>' +
                    '<th>Store Stock</th>' +
                    '<th>Predicted (' + periodLabel + ')</th>' +
                    '<th>Restock Suggest</th>' +
                    '<th>Status</th>' +
                    '</tr></thead>';

                const tbody = document.createElement('tbody');
                rows.forEach(f => {
                    const storeQ = f.store_quantity || 0;
                    const pred = f.predicted_qty || 0;
                    const restock = f.restock_suggest || 0;

                    let pillClass, pillLabel;
                    if (storeQ >= pred) {
                        pillClass = 'fc-pill-ok';
                        pillLabel = 'Sufficient';
                    } else if (storeQ >= pred * 0.5) {
                        pillClass = 'fc-pill-warn';
                        pillLabel = 'Low';
                    } else {
                        pillClass = 'fc-pill-danger';
                        pillLabel = 'Restock Now';
                    }

                    const tr = document.createElement('tr');
                    tr.innerHTML =
                        '<td style="font-weight:600;">' + f.name + '</td>' +
                        '<td style="color:var(--text3);font-size:.8rem;">' + (f.category || '—') + '</td>' +
                        '<td>' + CUR + parseFloat(f.price || 0).toFixed(2) + '</td>' +
                        '<td style="font-weight:600;">' + storeQ + '</td>' +
                        '<td style="font-weight:700;color:var(--primary);">' + pred + ' units</td>' +
                        '<td style="font-weight:700;color:' + (restock > 0 ? 'var(--danger)' : 'var(--green)') + ';">' + restock + ' units</td>' +
                        '<td><span class="fc-pill ' + pillClass + '">' + pillLabel + '</span></td>';
                    tbody.appendChild(tr);
                });

                tbl.appendChild(tbody);
                wrap.innerHTML = '';
                wrap.appendChild(tbl);
            }

            function filterFcTable() {
                const q = (document.getElementById('fc-search')?.value || '').toLowerCase();
                _fcFiltered = q ? _fcResults.filter(f => f.name.toLowerCase().includes(q) || (f.category || '').toLowerCase().includes(q)) : [..._fcResults];
                renderFcTable(_fcFiltered);
            }

            function renderRestockPanel(rows) {
                const panel = document.getElementById('fc-restock-panel');
                const list = document.getElementById('fc-restock-list');
                if (!panel || !list) return;

                const needRestock = rows.filter(f => (f.restock_suggest || 0) > 0)
                    .sort((a, b) => b.restock_suggest - a.restock_suggest);

                if (!needRestock.length) {
                    panel.style.display = 'none';
                    return;
                }

                panel.style.display = 'block';
                list.innerHTML = needRestock.map(f =>
                    '<div class="fc-restock-item">' +
                    '<div>' +
                    '<div style="font-weight:700;">' + f.name + '</div>' +
                    '<div style="font-size:.78rem;color:var(--text3);">' + (f.category || '') + ' · Store stock: ' + (f.store_quantity || 0) + ' · Predicted: ' + f.predicted_qty + '</div>' +
                    '</div>' +
                    '<div style="text-align:right;">' +
                    '<div style="font-size:1.2rem;font-weight:800;color:var(--danger);">+' + f.restock_suggest + ' units</div>' +
                    '<div style="font-size:.73rem;color:var(--text3);">recommended restock</div>' +
                    '</div>' +
                    '<button type="button" class="btn btn-primary btn-sm" onclick="openTransferModalFor(' + f.id + ')">Transfer to Store</button>' +
                    '</div>'
                ).join('');
            }

            // ── AUTOCOMPLETE: Quick Single Forecast (Product Name / Category) &
            // Product Combo Recommendations (Cart Items) ──
            // All three reuse the same lightweight product/category cache — loaded
            // once on first use per page visit, not on every keystroke — and the
            // same .cat-dropdown panel styling already used for the Add Product
            // category picker.
            let _fcProductsCache = null; // [{name, category_name, price}, ...]
            let _fcCategoriesCache = null; // [{id, name}, ...]

            async function ensureFcProductsLoaded() {
                if (_fcProductsCache) return _fcProductsCache;
                const r = await apiGetProducts();
                _fcProductsCache = (r?.success && Array.isArray(r.data)) ?
                    r.data.map(p => ({
                        name: p.name,
                        category_name: p.category_name || '',
                        price: p.price ?? ''
                    })) : [];
                return _fcProductsCache;
            }

            async function ensureFcCategoriesLoaded() {
                if (_fcCategoriesCache) return _fcCategoriesCache;
                const r = await apiGet('get_categories');
                _fcCategoriesCache = (r?.success && Array.isArray(r.data)) ? r.data : [];
                return _fcCategoriesCache;
            }

            // Product Name field — selecting a suggestion also fills in that
            // product's own Category and Price, since those two are what the
            // forecast model actually uses alongside the name.
            async function onFcProductInput() {
                const panel = document.getElementById('fc-product-dropdown');
                const typed = (document.getElementById('fc-product')?.value || '').trim().toLowerCase();
                const products = await ensureFcProductsLoaded();
                const matches = rankAutocompleteMatches(products, typed, p => p.name).slice(0, 20);
                if (!panel) return;
                panel.innerHTML = matches.length ?
                    matches.map(p =>
                        '<div class="cat-dropdown-item" onmousedown="event.preventDefault();selectFcProduct(' +
                        jsAttr(p.name) + ',' + jsAttr(p.category_name) + ',' + jsAttr(p.price) + ')">' +
                        escapeHtml(p.name) +
                        (p.category_name ? '<span style="color:var(--text3);font-size:.78rem;"> — ' + escapeHtml(p.category_name) + '</span>' : '') +
                        '</div>'
                    ).join('') :
                    '<div class="cat-dropdown-empty">No matching products yet</div>';
                panel.classList.add('open');
            }

            function selectFcProduct(name, categoryName, price) {
                document.getElementById('fc-product').value = name;
                if (categoryName) document.getElementById('fc-category').value = categoryName;
                if (price !== '' && price !== null && price !== undefined) document.getElementById('fc-price').value = price;
                document.getElementById('fc-product-dropdown')?.classList.remove('open');
            }

            // Category field — suggests from your actual category list.
            async function onFcCategoryInput() {
                const panel = document.getElementById('fc-category-dropdown');
                const typed = (document.getElementById('fc-category')?.value || '').trim().toLowerCase();
                const cats = await ensureFcCategoriesLoaded();
                const matches = rankAutocompleteMatches(cats, typed, c => c.name).slice(0, 20);
                if (!panel) return;
                panel.innerHTML = matches.length ?
                    matches.map(c =>
                        '<div class="cat-dropdown-item" onmousedown="event.preventDefault();selectFcCategory(' + jsAttr(c.name) + ')">' + escapeHtml(c.name) + '</div>'
                    ).join('') :
                    '<div class="cat-dropdown-empty">No matching categories yet</div>';
                panel.classList.add('open');
            }

            function selectFcCategory(name) {
                document.getElementById('fc-category').value = name;
                document.getElementById('fc-category-dropdown')?.classList.remove('open');
            }

            // Cart Items field — comma-separated, so suggestions filter on whatever
            // is typed after the LAST comma, and picking one just completes that
            // one item (leaving everything typed before it untouched) and leaves a
            // ", " ready for the next item.
            async function onComboCartInput() {
                const panel = document.getElementById('combo-cart-dropdown');
                const full = document.getElementById('combo-cart')?.value || '';
                const parts = full.split(',');
                const current = parts[parts.length - 1].trim().toLowerCase();
                const products = await ensureFcProductsLoaded();
                const matches = rankAutocompleteMatches(products, current, p => p.name).slice(0, 20);
                if (!panel) return;
                panel.innerHTML = matches.length ?
                    matches.map(p =>
                        '<div class="cat-dropdown-item" onmousedown="event.preventDefault();selectComboCartItem(' + jsAttr(p.name) + ')">' + escapeHtml(p.name) + '</div>'
                    ).join('') :
                    '<div class="cat-dropdown-empty">No matching products yet</div>';
                panel.classList.add('open');
            }

            function selectComboCartItem(name) {
                const input = document.getElementById('combo-cart');
                const cleanParts = (input.value || '').split(',').map(s => s.trim()).filter(Boolean);
                if (cleanParts.length === 0) {
                    cleanParts.push(name); // first item typed
                } else {
                    cleanParts[cleanParts.length - 1] = name; // completes whatever was being typed
                }
                input.value = cleanParts.join(', ') + ', ';
                input.focus();
                document.getElementById('combo-cart-dropdown')?.classList.remove('open');
            }

            // Close any of the three new dropdowns on an outside click.
            document.addEventListener('click', e => {
                [
                    ['fc-product-dropdown', 'fc-product'],
                    ['fc-category-dropdown', 'fc-category'],
                    ['combo-cart-dropdown', 'combo-cart']
                ].forEach(([panelId, inputId]) => {
                    const panel = document.getElementById(panelId);
                    const input = document.getElementById(inputId);
                    if (panel && panel.classList.contains('open') && e.target !== input && !panel.contains(e.target)) {
                        panel.classList.remove('open');
                    }
                });
            });

            // ── KEYBOARD NAVIGATION for autocomplete dropdowns ──
            // Every ".cat-dropdown" panel (Product Name, Category, Cart Items on the
            // Forecast page, and the Category picker in Add/Edit Product) is built the
            // same way: a list of ".cat-dropdown-item" rows, each wired only to
            // onmousedown so a click selects it. That meant the panel was completely
            // unusable from a keyboard — arrow keys did nothing (the browser just
            // moved the text cursor), Enter did nothing (nothing was "selected"), and
            // a long list couldn't be reached without a mouse. This one handler, wired
            // via onkeydown on each input, fixes all of them at once:
            //   ↓ / ↑   moves a highlighted row (wrapping at the ends) and scrolls it
            //           into view, so a tall list never gets stuck off-screen.
            //   Enter   "clicks" the highlighted row — dispatching the same mousedown
            //           event the row's own onmousedown handler already listens for,
            //           so it reuses each dropdown's existing select function exactly
            //           as if the person had clicked it, instead of duplicating that
            //           logic here per-dropdown. If nothing is highlighted yet, Enter
            //           is left alone (e.g. so Add Product's Save button still works).
            //   Escape  closes the panel without selecting anything.
            // Highlighting reuses the .cat-dropdown-item.active CSS rule that already
            // existed (same look as :hover) but was never actually toggled by any code.
            function dropdownKeyNav(e, panelId) {
                const panel = document.getElementById(panelId);
                if (!panel || !panel.classList.contains('open')) return;
                const items = Array.from(panel.querySelectorAll('.cat-dropdown-item'));
                if (!items.length) return;
                const curIdx = items.findIndex(i => i.classList.contains('active'));
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    setDropdownActiveItem(items, curIdx < 0 ? 0 : (curIdx + 1) % items.length);
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    setDropdownActiveItem(items, curIdx < 0 ? items.length - 1 : (curIdx - 1 + items.length) % items.length);
                } else if (e.key === 'Enter') {
                    if (curIdx < 0) return; // nothing highlighted — don't hijack Enter from anything else on the page
                    e.preventDefault();
                    items[curIdx].dispatchEvent(new MouseEvent('mousedown', {
                        bubbles: true,
                        cancelable: true
                    }));
                } else if (e.key === 'Escape') {
                    panel.classList.remove('open');
                }
            }

            function setDropdownActiveItem(items, idx) {
                items.forEach(i => i.classList.remove('active'));
                const el = items[idx];
                el.classList.add('active');
                el.scrollIntoView({
                    block: 'nearest'
                });
            }

            async function runSingleForecast() {
                const product = document.getElementById('fc-product')?.value.trim();
                const category = document.getElementById('fc-category')?.value.trim() || '';
                const price = parseFloat(document.getElementById('fc-price')?.value) || 0;
                const storeId = document.getElementById('fc-store-id')?.value.trim() || 'BAR-01';
                if (!product) {
                    toast('Enter a product name', 'warning');
                    return;
                }

                const btn = document.getElementById('fc-single-btn');
                setLoading(btn, true);
                document.getElementById('fc-single-result').style.display = 'none';

                // ONE call now covers daily/weekly/monthly (was 3 separate slow external
                // API calls before) — much faster, especially on a cold external API.
                const r = await apiPost('get_forecast_all_periods', {
                    store_id: storeId,
                    product,
                    category,
                    price
                });

                setLoading(btn, false);

                if (!r?.success) {
                    toast(r?.error || 'Forecast API error — check connection', 'error');
                    return;
                }

                const {
                    daily,
                    weekly,
                    monthly
                } = r.data;

                // Populate result cards
                const set = (id, val) => {
                    const el = document.getElementById(id);
                    if (el) el.textContent = val;
                };
                set('fc-r-daily-pred', (daily.predicted_qty || 0) + ' units');
                set('fc-r-daily-restock', daily.restock_suggest || 0);
                set('fc-r-weekly-pred', (weekly.predicted_qty || 0) + ' units');
                set('fc-r-weekly-restock', weekly.restock_suggest || 0);
                set('fc-r-monthly-pred', (monthly.predicted_qty || 0) + ' units');
                set('fc-r-monthly-restock', monthly.restock_suggest || 0);

                if (r.data.message) toast(''+ r.data.message, 'warning');
                document.getElementById('fc-single-result').style.display = 'block';
            }

            function analyticsInit() {
                if (cur_page !== 'analytics') return;
                apiGet('get_settings').then(s => {
                    CUR = s?.data?.currency || '₱';
                });
                Promise.all([
                    apiGet('get_stats'),
                    apiGet('get_top_products', {
                        limit: 10
                    })
                ]).then(([stats, top]) => {
                    if (stats?.success) {
                        const d = stats.data;
                        document.getElementById('a-rev').textContent = CUR + parseFloat(d.total_revenue).toFixed(2);
                        document.getElementById('a-orders').textContent = d.total_tx;
                        document.getElementById('a-avg').textContent = d.total_tx ? CUR + (d.total_revenue / d.total_tx).toFixed(2) : CUR + '0.00';
                    }
                    if (top?.success && top.data.length) document.getElementById('a-best').textContent = top.data[0].name;

                    // Load basket analysis in background
                    if (document.getElementById('mba-result')) loadBasketAnalysis();

                    // AI Insight
                    if (top?.success && stats?.success) {
                        const d = stats.data;
                        const t = top.data;
                        let msg = '';
                        if (d.total_tx < 3) {
                            msg = 'Make at least 3 sales to get AI-powered insights and restock recommendations.';
                        } else {
                            const topNames = t.slice(0, 3).map(p => p.name).join(', ');
                            if (catStats?.success && catStats.data.length) {
                                msg += '"' + catStats.data[0].category + '" is your top category — consider expanding it. ';
                            }
                            msg += 'Top sellers: ' + topNames + '. ';
                            if (d.low_stock > 0) msg += d.low_stock + ' product(s) are low on stock — reorder soon. ';
                            if (d.out_of_stock > 0) msg += d.out_of_stock + ' product(s) are out of stock. ';
                            msg += 'Avg order value is ' + CUR + (d.total_tx ? (d.total_revenue / d.total_tx).toFixed(2) : '0.00') + '. Maintain 2× stock for top sellers to avoid stockouts. View the Forecast page for AI-powered demand predictions and restock recommendations.';
                        }
                        const insightEl = document.getElementById('ai-insight');
                        if (insightEl) insightEl.textContent = msg;
                    }
                });

                // If the person tapped the Combo highlight card on the dashboard,
                // jump straight to the combo section here on Analytics and load it.
                if (localStorage.getItem('_gotoCombo') === '1' || location.hash === '#combo') {
                    localStorage.removeItem('_gotoCombo');
                    setTimeout(() => {
                        document.getElementById('combo')?.scrollIntoView({
                            behavior: 'smooth',
                            block: 'start'
                        });
                        loadCombos();
                    }, 350);
                }
            }

            // ════════════════════════════════
            // SHOP LOGO — upload/remove/preview
            // ════════════════════════════════
            function renderShopLogoPreview(url) {
                const img = document.getElementById('shop-logo-preview');
                const placeholder = document.getElementById('shop-logo-placeholder');
                const removeBtn = document.getElementById('shop-logo-remove-btn');
                if (!img) return;
                if (url) {
                    // BUGFIX: this used to call the nonexistent Date.CURRENT_TIMESTAMP
                    // (evaluates to undefined) — this cache-buster never actually
                    // varied, so a freshly-replaced logo could keep showing the
                    // browser's cached old one. Date.now() is the real API.
                    img.src = url + (url.includes('?') ? '&' : '?') + 'v=' + Date.now();
                    img.style.display = '';
                    // Same "DB says there's a file, but it's actually missing on disk"
                    // case as product photos — fall back to the placeholder instead of
                    // a broken-image icon.
                    img.onerror = function() {
                        this.style.display = 'none';
                        this.onerror = null;
                        if (placeholder) placeholder.style.display = '';
                        if (removeBtn) removeBtn.style.display = 'none';
                    };
                    if (placeholder) placeholder.style.display = 'none';
                    if (removeBtn) removeBtn.style.display = '';
                } else {
                    img.style.display = 'none';
                    if (placeholder) placeholder.style.display = '';
                    if (removeBtn) removeBtn.style.display = 'none';
                }
            }

            function onShopLogoFileChosen(inputEl) {
                const file = inputEl.files?.[0];
                if (!file) return;
                if (file.size > 5 * 1024 * 1024) {
                    toast('That image is over 5MB — please choose a smaller file', 'warning');
                    inputEl.value = '';
                    return;
                }
                const reader = new FileReader();
                reader.onload = () => {
                    const img = new Image();
                    img.onload = () => openLogoCropModal(img);
                    img.onerror = () => toast('Could not read that image file', 'error');
                    img.src = reader.result;
                };
                reader.readAsDataURL(file);
                // Reset immediately (rather than after upload) so re-choosing the same
                // file a second time — e.g. after Cancel — still fires onchange.
                inputEl.value = '';
            }

            // ── LOGO CROPPER — plain <canvas>, drag to pan + slider to zoom ──
            const CROP_FRAME = 280; // on-screen crop viewport, in CSS px (canvas is 1:1 with this)
            const CROP_OUTPUT = 512; // exported logo resolution
            let cropImg = null,
                cropScale = 1,
                cropMinScale = 1,
                cropOffsetX = 0,
                cropOffsetY = 0;
            let cropDragging = false,
                cropDragStartX = 0,
                cropDragStartY = 0,
                cropStartOffsetX = 0,
                cropStartOffsetY = 0;
            let cropShape = 'square'; // 'square' or 'circle' — circle exports with transparent corners

            function openLogoCropModal(img) {
                cropImg = img;
                // "cover" scale — the smallest scale at which the image still fills the
                // whole square frame with no empty edges, used as the zoomed-out limit.
                cropMinScale = Math.max(CROP_FRAME / img.width, CROP_FRAME / img.height);
                cropScale = cropMinScale;
                cropOffsetX = (CROP_FRAME - img.width * cropScale) / 2;
                cropOffsetY = (CROP_FRAME - img.height * cropScale) / 2;
                const slider = document.getElementById('crop-zoom-slider');
                if (slider) slider.value = '1';
                setCropShape('square');
                drawCropCanvas();
                setupCropDragHandlers();
                openModal('crop-logo-modal');
            }

            // Square keeps every corner (best for logos that are already a rectangular
            // lockup); Circle masks the frame + export to a circle — best for badge/coin
            // style artwork (like a round FIFA-style emblem) that otherwise gets stuck
            // with mismatched corner background when force-fit into a square.
            function setCropShape(shape) {
                cropShape = shape;
                const frame = document.getElementById('crop-frame-wrap');
                if (frame) frame.style.borderRadius = shape === 'circle' ? '50%' : '14px';
                const sqBtn = document.getElementById('crop-shape-square');
                const circBtn = document.getElementById('crop-shape-circle');
                if (sqBtn) sqBtn.className = 'btn btn-sm ' + (shape === 'square' ? 'btn-primary' : 'btn-secondary');
                if (circBtn) circBtn.className = 'btn btn-sm ' + (shape === 'circle' ? 'btn-primary' : 'btn-secondary');
            }

            function drawCropCanvas() {
                const canvas = document.getElementById('crop-canvas');
                if (!canvas || !cropImg) return;
                const ctx = canvas.getContext('2d');
                ctx.clearRect(0, 0, CROP_FRAME, CROP_FRAME);
                ctx.drawImage(cropImg, cropOffsetX, cropOffsetY, cropImg.width * cropScale, cropImg.height * cropScale);
            }

            // Keeps the image always fully covering the square frame — no gaps at the edges.
            function clampCropOffset() {
                const dw = cropImg.width * cropScale,
                    dh = cropImg.height * cropScale;
                cropOffsetX = Math.min(0, Math.max(CROP_FRAME - dw, cropOffsetX));
                cropOffsetY = Math.min(0, Math.max(CROP_FRAME - dh, cropOffsetY));
            }

            function onCropZoomChange() {
                if (!cropImg) return;
                const slider = document.getElementById('crop-zoom-slider');
                const zoomMult = parseFloat(slider?.value || '1');
                const newScale = cropMinScale * zoomMult;
                // Zoom around the center of the frame rather than the image's corner, so
                // the subject the user has already centered doesn't drift while zooming.
                const cx = CROP_FRAME / 2,
                    cy = CROP_FRAME / 2;
                const imgX = (cx - cropOffsetX) / cropScale;
                const imgY = (cy - cropOffsetY) / cropScale;
                cropScale = newScale;
                cropOffsetX = cx - imgX * cropScale;
                cropOffsetY = cy - imgY * cropScale;
                clampCropOffset();
                drawCropCanvas();
            }

            function setupCropDragHandlers() {
                const canvas = document.getElementById('crop-canvas');
                if (!canvas || canvas._cropHandlersBound) return;
                canvas._cropHandlersBound = true;
                canvas.addEventListener('pointerdown', (e) => {
                    cropDragging = true;
                    cropDragStartX = e.clientX;
                    cropDragStartY = e.clientY;
                    cropStartOffsetX = cropOffsetX;
                    cropStartOffsetY = cropOffsetY;
                    canvas.setPointerCapture(e.pointerId);
                    canvas.style.cursor = 'grabbing';
                });
                canvas.addEventListener('pointermove', (e) => {
                    if (!cropDragging) return;
                    cropOffsetX = cropStartOffsetX + (e.clientX - cropDragStartX);
                    cropOffsetY = cropStartOffsetY + (e.clientY - cropDragStartY);
                    clampCropOffset();
                    drawCropCanvas();
                });
                const endDrag = () => {
                    cropDragging = false;
                    canvas.style.cursor = 'grab';
                };
                canvas.addEventListener('pointerup', endDrag);
                canvas.addEventListener('pointercancel', endDrag);
                canvas.addEventListener('pointerleave', endDrag);
            }

            function cancelLogoCrop() {
                closeModal('crop-logo-modal');
                cropImg = null;
            }

            function applyLogoCrop() {
                if (!cropImg) return;
                const out = document.createElement('canvas');
                out.width = CROP_OUTPUT;
                out.height = CROP_OUTPUT;
                const ctx = out.getContext('2d');
                const factor = CROP_OUTPUT / CROP_FRAME; // scale the same crop math up to export resolution
                if (cropShape === 'circle') {
                    // Clip to a circle before drawing so the corners come out transparent
                    // (PNG) instead of getting a square background around round artwork.
                    ctx.save();
                    ctx.beginPath();
                    ctx.arc(CROP_OUTPUT / 2, CROP_OUTPUT / 2, CROP_OUTPUT / 2, 0, Math.PI * 2);
                    ctx.closePath();
                    ctx.clip();
                }
                ctx.drawImage(
                    cropImg,
                    cropOffsetX * factor, cropOffsetY * factor,
                    cropImg.width * cropScale * factor, cropImg.height * cropScale * factor
                );
                if (cropShape === 'circle') ctx.restore();
                const dataUrl = out.toDataURL('image/png');
                closeModal('crop-logo-modal');
                apiPost('upload_shop_logo', {
                    image: dataUrl
                }).then(r => {
                    if (r?.success) {
                        toast('Logo updated', 'success');
                        renderShopLogoPreview(r.data.logo_url);
                    } else {
                        toast(r?.error || 'Could not upload that logo', 'error');
                    }
                });
                cropImg = null;
            }

            function removeShopLogo() {
                apiPost('remove_shop_logo', {}).then(r => {
                    if (r?.success) {
                        toast('Logo removed', 'success');
                        renderShopLogoPreview('');
                    } else toast(r?.error || 'Could not remove the logo', 'error');
                });
            }

            // ════════════════════════════════
            // SETTINGS PAGE
            // ════════════════════════════════
            function settingsInit() {
                if (cur_page !== 'settings') return;
                apiGet('get_settings').then(r => {
                    const s = r?.data || {};
                    const sni = document.getElementById('shop-name-inp');
                    const ci = document.getElementById('currency-inp');
                    const adi = document.getElementById('shop-address-inp');
                    const tni = document.getElementById('shop-tin-inp');
                    const tii = document.getElementById('terminal-id-inp');
                    const vri = document.getElementById('vat-rate-inp');
                    const tri = document.getElementById('tax-rate-inp');
                    if (sni) sni.value = s.shop_name || '';
                    if (ci) ci.value = s.currency || '₱';
                    if (adi) adi.value = s.shop_address || '';
                    if (tni) tni.value = s.shop_tin || '';
                    if (tii) tii.value = s.terminal_id || 'POS-01';
                    if (vri) vri.value = s.vat_rate || 0;
                    if (tri) tri.value = s.tax_rate || 0;
                    // System Theme controls populate from localStorage (this is a
                    // per-browser display preference, not a store-wide setting — see
                    // saveSystemTheme()/resetSystemTheme() below), not from server settings.
                    syncThemeControls();
                    VAT_RATE = Math.max(0, parseFloat(s.vat_rate || 0));
                    TAX_RATE = Math.max(0, parseFloat(s.tax_rate || 0));
                    renderShopLogoPreview(s.shop_logo || '');
                    const dei = document.getElementById('hw-diag-drawer-enabled');
                    const dpi = document.getElementById('hw-diag-drawer-printer');
                    if (dei) dei.checked = !!s.qz_drawer_enabled;
                    if (dpi) dpi.value = s.qz_drawer_printer || '';
                });
                loadUsers();
                loadShiftStatusPanel();
                loadSalesCleanupStatus();
                checkHwDiagLibraryStatus();
                initHwDiagScannerTest();
            }

            // ════════════════════════════════════════════════
            // HARDWARE DIAGNOSTICS — Settings page
            // ════════════════════════════════════════════════
            // Reports whether the barcode-rendering library actually loaded. This is
            // the one check safe to run automatically on page load (unlike a pop-up
            // permission check, it needs no user gesture, so it isn't self-defeating
            // to run it up front).
            async function checkHwDiagLibraryStatus() {
                const el = document.getElementById('hw-diag-lib-status');
                if (!el) return;
                el.textContent = 'Checking…';
                try {
                    await ensureJsBarcodeLoaded();
                    el.textContent = typeof JsBarcode !== 'undefined' ? 'Loaded (on-demand)' : 'Failed to load';
                    el.style.color = typeof JsBarcode !== 'undefined' ? 'var(--green, #2D7A3A)' : 'var(--red, #C0392B)';
                } catch (e) {
                    el.textContent = 'Failed to load';
                    el.style.color = 'var(--red, #C0392B)';
                }
            }

            // Standalone check for a physical USB/handheld scanner (keyboard-wedge
            // type) — deliberately independent of the app-wide HID listener
            // (initGlobalHIDScanner) so this never routes a scan into cart/lookup
            // logic and never gets its own characters silently intercepted by that
            // listener's own scanner-vs-typing heuristics. It just watches raw
            // keydown timing on this one box and reports, in plain language,
            // whether what came in reads like a real scanner (fast, sustained,
            // ends in Enter) or like someone typing it by hand.
            function initHwDiagScannerTest() {
                const box = document.getElementById('hw-diag-scanner-box');
                if (!box || box.dataset.bound) return;
                box.dataset.bound = '1';
                let buf = '',
                    times = [];
                box.addEventListener('focus', () => {
                    box.textContent = 'Ready — scan now…';
                    box.style.color = 'var(--text2)';
                });
                box.addEventListener('keydown', e => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        const resEl = document.getElementById('hw-diag-scanner-result');
                        if (!buf) {
                            if (resEl) resEl.innerHTML = '<span style="color:var(--text3);">No characters captured — click the box again, then scan.</span>';
                            return;
                        }
                        const gaps = times.slice(1).map((t, i) => t - times[i]);
                        const avgGap = gaps.length ? (gaps.reduce((a, b) => a + b, 0) / gaps.length) : 0;
                        const looksLikeScanner = buf.length >= 3 && avgGap > 0 && avgGap < 50;
                        if (resEl) {
                            resEl.innerHTML = looksLikeScanner ?
                                '<span style="color:var(--green,#2D7A3A);font-weight:700;">Reading correctly</span> — captured "' + escapeHtml(buf) + '" (' + buf.length + ' chars, ~' + avgGap.toFixed(1) + 'ms/char). Fast enough to be recognized as a scanner everywhere in the app.' :
                                '<span style="color:var(--red,#C0392B);font-weight:700;">Captured "' + escapeHtml(buf) + '"</span> (' + buf.length + ' chars' + (avgGap ? ', ~' + avgGap.toFixed(1) + 'ms/char' : '') + ') — that\'s slower/shorter than a real scanner burst. If this WAS a physical scan, check the cable/USB port, or try a different USB port; if you typed it, that\'s expected.';
                        }
                        buf = '';
                        times = [];
                        box.textContent = 'Click here, then scan a barcode…';
                        box.style.color = 'var(--text3)';
                        return;
                    }
                    if (e.key.length === 1) {
                        e.preventDefault(); // keep the box itself blank; result line shows what was captured
                        buf += e.key;
                        times.push(Date.now());
                        box.textContent = '•'.repeat(buf.length);
                    }
                });
            }

            function hwDiagResult(msg, ok) {
                const el = document.getElementById('hw-diag-result');
                if (!el) return;
                el.innerHTML = (ok ? '✓ ' : '✗ ') + msg;
                el.style.color = ok ? 'var(--green, #2D7A3A)' : 'var(--red, #C0392B)';
            }

            // Sends a sample receipt through the exact same template/print pipeline
            // used for a real sale (receiptBaseCSS/receiptHeaderHTML/receiptFooterHTML),
            // so a pass here means the real thing will work too — not just that SOME
            // window can print. Also doubles as the pop-up-permission check, since
            // that can only be read accurately from a direct click, not on page load.
            async function testPrintReceipt() {
                // 1. Try Native Thermal Print Agent first (silent ESC/POS print)
                const testPayload = {
                    shop_name: SHOP_NAME || 'RE M STORE',
                    shop_address: SHOP_ADDRESS || '',
                    shop_tin: SHOP_TIN || '',
                    terminal_id: TERMINAL_ID || 'POS-01',
                    cashier: CASHIER_NAME || 'Admin',
                    ref: 'TEST-OR-001',
                    date_time: new Date().toLocaleString(),
                    currency: CUR,
                    items: [
                        { name: 'Sample Item A', qty: 2, price: 25.00 },
                        { name: 'Sample Item B', qty: 1, price: 75.00 }
                    ],
                    item_count: 3,
                    subtotal: 125.00,
                    vat_rate: VAT_RATE || 0,
                    vat: 0.00,
                    tax_rate: TAX_RATE || 0,
                    tax: 0.00,
                    total: 125.00,
                    cash: 150.00,
                    change: 25.00
                };
                const nativeOk = await tryNativePrintAgent(testPayload);
                if (nativeOk) {
                    hwDiagResult('Test receipt printed directly via POS Native Print Agent (port 9100)!', true);
                    toast('Test receipt printed via Native Agent', 'success');
                    return;
                }

                // 2. Fallback to browser print window
                const win = window.open('', '_blank', 'width=380,height=650');
                if (!win) {
                    hwDiagResult('Pop-up blocked — allow pop-ups for this site, then try again.', false);
                    toast('Pop-up blocked — allow pop-ups to test print', 'warning');
                    return;
                }
                const esc = receiptEsc;
                const itemsHtml =
                    '<tr><td>2</td><td>Sample Item A</td><td class="right">' + fmt(25) + '</td><td class="right">' + fmt(50) + '</td></tr>' +
                    '<tr><td>1</td><td>Sample Item B</td><td class="right">' + fmt(75) + '</td><td class="right">' + fmt(75) + '</td></tr>';
                win.document.write(
                    '<!DOCTYPE html><html><head><title>Test Receipt</title><meta charset="utf-8"/><style>' +
                    receiptBaseCSS() +
                    '</style></head><body>' +
                    '<div class="receipt-container">' +
                    receiptHeaderHTML('DIAGNOSTIC TEST PRINT') +
                    '<div class="divider"></div>' +
                    '<table class="items"><colgroup><col class="qty"><col class="desc"><col class="price"><col class="total"></colgroup>' +
                    '<thead><tr><th>Qty</th><th>Item</th><th class="right">Price</th><th class="right">Total</th></tr></thead>' +
                    '<tbody>' + itemsHtml + '</tbody></table>' +
                    '<div class="divider"></div>' +
                    '<div class="total-band"><span>TOTAL</span><span>' + fmt(125) + '</span></div>' +
                    '<div class="divider"></div>' +
                    receiptFooterHTML(['This is a diagnostic test print', 'No sale was recorded — ' + esc(new Date().toLocaleString())]) +
                    '</div>' +
                    receiptPrintScript() +
                    '</body></html>'
                );
                win.document.close();
                hwDiagResult('Test receipt sent to browser print. If nothing came out, check the printer power/cable/paper.', true);
            }

            // Runs a single barcode through the exact JsBarcode → SVG → canvas → PNG
            // pipeline used for real product labels, then prints it. A pass here means
            // generated labels will actually scan, not just that the printer accepted
            // a page.
            async function testPrintBarcodeLabel() {
                try {
                    await ensureJsBarcodeLoaded();
                } catch (e) {}
                if (typeof JsBarcode === 'undefined') {
                    hwDiagResult('Barcode library did not load — check your internet connection and reload the page.', false);
                    toast('Barcode library not loaded', 'error');
                    return;
                }
                const win = window.open('', '_blank');
                if (!win) {
                    hwDiagResult('Pop-up blocked — allow pop-ups for this site, then try again.', false);
                    toast('Pop-up blocked — allow pop-ups to test print', 'warning');
                    return;
                }
                const testCode = 'TEST-' + Date.now().toString().slice(-8);
                const tmpSvg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                tmpSvg.style.cssText = 'position:absolute;left:-9999px;top:-9999px;';
                document.body.appendChild(tmpSvg);
                try {
                    JsBarcode(tmpSvg, testCode, {
                        format: 'CODE128',
                        width: 2,
                        height: 55,
                        displayValue: true,
                        fontSize: 12,
                        margin: 10,
                        background: '#ffffff',
                        lineColor: '#000000'
                    });
                } catch (e) {
                    document.body.removeChild(tmpSvg);
                    win.close();
                    hwDiagResult('Could not generate the test barcode: ' + e.message, false);
                    return;
                }
                svgToCanvasPng(tmpSvg, (png) => {
                    document.body.removeChild(tmpSvg);
                    if (!png) {
                        win.close();
                        hwDiagResult('Barcode rendered but could not be converted to an image for printing.', false);
                        return;
                    }
                    win.document.write(
                        '<!DOCTYPE html><html><head><title>Test Barcode Label</title><meta charset="utf-8"/><style>' +
                        'body{margin:0;padding:24px;font-family:Arial,sans-serif;text-align:center;}' +
                        'img{max-width:100%;height:auto;image-rendering:crisp-edges;}' +
                        'p{font-size:11px;color:#666;margin-top:10px;}' +
                        '</style></head><body>' +
                        '<img src="' + png + '" alt="test barcode"/>' +
                        '<p>Diagnostic test label — scan this with your handheld scanner to confirm it reads back as "' + testCode + '"</p>' +
                        receiptPrintScript() +
                        '</body></html>'
                    );
                    win.document.close();
                    hwDiagResult('Test label sent to print. Scan it afterward to confirm the code reads back correctly.', true);
                });
            }

            // ════════════════════════════════════════════════
            // CASH DRAWER — PHYSICAL TRIGGER
            // ════════════════════════════════════════════════
            // Automatically prioritizes POS Native Print Agent (port 9100) for instant
            // hardware kick via winspool.drv directly to Xprinter XP-58, with fallback to QZ Tray.
            let _qzConnectPromise = null;

            async function qzConnect() {
                await ensureQzLoaded();
                if (typeof qz === 'undefined') throw new Error('QZ Tray script did not load (offline/CDN blocked)');
                if (qz.websocket.isActive()) return;
                // Reuse an in-flight connection attempt instead of racing two at once
                // (e.g. auto-open-after-payment firing while someone also clicks Test).
                if (_qzConnectPromise) return _qzConnectPromise;
                _qzConnectPromise = qz.websocket.connect({
                        retries: 2,
                        delay: 1
                    })
                    .catch(err => {
                        _qzConnectPromise = null;
                        throw err;
                    })
                    .then(res => {
                        _qzConnectPromise = null;
                        return res;
                    });
                return _qzConnectPromise;
            }

            // Universal composite drawer-kick pulse:
            // 1. ESC p 0 25 250 (Pin 2 — standard Epson, Xprinter, Citizen, Munbyn, Bixolon)
            // 2. ESC p 1 25 250 (Pin 5 — alternate pin cash drawers)
            // 3. ASCII 0x07 BEL (Star Micronics receipt printers)
            // Combined, this opens 100% of cash drawers regardless of brand or pin wiring.
            const DRAWER_KICK_ESCPOS = '\x1B\x70\x00\x19\xFA\x1B\x70\x01\x19\xFA\x07';

            // silent=true (used right after a real cash payment) never throws/toasts —
            // a printer being off or agent not running must NEVER block or interrupt
            // an already-completed sale. silent=false (the Settings test button) always
            // reports a clear pass/fail so a manager can actually debug the wiring.
            async function openCashDrawer(silent = false) {
                // 1. Try POS Native Print Agent first (direct hardware pulse to Xprinter XP-58 via winspool.drv)
                try {
                    const kicked = await tryNativeDrawerKick(!silent);
                    if (kicked) {
                        if (!silent) hwDiagResult('Cash drawer kick pulse sent successfully via Native Print Agent.', true);
                        return true;
                    }
                } catch (e) {}

                // 2. Try QZ Tray fallback if configured
                if (QZ_DRAWER_PRINTER) {
                    try {
                        await qzConnect();
                        const config = qz.configs.create(QZ_DRAWER_PRINTER);
                        await qz.print(config, [{
                            type: 'raw',
                            format: 'command',
                            flavor: 'plain',
                            data: DRAWER_KICK_ESCPOS
                        }]);
                        if (!silent) hwDiagResult('Drawer-kick signal sent to "' + QZ_DRAWER_PRINTER + '" via QZ Tray.', true);
                        return true;
                    } catch (err) {
                        const reason = (err && err.message) ? err.message : String(err);
                        if (silent) {
                            console.warn('Cash drawer kick skipped (sale still completed):', reason);
                        } else {
                            hwDiagResult('Could not open the drawer via QZ Tray: ' + reason, false);
                        }
                    }
                } else if (!silent) {
                    hwDiagResult('Could not kick cash drawer: Native Print Agent (port 9100) is not reachable, and no QZ printer is configured.', false);
                }
                return false;
            }

            // Persists the two drawer settings (enabled + printer name) via the
            // existing generic save_settings action — no new endpoint needed.
            function saveDrawerConfig() {
                const enabledEl = document.getElementById('hw-diag-drawer-enabled');
                const printerEl = document.getElementById('hw-diag-drawer-printer');
                const enabled = !!enabledEl?.checked;
                const printer = (printerEl?.value || '').trim();
                apiPost('save_settings', {
                    qz_drawer_enabled: enabled ? '1' : '',
                    qz_drawer_printer: printer
                }).then(r => {
                    if (!r?.success) {
                        toast('Could not save cash drawer settings', 'error');
                        return;
                    }
                    QZ_DRAWER_ENABLED = enabled;
                    QZ_DRAWER_PRINTER = printer;
                    toast('Cash drawer settings saved', 'success');
                });
            }

            // ══════════════════════════════════════════════════
            //  SALES HISTORY RETENTION & CLEANUP (Settings page)
            // ══════════════════════════════════════════════════
            function loadSalesCleanupStatus() {
                const activeEl = document.getElementById('sales-retention-active-count');
                const oldEl = document.getElementById('sales-retention-old-count');
                const archEl = document.getElementById('sales-retention-archived-count');
                const lastEl = document.getElementById('sales-retention-last-run');
                const sel = document.getElementById('sales-retention-select');
                if (!activeEl && !sel) return;

                apiGet('get_sales_cleanup_status').then(r => {
                    if (!r?.success || !r.data) return;
                    const d = r.data;
                    if (sel && d.retention_days !== undefined) {
                        sel.value = String(d.retention_days);
                    }
                    if (activeEl) activeEl.textContent = (d.total_active_transactions || 0).toLocaleString() + ' orders';
                    if (oldEl) {
                        const oc = d.old_transactions_count || 0;
                        oldEl.textContent = oc.toLocaleString() + ' orders';
                        oldEl.style.color = oc > 0 ? 'var(--amber, #E67E22)' : 'var(--text2)';
                    }
                    if (archEl) {
                        const at = d.archived_transactions || 0;
                        const am = d.archived_months_count || 0;
                        archEl.textContent = at.toLocaleString() + ' orders across ' + am + ' months';
                    }
                    if (lastEl) {
                        lastEl.textContent = d.last_cleanup ? new Date(d.last_cleanup).toLocaleString() : 'Never';
                    }
                }).catch(() => {});
            }

            function saveSalesRetentionSetting() {
                const sel = document.getElementById('sales-retention-select');
                if (!sel) return;
                const days = parseInt(sel.value, 10);
                apiPost('save_settings', { sales_retention_days: days }).then(r => {
                    if (r?.success) {
                        toast('Retention setting updated!', 'success');
                        loadSalesCleanupStatus();
                    } else {
                        toast('Failed to save retention setting', 'error');
                    }
                });
            }

            function triggerManualSalesCleanup() {
                const btn = document.getElementById('sales-cleanup-now-btn');
                const msgEl = document.getElementById('sales-cleanup-result-msg');
                const sel = document.getElementById('sales-retention-select');
                const days = sel ? parseInt(sel.value, 10) : 30;

                if (days === 0) {
                    toast('Retention is set to "Keep All". Choose a retention period first.', 'warning');
                    return;
                }

                if (!confirm('Clean all transactions older than ' + days + ' days?\n\nPast earnings and revenue will be preserved in the monthly summary.')) {
                    return;
                }

                if (btn) {
                    btn.disabled = true;
                    btn.textContent = 'Cleaning…';
                }

                apiPost('cleanup_old_sales', { retention_days: days }).then(r => {
                    if (btn) {
                        btn.disabled = false;
                        btn.textContent = 'Clean Old Transactions Now';
                    }
                    if (r?.success) {
                        const delCount = r.data?.deleted_count || 0;
                        const archMonths = r.data?.archived_months || 0;
                        toast('Cleanup complete: ' + delCount + ' old orders cleaned!', 'success');
                        if (msgEl) {
                            msgEl.style.display = 'block';
                            msgEl.style.color = 'var(--green, #2D7A3A)';
                            msgEl.textContent = 'Successfully cleaned ' + delCount.toLocaleString() + ' transactions (' + archMonths + ' months archived).';
                        }
                        loadSalesCleanupStatus();
                    } else {
                        toast(r?.error || 'Cleanup failed', 'error');
                        if (msgEl) {
                            msgEl.style.display = 'block';
                            msgEl.style.color = 'var(--red, #C0392B)';
                            msgEl.textContent = r?.error || 'Cleanup failed';
                        }
                    }
                }).catch(err => {
                    if (btn) {
                        btn.disabled = false;
                        btn.textContent = 'Clean Old Transactions Now';
                    }
                    toast('Cleanup request failed', 'error');
                });
            }


            // ════════════════════════════════════════════════
            // CASH DRAWER — live shift status panel (Settings page)
            // ════════════════════════════════════════════════
            function loadShiftStatusPanel() {
                apiGet('check_cash_float').then(r => {
                    const statusEl = document.getElementById('cf-status');
                    if (!r?.success || !statusEl) return;
                    const d = r.data;
                    if (d.initialized && d.shift) {
                        const s = d.shift;
                        statusEl.innerHTML =
                            '<div style="background:rgba(45,122,58,.1);border:1.5px solid rgba(45,122,58,.3);border-radius:9px;padding:12px 14px;font-size:.83rem;color:#1e6328;line-height:1.7;">' +
                            'Shift active since <strong>' + fmtDate(s.login_time) + '</strong><br>' +
                            'Opening float: <strong>' + fmt(s.opening_float) + '</strong> · Cash sales so far: <strong>' + fmt(s.cash_sales) + '</strong><br>' +
                            'Expected cash in drawer right now: <strong>' + fmt(s.expected_cash) + '</strong>' +
                            '</div>';
                    } else {
                        statusEl.innerHTML = '<div style="background:rgba(244,160,36,.12);border:1.5px solid rgba(244,160,36,.4);border-radius:9px;padding:10px 13px;font-size:.83rem;color:#7a5500;">No active shift. You\'ll be asked to count the drawer next time the lock screen appears.</div>';
                    }
                });
                if (typeof USER_ROLE !== 'undefined' && USER_ROLE === 'owner') loadShiftMonitor();
            }

            // ════════════════════════════════════════════════
            // CASHIER SHIFT MONITOR — owner-only accountability view
            // ════════════════════════════════════════════════
            function loadShiftMonitor() {
                const activeEl = document.getElementById('sm-active');
                const summaryEl = document.getElementById('sm-summary');
                const recentEl = document.getElementById('sm-recent');
                if (!activeEl) return;
                apiGet('get_shift_monitor').then(r => {
                    if (!r?.success) {
                        activeEl.innerHTML = '<p style="font-size:.8rem;color:var(--text3);">Couldn\'t load shift monitor.</p>';
                        return;
                    }
                    const d = r.data;

                    // ── Currently clocked in ──
                    let activeHtml = '<div style="font-size:.78rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--text3);margin-bottom:8px;">On Shift Right Now</div>';
                    if (!d.active.length) {
                        activeHtml += '<p style="font-size:.83rem;color:var(--text3);">No cashiers are currently clocked in.</p>';
                    } else {
                        activeHtml += '<div style="display:flex;flex-direction:column;gap:8px;">' + d.active.map(s => {
                            // Same fraud-threshold rule as the closed-shift history below (>3
                            // voids or >₱2,000 voided) — but shown LIVE so an owner can catch it
                            // while the shift is still open, not just after the Z-read.
                            const fraudFlag = (s.void_count > 3) || (s.void_value > 2000);
                            return '<div style="background:' + (fraudFlag ? 'rgba(192,57,43,.08)' : 'rgba(45,122,58,.08)') + ';border:1.5px solid ' + (fraudFlag ? 'var(--danger)' : 'rgba(45,122,58,.25)') + ';border-radius:9px;padding:10px 13px;font-size:.82rem;line-height:1.6;">' +
                                '<strong>' + escapeHtml(s.full_name) + '</strong> <span style="color:var(--text3);">@' + escapeHtml(s.username) + '</span><br>' +
                                'Clocked in ' + fmtDate(s.login_time) + ' · Opening float: <strong>' + fmt(s.opening_float) + '</strong><br>' +
                                'Cash sales so far: <strong>' + fmt(s.cash_sales) + '</strong>' + (s.void_count > 0 ? ' · Voids: <strong style="color:var(--danger);">' + s.void_count + ' (' + fmt(s.void_value) + ')</strong>' : '') + '<br>' +
                                'Expected in drawer now: <strong>' + fmt(s.expected_cash) + '</strong>' +
                                (fraudFlag ? '<br><strong style="color:var(--danger);">Exceeds void threshold — review live</strong>' : '') +
                                '</div>';
                        }).join('') + '</div>';
                    }
                    if (d.off_shift && d.off_shift.length) {
                        activeHtml += '<div style="font-size:.76rem;color:var(--text3);margin-top:8px;">Off shift: ' + d.off_shift.map(u => escapeHtml(u.full_name)).join(', ') + '</div>';
                    }
                    activeEl.innerHTML = activeHtml;

                    // ── Per-cashier accountability summary (who runs short vs over, and voids) ──
                    let summaryHtml = '<div style="font-size:.78rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--text3);margin-bottom:8px;">Track Record</div>';
                    if (!d.summary.length) {
                        summaryHtml += '<p style="font-size:.83rem;color:var(--text3);">No closed shifts yet — track record builds up as cashiers end their shifts.</p>';
                    } else {
                        summaryHtml += '<div style="overflow-x:auto;"><table style="width:100%;border-collapse:collapse;font-size:.8rem;">' +
                            '<thead><tr style="text-align:left;color:var(--text3);font-size:.7rem;text-transform:uppercase;letter-spacing:.04em;">' +
                            '<th style="padding:6px 8px;">Cashier</th><th style="padding:6px 8px;">Shifts</th><th style="padding:6px 8px;">Short</th><th style="padding:6px 8px;">Over</th><th style="padding:6px 8px;">Voids</th><th style="padding:6px 8px;">Void Value</th><th style="padding:6px 8px;">Net Variance</th><th style="padding:6px 8px;">Worst Short</th></tr></thead><tbody>' +
                            d.summary.map(s => {
                                const netColor = s.total_variance < -0.005 ? 'var(--danger)' : (s.total_variance > 0.005 ? 'var(--green)' : 'var(--text2)');
                                const voidCount = s.total_voids || 0;
                                const voidValue = parseFloat(s.total_void_value || 0);
                                return '<tr style="border-top:1px solid var(--border);">' +
                                    '<td style="padding:6px 8px;font-weight:700;">' + escapeHtml(s.full_name) + '</td>' +
                                    '<td style="padding:6px 8px;">' + s.shifts_closed + '</td>' +
                                    '<td style="padding:6px 8px;' + (s.short_count > 0 ? 'color:var(--danger);font-weight:700;' : '') + '">' + s.short_count + '</td>' +
                                    '<td style="padding:6px 8px;">' + s.over_count + '</td>' +
                                    '<td style="padding:6px 8px;' + (voidCount > 0 ? 'font-weight:700;' : '') + '">' + voidCount + '</td>' +
                                    '<td style="padding:6px 8px;' + (voidValue > 0 ? 'color:var(--danger);font-weight:700;' : '') + '">' + fmt(voidValue) + '</td>' +
                                    '<td style="padding:6px 8px;color:' + netColor + ';font-weight:700;">' + fmt(s.total_variance) + '</td>' +
                                    '<td style="padding:6px 8px;">' + (s.worst_short < -0.005 ? fmt(s.worst_short) : '—') + '</td>' +
                                    '</tr>';
                            }).join('') + '</tbody></table></div>';
                    }
                    summaryEl.innerHTML = summaryHtml;

                    // ── Most recent closed shifts (last 20), flagged short / over / balanced,
                    //    with a fraud-alert highlight if a single shift had heavy voids ──
                    let recentHtml = '<div style="font-size:.78rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--text3);margin-bottom:8px;">Recent Closed Shifts</div>';
                    if (!d.closed.length) {
                        recentHtml += '<p style="font-size:.83rem;color:var(--text3);">No closed shifts to show yet.</p>';
                    } else {
                        recentHtml += '<div style="display:flex;flex-direction:column;gap:6px;max-height:320px;overflow-y:auto;">' + d.closed.map(s => {
                            const v = parseFloat(s.variance);
                            let badge, badgeColor;
                            if (v < -0.005) {
                                badge = 'Short ' + fmt(Math.abs(v));
                                badgeColor = 'var(--danger)';
                            } else if (v > 0.005) {
                                badge = 'Over ' + fmt(v);
                                badgeColor = 'var(--accent2)';
                            } else {
                                badge = 'Balanced';
                                badgeColor = 'var(--green)';
                            }
                            const voidCount = s.total_void_count || 0;
                            const voidValue = parseFloat(s.total_void_value || 0);
                            // FRAUD ALERT RULE: flag a single shift with >3 voids or >₱2,000 voided
                            const fraudFlag = voidCount > 3 || voidValue > 2000;
                            const voidSub = voidCount > 0 ?
                                '<div style="font-size:.72rem;margin-top:2px;font-weight:' + (fraudFlag ? '800' : '600') + ';color:' + (fraudFlag ? 'var(--danger)' : 'var(--accent2)') + ';">' +
                                voidCount + ' void(s) · ' + fmt(voidValue) + '</div>' :
                                '';
                            return '<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:8px 11px;background:var(--surface2);border-radius:8px;font-size:.79rem;' +
                                (fraudFlag ? 'border:1.5px solid var(--danger);' : '') + '">' +
                                '<div><strong>' + escapeHtml(s.full_name) + '</strong><br><span style="color:var(--text3);font-size:.73rem;">' + fmtDate(s.logout_time) + '</span>' + voidSub + '</div>' +
                                '<div style="text-align:right;color:' + badgeColor + ';font-weight:700;">' + badge + '</div>' +
                                '</div>';
                        }).join('') + '</div>';
                    }
                    recentEl.innerHTML = recentHtml;
                });
            }

            function saveSettings() {
                const shop_name = document.getElementById('shop-name-inp')?.value || '';
                const currency = document.getElementById('currency-inp')?.value || '₱';
                const shop_address = document.getElementById('shop-address-inp')?.value.trim() || '';
                const shop_tin = document.getElementById('shop-tin-inp')?.value.trim() || '';
                const terminal_id = document.getElementById('terminal-id-inp')?.value.trim() || 'POS-01';
                const vat_rate = Math.max(0, parseFloat(document.getElementById('vat-rate-inp')?.value || 0));
                const tax_rate = Math.max(0, parseFloat(document.getElementById('tax-rate-inp')?.value || 0));
                apiPost('save_settings', {
                    shop_name,
                    currency,
                    shop_address,
                    shop_tin,
                    terminal_id
                    , vat_rate
                    , tax_rate
                }).then(r => {
                    toast(r?.success ? 'Settings saved!' : 'Error saving settings', r?.success ? 'success' : 'error');
                });
            }


            // ── COLLAPSIBLE CARDS CONTROLLER ──
            function toggleCollapseCard(bodyId, toggleEl) {
                const body = document.getElementById(bodyId);
                if (!body) return;
                const isHidden = window.getComputedStyle(body).display === 'none';
                if (isHidden) {
                    body.style.display = 'block';
                    if (toggleEl) toggleEl.classList.add('is-open');
                } else {
                    body.style.display = 'none';
                    if (toggleEl) toggleEl.classList.remove('is-open');
                }
            }

            document.addEventListener('DOMContentLoaded', () => {
                document.querySelectorAll('.collapse-toggle').forEach(toggle => {
                    const onclickAttr = toggle.getAttribute('onclick') || '';
                    const match = onclickAttr.match(/toggleCollapseCard\(['"]([^'"]+)['"]/);
                    if (match && match[1]) {
                        const body = document.getElementById(match[1]);
                        if (body && window.getComputedStyle(body).display !== 'none') {
                            toggle.classList.add('is-open');
                        }
                    }
                });
            });

            // ── UNIFIED SYSTEM THEME ENGINE (Settings → System Theme) ──
            const THEME_PRESETS = {
                white: {
                    name: 'Clean White',
                    mode: 'light',
                    bg: '#f3f6fb',
                    surface: '#ffffff',
                    text: '#16233a',
                    accent: '#2f7ff5'
                },
                midnight: {
                    name: 'Midnight Navy',
                    mode: 'dark',
                    bg: '#0a1628',
                    surface: '#101f38',
                    text: '#e8eef7',
                    accent: '#2f7ff5'
                },
                emerald: {
                    name: 'Emerald Forest',
                    mode: 'dark',
                    bg: '#061a14',
                    surface: '#0d2820',
                    text: '#e6f4ea',
                    accent: '#10b981'
                },
                sapphire: {
                    name: 'Royal Sapphire',
                    mode: 'dark',
                    bg: '#081226',
                    surface: '#0f1f3d',
                    text: '#e1e7f5',
                    accent: '#3b82f6'
                }
            };

            function getThemeConfig() {
                if (window._themeConfig) return window._themeConfig;
                let cfg = null;
                try {
                    cfg = JSON.parse(localStorage.getItem('pos_theme_config') || 'null');
                } catch(e) {}
                if (!cfg) {
                    const legacyTheme = localStorage.getItem('pos_theme');
                    let legacyCustom = null;
                    try { legacyCustom = JSON.parse(localStorage.getItem('pos_custom_theme') || 'null'); } catch(e) {}
                    cfg = {
                        mode: legacyTheme === 'dark' ? 'dark' : (legacyTheme === 'system' ? 'system' : 'light'),
                        custom: legacyCustom
                    };
                }
                window._themeConfig = cfg;
                return cfg;
            }

            function setThemeMode(mode, persist) {
                const cfg = getThemeConfig();
                cfg.mode = mode;
                if (cfg.custom && cfg.custom.bg) {
                    const customIsLight = window._themeUtil ? (window._themeUtil.relLuma(cfg.custom.bg) >= 0.5) : false;
                    if (mode === 'light' && !customIsLight) {
                        cfg.custom = null;
                    } else if (mode === 'dark' && customIsLight) {
                        cfg.custom = null;
                    }
                }
                if (persist) {
                    try {
                        localStorage.setItem('pos_theme_config', JSON.stringify(cfg));
                        localStorage.setItem('pos_theme', mode);
                        if (!cfg.custom) localStorage.removeItem('pos_custom_theme');
                    } catch (e) {}
                }
                window._themeUtil?.applyThemeConfig(cfg);
                syncThemeControls();
            }

            function applyPreset(presetKey) {
                const preset = THEME_PRESETS[presetKey];
                if (!preset) return;
                const cfg = {
                    mode: preset.mode,
                    custom: {
                        bg: preset.bg,
                        surface: preset.surface,
                        text: preset.text,
                        accent: preset.accent,
                        font: document.getElementById('theme-font-inp')?.value || "'Inter', sans-serif",
                        fontSize: parseFloat(document.getElementById('theme-fontsize-inp')?.value) || 100
                    }
                };
                window._themeConfig = cfg;
                try {
                    localStorage.setItem('pos_theme_config', JSON.stringify(cfg));
                    localStorage.setItem('pos_custom_theme', JSON.stringify(cfg.custom));
                    localStorage.setItem('pos_theme', preset.mode);
                } catch (e) {}
                window._themeUtil?.applyThemeConfig(cfg);
                syncThemeControls();
                toast('Preset ' + preset.name + ' applied!', 'success');
            }

            function syncThemeControls() {
                const cfg = getThemeConfig();
                const mode = cfg.mode || 'system';

                ['system', 'light', 'dark'].forEach(m => {
                    const btn = document.getElementById('theme-mode-' + m);
                    if (btn) {
                        if (m === mode) {
                            btn.classList.add('btn-primary');
                            btn.classList.remove('btn-secondary');
                        } else {
                            btn.classList.remove('btn-primary');
                            btn.classList.add('btn-secondary');
                        }
                    }
                });

                populateSystemThemeInputs();
            }

            function readSystemThemeInputs() {
                const cfg = getThemeConfig();
                const effective = window._themeUtil?.getEffectiveMode(cfg.mode) || 'dark';
                const isLight = effective === 'light';
                const defaultRef = isLight ? THEME_PRESETS.white : THEME_PRESETS.midnight;

                return {
                    bg: document.getElementById('theme-bg-inp')?.value || defaultRef.bg,
                    surface: document.getElementById('theme-surface-inp')?.value || defaultRef.surface,
                    text: document.getElementById('theme-text-inp')?.value || defaultRef.text,
                    accent: document.getElementById('theme-accent-inp')?.value || defaultRef.accent,
                    font: document.getElementById('theme-font-inp')?.value || "'Inter', sans-serif",
                    fontSize: parseFloat(document.getElementById('theme-fontsize-inp')?.value) || 100
                };
            }

            function populateSystemThemeInputs() {
                const cfg = getThemeConfig();
                const effective = window._themeUtil?.getEffectiveMode(cfg.mode) || 'dark';
                const isLight = effective === 'light';
                const defaultRef = isLight ? THEME_PRESETS.white : THEME_PRESETS.midnight;
                const c = cfg.custom || defaultRef;

                const bgi = document.getElementById('theme-bg-inp');
                const sfi = document.getElementById('theme-surface-inp');
                const txi = document.getElementById('theme-text-inp');
                const aci = document.getElementById('theme-accent-inp');
                const fni = document.getElementById('theme-font-inp');
                const fsi = document.getElementById('theme-fontsize-inp');

                if (bgi) bgi.value = c.bg || defaultRef.bg;
                if (sfi) sfi.value = c.surface || defaultRef.surface;
                if (txi) txi.value = c.text || defaultRef.text;
                if (aci) aci.value = c.accent || defaultRef.accent;
                if (fni) fni.value = c.font || "'Inter', sans-serif";
                if (fsi) fsi.value = String(c.fontSize || 100);
            }

            function previewSystemTheme() {
                const inputs = readSystemThemeInputs();
                const cfg = getThemeConfig();
                cfg.custom = inputs;
                window._themeUtil?.applyThemeConfig(cfg);
            }

            function saveSystemTheme() {
                const inputs = readSystemThemeInputs();
                const cfg = getThemeConfig();
                cfg.custom = inputs;
                // Auto-adapt mode to background luminance so CSS cascade matches custom colors
                if (inputs.bg && window._themeUtil) {
                    cfg.mode = window._themeUtil.relLuma(inputs.bg) >= 0.5 ? 'light' : 'dark';
                }
                // Explicitly update the in-memory config cache
                window._themeConfig = cfg;
                try {
                    localStorage.setItem('pos_theme_config', JSON.stringify(cfg));
                    localStorage.setItem('pos_custom_theme', JSON.stringify(inputs));
                    localStorage.setItem('pos_theme', cfg.mode);
                } catch (e) {
                    toast('Could not save theme (storage full or blocked)', 'error');
                    return;
                }
                // Apply the theme visually
                window._themeUtil?.applyThemeConfig(cfg);
                // Re-populate controls to reflect saved state
                syncThemeControls();
                toast('Theme saved!', 'success');
            }

            function resetSystemTheme() {
                const cfg = {
                    mode: 'system',
                    custom: null
                };
                window._themeConfig = cfg;
                try {
                    localStorage.removeItem('pos_theme_config');
                    localStorage.removeItem('pos_custom_theme');
                    localStorage.removeItem('pos_theme');
                } catch (e) {}

                window._themeUtil?.applyThemeConfig(cfg);
                syncThemeControls();
                toast('Theme reset to default', 'success');
            }

            function applyTheme(theme, persist) {
                setThemeMode(theme === 'light' ? 'light' : (theme === 'dark' ? 'dark' : 'system'), persist);
            }

            function toggleTheme() {
                const cfg = getThemeConfig();
                const cur = window._themeUtil?.getEffectiveMode(cfg.mode) || 'dark';
                setThemeMode(cur === 'light' ? 'dark' : 'light', true);
            }

            function saveMyEmail() {
                const em = document.getElementById('my-email')?.value.trim() || '';
                apiPost('update_email', {
                    email: em
                }).then(r => {
                    if (!r?.success) {
                        toast(r?.error || 'Error saving email', 'error');
                        return;
                    }
                    toast('Email saved!', 'success');
                });
            }

            function changePW() {
                const o = document.getElementById('old-pw')?.value || '';
                const n = document.getElementById('new-pw')?.value || '';
                if (!o || !n) {
                    toast('Please fill both password fields', 'error');
                    return;
                }
                if (n.length < 6) {
                    toast('New password must be at least 6 characters', 'error');
                    return;
                }
                apiPost('change_password', {
                    old_password: o,
                    new_password: n
                }).then(r => {
                    if (!r?.success) {
                        toast(r?.error || 'Error changing password', 'error');
                        return;
                    }
                    toast('Password updated successfully!', 'success');
                    document.getElementById('old-pw').value = '';
                    document.getElementById('new-pw').value = '';
                });
            }

            function loadUsers() {
                const el = document.getElementById('users-list');
                if (!el) return;
                apiGet('get_users').then(r => {
                    if (!r?.success) return;
                    el.innerHTML = r.data.map(u =>
                        '<div style="display:flex;align-items:center;gap:8px;padding:9px 0;border-bottom:1px solid var(--border);">' +
                        '<div style="flex:1;">' +
                        '<div style="font-size:.88rem;font-weight:600;">' + (u.full_name || u.username) + '</div>' +
                        '<div style="font-size:.74rem;color:var(--text3);">@' + u.username + ' · ' + u.role + (u.email ? ' · ' + u.email : '') + '</div>' +
                        '</div>' +
                        '<button type="button" class="btn btn-danger btn-sm" onclick="deleteUser(' + u.id + ')">Delete</button>' +
                        '</div>'
                    ).join('');
                });
            }

            function addUser() {
                const u = document.getElementById('new-uname')?.value.trim() || '';
                const p = document.getElementById('new-upass')?.value || '';
                const fn = document.getElementById('new-uname-full')?.value.trim() || '';
                const em = document.getElementById('new-uemail')?.value.trim() || '';
                const role = document.getElementById('new-urole')?.value || 'staff';
                if (!u || !p) {
                    toast('Username and password are required', 'error');
                    return;
                }
                apiPost('add_user', {
                    username: u,
                    password: p,
                    full_name: fn,
                    email: em,
                    role
                }).then(r => {
                    if (!r?.success) {
                        toast(r?.error || 'Error adding user', 'error');
                        return;
                    }
                    toast('User added!', 'success');
                    ['new-uname', 'new-upass', 'new-uname-full', 'new-uemail'].forEach(id => {
                        const el = document.getElementById(id);
                        if (el) el.value = '';
                    });
                    loadUsers();
                });
            }

            function deleteUser(id) {
                if (!confirm('Delete this user account?')) return;
                apiPost('delete_user', {
                    id
                }).then(r => {
                    if (!r?.success) {
                        toast(r?.error || 'Error deleting user', 'error');
                        return;
                    }
                    toast('User deleted', 'success');
                    loadUsers();
                });
            }

            // ── INIT ON PAGE LOAD ──

            // ════════════════════════════════════════════════
            // BARCODE GENERATION (JsBarcode — CODE128)
            // ════════════════════════════════════════════════

            // ── BARCODE OPTIONS — single source of truth ──
            const BC_OPTS = {
                format: 'CODE128',
                width: 2,
                height: 55,
                displayValue: true,
                fontSize: 11,
                margin: 10, // wider quiet zone prevents mirror-read failures
                marginLeft: 10,
                marginRight: 10,
                background: '#ffffff',
                lineColor: '#000000'
            };

            // generateBarcode — renders to CANVAS (not SVG) for the on-screen preview.
            // Pipeline: value → hidden SVG (JsBarcode) → svgToCanvasPng → <canvas> displayed.
            // This eliminates all mirror/flip issues because canvas pixels are always LTR.
            let _barcodeRenderSeq = 0;

            function generateBarcode(value, svgId) {
                // svgId param kept for backwards compat but we always use barcode-canvas for display
                const wrap = document.getElementById('qr-preview-wrap');
                const canvas = document.getElementById('barcode-canvas');
                const hiddenSvg = document.getElementById('barcode-svg'); // off-screen, never shown
                if (!canvas && !hiddenSvg) return;

                const cleanValue = String(value ?? '').trim();
                const seq = ++_barcodeRenderSeq;
                if (!cleanValue) {
                    if (canvas) {
                        canvas.width = 0;
                        canvas.height = 0;
                        canvas.dataset.barcodeValue = '';
                    }
                    if (wrap) wrap.style.display = 'none';
                    return;
                }
                if (wrap) wrap.style.display = 'block';

                if (typeof JsBarcode === 'undefined') {
                    if (canvas) {
                        canvas.width = 260;
                        canvas.height = 70;
                        canvas.dataset.barcodeValue = '';
                        const ctx = canvas.getContext('2d');
                        ctx.fillStyle = '#fff';
                        ctx.fillRect(0, 0, 260, 70);
                        ctx.fillStyle = '#888';
                        ctx.font = '12px sans-serif';
                        ctx.textAlign = 'center';
                        ctx.fillText('Loading barcode…', 130, 38);
                    }
                    ensureJsBarcodeLoaded().then(() => {
                        if (seq === _barcodeRenderSeq) generateBarcode(cleanValue, svgId);
                    }).catch(() => {
                        if (canvas && seq === _barcodeRenderSeq) {
                            canvas.width = 260;
                            canvas.height = 50;
                            canvas.dataset.barcodeValue = '';
                            const ctx = canvas.getContext('2d');
                            ctx.fillStyle = '#fff';
                            ctx.fillRect(0, 0, 260, 50);
                            ctx.fillStyle = '#c00';
                            ctx.font = '11px sans-serif';
                            ctx.textAlign = 'center';
                            ctx.fillText('Barcode library failed to load', 130, 28);
                        }
                    });
                    return;
                }

                // Step 1 — Render into a fresh off-screen SVG so prior attributes never leak
                const tmpSvg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                tmpSvg.style.cssText = 'position:absolute;left:-9999px;top:-9999px;visibility:hidden;';
                document.body.appendChild(tmpSvg);
                try {
                    JsBarcode(tmpSvg, cleanValue, BC_OPTS);
                } catch (e) {
                    document.body.removeChild(tmpSvg);
                    if (canvas) {
                        canvas.width = 260;
                        canvas.height = 50;
                        canvas.dataset.barcodeValue = '';
                        const ctx = canvas.getContext('2d');
                        ctx.fillStyle = '#fff';
                        ctx.fillRect(0, 0, 260, 50);
                        ctx.fillStyle = '#c00';
                        ctx.font = '11px sans-serif';
                        ctx.textAlign = 'center';
                        ctx.fillText('Invalid barcode value', 130, 28);
                    }
                    return;
                }

                // Step 2 — Rasterize the SVG to PNG, then paint onto the visible canvas
                svgToCanvasPng(tmpSvg, (png) => {
                    if (tmpSvg.parentNode) tmpSvg.parentNode.removeChild(tmpSvg);
                    if (!png || !canvas || seq !== _barcodeRenderSeq) return;
                    const img = new Image();
                    img.onload = () => {
                        if (seq !== _barcodeRenderSeq) return;
                        // Display at 1× logical pixels (the PNG is already 2× from svgToCanvasPng)
                        canvas.width = Math.round(img.naturalWidth / 2);
                        canvas.height = Math.round(img.naturalHeight / 2);
                        canvas.style.width = Math.min(canvas.width, 280) + 'px';
                        canvas.style.height = Math.min(canvas.height, 90) + 'px';
                        canvas.dataset.barcodeValue = cleanValue;
                        const ctx = canvas.getContext('2d');
                        ctx.imageSmoothingEnabled = false;
                        ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
                    };
                    img.src = png;
                });
            }

            // Rasterize an SVG barcode element to a PNG data-URL via canvas.
            // This is the ONLY way to guarantee the printed barcode is never mirrored.
            function svgToCanvasPng(svgEl, callback) {
                const svgData = new XMLSerializer().serializeToString(svgEl);
                const svgBlob = new Blob([svgData], {
                    type: 'image/svg+xml;charset=utf-8'
                });
                const url = URL.createObjectURL(svgBlob);
                const img = new Image();
                img.onload = () => {
                    const W = img.naturalWidth || svgEl.width?.baseVal?.value || 300;
                    const H = img.naturalHeight || svgEl.height?.baseVal?.value || 100;
                    const canvas = document.createElement('canvas');
                    canvas.width = W * 2; // 2× for crisp printing
                    canvas.height = H * 2;
                    const ctx = canvas.getContext('2d');
                    ctx.imageSmoothingEnabled = false;
                    ctx.fillStyle = '#ffffff';
                    ctx.fillRect(0, 0, canvas.width, canvas.height);
                    // Draw WITHOUT any flipping — canvas origin is top-left, positive x is right
                    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
                    URL.revokeObjectURL(url);
                    callback(canvas.toDataURL('image/png'), canvas.width, canvas.height);
                };
                img.onerror = () => {
                    URL.revokeObjectURL(url);
                    callback(null);
                };
                img.src = url;
            }

            // Generate a fresh barcode directly onto a canvas (bypasses SVG entirely).
            // width/height are the canvas pixel dimensions.
            async function renderBarcodeToCanvas(value, canvas) {
                try {
                    await ensureJsBarcodeLoaded();
                } catch (e) {
                    return null;
                }
                return new Promise(resolve => {
                    const tmpSvg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                    document.body.appendChild(tmpSvg);
                    try {
                        JsBarcode(tmpSvg, value, BC_OPTS);
                    } catch (e) {
                        document.body.removeChild(tmpSvg);
                        resolve(null);
                        return;
                    }
                    svgToCanvasPng(tmpSvg, (png, w, h) => {
                        document.body.removeChild(tmpSvg);
                        if (!png) {
                            resolve(null);
                            return;
                        }
                        const img = new Image();
                        img.onload = () => {
                            canvas.width = img.naturalWidth;
                            canvas.height = img.naturalHeight;
                            const ctx = canvas.getContext('2d');
                            ctx.imageSmoothingEnabled = false;
                            ctx.fillStyle = '#fff';
                            ctx.fillRect(0, 0, canvas.width, canvas.height);
                            ctx.drawImage(img, 0, 0);
                            resolve(canvas.toDataURL('image/png'));
                        };
                        img.src = png;
                    });
                });
            }

            // Kept as alias — called in several places
            function generateQRCode(text) {
                let bc = text;
                try {
                    const d = JSON.parse(text);
                    bc = d.barcode || text;
                } catch (e) {}
                generateBarcode(bc, 'barcode-svg');
            }

            function showQRPreview() {
                const barcode = document.getElementById('p-barcode')?.value.trim();
                if (!barcode) {
                    toast('Enter a barcode value first', 'warning');
                    return;
                }
                generateBarcode(barcode, 'barcode-svg');
            }

            // Tracks whether the current p-barcode value came from the Auto-Generate
            // button (vs typed or scanned from a real physical label). Only an
            // auto-generated code is safe to silently replace on a collision —
            // a real scanned/typed barcode colliding means something else already
            // legitimately owns that code, so that case must still show the error.
            let _barcodeAutoGenerated = false;

            // High-entropy suffix: crypto-random bytes instead of Math.random(),
            // and always exactly 10 chars (Math.random().toString(36) can silently
            // produce FEWER characters when the random float has trailing zeros,
            // shrinking the effective entropy right when you need it most).
            function generateBarcodeSuffix() {
                const bytes = new Uint8Array(8);
                (window.crypto || window.msCrypto).getRandomValues(bytes);
                let s = '';
                for (const b of bytes) s += b.toString(36).padStart(2, '0');
                return s.slice(0, 10).toUpperCase();
            }

            function genBarcode(targetId) {
                targetId = targetId || 'p-barcode';
                const bc = 'BC-' + generateBarcodeSuffix();
                const inp = document.getElementById(targetId);
                if (inp) {
                    inp.value = bc;
                    if (targetId === 'p-barcode') {
                        _barcodeAutoGenerated = true;
                        const showQrBtn = document.getElementById('show-qr-btn');
                        if (showQrBtn) showQrBtn.style.display = '';
                        generateBarcode(bc, 'barcode-svg');
                        onBarcodeFieldChange(true);
                    }
                }
            }

            // ════════════════════════════════════════════════
            // SCAN-TO-ADD PRODUCT BARCODE
            // Lets the owner/employee scan the item's real printed barcode straight
            // into the product form (camera or physical HID scanner both work), instead
            // of typing/guessing a code. Also live-checks for duplicates so two staff
            // members can't accidentally register the same barcode on two products.
            // ════════════════════════════════════════════════
            let _scanTargetField = 'p-barcode';
            let _scanDeliveryRowId = null;

            function openProductBarcodeScan(targetId) {
                _scanDeliveryRowId = null;
                _scanTargetField = targetId || 'p-barcode';
                const titleEl = document.getElementById('prod-scan-title');
                if (titleEl) titleEl.textContent = 'Scan Product Barcode';
                const statusEl = document.getElementById('prod-scan-status');
                if (statusEl) statusEl.textContent = 'Point the camera at the product\'s printed barcode';
                const manualEl = document.getElementById('prod-scan-manual');
                if (manualEl) manualEl.value = '';
                openModal('prod-scan-modal');
                startScanner('prod-scan-video', null, code => {
                    // Grab the exact camera frame the barcode was read from and use it as the
                    // product photo too — one scan fills in BOTH the barcode and a starting
                    // photo, instead of scanning the barcode then separately uploading a photo.
                    // Only applies when scanning the product's own (piece) barcode.
                    if (_scanTargetField === 'p-barcode') captureVideoFrameAsProductPhoto('prod-scan-video');
                    stopScanner();
                    confirmProductBarcode(code);
                });
            }

            function openDeliveryLineBarcodeScan(rowId) {
                _scanDeliveryRowId = rowId;
                _scanTargetField = null;
                _ndFocusedRowId = 'nd-item-' + rowId;
                const titleEl = document.getElementById('prod-scan-title');
                if (titleEl) titleEl.textContent = 'Scan Delivery Product';
                const statusEl = document.getElementById('prod-scan-status');
                if (statusEl) statusEl.textContent = 'Point the camera at the product\'s printed barcode';
                const manualEl = document.getElementById('prod-scan-manual');
                if (manualEl) manualEl.value = '';
                openModal('prod-scan-modal');
                startScanner('prod-scan-video', null, code => {
                    stopScanner();
                    confirmProductBarcode(code);
                });
            }

            function _ndFindOrCreateEmptyRow() {
                const rows = document.querySelectorAll('#nd-items .nd-item');
                for (const r of rows) {
                    const pid = r.querySelector('.nd-product-id')?.value;
                    if (!pid) return r;
                }
                addDeliveryLineItem();
                return document.getElementById('nd-item-' + ndItemSeq);
            }

            function openDeliveryBarcodeScanAuto() {
                const emptyRow = _ndFindOrCreateEmptyRow();
                const rowId = emptyRow ? parseInt(emptyRow.id.replace('nd-item-', '')) : 1;
                openDeliveryLineBarcodeScan(rowId);
            }

            function openNewDeliveryWithCamera() {
                openNewDeliveryModal();
                setTimeout(() => {
                    openDeliveryLineBarcodeScan(1);
                }, 150);
            }

            // Snapshots the live scanner video into a still image and drops it straight
            // into the product photo field (same compression pipeline as a normal upload).
            // Only auto-fills for a brand-new product that doesn't already have a photo —
            // scanning a barcode to FIX an existing product's code should never silently
            // replace a photo someone already chose deliberately.
            function captureVideoFrameAsProductPhoto(videoId) {
                const isEditingExisting = !!document.getElementById('edit-id')?.value;
                if (isEditingExisting || imgB64) return;
                const video = document.getElementById(videoId);
                if (!video || !video.videoWidth) return; // camera frame not ready yet
                const c = document.createElement('canvas');
                c.width = video.videoWidth;
                c.height = video.videoHeight;
                c.getContext('2d').drawImage(video, 0, 0, c.width, c.height);
                compressImg(c.toDataURL('image/jpeg', 0.9)).then(b64 => {
                    imgB64 = b64;
                    const preview = document.getElementById('img-preview');
                    const placeholder = document.getElementById('img-placeholder');
                    const removeBtn = document.getElementById('img-remove-btn');
                    if (preview) {
                        preview.src = b64;
                        preview.style.display = 'block';
                    }
                    if (placeholder) placeholder.style.display = 'none';
                    if (removeBtn) removeBtn.style.display = '';
                    toast('Photo captured from scan — retake below if you\'d like a better shot', 'success');
                }).catch(() => {}); // silently skip — barcode still gets filled in either way
            }

            function closeProductBarcodeScan() {
                stopScanner();
                closeModal('prod-scan-modal');
                _scanDeliveryRowId = null;
            }

            async function confirmProductBarcode(rawCode) {
                let barcode = (rawCode || '').trim();
                try {
                    const d = JSON.parse(barcode);
                    barcode = (d.barcode || barcode).trim();
                } catch (e) {}
                barcode = barcode.replace(/[\s\r\n\t]/g, '');
                if (!barcode) return;

                if (_scanDeliveryRowId !== null) {
                    const rowId = _scanDeliveryRowId;
                    closeProductBarcodeScan();
                    handleDeliveryBarcodeScanned(barcode, rowId);
                    return;
                }

                closeProductBarcodeScan();
                const targetId = _scanTargetField || 'p-barcode';
                const inp = document.getElementById(targetId);
                if (inp) {
                    inp.value = barcode;
                    inp.dispatchEvent(new Event('input'));
                }
                if (targetId === 'p-barcode') {
                    await onBarcodeFieldChange();
                    autofillFromScannedBarcode(barcode);
                }
            }

            async function handleDeliveryBarcodeScanned(barcode, rowId) {
                barcode = (barcode || '').trim();
                if (!barcode) return;

                // 1. Search in-memory product lists
                let p = null;
                const prods = (typeof _ndGetProds === 'function') ? _ndGetProds() :
                              ((typeof whProds !== 'undefined' && whProds.length) ? whProds :
                              ((typeof invProds !== 'undefined' && invProds.length) ? invProds :
                              ((typeof allProds !== 'undefined' && allProds.length) ? allProds : [])));
                p = prods.find(x => (x.barcode || '').trim().toLowerCase() === barcode.toLowerCase());

                // 2. Query backend API if not found locally
                if (!p) {
                    try {
                        const r = await apiGet('get_product_by_barcode', { barcode });
                        if (r?.success && r.data) {
                            p = r.data;
                            if (typeof invProds !== 'undefined' && !invProds.find(x => x.id == p.id)) {
                                invProds.push(p);
                            }
                            if (typeof whProds !== 'undefined' && !whProds.find(x => x.id == p.id)) {
                                whProds.push(p);
                            }
                        }
                    } catch (e) {}
                }

                // 3. Resolve target row element
                let targetRow = document.getElementById('nd-item-' + rowId);
                if (!targetRow) {
                    targetRow = _ndFindOrCreateEmptyRow();
                    rowId = targetRow ? parseInt(targetRow.id.replace('nd-item-', '')) : 1;
                }

                if (!p) {
                    toast('Product with barcode "' + barcode + '" not found in system', 'error');
                    if (targetRow) {
                        const searchInp = targetRow.querySelector('.nd-product-search');
                        if (searchInp) {
                            searchInp.value = barcode;
                            _ndFilterProducts(searchInp);
                        }
                    }
                    return;
                }

                // 4. Select the found product
                _ndSelectProduct(rowId, p.id);
                _ndFocusedRowId = 'nd-item-' + rowId;

                // 5. Fill supplier if empty
                const supEl = document.getElementById('nd-supplier');
                if (supEl && !supEl.value.trim() && p.supplier) {
                    supEl.value = p.supplier;
                }

                toast('Scanned: ' + p.name, 'success');

                // 6. Focus quantity field for instant typing
                setTimeout(() => {
                    const casesInp = targetRow.querySelector('.nd-st-cases') || targetRow.querySelector('.nd-wh-cases');
                    if (casesInp) casesInp.focus();
                }, 120);
            }

            // Auto-fills Name/Brand/Description/Unit from the public Open Food
            // Facts database right after a scan — for a BRAND-NEW product only,
            // and only into fields the user hasn't already typed something into
            // (never overwrites a deliberate entry). Expiry date is NOT touched —
            // no barcode format used at retail encodes it, so that one always
            // stays manual. Silent on a miss (unknown barcode, offline, etc.) —
            // the barcode itself is already filled in fine either way.
            async function autofillFromScannedBarcode(barcode) {
                const isEditingExisting = !!document.getElementById('edit-id')?.value;
                if (isEditingExisting) return;

                const nameEl = document.getElementById('p-name');
                const brandEl = document.getElementById('p-brand');
                const descEl = document.getElementById('p-desc');
                const unitSizeEl = document.getElementById('p-unit-size');
                const unitTypeEl = document.getElementById('p-unit-type');

                // Everything's already filled in — nothing to look up for.
                const nothingToFill = nameEl?.value.trim() && brandEl?.value.trim() && descEl?.value.trim() && unitSizeEl?.value.trim();
                if (nothingToFill) return;

                const r = await apiGet('lookup_barcode_external', {
                    barcode
                });
                if (!r?.success || !r.data) return;

                const d = r.data;
                let filledAny = false;
                if (d.name && nameEl && !nameEl.value.trim()) {
                    nameEl.value = d.name;
                    filledAny = true;
                }
                if (d.brand && brandEl && !brandEl.value.trim()) {
                    brandEl.value = d.brand;
                    filledAny = true;
                }
                if (d.description && descEl && !descEl.value.trim()) {
                    descEl.value = d.description;
                    filledAny = true;
                }
                if (d.unit_size && unitSizeEl && !unitSizeEl.value.trim()) {
                    unitSizeEl.value = d.unit_size;
                    filledAny = true;
                }
                // p-unit-type is a <select> — it always HAS a value ("Pieces (pcs)",
                // the first option), so it's never "empty" the way a text input is.
                // The real signal that the person hasn't touched it yet is that it's
                // still sitting on that default — check THAT instead of emptiness,
                // or this auto-fill silently never applies the kg/ml/g/L the lookup
                // found (the number field would fill in fine, but the unit dropdown
                // next to it would stay stuck on "Pieces").
                if (d.unit_type && unitTypeEl && unitTypeEl.value === 'pcs') {
                    const validOption = [...unitTypeEl.options].some(o => o.value === d.unit_type);
                    if (validOption) {
                        unitTypeEl.value = d.unit_type;
                        if (typeof onUnitTypeChange === 'function') onUnitTypeChange();
                        filledAny = true;
                    }
                }

                if (filledAny) {
                    toast('Filled in Name/Brand/Description/Unit from product database — please double-check before saving', 'success');
                }
            }

            // Live duplicate check — runs whenever the barcode field changes (typed,
            // scanned, or auto-generated). Warns before Save if this barcode is
            // already registered on a DIFFERENT product, so the owner/employee never
            // accidentally overwrites or shares a code between two items.
            let _barcodeCheckTimer = null;

            function onBarcodeFieldChange(skipPreview = false) {
                clearTimeout(_barcodeCheckTimer);
                const msgEl = document.getElementById('p-barcode-check');
                const barcode = document.getElementById('p-barcode')?.value.trim();
                const editingId = document.getElementById('edit-id')?.value;
                if (!skipPreview) {
                    const wrap = document.getElementById('qr-preview-wrap');
                    if (wrap && wrap.style.display !== 'none') {
                        generateBarcode(barcode || '', 'barcode-svg');
                    } else {
                        const bcCanvas = document.getElementById('barcode-canvas');
                        if (bcCanvas) bcCanvas.dataset.barcodeValue = '';
                    }
                }
                if (!msgEl) return;
                if (!barcode) {
                    msgEl.textContent = '';
                    return;
                }
                msgEl.textContent = 'Checking…';
                msgEl.style.color = 'var(--text3)';
                _barcodeCheckTimer = setTimeout(async () => {
                    const r = await apiGet('get_product_by_barcode', {
                        barcode
                    });
                    if (r?.success && r.data && String(r.data.id) !== String(editingId)) {
                        msgEl.innerHTML = 'Already used by <strong>' + r.data.name + '</strong> — choose a different code';
                        msgEl.style.color = 'var(--danger)';
                    } else {
                        msgEl.textContent = 'This barcode is available';
                        msgEl.style.color = 'var(--green)';
                    }
                }, 400);
            }

            // Recomputes Store/Warehouse Stock totals from their Cases + Bundles + Loose
            // Pcs sub-fields (cases/bundles only count if the ledger above has a
            // case_qty/pack_qty configured), and shows/hides the Cases/Bundles inputs
            // so a product with no Bundle or Case configured just shows a plain "Pcs"
            // field to type the total manually — per-product, not a global toggle.
            function updatePackHints() {
                const packQty = +(document.getElementById('p-pack-qty')?.value) || 0;
                const caseQty = +(document.getElementById('p-case-qty')?.value) || 0;

                ['p-qty', 'p-wh-qty'].forEach(prefix => {
                    const casesWrap = document.getElementById(prefix + '-cases-wrap');
                    const bundlesWrap = document.getElementById(prefix + '-bundles-wrap');
                    const looseLabel = document.getElementById(prefix + '-loose-label');
                    if (casesWrap) casesWrap.style.display = caseQty > 0 ? '' : 'none';
                    if (bundlesWrap) bundlesWrap.style.display = packQty > 0 ? '' : 'none';
                    if (looseLabel) looseLabel.textContent = (caseQty > 0 || packQty > 0) ? 'Loose Pcs' : 'Pcs';

                    const cases = +(document.getElementById(prefix + '-cases')?.value) || 0;
                    const bundles = +(document.getElementById(prefix + '-bundles')?.value) || 0;
                    const loose = +(document.getElementById(prefix + '-loose')?.value) || 0;
                    const total = (cases * caseQty) + (bundles * packQty) + loose;
                    const hidden = document.getElementById(prefix);
                    if (hidden) hidden.value = total;

                    const hint = document.getElementById(prefix + '-hint');
                    if (hint) {
                        const parts = [];
                        if (caseQty > 0 && cases > 0) parts.push(cases + ' case' + (cases !== 1 ? 's' : ''));
                        if (packQty > 0 && bundles > 0) parts.push(bundles + ' bundle' + (bundles !== 1 ? 's' : ''));
                        if (loose > 0) parts.push(loose + ' loose pc' + (loose !== 1 ? 's' : ''));
                        hint.textContent = 'Total: ' + total + ' Pcs' + (parts.length ? ' (' + parts.join(' + ') + ')' : '');
                    }
                });
            }

            // ── CATEGORY (custom dropdown combobox) ──
            // p-cat-input is what the user types/sees; p-cat (hidden) holds the resolved
            // category_id. If the typed text exactly matches an existing category name
            // (case-insensitive) we resolve it immediately; otherwise we leave the hidden
            // id blank and saveProduct() will create the new category on the fly.
            function syncCatFromInput() {
                const typed = (document.getElementById('p-cat-input')?.value || '').trim();
                const hidden = document.getElementById('p-cat');
                if (!hidden) return;
                const match = invCats.find(c => c.name.toLowerCase() === typed.toLowerCase());
                hidden.value = match ? match.id : '';
            }

            // Renders the dropdown panel, filtered to categories whose name contains
            // the currently typed text (empty text = show all, so tapping an empty
            // field still shows every category — the whole point of this custom
            // dropdown, since the native <input list=datalist> combo often didn't
            // show anything at all on tap on mobile Chrome).
            function renderCatDropdown() {
                const panel = document.getElementById('p-cat-dropdown');
                if (!panel) return;
                const typed = (document.getElementById('p-cat-input')?.value || '').trim().toLowerCase();
                const matches = rankAutocompleteMatches(invCats, typed, c => c.name);
                if (!matches.length) {
                    panel.innerHTML = typed
                        ? '<div class="cat-dropdown-empty">No match — Save will create "' + escapeHtml(document.getElementById('p-cat-input').value.trim()) + '" as a new category</div>'
                        : '<div class="cat-dropdown-empty">No categories yet — type a name to create one</div>';
                    return;
                }
                panel.innerHTML = matches.map(c =>
                    '<div class="cat-dropdown-item" onmousedown="event.preventDefault();selectCatOption(' + c.id + ')">' + escapeHtml(c.name) + '</div>'
                ).join('');
            }

            function openCatDropdown() {
                if (!invCats.length) {
                    loadInvCats().then(renderCatDropdown);
                } else {
                    renderCatDropdown();
                }
                document.getElementById('p-cat-dropdown')?.classList.add('open');
            }

            function closeCatDropdown() {
                document.getElementById('p-cat-dropdown')?.classList.remove('open');
            }

            function onCatInputType() {
                syncCatFromInput();
                renderCatDropdown();
                document.getElementById('p-cat-dropdown')?.classList.add('open');
            }

            function selectCatOption(id) {
                const match = invCats.find(c => c.id == id);
                if (!match) return;
                document.getElementById('p-cat-input').value = match.name;
                document.getElementById('p-cat').value = match.id;
                closeCatDropdown();
            }

            // Close the dropdown on any click outside it (a plain blur is too eager —
            // it'd fire before the onmousedown selection above gets to run).
            document.addEventListener('click', e => {
                const panel = document.getElementById('p-cat-dropdown');
                const input = document.getElementById('p-cat-input');
                if (panel && panel.classList.contains('open') && e.target !== input && !panel.contains(e.target)) {
                    closeCatDropdown();
                }
            });

            // Resolves the typed category name to an id, creating the category first if
            // it doesn't already exist. Returns a Promise<string|null> (category_id).
            async function resolveCategoryId() {
                const typed = (document.getElementById('p-cat-input')?.value || '').trim();
                if (!typed) return null;
                const match = invCats.find(c => c.name.toLowerCase() === typed.toLowerCase());
                if (match) return match.id;
                const r = await apiPost('add_category', {
                    name: typed
                });
                if (r?.success && r.data?.id) {
                    invCats.push({
                        id: r.data.id,
                        name: r.data.name || typed
                    });
                    return r.data.id;
                }
                return null;
            }

            // ── EXPIRY DATE (typeable MM/DD/YYYY, with a native picker fallback) ──
            // ── DATE PARSER & SYNC (supports YYYY-MM-DD, MM/DD/YYYY, DD/MM/YYYY, etc.) ──
            function parseAnyDateToIso(str) {
                if (!str) return '';
                str = String(str).trim();
                if (/^\d{4}-\d{2}-\d{2}/.test(str)) return str.slice(0, 10);
                if (/^\d{4}\/\d{1,2}\/\d{1,2}/.test(str)) {
                    const [y, m, d] = str.split('/');
                    return y + '-' + String(m).padStart(2, '0') + '-' + String(d).padStart(2, '0');
                }
                const parts = str.split(/[\/\-\.]/);
                if (parts.length === 3) {
                    let [p1, p2, p3] = parts;
                    if (p3.length === 2) p3 = '20' + p3;
                    if (p1.length === 4) {
                        return p1 + '-' + String(p2).padStart(2, '0') + '-' + String(p3).padStart(2, '0');
                    }
                    if (p3.length === 4) {
                        let n1 = parseInt(p1, 10);
                        let n2 = parseInt(p2, 10);
                        if (n1 > 12 && n2 <= 12) {
                            return p3 + '-' + String(p2).padStart(2, '0') + '-' + String(p1).padStart(2, '0');
                        }
                        return p3 + '-' + String(p1).padStart(2, '0') + '-' + String(p2).padStart(2, '0');
                    }
                }
                const d = new Date(str);
                if (!isNaN(d.getTime())) {
                    return d.toISOString().slice(0, 10);
                }
                return '';
            }

            function _smartFormatDateInput(el, hiddenId, nativeId) {
                let v = el.value.replace(/[^\d]/g, '').slice(0, 8);
                let out = v;
                if (v.startsWith('20') || v.startsWith('19')) {
                    if (v.length >= 7) out = v.slice(0, 4) + '-' + v.slice(4, 6) + '-' + v.slice(6);
                    else if (v.length >= 5) out = v.slice(0, 4) + '-' + v.slice(4);
                } else {
                    if (v.length >= 5) out = v.slice(0, 2) + '/' + v.slice(2, 4) + '/' + v.slice(4);
                    else if (v.length >= 3) out = v.slice(0, 2) + '/' + v.slice(2);
                }
                el.value = out;
                const hidden = document.getElementById(hiddenId);
                const iso = parseAnyDateToIso(out);
                if (iso) {
                    if (hidden) hidden.value = iso;
                    const native = document.getElementById(nativeId);
                    if (native) native.value = iso;
                } else if (hidden) {
                    hidden.value = '';
                }
            }

            // ── EXPIRY DATE (typeable MM/DD/YYYY or YYYY-MM-DD, with native picker fallback) ──
            function formatExpiryInput(el) {
                _smartFormatDateInput(el, 'p-expiry', 'p-expiry-native');
            }

            function syncExpiryFromNative() {
                const iso = document.getElementById('p-expiry-native')?.value;
                if (!iso) return;
                const hidden = document.getElementById('p-expiry');
                if (hidden) hidden.value = iso;
                const [y, m, d] = iso.split('-');
                const display = document.getElementById('p-expiry-display');
                if (display) display.value = m + '/' + d + '/' + y;
            }

            function setExpiryFromIso(iso) {
                const hidden = document.getElementById('p-expiry');
                const display = document.getElementById('p-expiry-display');
                const native = document.getElementById('p-expiry-native');
                if (!iso) {
                    if (hidden) hidden.value = '';
                    if (display) display.value = '';
                    if (native) native.value = '';
                    return;
                }
                const parsed = parseAnyDateToIso(iso);
                if (parsed && parsed.includes('-')) {
                    const [y, m, d] = parsed.split('-');
                    if (hidden) hidden.value = parsed;
                    if (display) display.value = m + '/' + d + '/' + y;
                    if (native) native.value = parsed;
                } else {
                    if (hidden) hidden.value = '';
                    if (display) display.value = '';
                    if (native) native.value = '';
                }
            }

            // ── DELIVERY DATE (batch received) ──
            function formatDeliveryInput(el) {
                _smartFormatDateInput(el, 'p-delivery', 'p-delivery-native');
            }

            function syncDeliveryFromNative() {
                const iso = document.getElementById('p-delivery-native')?.value;
                if (!iso) return;
                const hidden = document.getElementById('p-delivery');
                if (hidden) hidden.value = iso;
                const [y, m, d] = iso.split('-');
                const display = document.getElementById('p-delivery-display');
                if (display) display.value = m + '/' + d + '/' + y;
            }

            function setDeliveryFromIso(iso) {
                const hidden = document.getElementById('p-delivery');
                const display = document.getElementById('p-delivery-display');
                const native = document.getElementById('p-delivery-native');
                if (!iso) {
                    if (hidden) hidden.value = '';
                    if (display) display.value = '';
                    if (native) native.value = '';
                    return;
                }
                const parsed = parseAnyDateToIso(iso);
                if (parsed && parsed.includes('-')) {
                    const [y, m, d] = parsed.split('-');
                    if (hidden) hidden.value = parsed;
                    if (display) display.value = m + '/' + d + '/' + y;
                    if (native) native.value = parsed;
                } else {
                    if (hidden) hidden.value = '';
                    if (display) display.value = '';
                    if (native) native.value = '';
                }
            }

            async function downloadBarcode() {
                const barcode = (document.getElementById('p-barcode')?.value || '').trim();
                if (!barcode) {
                    toast('Generate a barcode first', 'warning');
                    return;
                }
                const canvas = document.getElementById('barcode-canvas');
                let png = null;
                if (canvas && canvas.width > 0 && canvas.dataset.barcodeValue === barcode) {
                    png = canvas.toDataURL('image/png');
                } else {
                    const tmpCanvas = canvas || document.createElement('canvas');
                    png = await renderBarcodeToCanvas(barcode, tmpCanvas);
                    if (png && canvas) {
                        canvas.dataset.barcodeValue = barcode;
                        generateBarcode(barcode, 'barcode-svg');
                    }
                }
                if (!png) {
                    toast('Invalid barcode value', 'error');
                    return;
                }
                const a = document.createElement('a');
                a.download = 'barcode_' + barcode + '.png';
                a.href = png;
                a.click();
                toast('Barcode downloaded!', 'success');
            }
            // Alias
            function downloadQR() {
                downloadBarcode();
            }

            async function printBarcode() {
                const barcode = (document.getElementById('p-barcode')?.value || '').trim();
                const name = (document.getElementById('p-name')?.value || '').trim() || 'Product';
                if (!barcode) {
                    toast('No barcode to print', 'warning');
                    return;
                }
                const win = window.open('', '_blank');
                if (!win) {
                    toast('Pop-up blocked — allow pop-ups for printing', 'warning');
                    return;
                }
                try {
                    await ensureJsBarcodeLoaded();
                } catch (e) {}
                if (typeof JsBarcode === 'undefined') {
                    win.close();
                    toast('Barcode library failed to load', 'error');
                    return;
                }
                const tmpSvg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                tmpSvg.style.cssText = 'position:absolute;left:-9999px;top:-9999px;visibility:hidden;';
                document.body.appendChild(tmpSvg);
                try {
                    JsBarcode(tmpSvg, barcode, BC_OPTS);
                } catch (e) {
                    document.body.removeChild(tmpSvg);
                    win.close();
                    toast('Invalid barcode value', 'error');
                    return;
                }
                svgToCanvasPng(tmpSvg, (png) => {
                    if (tmpSvg.parentNode) tmpSvg.parentNode.removeChild(tmpSvg);
                    if (!png) {
                        win.close();
                        toast('Could not render barcode', 'error');
                        return;
                    }
                    const wrap = document.getElementById('qr-preview-wrap');
                    if (wrap && wrap.style.display !== 'none') {
                        generateBarcode(barcode, 'barcode-svg');
                    }
                    const barcodeHtml =
                        '<!DOCTYPE html><html><head><title>' + receiptEsc(name) + '</title>' +
                        '<style>*{margin:0;padding:0;box-sizing:border-box;}' +
                        'body{font-family:Arial,sans-serif;text-align:center;padding:8px;background:#fff;}' +
                        'h3{font-size:12px;margin-bottom:2px;font-weight:700;word-break:break-word;}' +
                        'p{font-size:10px;color:#444;margin-bottom:4px;letter-spacing:.05em;font-family:monospace;}' +
                        'img{display:block;margin:0 auto;max-width:100%;height:auto;image-rendering:crisp-edges;image-rendering:-webkit-optimize-contrast;image-rendering:pixelated;}' +
                        '@media print{@page{margin:1mm 2mm;size:auto;}body{padding:2px;}}' +
                        '</style></head><body>' +
                        '<h3>' + receiptEsc(name) + '</h3>' +
                        '<p>' + receiptEsc(barcode) + '</p>' +
                        '<img src="' + png + '" alt="barcode"/>' +
                        receiptPrintScript() +
                        '</body></html>';
                    win.document.write(barcodeHtml);
                    win.document.close();
                });
            }
            // Alias
            function printQR() {
                printBarcode();
            }

            // ════════════════════════════════════════════════
            // PRINT ALL BARCODES (5 per row, custom qty each)
            // ════════════════════════════════════════════════
            // whProds populated by warehouseInit; fallback to empty
            let printAllProds = []; // full cached list backing the search filter below
            let printAllSelected = new Set(); // product ids checked — persists across search filtering

            function openPrintAllModal() {
                const prods = (typeof whProds !== 'undefined' ? whProds : []).filter(p => p.barcode);
                const searchEl = document.getElementById('print-all-search');
                if (searchEl) searchEl.value = '';
                printAllSelected = new Set();
                const selectAllEl = document.getElementById('print-all-select-all');
                if (selectAllEl) selectAllEl.checked = false;
                if (!prods.length) {
                    // Try fetching fresh
                    apiGet('get_warehouse_products').then(r => {
                        whProds = r?.data || [];
                        printAllProds = whProds.filter(p => p.barcode);
                        buildPrintAllList(printAllProds);
                        openModal('print-all-modal');
                    });
                    return;
                }
                printAllProds = prods;
                buildPrintAllList(printAllProds);
                openModal('print-all-modal');
            }

            // Re-filters the cached product list by name/barcode as the user types, so
            // they can find one specific product instead of scrolling the whole catalog.
            // Selections (printAllSelected) survive filtering, so ticking a few items,
            // searching for more, and ticking those too all accumulates correctly.
            function filterPrintAllList() {
                const q = (document.getElementById('print-all-search')?.value || '').toLowerCase().trim();
                if (!q) {
                    buildPrintAllList(printAllProds);
                    return;
                }
                const filtered = printAllProds.filter(p =>
                    p.name.toLowerCase().includes(q) || (p.barcode || '').toLowerCase().includes(q)
                );
                buildPrintAllList(filtered);
            }

            function updatePrintAllSelectedCount() {
                const el = document.getElementById('print-all-selected-count');
                if (el) el.textContent = printAllSelected.size + ' selected';
                // Select All reflects whether every currently-VISIBLE row is checked —
                // not the whole catalog — so it stays meaningful after a search filters
                // the list down.
                const visibleIds = [...document.querySelectorAll('.print-all-row-check')].map(c => parseInt(c.dataset.pid));
                const selectAllEl = document.getElementById('print-all-select-all');
                if (selectAllEl) selectAllEl.checked = visibleIds.length > 0 && visibleIds.every(id => printAllSelected.has(id));
            }

            function togglePrintAllRow(pid, checked) {
                if (checked) printAllSelected.add(pid);
                else printAllSelected.delete(pid);
                updatePrintAllSelectedCount();
            }

            // Selects/deselects every row currently visible (i.e. matching the active
            // search), not the entire catalog — so "Select All" after a search only
            // grabs the filtered set, which is what someone searching first would expect.
            function togglePrintAllSelectAll(checkboxEl) {
                const checked = checkboxEl.checked;
                document.querySelectorAll('.print-all-row-check').forEach(c => {
                    c.checked = checked;
                    const pid = parseInt(c.dataset.pid);
                    if (checked) printAllSelected.add(pid);
                    else printAllSelected.delete(pid);
                });
                updatePrintAllSelectedCount();
            }

            function buildPrintAllList(prods) {
                const el = document.getElementById('print-all-list');
                if (!el) return;
                if (!prods.length) {
                    el.innerHTML = '<p style="color:var(--text3);font-size:.83rem;text-align:center;padding:12px;">No matching products found.</p>';
                    updatePrintAllSelectedCount();
                    return;
                }
                el.innerHTML = prods.map(p =>
                    '<div style="display:flex;align-items:center;gap:8px;padding:7px 0;border-bottom:1px solid var(--border);">' +
                    '<input type="checkbox" class="print-all-row-check" data-pid="' + p.id + '" ' +
                    (printAllSelected.has(p.id) ? 'checked' : '') + ' onchange="togglePrintAllRow(' + p.id + ',this.checked)" ' +
                    'aria-label="Select ' + escapeHtml(p.name) + ' for printing"/>' +
                    '<div style="flex:1;font-size:.84rem;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + escapeHtml(p.name) + '</div>' +
                    // Barcode is now a real clickable button — opens the same barcode
                    // preview/print/download modal used everywhere else, so a single item
                    // can be printed right from here without going through "Print All".
                    '<button type="button" onclick="showProductBarcode(' + p.id + ',' + jsAttr(p.barcode) + ',' + jsAttr(p.name) + ')" ' +
                    'style="font-size:.72rem;color:var(--accent);background:var(--surface2);border:1px solid var(--border);border-radius:5px;padding:3px 7px;cursor:pointer;min-width:90px;text-align:center;" ' +
                    'title="Click to preview / print this barcode">' + escapeHtml(p.barcode) + '</button>' +
                    '<div style="display:flex;align-items:center;gap:4px;flex-shrink:0;">' +
                    '<label style="font-size:.72rem;color:var(--text2);">Qty:</label>' +
                    '<input type="number" min="1" max="200" value="1" class="bc-qty-inp" data-pid="' + p.id + '" ' +
                    'data-barcode="' + p.barcode + '" data-name="' + (p.name || '').replace(/"/g, '&quot;') + '" ' +
                    'style="width:52px;padding:3px 6px;border:1.5px solid var(--border);border-radius:6px;font-size:.8rem;"/>' +
                    '</div>' +
                    '<button type="button" class="btn btn-secondary btn-sm" onclick="printWhBarcode(' + jsAttr(p.barcode) + ',' + jsAttr(p.name) + ')" title="Print just this product">Print</button>' +
                    '</div>'
                ).join('');
                updatePrintAllSelectedCount();
            }

            // Sticker label presets, keyed by how many print per row (matches how
            // sticker rolls are actually sold/labeled, e.g. "3 in 1 row"). cols = labels
            // printed per row; bar* controls JsBarcode's own rendered size; the
            // *FontSize values scale the product name / barcode-number text underneath
            // so tiny labels don't get text bigger than the label itself.
            const LABEL_SIZES = {
                r6: {
                    cols: 2,
                    barWidth: 2.4,
                    barHeight: 64,
                    barFontSize: 12,
                    nameFontSize: 10,
                    codeFontSize: 9
                },
                r5: {
                    cols: 3,
                    barWidth: 2.0,
                    barHeight: 55,
                    barFontSize: 10,
                    nameFontSize: 9,
                    codeFontSize: 8
                },
                r4: {
                    cols: 4,
                    barWidth: 1.8,
                    barHeight: 48,
                    barFontSize: 9,
                    nameFontSize: 8,
                    codeFontSize: 7
                },
                r3: {
                    cols: 5,
                    barWidth: 1.5,
                    barHeight: 38,
                    barFontSize: 8,
                    nameFontSize: 7,
                    codeFontSize: 6
                },
                r2: {
                    cols: 6,
                    barWidth: 1.2,
                    barHeight: 30,
                    barFontSize: 7,
                    nameFontSize: 6.5,
                    codeFontSize: 5.5
                },
            };

            async function doPrintAll() {
                const sizeKey = document.getElementById('print-label-size')?.value || 'r3';
                const size = LABEL_SIZES[sizeKey] || LABEL_SIZES.r3;

                // Only the ticked rows get printed — this is the whole point of the
                // checkboxes/Select All, so "Print" never silently prints the entire
                // catalog just because it happened to be the current search result.
                if (!printAllSelected.size) {
                    toast('Select at least one product first', 'warning');
                    return;
                }

                const items = [];
                document.querySelectorAll('.bc-qty-inp').forEach(inp => {
                    const pid = parseInt(inp.dataset.pid);
                    if (!printAllSelected.has(pid)) return;
                    const qty = Math.max(1, Math.min(200, parseInt(inp.value) || 1));
                    for (let i = 0; i < qty; i++) {
                        items.push({
                            barcode: inp.dataset.barcode,
                            name: inp.dataset.name
                        });
                    }
                });
                // A selected product can fall outside the CURRENT search filter (it was
                // ticked before searching for something else), so its qty input isn't in
                // the DOM right now — fall back to qty 1 for those from the full cached list.
                const visiblePids = new Set([...document.querySelectorAll('.bc-qty-inp')].map(i => parseInt(i.dataset.pid)));
                printAllProds.forEach(p => {
                    if (printAllSelected.has(p.id) && !visiblePids.has(p.id) && p.barcode) {
                        items.push({
                            barcode: p.barcode,
                            name: p.name
                        });
                    }
                });
                if (!items.length) {
                    toast('No items to print', 'error');
                    return;
                }

                toast('Rasterizing barcodes… please wait', 'default');
                try {
                    await ensureJsBarcodeLoaded();
                } catch (e) {
                    toast('Barcode library failed to load', 'error');
                    return;
                }

                // De-duplicate barcodes so we only rasterize each unique code once
                const unique = [...new Map(items.map(it => [it.barcode, it])).values()];
                const pngCache = {};
                let budgetDeadline = performance.now() + 50;

                // Render each unique barcode to a PNG using an offscreen SVG → canvas pipeline
                for (const it of unique) {
                    if (performance.now() >= budgetDeadline) {
                        await yieldToMain();
                        budgetDeadline = performance.now() + 50;
                    }
                    await new Promise(resolve => {
                        const tmpSvg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                        tmpSvg.style.cssText = 'position:absolute;left:-9999px;top:-9999px;';
                        document.body.appendChild(tmpSvg);
                        try {
                            JsBarcode(tmpSvg, it.barcode, {
                                format: 'CODE128',
                                width: size.barWidth,
                                height: size.barHeight,
                                displayValue: true,
                                fontSize: size.barFontSize,
                                margin: 8,
                                marginLeft: 8,
                                marginRight: 8,
                                background: '#ffffff',
                                lineColor: '#000000'
                            });
                        } catch (e) {
                            document.body.removeChild(tmpSvg);
                            resolve();
                            return;
                        }
                        svgToCanvasPng(tmpSvg, (png) => {
                            document.body.removeChild(tmpSvg);
                            if (png) pngCache[it.barcode] = png;
                            resolve();
                        });
                    });
                }

                // Build label cells using <img> tags (PNGs) — never raw SVG
                const COLS = size.cols;
                const cellWidthPct = (100 / COLS).toFixed(4) + '%';
                let rows = '';
                for (let i = 0; i < items.length; i += COLS) {
                    const chunk = items.slice(i, i + COLS);
                    while (chunk.length < COLS) chunk.push(null);
                    const cells = chunk.map(it => {
                        if (!it) return '<td style="width:' + cellWidthPct + ';padding:4px;"></td>';
                        const png = pngCache[it.barcode] || '';
                        return '<td style="width:' + cellWidthPct + ';padding:4px;text-align:center;vertical-align:top;border:1px dashed #ccc;">' +
                            (png ?
                                '<img src="' + png + '" style="max-width:100%;height:auto;display:block;margin:0 auto;image-rendering:crisp-edges;" alt="barcode"/>' :
                                '<div style="height:40px;line-height:40px;font-size:9px;color:#c00;">Error</div>'
                            ) +
                            '<div style="font-size:' + size.nameFontSize + 'px;font-weight:700;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;margin-top:2px;">' + (it.name || '').replace(/</g, '&lt;') + '</div>' +
                            '<div style="font-size:' + size.codeFontSize + 'px;color:#888;">' + (it.barcode || '').replace(/</g, '&lt;') + '</div>' +
                            '</td>';
                    }).join('');
                    rows += '<tr>' + cells + '</tr>';
                }

                const win = window.open('', '_blank');
                if (!win) {
                    toast('Pop-up blocked — allow pop-ups for printing', 'warning');
                    return;
                }
                win.document.write(
                    '<!DOCTYPE html><html><head><title>Barcode Labels</title>' +
                    '<style>*{margin:0;padding:0;box-sizing:border-box;}' +
                    'body{font-family:Arial,sans-serif;background:#fff;}' +
                    'table{width:100%;border-collapse:collapse;}' +
                    'img{image-rendering:-webkit-optimize-contrast;image-rendering:crisp-edges;}' +
                    '@media print{@page{margin:6mm;}}</style>' +
                    '</head><body>' +
                    '<table>' + rows + '</table>' +
                    receiptPrintScript() +
                    '</body></html>'
                );
                win.document.close();
                setTimeout(() => { try { if (win && !win.closed) { win.focus(); win.print(); } } catch(e){} }, 450);
                toast('Sent ' + items.length + ' label' + (items.length > 1 ? 's' : '') + ' to print', 'success');
                closeModal('print-all-modal');
            }

            // ════════════════════════════════════════════════
            // ════════════════════════════════════════════════
            // BARCODE SCANNER — Multi-method: BarcodeDetector → ZXing → jsQR
            // Handles: Code128, EAN-13, EAN-8, UPC-A, UPC-E, QR, Code39, Code93, ITF, PDF417
            // Works at any angle, any position, any distance
            // ════════════════════════════════════════════════
            // Camera scanner state
            let scanStream = null,
                scanInterval = null,
                scanCooldown = false;
            let _barcodeDetector = null,
                _zxingReader = null;
            let _scannerFacingMode = 'environment';
            let _scannerCurrentVideoId = null;
            let _scannerCurrentCanvasId = null;
            let _scannerCurrentOnResult = null;
            let _scannerTorchOn = false;

            // Init BarcodeDetector + lazy-load ZXing/jsQR when scanner is opened
            let _scanEnginesReady = null;
            async function initScanEngines() {
                if (_scanEnginesReady) return _scanEnginesReady;
                _scanEnginesReady = (async () => {
                    // 1. Native BarcodeDetector (Chrome/Edge/Android — handles ALL formats natively)
                    if ('BarcodeDetector' in window) {
                        try {
                            const supported = await BarcodeDetector.getSupportedFormats().catch(() => []);
                            const formats = supported.length > 0 ? supported : [
                                'code_128', 'ean_13', 'ean_8', 'upc_a', 'upc_e', 'qr_code',
                                'code_39', 'code_93', 'itf', 'pdf417', 'aztec', 'data_matrix'
                            ];
                            _barcodeDetector = new BarcodeDetector({ formats });
                        } catch (e) {
                            _barcodeDetector = null;
                        }
                    }

                    // 2. Lazy-load ZXing + jsQR fallback libraries only when camera scanner starts
                    try {
                        await ensureScanLibsLoaded();
                    } catch (e) {}

                    if (typeof ZXing !== 'undefined') {
                        try {
                            const hints = new Map();
                            if (ZXing.DecodeHintType) {
                                hints.set(ZXing.DecodeHintType.TRY_HARDER, true);
                                hints.set(ZXing.DecodeHintType.POSSIBLE_FORMATS, [
                                    ZXing.BarcodeFormat.CODE_128,
                                    ZXing.BarcodeFormat.EAN_13,
                                    ZXing.BarcodeFormat.EAN_8,
                                    ZXing.BarcodeFormat.UPC_A,
                                    ZXing.BarcodeFormat.UPC_E,
                                    ZXing.BarcodeFormat.CODE_39,
                                    ZXing.BarcodeFormat.CODE_93,
                                    ZXing.BarcodeFormat.ITF,
                                    ZXing.BarcodeFormat.PDF_417,
                                    ZXing.BarcodeFormat.QR_CODE,
                                    ZXing.BarcodeFormat.DATA_MATRIX,
                                    ZXing.BarcodeFormat.AZTEC,
                                ].filter(Boolean));
                            }
                            _zxingReader = new ZXing.BrowserMultiFormatReader(hints);
                        } catch (e) {
                            _zxingReader = null;
                        }
                    }
                })();
                return _scanEnginesReady;
            }

            // ── Core decode function — tries all 3 engines in order ──
            async function tryDecode(video, canvas) {
                const vw = video.videoWidth;
                const vh = video.videoHeight;
                if (!vw || !vh) return null;

                // Method 1: Native BarcodeDetector (fastest, any rotation, checksum-verified)
                if (_barcodeDetector) {
                    try {
                        const results = await _barcodeDetector.detect(video);
                        if (results && results.length > 0 && results[0].rawValue) {
                            return { text: results[0].rawValue, engine: 'native' };
                        }
                    } catch (e) {}
                }

                // Shared canvas snapshot — draw once, reuse for ZXing + jsQR
                let snapshotCanvas = canvas;
                if (!snapshotCanvas || typeof snapshotCanvas.getContext !== 'function') {
                    snapshotCanvas = document.createElement('canvas');
                }
                snapshotCanvas.width = vw;
                snapshotCanvas.height = vh;
                const ctx = snapshotCanvas.getContext('2d');
                ctx.drawImage(video, 0, 0, vw, vh);

                // Method 2: jsQR (QR codes — reliable, Reed-Solomon checksum verified)
                if (typeof jsQR !== 'undefined') {
                    try {
                        const imgData = ctx.getImageData(0, 0, vw, vh);
                        const code = jsQR(imgData.data, vw, vh, {
                            inversionAttempts: 'attemptBoth'
                        });
                        if (code && code.data) return { text: code.data, engine: 'jsqr' };
                    } catch (e) {}
                }

                // Method 3: ZXing decodeFromCanvas (handles Code128, EAN, UPC, QR, Code39, etc.)
                if (_zxingReader) {
                    try {
                        const result = await _zxingReader.decodeFromCanvas(snapshotCanvas);
                        if (result && result.getText()) {
                            return { text: result.getText(), engine: 'zxing' };
                        }
                    } catch (e) {
                        // NotFoundException is normal when no barcode is in view
                    }
                }

                return null;
            }

            // ── Camera Switcher & Torch Controls ──
            async function switchScannerCamera() {
                if (!scanStream) return;
                _scannerFacingMode = (_scannerFacingMode === 'environment') ? 'user' : 'environment';
                _scannerTorchOn = false;
                stopScanner();
                if (_scannerCurrentVideoId && _scannerCurrentOnResult) {
                    await startScanner(_scannerCurrentVideoId, _scannerCurrentCanvasId, _scannerCurrentOnResult, _scannerFacingMode);
                    toast('Switched to ' + (_scannerFacingMode === 'user' ? 'Front' : 'Back') + ' camera', 'info');
                }
            }

            async function toggleScannerTorch() {
                if (!scanStream) {
                    toast('Camera is not active', 'warning');
                    return;
                }
                const track = scanStream.getVideoTracks()[0];
                if (!track) return;
                const capabilities = (typeof track.getCapabilities === 'function') ? track.getCapabilities() : {};
                if (!capabilities.torch) {
                    toast('Flashlight / torch not supported on this camera/device', 'warning');
                    return;
                }
                try {
                    _scannerTorchOn = !_scannerTorchOn;
                    await track.applyConstraints({
                        advanced: [{ torch: _scannerTorchOn }]
                    });
                    toast(_scannerTorchOn ? 'Flashlight ON' : 'Flashlight OFF', 'info');
                } catch(e) {
                    toast('Flashlight error: ' + e.message, 'error');
                }
            }

            // ── Start camera scanner ──
            async function startScanner(videoId, canvasId, onResult, preferredFacingMode) {
                if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                    const isSecure = window.isSecureContext;
                    if (!isSecure) {
                        toast('Camera needs a secure (https://) connection — this page loaded over http://. Use manual entry below, or ask your admin to enable HTTPS.', 'error');
                    } else {
                        toast('Camera not supported on this browser — use manual entry below', 'warning');
                    }
                    return;
                }

                _scannerCurrentVideoId = videoId;
                _scannerCurrentCanvasId = canvasId;
                _scannerCurrentOnResult = onResult;
                if (preferredFacingMode) _scannerFacingMode = preferredFacingMode;
                // Warm scanner decode engines in parallel with camera stream acquisition
                initScanEngines();

                try {
                    let stream;
                    try {
                        stream = await navigator.mediaDevices.getUserMedia({
                            video: {
                                facingMode: {
                                    ideal: _scannerFacingMode
                                },
                                width: {
                                    ideal: 1280,
                                    min: 640
                                },
                                height: {
                                    ideal: 720,
                                    min: 480
                                },
                                advanced: [{
                                    focusMode: 'continuous'
                                }]
                            }
                        });
                    } catch (e) {
                        // Fallback: any camera with relaxed constraints
                        stream = await navigator.mediaDevices.getUserMedia({
                            video: true
                        });
                    }
                    scanStream = stream;

                    const video = document.getElementById(videoId);
                    if (!video) {
                        stream.getTracks().forEach(t => t.stop());
                        return;
                    }
                    video.srcObject = stream;
                    video.setAttribute('playsinline', 'true');
                    video.muted = true;

                    // Wait for video to actually start playing with valid dimensions
                    await new Promise((resolve, reject) => {
                        const timeout = setTimeout(() => reject(new Error('Video timeout')), 10000);
                        const check = () => {
                            if (video.readyState >= 2 && video.videoWidth > 0 && video.videoHeight > 0) {
                                clearTimeout(timeout);
                                resolve();
                            } else {
                                video.play().catch(() => {});
                                setTimeout(check, 100);
                            }
                        };
                        video.addEventListener('loadedmetadata', check, {
                            once: true
                        });
                        video.addEventListener('canplay', check, {
                            once: true
                        });
                        video.play().catch(() => {});
                        setTimeout(check, 300);
                    }).catch(() => {});

                    let offscreen = canvasId ? document.getElementById(canvasId) : null;
                    if (!offscreen || typeof offscreen.getContext !== 'function') {
                        offscreen = document.createElement('canvas');
                        offscreen.style.display = 'none';
                    }

                    scanCooldown = false;
                    let _zxingActive = false;
                    let _lastSeenCode = null;
                    let _lastSeenTime = 0;

                    scanInterval = setInterval(async () => {
                        if (scanCooldown) return;
                        if (video.readyState < 2 || !video.videoWidth || !video.videoHeight) return;
                        if (_zxingActive) return;
                        _zxingActive = true;
                        try {
                            const res = await tryDecode(video, offscreen);
                            if (res && res.text) {
                                const code = res.text.trim();
                                const now = Date.now();
                                const isVerified = (res.engine === 'native' || res.engine === 'jsqr' || (res.engine === 'zxing' && code.length >= 3));
                                const isMatch = (code === _lastSeenCode && (now - _lastSeenTime) < 1000);
                                _lastSeenCode = code;
                                _lastSeenTime = now;

                                if ((isVerified || isMatch) && !scanCooldown) {
                                    scanCooldown = true;
                                    _lastSeenCode = null;
                                    _lastSeenTime = 0;
                                    onResult(code);
                                }
                            }
                        } catch (e) {
                            // ignore decode errors
                        } finally {
                            _zxingActive = false;
                        }
                    }, 220);

                } catch (e) {
                    if (e.name === 'NotAllowedError') {
                        toast('Camera permission denied — use manual entry below', 'warning');
                    } else if (e.name === 'NotFoundError') {
                        toast('No camera found — use manual entry below', 'warning');
                    } else {
                        toast('Camera error: ' + e.message, 'error');
                    }
                }
            }

            function stopScanner() {
                if (scanInterval) {
                    clearInterval(scanInterval);
                    scanInterval = null;
                }
                if (scanStream) {
                    scanStream.getTracks().forEach(t => t.stop());
                    scanStream = null;
                }
                _scannerTorchOn = false;
                scanCooldown = false;
            }

            function resumeScanning(ms) {
                setTimeout(() => {
                    if (scanStream) scanCooldown = false;
                }, ms || 1800);
            }

            // ── DASHBOARD SCANNER ──
            // Ensure a hidden canvas exists for the dash scanner (ZXing needs it)
            function ensureDashScanCanvas() {
                let c = document.getElementById('dash-scan-canvas');
                if (!c) {
                    c = document.createElement('canvas');
                    c.id = 'dash-scan-canvas';
                    c.style.display = 'none';
                    const modal = document.getElementById('dash-scan-modal');
                    if (modal) modal.appendChild(c);
                    else document.body.appendChild(c);
                }
                return c;
            }

            function openDashScan() {
                // Stop any running scanner before opening a new one
                stopScanner();
                openModal('dash-scan-modal');
                updateScanCartCount();
                hideDashScanNotFoundAction();
                ensureDashScanCanvas();
                const statusEl = document.getElementById('dash-scan-status');
                if (statusEl) statusEl.textContent = 'Point at any barcode — Code128, QR, EAN, UPC all supported';
                startScanner('dash-scan-video', 'dash-scan-canvas', code => {
                    let barcode = code.trim();
                    try {
                        const d = JSON.parse(code);
                        barcode = (d.barcode || code).trim();
                    } catch (e) {}
                    barcode = barcode.replace(/[\s\r\n\t]/g, '');
                    if (!barcode) {
                        resumeScanning(800);
                        return;
                    }
                    if (statusEl) statusEl.textContent = 'Looking up: ' + barcode;
                    apiGet('get_product_by_barcode', {
                        barcode
                    }).then(r => {
                        if (isOfflineResult(r)) {
                            if (statusEl) statusEl.textContent = 'Offline — can\'t verify this item against the catalog right now';
                            toast('Offline — showing/adding items works from what\'s already loaded, but a brand-new barcode can\'t be checked until you\'re back online', 'warning');
                            resumeScanning(2200);
                            return;
                        }
                        if (!r?.success) {
                            handleDashScanNotFound(barcode, statusEl);
                            return;
                        }
                        const p = r.data;
                        hideDashScanNotFoundAction();
                        // Ensure product is in allProds so addToCart can find it
                        if (!allProds.find(x => x.id == p.id)) allProds.push(p);
                        const addQty = scanUnitQty(p);
                        addToCart(p.id, addQty);
                        updateScanCartCount();
                        if (statusEl) statusEl.textContent = 'Added: ' + p.name + (addQty > 1 ? ' ×' + addQty : '') + ' — ready for next scan';
                        toast('Added: ' + p.name + (addQty > 1 ? ' ×' + addQty : ''), 'success');
                        resumeScanning(1800);
                    }).catch(() => {
                        if (statusEl) statusEl.textContent = 'Network error — try again';
                        resumeScanning(2000);
                    });
                });
            }

            // Genuinely not in this store's catalog (as opposed to a misread — the
            // confirm-before-accept check in startScanner already filters most of
            // those out before we ever get here). Rather than a dead-end "try next
            // item", quietly try the same public product database the Add Product
            // form uses, and always surface a one-tap way to add it as new — no
            // reason to make the cashier walk back to Products just to register an
            // item they're holding right now.
            let _lastNotFoundBarcode = null;

            async function handleDashScanNotFound(barcode, statusEl) {
                _lastNotFoundBarcode = barcode;
                const actionsEl = document.getElementById('dash-scan-notfound-actions');
                if (actionsEl) actionsEl.style.display = '';
                toast('Not found: ' + barcode, 'error');
                if (statusEl) statusEl.textContent = 'Checking product database…';
                let known = null;
                try {
                    const ext = await apiGet('lookup_barcode_external', {
                        barcode
                    });
                    if (ext?.success && ext.data?.name) known = ext.data.name;
                } catch (e) {}
                if (statusEl) {
                    statusEl.textContent = known ?
                        'Not in this store yet — recognized as "' + known + '" — tap below to add it' :
                        'Not found — tap below to add as new, or try next item';
                }
                resumeScanning(2200);
            }

            function hideDashScanNotFoundAction() {
                _lastNotFoundBarcode = null;
                const actionsEl = document.getElementById('dash-scan-notfound-actions');
                if (actionsEl) actionsEl.style.display = 'none';
            }

            // Hands a scanned-but-unrecognized barcode straight to the Add Product
            // form — prefills the barcode field and runs the same external-database
            // autofill the manual "scan into barcode field" flow uses, so Name/
            // Brand/Description/Unit come pre-populated whenever that lookup knows it.
            function addNewProductFromScan(barcode) {
                if (!barcode) return;
                closeDashScan();
                openAddModal();
                const inp = document.getElementById('p-barcode');
                if (inp) {
                    inp.value = barcode;
                    inp.dispatchEvent(new Event('input'));
                }
                onBarcodeFieldChange();
                autofillFromScannedBarcode(barcode);
                document.getElementById('p-name')?.focus();
            }

            function updateScanCartCount() {
                const cnt = (typeof cart !== 'undefined') ? cart.reduce((s, c) => s + c.qty, 0) : 0;
                const el = document.getElementById('scan-cart-count');
                if (el) el.textContent = cnt;
            }

            function closeDashScan() {
                stopScanner();
                closeModal('dash-scan-modal');
            }

            function dashManualLookup() {
                const bc = document.getElementById('dash-manual-bc')?.value.trim();
                if (!bc) return;
                let barcode = bc.replace(/[\s\r\n\t]/g, '');
                try {
                    const d = JSON.parse(bc);
                    barcode = (d.barcode || bc).trim();
                } catch (e) {}
                apiGet('get_product_by_barcode', {
                    barcode
                }).then(r => {
                    if (!r?.success) {
                        handleDashScanNotFound(barcode, document.getElementById('dash-scan-status'));
                        return;
                    }
                    const p = r.data;
                    hideDashScanNotFoundAction();
                    if (!allProds.find(x => x.id == p.id)) allProds.push(p);
                    const addQty = scanUnitQty(p);
                    addToCart(p.id, addQty);
                    updateScanCartCount();
                    document.getElementById('dash-manual-bc').value = '';
                    toast('Added: ' + p.name + (addQty > 1 ? ' ×' + addQty : ''), 'success');
                });
            }

            // ════════════════════════════════════════════════
            // DRAGGABLE SCANNER BUTTON
            // ════════════════════════════════════════════════
            // ── POS AUDIO CONFIRMATION BEEP (Web Audio API) ──
            function playScanBeep() {
                try {
                    const AudioCtx = window.AudioContext || window.webkitAudioContext;
                    if (!AudioCtx) return;
                    const ctx = window._scanAudioCtx || (window._scanAudioCtx = new AudioCtx());
                    if (ctx.state === 'suspended') ctx.resume();
                    const osc = ctx.createOscillator();
                    const gain = ctx.createGain();
                    osc.type = 'sine';
                    osc.frequency.setValueAtTime(1900, ctx.currentTime);
                    gain.gain.setValueAtTime(0.14, ctx.currentTime);
                    gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.12);
                    osc.connect(gain);
                    gain.connect(ctx.destination);
                    osc.start();
                    osc.stop(ctx.currentTime + 0.13);
                } catch (e) {}
            }

            // ── IN-CART CAMERA SCANNER ──
            let _cartCameraActive = false;

            function toggleCartCameraScanner() {
                if (_cartCameraActive) {
                    closeCartCameraScanner();
                } else {
                    openCartCameraScanner();
                }
            }

            function openCartCameraScanner() {
                const panel = document.getElementById('cart-camera-panel');
                const btnText = document.getElementById('cart-camera-btn-text');
                if (!panel) return;
                panel.style.display = 'block';
                _cartCameraActive = true;
                if (btnText) btnText.textContent = 'Close Camera';
                const statusEl = document.getElementById('cart-scan-status');
                if (statusEl) statusEl.textContent = 'Point camera at product barcode...';

                // Stop any previous scanner stream before starting cart scanner
                stopScanner();

                // Ensure offscreen canvas exists for frame decode
                let offscreen = document.getElementById('cart-scan-canvas');
                if (!offscreen) {
                    offscreen = document.createElement('canvas');
                    offscreen.id = 'cart-scan-canvas';
                    offscreen.style.display = 'none';
                    document.body.appendChild(offscreen);
                }

                startScanner('cart-scan-video', 'cart-scan-canvas', code => {
                    let barcode = code.trim();
                    try {
                        const d = JSON.parse(code);
                        barcode = (d.barcode || code).trim();
                    } catch (e) {}
                    barcode = barcode.replace(/[\s\r\n\t]/g, '');
                    if (!barcode) {
                        resumeScanning(800);
                        return;
                    }
                    if (statusEl) statusEl.textContent = 'Looking up ' + barcode + '...';

                    apiGet('get_product_by_barcode', { barcode }).then(r => {
                        if (isOfflineResult(r)) {
                            if (statusEl) statusEl.textContent = 'Offline - item not in local cache';
                            toast('Offline - cannot verify new barcode right now', 'warning');
                            resumeScanning(1800);
                            return;
                        }
                        if (!r?.success) {
                            if (statusEl) statusEl.textContent = 'Barcode not found: ' + barcode;
                            toast('Product not found: ' + barcode, 'error');
                            resumeScanning(1600);
                            return;
                        }
                        const p = r.data;
                        if (!allProds.find(x => x.id == p.id)) allProds.push(p);
                        const addQty = scanUnitQty(p);
                        const ex = cart.find(c => c.product_id === p.id && (c.stock_source || 'store') === 'store');
                        addToCart(p.id, addQty);
                        playScanBeep();
                        const finalQty = ex ? ex.qty : addQty;
                        if (statusEl) statusEl.textContent = p.name + ' (Qty: ' + finalQty + ')';
                        toast(p.name + ' ×' + finalQty + ' in cart', 'success');
                        resumeScanning(850);
                    }).catch(() => {
                        if (statusEl) statusEl.textContent = 'Lookup error - try again';
                        resumeScanning(1500);
                    });
                });
            }

            function closeCartCameraScanner() {
                const panel = document.getElementById('cart-camera-panel');
                const btnText = document.getElementById('cart-camera-btn-text');
                if (panel) panel.style.display = 'none';
                if (btnText) btnText.textContent = 'Camera Scan';
                _cartCameraActive = false;
                stopScanner();
            }

            function initDraggableScanner() {
                const el = document.getElementById('scanner-float');
                if (!el) return;
                let dragging = false,
                    startX, startY, origL, origT, moved = false;

                function pointerStart(cx, cy) {
                    dragging = true;
                    moved = false;
                    startX = cx;
                    startY = cy;
                    const r = el.getBoundingClientRect();
                    origL = r.left;
                    origT = r.top;
                    el.style.right = 'auto';
                    el.style.bottom = 'auto';
                    el.style.left = origL + 'px';
                    el.style.top = origT + 'px';
                }

                function pointerMove(cx, cy) {
                    if (!dragging) return;
                    const dx = cx - startX,
                        dy = cy - startY;
                    if (Math.abs(dx) > 4 || Math.abs(dy) > 4) moved = true;
                    const maxL = window.innerWidth - el.offsetWidth;
                    const maxT = window.innerHeight - el.offsetHeight;
                    el.style.left = Math.max(0, Math.min(maxL, origL + dx)) + 'px';
                    el.style.top = Math.max(0, Math.min(maxT, origT + dy)) + 'px';
                }

                function pointerEnd() {
                    dragging = false;
                }

                el.addEventListener('mousedown', e => {
                    if (e.button !== 0) return;
                    pointerStart(e.clientX, e.clientY);
                });
                document.addEventListener('mousemove', e => pointerMove(e.clientX, e.clientY));
                document.addEventListener('mouseup', pointerEnd);

                el.addEventListener('touchstart', e => {
                    if (e.touches && e.touches[0]) pointerStart(e.touches[0].clientX, e.touches[0].clientY);
                }, {
                    passive: true
                });
                document.addEventListener('touchmove', e => {
                    if (dragging && e.touches && e.touches[0]) {
                        pointerMove(e.touches[0].clientX, e.touches[0].clientY);
                    }
                }, {
                    passive: true
                });
                document.addEventListener('touchend', pointerEnd);

                el.addEventListener('click', e => {
                    if (moved) {
                        e.preventDefault();
                        e.stopPropagation();
                    }
                }, true);
            }

            // ════════════════════════════════════════════════
            // WAREHOUSE PAGE
            // ════════════════════════════════════════════════
            let whProds = [],
                whFilter = 'all',
                whFilteredList = [];

            function warehouseInit() {
                if (cur_page !== 'warehouse') return;
                apiGet('get_settings').then(s => {
                    setAppCurrency(s?.data?.currency);
                });
                loadWhProducts();
                loadWhLog();
                loadAlertBanner();
            }

            function loadWhProducts(force = false) {
                if (force) invalidateProdCache();

                // Instant paint from cache!
                if (!force && _prodCache.data?.data && Array.isArray(_prodCache.data.data) && _prodCache.data.data.length > 0) {
                    whProds = _prodCache.data.data;
                    updateWhStats();
                    renderWhProducts();
                }

                apiGetProducts(force, (fresh) => {
                    if (fresh?.success && Array.isArray(fresh.data)) {
                        whProds = fresh.data;
                        updateWhStats();
                        renderWhProducts();
                    }
                }).then(r => {
                    if (!r?.success || !Array.isArray(r.data)) return;
                    whProds = r.data;
                    updateWhStats();
                    renderWhProducts();
                });
            }

            function updateWhStats() {
                const total = whProds.length;
                // Uses store_quantity — the same figure shown in the "Store" column and
                // relied on by the Low Stock / Out of Stock filter pills below — instead
                // of the legacy `quantity` field, which can drift from it.
                // FIX: this used to require sq > 0, which silently excluded every
                // Out-of-Stock item (sq === 0) from the count — so a shelf that's
                // completely empty for 5 products showed "Low Stock: 0" right next to
                // 5 rows tagged "Out of Stock" on the same page. Out of stock IS the most
                // urgent form of low stock, so it's included here now.
                const low = whProds.filter(p => {
                    const sq = p.store_quantity !== undefined ? p.store_quantity : p.quantity;
                    return sq <= (p.low_stock_threshold ?? 5);
                }).length;
                // FIX: this used to be price (selling price) × quantity (the legacy,
                // largely-unused field) — selling price isn't "cost", and `quantity`
                // drifts to 0 once a product uses the store/warehouse split, which is
                // why this showed ₱0.00 even with thousands of units on hand. Now uses
                // the real Cost Price field × units actually on hand across BOTH
                // locations (store + warehouse) — a true at-cost inventory valuation.
                // Products with no Cost Price set yet contribute ₱0 for themselves only
                // (not the whole total), so it's safe to fill these in gradually.
                const value = whProds.reduce((s, p) => {
                    const cost = parseFloat(p.cost_price);
                    if (isNaN(cost)) return s;
                    const sq = p.store_quantity !== undefined ? p.store_quantity : p.quantity;
                    const wq = p.warehouse_quantity ?? 0;
                    return s + cost * (sq + wq);
                }, 0);
                const missingCost = whProds.filter(p => p.cost_price === null || p.cost_price === undefined || p.cost_price === '').length;
                // FIX: a strict 7-day window meant this almost always read 0 for a
                // small store restocking every week or two — not wrong, just not useful
                // as an early warning. 30 days gives enough lead time to actually mark
                // it down or bundle it before it expires. Comparing plain YYYY-MM-DD
                // strings (not Date objects) also avoids a timezone off-by-one where a
                // product expiring "today" could fall just outside the window.
                const todayStr = new Date().toISOString().slice(0, 10);
                const in30 = new Date();
                in30.setDate(in30.getDate() + 30);
                const in30Str = in30.toISOString().slice(0, 10);
                const expiring = whProds.filter(p => {
                    const eff = p.expiry_date || p.next_batch_expiry;
                    if (!eff) return false;
                    const expStr = String(eff).slice(0, 10);
                    return expStr >= todayStr && expStr <= in30Str;
                }).length;
                document.getElementById('wh-total').textContent = fmtQty(total);
                document.getElementById('wh-low').textContent = fmtQty(low);
                document.getElementById('wh-value').textContent = fmt(value) + (missingCost ? ' *' : '');
                const valSub = document.getElementById('wh-value-sub');
                if (valSub) valSub.textContent = missingCost ? ('at cost · * ' + missingCost + ' product(s) missing a Cost Price') : 'at cost price';
                document.getElementById('wh-expiring').textContent = fmtQty(expiring);
                const expSub = document.getElementById('wh-expiring-sub');
                if (expSub) expSub.textContent = 'within 30 days';
            }

            function setWhFilter(f, btn) {
                whFilter = f;
                document.querySelectorAll('#wh-filter-pills .cat-pill').forEach(b => b.classList.remove('active'));
                if (btn) btn.classList.add('active');
                renderWhProducts();
            }

            // Splits a raw piece count into { cases, bundles, pcs } using this product's
            // configured Case/Bundle sizes (case_qty/pack_qty) — largest unit first.
            // Single source of truth for "how many cases/bundles/pcs is this total",
            // shared by the Warehouse table display (formatUnitBreakdown, below) AND the
            // Add/Edit Product form, which used to re-flatten every saved quantity back
            // into a single "Loose Pcs" number on every edit, losing whatever Cases/
            // Bundles split was originally entered (e.g. "24 Cases" would reappear as
            // "0 Cases, 2880 Loose Pcs" the next time the product was opened).
            function splitQtyIntoUnits(qty, p) {
                qty = parseInt(qty) || 0;
                const caseQty = parseInt(p.case_qty) || 0;
                const packQty = parseInt(p.pack_qty) || 0;
                let remaining = qty;
                let cases = 0,
                    bundles = 0;
                if (caseQty > 0) {
                    cases = Math.floor(remaining / caseQty);
                    remaining -= cases * caseQty;
                }
                if (packQty > 0) {
                    bundles = Math.floor(remaining / packQty);
                    remaining -= bundles * packQty;
                }
                return {
                    cases,
                    bundles,
                    pcs: remaining
                };
            }

            // Converts a raw piece count into "X case(s) + Y bundle(s) + Z pcs" for
            // display — e.g. a warehouse count of 2880 pcs on a 120-pcs case reads as
            // "24 cases" instead of a bare number. Falls back to plain "N pcs" for any
            // product that hasn't configured Bundle/Case tiers. Purely a display
            // transformation — the underlying stored value is always the raw pcs total.
            function formatUnitBreakdown(qty, p) {
                const {
                    cases,
                    bundles,
                    pcs
                } = splitQtyIntoUnits(qty, p);
                const caseQty = parseInt(p.case_qty) || 0;
                const packQty = parseInt(p.pack_qty) || 0;
                if (!caseQty && !packQty) return (parseInt(qty) || 0) + ' pcs';
                const parts = [];
                if (cases > 0) parts.push(cases + ' case' + (cases === 1 ? '' : 's'));
                if (bundles > 0) parts.push(bundles + ' bundle' + (bundles === 1 ? '' : 's'));
                if (pcs > 0 || !parts.length) parts.push(pcs + ' pcs');
                return parts.join(' + ');
            }

            function getExpiryStatus(expiry_date) {
                if (!expiry_date) return null;
                const today = new Date();
                today.setHours(0, 0, 0, 0);
                const exp = new Date(expiry_date);
                exp.setHours(0, 0, 0, 0);
                const diff = Math.ceil((exp - today) / (1000 * 60 * 60 * 24));
                if (diff < 0) return {
                    label: 'EXPIRED',
                    cls: 'expired',
                    days: diff
                };
                if (diff <= 3) return {
                    label: diff === 0 ? 'Expires TODAY' : 'Expires in ' + diff + 'd',
                    cls: 'critical',
                    days: diff
                };
                if (diff <= 7) return {
                    label: 'Expires in ' + diff + 'd',
                    cls: 'soon',
                    days: diff
                };
                if (diff <= 30) return {
                    label: 'Expires in ' + diff + 'd',
                    cls: 'upcoming',
                    days: diff
                };
                return {
                    label: exp.toLocaleDateString('en', {
                        month: 'short',
                        day: 'numeric',
                        year: 'numeric'
                    }),
                    cls: 'ok',
                    days: diff
                };
            }

            let _whSuggestTimer = null;
            function hideWhSearchSuggestSoon() {
                clearTimeout(_whSuggestTimer);
                _whSuggestTimer = setTimeout(() => {
                    const box = document.getElementById('wh-search-suggest');
                    if (box) box.style.display = 'none';
                }, 220);
            }

            function selectWhSearchProduct(name) {
                const inp = document.getElementById('wh-search');
                if (inp) {
                    inp.value = name;
                }
                const box = document.getElementById('wh-search-suggest');
                if (box) {
                    box.style.display = 'none';
                    box.innerHTML = '';
                }
                renderWhProducts();
            }

            function onWhSearchInput(el) {
                renderWhProducts();
                const box = document.getElementById('wh-search-suggest');
                if (!box) return;
                const val = (el ? el.value : (document.getElementById('wh-search')?.value || '')).trim();
                if (!val) {
                    box.style.display = 'none';
                    box.innerHTML = '';
                    return;
                }
                const prods = Array.isArray(whProds) && whProds.length ? whProds : [];
                const matches = getProductSuggestions(prods, val, 8);
                if (!matches.length) {
                    box.style.display = 'none';
                    box.innerHTML = '';
                    return;
                }
                box.innerHTML = matches.map(p => {
                    const sq = p.store_quantity !== undefined ? p.store_quantity : (p.quantity ?? 0);
                    const wq = p.warehouse_quantity ?? 0;
                    return '<div class="search-suggest-item" onmousedown="selectWhSearchProduct(' + jsAttr(p.name) + ')">' +
                        '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">' +
                            '<span style="font-weight:600;color:var(--text);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + escapeHtml(p.name) + '</span>' +
                            (p.brand ? '<span style="font-size:.75rem;color:var(--text2);white-space:nowrap;">' + escapeHtml(p.brand) + '</span>' : '') +
                        '</div>' +
                        '<div style="font-size:.74rem;color:var(--text3);margin-top:2px;display:flex;gap:8px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' +
                            '<span>Store: ' + sq + '</span>' +
                            '<span>WH: ' + wq + '</span>' +
                            (p.supplier ? '<span>' + escapeHtml(p.supplier) + '</span>' : '') +
                            (p.barcode ? '<span>SKU: ' + escapeHtml(p.barcode) + '</span>' : '') +
                        '</div>' +
                    '</div>';
                }).join('');
                box.style.display = 'block';
            }

            function renderWhProducts() {
                const q = (document.getElementById('wh-search')?.value || '').toLowerCase();
                const today = new Date();
                today.setHours(0, 0, 0, 0);
                const in30 = new Date(today);
                in30.setDate(today.getDate() + 30);

                let list = whProds.filter(p => {
                    if (q) {
                        const hit = p.name.toLowerCase().includes(q) ||
                            (p.barcode || '').toLowerCase().includes(q) ||
                            (p.brand || '').toLowerCase().includes(q) ||
                            (p.supplier || '').toLowerCase().includes(q);
                        if (!hit) return false;
                    }
                    // store_quantity is what the table's "Store" column actually shows, so the
                    // filter pills must key off the same field — otherwise a product can look
                    // "Low Stock" in the table but never appear when that pill is clicked (or
                    // vice versa) whenever the legacy `quantity` field has drifted from it.
                    const sq = p.store_quantity !== undefined ? p.store_quantity : p.quantity;
                    if (whFilter === 'low') return sq > 0 && sq <= (p.low_stock_threshold ?? 5);
                    if (whFilter === 'out') return sq == 0;
                    if (whFilter === 'expiring') {
                        const effExp = p.expiry_date || p.next_batch_expiry;
                        if (!effExp) return false;
                        const exp = new Date(effExp);
                        return exp >= today && exp <= in30;
                    }
                    if (whFilter === 'expired') {
                        const effExp = p.expiry_date || p.next_batch_expiry;
                        if (!effExp) return false;
                        return new Date(effExp) < today;
                    }
                    return true;
                });
                whFilteredList = list; // captured for the "Export to Excel" button — exports exactly what's on screen

                const body = document.getElementById('wh-body');
                const empty = document.getElementById('wh-empty');
                if (!list.length) {
                    body.innerHTML = '';
                    empty.style.display = 'block';
                    return;
                }
                empty.style.display = 'none';

                body.innerHTML = list.map(p => {
                    const effExp = p.expiry_date || p.next_batch_expiry;
                    const expSt = getExpiryStatus(effExp);
                    const expiryHTML = expSt ?
                        '<span class="expiry-' + expSt.cls + '">' + expSt.label + '</span>' :
                        '<span style="color:var(--text3);font-size:.78rem;">—</span>';

                    const storeQty = p.store_quantity !== undefined ? p.store_quantity : p.quantity;
                    const whQty = p.warehouse_quantity !== undefined ? p.warehouse_quantity : 0;
                    const threshold = p.low_stock_threshold ?? 5;

                    let statusHTML;
                    if (storeQty == 0) statusHTML = '<span class="status-pill status-out">Out of Stock</span>';
                    else if (storeQty <= threshold) statusHTML = '<span class="status-pill status-low">Low Store</span>';
                    else if (expSt && expSt.cls === 'expired') statusHTML = '<span class="status-pill status-expired">Expired</span>';
                    else if (expSt && (expSt.cls === 'critical' || expSt.cls === 'soon' || expSt.cls === 'upcoming')) statusHTML = '<span class="status-pill status-expiring">Expiring</span>';
                    else statusHTML = '<span class="status-pill status-ok">Good</span>';

                    const storeColor = storeQty <= 0 ? 'var(--danger)' : storeQty <= threshold ? 'var(--accent2)' : 'var(--green)';
                    const whColor = whQty <= 0 ? 'var(--text3)' : 'var(--green)';
                    // Explicit Cases / Bundle / Pcs columns for Store & Warehouse — same
                    // splitQtyIntoUnits() math that used to only feed the subtext under the
                    // single Store/Warehouse totals, now broken out into its own cells so
                    // each unit is readable at a glance instead of parsed out of a string.
                    const storeUnits = splitQtyIntoUnits(storeQty, p);
                    const whUnits = splitQtyIntoUnits(whQty, p);
                    const unitCell = (n, color) => '<td style="text-align:center;' + (color ? 'color:' + color + ';' : '') + '">' + (n > 0 ? n : '—') + '</td>';

                    // Adjustments: cumulative damaged / expired / customer-return totals for
                    // this product, from the Pull-Out & Returns log (inventory_adjustments) —
                    // separate from ordinary sales, so shrinkage is visible at a glance
                    // instead of buried inside the Store/Warehouse numbers. Blank when a
                    // product has never had one, so normal fast-movers don't get cluttered.
                    const dmg = parseInt(p.qty_damaged) || 0;
                    const exp2 = parseInt(p.qty_expired) || 0;
                    const retWrite = parseInt(p.qty_returned_writeoff) || 0;
                    const retStock = parseInt(p.qty_returned_restocked) || 0;
                    const adjChips = [];
                    if (dmg) adjChips.push('<span class="adj-chip adj-damaged" title="Damaged on delivery">Damaged: ' + dmg + '</span>');
                    if (exp2) adjChips.push('<span class="adj-chip adj-expired" title="Pulled out expired">Expired: ' + exp2 + '</span>');
                    if (retWrite) adjChips.push('<span class="adj-chip adj-writeoff" title="Customer returns written off">Returns (Write-off): ' + retWrite + '</span>');
                    if (retStock) adjChips.push('<span class="adj-chip adj-restocked" title="Customer returns put back into stock">Returns (Restocked): ' + retStock + '</span>');
                    const adjHTML = adjChips.length ? adjChips.join(' ') : '<span style="color:var(--text3);font-size:.75rem;">—</span>';

                    const deliveryHTML = (p.delivery_date ?
                            '<span style="font-size:.78rem;">' + p.delivery_date.slice(0, 10) + '</span>' :
                            '<span style="color:var(--text3);font-size:.78rem;">—</span>') +
                        (parseInt(p.batch_count) > 0 ?
                            '<div><button type="button" onclick="openWhProductDetails(' + p.id + ')" style="background:var(--surface2);border:none;border-radius:6px;padding:1px 6px;font-size:.68rem;cursor:pointer;color:var(--text2);margin-top:2px;" title="View batches, FEFO order">' + p.batch_count + (p.batch_count == 1 ? ' batch' : ' batches') + '</button></div>' :
                            '');

                    const restockDateHTML = p.last_restock_date ?
                        '<span style="font-size:.78rem;">' + p.last_restock_date.slice(0, 10) + '</span>' :
                        '<span style="color:var(--text3);font-size:.78rem;">—</span>';
                    const pulloutDateHTML = p.last_pullout_date ?
                        '<span style="font-size:.78rem;">' + p.last_pullout_date.slice(0, 10) + '</span>' :
                        '<span style="color:var(--text3);font-size:.78rem;">—</span>';

                    return '<tr>' +
                        '<td><div style="font-weight:600;font-size:.88rem;">' + p.name + '</div><div style="font-size:.72rem;color:var(--text3);">' + (p.category_name || '') + (p.brand ? ' · ' + p.brand : '') + '</div></td>' +
                        '<td><code style="font-size:.75rem;background:var(--surface2);padding:2px 6px;border-radius:5px;">' + (p.barcode || '—') + '</code></td>' +
                        unitCell(storeUnits.cases) + unitCell(storeUnits.bundles) + unitCell(storeUnits.pcs) +
                        '<td style="font-weight:700;font-size:.95rem;color:' + storeColor + ';">' + storeQty + '</td>' +
                        '<td><button type="button" class="btn btn-secondary btn-sm" onclick="openTransferModalFor(' + p.id + ')" title="Restock store from warehouse">Restock</button></td>' +
                        '<td><button type="button" class="btn btn-secondary btn-sm" onclick="openPulloutModal(' + p.id + ')" title="Pull-out from store, warehouse, or supplier">Pull-out</button></td>' +
                        unitCell(whUnits.cases) + unitCell(whUnits.bundles) + unitCell(whUnits.pcs) +
                        '<td style="font-weight:700;font-size:.95rem;color:' + whColor + ';">' + whQty + '</td>' +
                        '<td class="move-in">+' + (p.warehouse_in || 0) + '</td>' +
                        '<td>' + restockDateHTML + '</td>' +
                        '<td class="move-out">-' + (p.warehouse_out || 0) + '</td>' +
                        '<td>' + pulloutDateHTML + '</td>' +
                        '<td>' + adjHTML + '</td>' +
                        '<td>' + deliveryHTML + '</td>' +
                        '<td>' + expiryHTML + '</td>' +
                        '<td>' + statusHTML + '</td>' +
                        '<td style="display:flex;gap:5px;">' +
                        '<button type="button" class="btn btn-secondary btn-sm" onclick="openWhProductDetails(' + p.id + ')" title="View Complete Details">View</button>' +
                        '<button type="button" class="btn btn-secondary btn-sm" onclick="openEditModal(' + p.id + ')" title="Edit Product">Edit</button>' +
                        '<button type="button" class="btn btn-secondary btn-sm" onclick="openQuickRestockModal(' + p.id + ')" title="Quick Restock">+ Restock</button>' +
                        '<button type="button" class="btn btn-secondary btn-sm" onclick="openMoveModal(' + p.id + ',\'in\',\'warehouse\')" title="Warehouse In">Wh-In</button>' +
                        '</td>' +
                        '</tr>';
                }).join('');
            }

            // ── EXCEL EXPORT (SheetJS) ── shared helper: turns an array of row objects
            // into a downloadable .xlsx, used by both the Warehouse export and the
            // Product History export below.
            async function downloadRowsAsExcel(rows, headers, filename, sheetName) {
                if (!rows.length) {
                    toast('Nothing to export for the current filter', 'warning');
                    return;
                }
                try {
                    await ensureXlsxLoaded();
                } catch (e) {
                    toast('Excel library failed to load — check your connection', 'error');
                    return;
                }
                if (typeof XLSX === 'undefined') {
                    toast('Excel library failed to load — check your connection', 'error');
                    return;
                }
                const aoa = [headers, ...rows];
                const ws = XLSX.utils.aoa_to_sheet(aoa);
                const wb = XLSX.utils.book_new();
                XLSX.utils.book_append_sheet(wb, ws, sheetName || 'Sheet1');
                XLSX.writeFile(wb, filename);
            }

            function whStatusText(p) {
                const storeQty = p.store_quantity !== undefined ? p.store_quantity : p.quantity;
                const threshold = p.low_stock_threshold ?? 5;
                const expSt = getExpiryStatus(p.expiry_date || p.next_batch_expiry);
                if (storeQty == 0) return 'Out of Stock';
                if (storeQty <= threshold) return 'Low Store';
                if (expSt && expSt.cls === 'expired') return 'Expired';
                if (expSt && (expSt.cls === 'critical' || expSt.cls === 'soon' || expSt.cls === 'upcoming')) return 'Expiring';
                return 'Good';
            }

            function exportWhToExcel() {
                const headers = ['Product Name', 'Barcode', 'Brand', 'Supplier', 'Store Stock (pcs)', 'Store Stock (breakdown)',
                    'Warehouse Stock (pcs)', 'Warehouse Stock (breakdown)', 'WH-IN', 'Restocking Date', 'WH-OUT', 'Pull-out Date', 'Cost Price', 'Stock Value (at cost)',
                    'Damaged', 'Expired', 'Returned (write-off)', 'Returned (restocked)', 'Delivery Date', 'Expiry Date', 'Status'
                ];
                const rows = whFilteredList.map(p => {
                    const sq = p.store_quantity !== undefined ? p.store_quantity : p.quantity;
                    const wq = p.warehouse_quantity ?? 0;
                    const cost = parseFloat(p.cost_price);
                    const value = isNaN(cost) ? '' : (cost * (sq + wq)).toFixed(2);
                    return [
                        p.name,
                        p.barcode || '',
                        p.brand || '',
                        p.supplier || '',
                        sq,
                        formatUnitBreakdown(sq, p),
                        wq,
                        formatUnitBreakdown(wq, p),
                        p.warehouse_in ?? 0,
                        p.last_restock_date ? p.last_restock_date.slice(0, 10) : '',
                        p.warehouse_out ?? 0,
                        p.last_pullout_date ? p.last_pullout_date.slice(0, 10) : '',
                        isNaN(cost) ? '' : cost.toFixed(2),
                        value,
                        p.qty_damaged || 0,
                        p.qty_expired || 0,
                        p.qty_returned_writeoff || 0,
                        p.qty_returned_restocked || 0,
                        p.delivery_date ? p.delivery_date.slice(0, 10) : '',
                        (p.expiry_date || p.next_batch_expiry || '').slice(0, 10),
                        whStatusText(p)
                    ];
                });
                const stamp = new Date().toISOString().slice(0, 10);
                downloadRowsAsExcel(rows, headers, 'Warehouse_Inventory_' + stamp + '.xlsx', 'Inventory');
            }

            function loadWhLog() {
                apiGet('get_warehouse_log', {
                    limit: 30
                }).then(r => {
                    if (!r?.success) return;
                    const body = document.getElementById('wh-log-body');
                    const empty = document.getElementById('wh-log-empty');
                    if (!r.data.length) {
                        body.innerHTML = '';
                        empty.style.display = 'block';
                        return;
                    }
                    empty.style.display = 'none';
                    body.innerHTML = r.data.map(row => {
                        const isIn = row.qty_in > 0;
                        const qty = isIn ? row.qty_in : row.qty_out;
                        const showBreakdown = (row.case_qty || row.pack_qty) && qty > 0;
                        const breakdownHTML = showBreakdown ?
                            '<div style="font-size:.68rem;color:var(--text3);font-weight:400;">' + formatUnitBreakdown(qty, row) + '</div>' : '';
                        const eventDateHTML = row.event_date ? row.event_date.slice(0, 10) : '—';
                        const batchHTML = row.batch_id ?
                            '<span style="font-size:.74rem;color:var(--text3);" title="' + escapeHtml(row.batch_supplier || 'Delivery') + (row.batch_delivery_date ? ' · ' + row.batch_delivery_date.slice(0, 10) : '') + '">#' + row.batch_id + '</span>' :
                            '<span style="color:var(--text3);">—</span>';
                        return '<tr>' +
                            '<td style="font-weight:600;">' + (row.product_name || '—') + '</td>' +
                            '<td>' + (isIn ? '<span class="move-in">Stock In</span>' : '<span class="move-out">Stock Out</span>') + '</td>' +
                            '<td style="font-weight:700;">' + (isIn ? '+' + row.qty_in : '-' + row.qty_out) + breakdownHTML + '</td>' +
                            '<td style="font-size:.78rem;color:var(--text3);">' + (isIn ? eventDateHTML : '—') + '</td>' +
                            '<td style="font-size:.78rem;color:var(--text3);">' + (!isIn ? eventDateHTML : '—') + '</td>' +
                            '<td style="font-size:.78rem;color:var(--text3);">' + (row.delivery_date ? row.delivery_date.slice(0, 10) : '—') + '</td>' +
                            '<td>' + batchHTML + '</td>' +
                            '<td style="color:var(--text3);font-size:.82rem;">' + (row.note || '—') + '</td>' +
                            '<td style="font-size:.78rem;">' + (row.added_by || '—') + '</td>' +
                            '<td style="font-size:.75rem;color:var(--text3);">' + fmtDate(row.created_at) + '</td>' +
                            '</tr>';
                    }).join('');
                });
            }

            // ── DYNAMIC ALERT BANNER: low stock + expiring/expired, checked DAILY ──
            // Fixed to the "daily" window (expiring today or already expired) — there's
            // no toggle for the admin to dismiss or widen it. It's recomputed fresh from
            // the DB every time this loads, so it keeps showing every single day until
            // the admin actually resolves it via Quick Restock or Pull-Out/Adjust.
            function loadAlertBanner() {
                const el = document.getElementById('expiry-alerts');
                if (!el) return;
                apiGet('get_alert_products', {
                    timeframe: 'daily'
                }).then(r => {
                    if (!r?.success) return;
                    const lowStock = r.data.low_stock || [];
                    const expiring = r.data.expiring || [];
                    window._alertBannerProds = [...lowStock, ...expiring];
                    if (!lowStock.length && !expiring.length) {
                        el.innerHTML = '';
                        return;
                    }
                    const summary = 'Daily Alert: ' + lowStock.length + ' item(s) hit low stock limits and ' + expiring.length + ' item(s) are expiring today.';

                    // Products appearing in BOTH lists only get one row (low-stock takes
                    // priority for which action buttons are the primary ones).
                    const expiringOnly = expiring.filter(p => !lowStock.find(l => l.id === p.id));
                    const uniqueCount = lowStock.length + expiringOnly.length;

                    const rowsHtml = lowStock.map(p => alertRowHtml(p, 'low')).join('') +
                        expiringOnly.map(p => alertRowHtml(p, 'expiring')).join('');

                    el.innerHTML = '<div class="wh-alert-card">' +
                        '<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;padding:12px 16px;background:rgba(239,68,68,0.08);border-bottom:1px solid rgba(239,68,68,0.2);">' +
                            '<div style="display:flex;align-items:center;gap:8px;font-weight:700;font-size:0.92rem;color:var(--text);">' +
                                '' +
                                '<span>Daily Stock &amp; Expiry Alerts</span>' +
                            '</div>' +
                            '<span style="background:rgba(239,68,68,0.18);color:var(--danger,#ef4444);font-size:0.78rem;font-weight:600;padding:4px 10px;border-radius:6px;white-space:nowrap;">' +
                                uniqueCount + ' item' + (uniqueCount === 1 ? '' : 's') + ' • Scroll ↕' +
                            '</span>' +
                        '</div>' +
                        '<div style="padding:7px 16px;font-size:0.81rem;color:var(--text2);background:rgba(239,68,68,0.03);border-bottom:1px solid rgba(239,68,68,0.1);">' +
                            lowStock.length + ' item(s) hit low stock limits and ' + expiring.length + ' item(s) are expiring today.' +
                        '</div>' +
                        '<div class="table-wrap scroll-panel wh-alert-scroll" tabindex="0" aria-label="Product alerts list — scrollable with mouse or arrow keys" style="max-height:280px;overflow-y:auto !important;overflow-x:hidden;padding:0 16px;">' +
                            rowsHtml +
                        '</div>' +
                        '</div>';
                });
            }

            function alertRowHtml(p, kind) {
                const threshold = p.low_stock_threshold ?? 5;
                const qty = p.store_quantity !== undefined ? p.store_quantity : p.quantity;
                let info;
                if (kind === 'low') {
                    info = '<strong>' + escapeHtml(p.name) + '</strong> (Stock: ' + qty + ') - ' + (qty == 0 ? 'Out of Stock' : 'Hits Low Stock Limit (Threshold: ' + threshold + ')');
                } else {
                    const expSt = getExpiryStatus(p.expiry_date || p.next_batch_expiry);
                    info = '<strong>' + escapeHtml(p.name) + '</strong> - ' + (expSt?.label || 'Expiring soon');
                }
                return '<div class="alert-banner-row" style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:9px 0;border-top:1px solid rgba(255,255,255,0.06);">' +
                    '<div class="alert-banner-row-info">' + info + '</div>' +
                    '<div class="alert-banner-row-actions" style="display:flex;gap:6px;flex-shrink:0;">' +
                    '<button type="button" class="btn btn-primary btn-sm" onclick="openQuickRestockModal(' + p.id + ')">Quick Restock</button>' +
                    '<button type="button" class="btn btn-secondary btn-sm" onclick="openPulloutModal(' + p.id + ')">Pull-Out / Adjust</button>' +
                    '</div>' +
                    '</div>';
            }

            function findWhProdById(id) {
                return (typeof whProds !== 'undefined' && whProds.find(x => x.id == id)) ||
                       (typeof invProds !== 'undefined' && invProds.find(x => x.id == id)) ||
                       (typeof allProds !== 'undefined' && allProds.find(x => x.id == id)) ||
                       (typeof window._alertBannerProds !== 'undefined' && window._alertBannerProds.find(x => x.id == id)) || null;
            }

            // ── PRODUCT DETAILS MODAL (Warehouse) ──
            // Shows every field configurable in Add Product — pricing (incl. Promo),
            // packaging tiers, stock counts, expiry, brand/supplier/unit info — plus
            // that single product's own Recent Stock Movement feed (via
            // get_product_history filtered by product_id) so nothing about it has to be
            // hunted down across the Products page, Add Product form, and history modal.
            function openWhProductDetails(productId) {
                const p = findWhProdById(productId);
                if (!p) {
                    toast('Product not found', 'error');
                    return;
                }
                openModal('wh-details-modal');
                const body = document.getElementById('wh-details-body');
                if (!body) return;

                const storeQty = p.store_quantity !== undefined ? p.store_quantity : p.quantity;
                const whQty = p.warehouse_quantity ?? 0;
                const promoInfo = getPromoInfo(p);
                const priceHTML = promoInfo.active ?
                    '<span style="text-decoration:line-through;color:var(--text3);">' + CUR + promoInfo.price.toFixed(2) + '</span> <span style="color:#e74c3c;font-weight:700;">' + CUR + promoInfo.promo.toFixed(2) + '</span> <span class="badge" style="background:#e74c3c;color:#fff;">PROMO</span>' :
                    CUR + parseFloat(p.price || 0).toFixed(2);
                const expSt = getExpiryStatus(p.expiry_date || p.next_batch_expiry);
                const expiryHTML = expSt ? '<span class="expiry-' + expSt.cls + '">' + expSt.label + '</span>' : '—';

                const row = (label, value) => value ?
                    '<div style="display:flex;justify-content:space-between;gap:12px;padding:6px 0;border-bottom:1px solid var(--border);font-size:.85rem;"><span style="color:var(--text3);">' + label + '</span><span style="font-weight:600;text-align:right;">' + value + '</span></div>' :
                    '';

                const img = p.has_image == 1 ?
                    '<img src="' + prodImgUrl(p.id, p.updated_at) + '" style="width:100%;max-width:160px;aspect-ratio:1;object-fit:cover;border-radius:var(--r-sm);display:block;margin:0 auto 12px;" data-fallback="blank" onerror="imgFallback(this)"/>' :
                    '';

                const costVal = parseFloat(p.cost_price);
                const hasCost = !isNaN(costVal);
                const stockValueHTML = hasCost ? CUR + (costVal * (storeQty + whQty)).toFixed(2) : '<span style="color:var(--text3);">not set</span>';

                // Cumulative shrinkage/return totals — computed server-side (see
                // get_products) from the Pull-Out & Returns log, so this reflects the
                // product's whole history, not just what's on the most recent page.
                const dmg = parseInt(p.qty_damaged) || 0;
                const exp2 = parseInt(p.qty_expired) || 0;
                const retWrite = parseInt(p.qty_returned_writeoff) || 0;
                const retStock = parseInt(p.qty_returned_restocked) || 0;
                const hasAnyAdjustment = dmg || exp2 || retWrite || retStock;

                body.innerHTML =
                    img +
                    '<div style="font-family:\'Poppins\',sans-serif;font-size:1.15rem;font-weight:600;text-align:center;margin-bottom:2px;">' + escapeHtml(p.name) + '</div>' +
                    (p.description ? '<div style="font-size:.8rem;color:var(--text3);text-align:center;margin-bottom:12px;">' + escapeHtml(p.description) + '</div>' : '<div style="margin-bottom:12px;"></div>') +
                    '<div style="font-family:\'Poppins\',sans-serif;font-style:italic;color:var(--text2);margin:10px 0 4px;">Pricing</div>' +
                    row('Selling Price', priceHTML) +
                    row('Bundle Price', p.pack_qty ? CUR + parseFloat(p.pack_price || 0).toFixed(2) + ' (' + p.pack_qty + ' pcs)' : '') +
                    row('Case Price', p.case_qty ? CUR + parseFloat(p.case_price || 0).toFixed(2) + ' (' + p.case_qty + ' pcs)' : '') +
                    row('Cost Price', hasCost ? CUR + costVal.toFixed(2) + ' /pc' : '<span style="color:var(--text3);">not set — edit product to add it</span>') +
                    '<div style="font-family:\'Poppins\',sans-serif;font-style:italic;color:var(--text2);margin:14px 0 4px;">Stock</div>' +
                    row('Store Stock', storeQty + ' pcs <span style="font-weight:400;color:var(--text3);">(' + formatUnitBreakdown(storeQty, p) + ')</span>') +
                    row('Warehouse Stock', whQty + ' pcs <span style="font-weight:400;color:var(--text3);">(' + formatUnitBreakdown(whQty, p) + ')</span>') +
                    row('Total Stock Value', stockValueHTML) +
                    row('Low Stock Threshold', p.low_stock_threshold ?? 5) +
                    row('Delivery Date', p.delivery_date ? p.delivery_date.slice(0, 10) : '') +
                    row('Last Restocking Date', p.last_restock_date ? p.last_restock_date.slice(0, 10) : '') +
                    row('Last Pull-out Date', p.last_pullout_date ? p.last_pullout_date.slice(0, 10) : '') +
                    row('Expiry Date', expiryHTML) +
                    row('Status', whStatusText(p)) +
                    '<div style="font-family:\'Poppins\',sans-serif;font-style:italic;color:var(--text2);margin:14px 0 4px;">Movement Summary (all-time)</div>' +
                    row('Total Restocked (in)', (parseInt(p.warehouse_in) || 0) + ' pcs') +
                    row('Total Removed (out)', (parseInt(p.warehouse_out) || 0) + ' pcs') +
                    (hasAnyAdjustment ? (
                        row('Damaged on Delivery', dmg ? dmg + ' pcs' : '') +
                        row('Pulled Out Expired', exp2 ? exp2 + ' pcs' : '') +
                        row('Customer Returns (written off)', retWrite ? retWrite + ' pcs' : '') +
                        row('Customer Returns (restocked)', retStock ? retStock + ' pcs' : '')
                    ) : '<div style="font-size:.8rem;color:var(--text3);padding:4px 0 2px;">No damaged, expired, or returned stock recorded for this product.</div>') +
                    '<div style="font-family:\'Poppins\',sans-serif;font-style:italic;color:var(--text2);margin:14px 0 4px;">Identification</div>' +
                    row('Barcode', p.barcode ? '<code>' + escapeHtml(p.barcode) + '</code>' : '') +
                    row('Bundle Barcode', p.pack_barcode ? '<code>' + escapeHtml(p.pack_barcode) + '</code>' : '') +
                    row('Case Barcode', p.case_barcode ? '<code>' + escapeHtml(p.case_barcode) + '</code>' : '') +
                    row('Category', p.category_name ? escapeHtml(p.category_name) : '') +
                    row('Brand', p.brand ? escapeHtml(p.brand) : '') +
                    row('Supplier', p.supplier ? escapeHtml(p.supplier) : '') +
                    row('Unit Type', p.unit_type ? escapeHtml(p.unit_type) + (p.unit_size ? ' (' + p.unit_size + ')' : '') : '') +
                    row('Auto-Convert Bundle/Case', p.auto_convert ? 'Enabled' : '') +
                    '<div style="font-family:\'Poppins\',sans-serif;font-style:italic;color:var(--text2);margin:14px 0 4px;">Batches <span style="font-size:.72rem;font-style:normal;color:var(--text3);">(FEFO — soonest-expiring first)</span></div>' +
                    '<div id="wh-details-batches"><div style="text-align:center;color:var(--text3);font-size:.8rem;padding:6px;">Loading…</div></div>' +
                    '<div style="font-family:\'Poppins\',sans-serif;font-style:italic;color:var(--text2);margin:14px 0 4px;">Delivery &amp; Movement History <span style="font-size:.72rem;font-style:normal;color:var(--text3);">(newest first)</span></div>' +
                    '<div id="wh-details-movement"><div style="text-align:center;color:var(--text3);font-size:.8rem;padding:10px;">Loading…</div></div>' +
                    '<div style="display:flex;gap:8px;margin-top:16px;">' +
                    '<button type="button" class="btn btn-primary btn-full" onclick="closeModal(\'wh-details-modal\');openEditModal(' + p.id + ')">Edit Product</button>' +
                    '<button type="button" class="btn btn-secondary" onclick="closeModal(\'wh-details-modal\')">Close</button>' +
                    '</div>';

                apiGet('get_batches', {
                    product_id: productId
                }).then(r => {
                    const el = document.getElementById('wh-details-batches');
                    if (!el) return;
                    if (!r?.success || !r.data.length) {
                        el.innerHTML = '<div style="text-align:center;color:var(--text3);font-size:.8rem;padding:6px;">No batches recorded yet</div>';
                        return;
                    }
                    el.innerHTML = r.data.map(b => {
                        const remaining = (parseInt(b.qty_warehouse) || 0) + (parseInt(b.qty_store) || 0);
                        const exhausted = remaining <= 0;
                        const expSt = getExpiryStatus(b.expiry_date);
                        const expiryHTML = b.expiry_date ? (expSt ? '<span class="expiry-' + expSt.cls + '">' + expSt.label + '</span>' : b.expiry_date.slice(0, 10)) : '<span style="color:var(--text3);">No expiry set</span>';
                        return '<div style="background:var(--surface2);border:1.5px solid ' + (exhausted ? 'var(--border)' : 'var(--green)') + ';border-radius:var(--r-sm);padding:9px 12px;font-size:.83rem;margin-bottom:8px;' + (exhausted ? 'opacity:.6;' : '') + '">' +
                            '<div style="display:flex;justify-content:space-between;gap:10px;">' +
                            '<span style="font-weight:700;">Batch #' + b.id + (exhausted ? ' — used up' : '') + '</span>' +
                            '<span style="color:var(--text3);font-size:.76rem;">' + (b.delivery_event_date ? b.delivery_event_date.slice(0, 10) : '—') + '</span>' +
                            '</div>' +
                            '<div style="margin-top:4px;">Received ' + b.qty_received + ' pcs · Remaining ' + remaining + ' pcs <span style="color:var(--text3);font-size:.76rem;">(WH ' + (b.qty_warehouse || 0) + ' / Store ' + (b.qty_store || 0) + ')</span></div>' +
                            '<div style="margin-top:3px;color:var(--text2);">' + (b.cost_price ? 'Cost ' + CUR + parseFloat(b.cost_price).toFixed(2) + '/pc · ' : '') + expiryHTML + '</div>' +
                            (b.supplier_ref ? '<div style="margin-top:2px;color:var(--text3);font-size:.76rem;">' + escapeHtml(b.supplier_ref) + '</div>' : '') +
                            '</div>';
                    }).join('');
                });

                apiGet('get_product_history', {
                    product_id: productId,
                    limit: 50
                }).then(r => {
                    const el = document.getElementById('wh-details-movement');
                    if (!el) return;
                    if (!r?.success || !r.data.length) {
                        el.innerHTML = '<div style="text-align:center;color:var(--text3);font-size:.8rem;padding:10px;">No stock movement recorded yet</div>';
                        return;
                    }
                    el.innerHTML = '<div class="table-wrap"><table><thead><tr><th>Date</th><th>Type</th><th>Qty</th><th>Restock/Pull-out Date</th><th>Batch</th><th>Note (explanation)</th><th>By</th></tr></thead><tbody>' +
                        r.data.map(row => {
                            const isIn = row.qty_in > 0;
                            const qty = isIn ? row.qty_in : row.qty_out;
                            const breakdownHTML = (p.case_qty || p.pack_qty) && qty > 0 ?
                                '<div style="font-size:.68rem;color:var(--text3);font-weight:400;">' + formatUnitBreakdown(qty, p) + '</div>' : '';
                            const evtDate = (row.restocking_date || row.pullout_date);
                            const batchHTML = row.batch_id ? '<span style="font-size:.74rem;color:var(--text3);">#' + row.batch_id + '</span>' : '<span style="color:var(--text3);">—</span>';
                            return '<tr>' +
                                '<td style="font-size:.75rem;color:var(--text3);">' + fmtDate(row.created_at) + '</td>' +
                                '<td>' + (isIn ? '<span class="move-in">' + escapeHtml(row.type) + '</span>' : '<span class="move-out">' + escapeHtml(row.type) + '</span>') + '</td>' +
                                '<td style="font-weight:700;">' + (isIn ? '+' + row.qty_in : '-' + row.qty_out) + breakdownHTML + '</td>' +
                                '<td style="font-size:.75rem;color:var(--text3);">' + (evtDate ? evtDate.slice(0, 10) : '—') + '</td>' +
                                '<td>' + batchHTML + '</td>' +
                                '<td style="color:var(--text3);font-size:.8rem;">' + escapeHtml(row.note || '—') + '</td>' +
                                '<td style="font-size:.78rem;">' + escapeHtml(row.added_by || '—') + '</td>' +
                                '</tr>';
                        }).join('') + '</tbody></table></div>';
                });
            }

            function openQuickRestockModal(productId) {
                const p = findWhProdById(productId);
                const idEl = document.getElementById('qr-product-id');
                if (!idEl) {
                    toast('Quick restock modal element not found', 'error');
                    return;
                }
                idEl.value = productId;
                // Stash this product's Case/Bundle sizes on the hidden id field so
                // _qrUpdateTotal() can convert Cases/Bundle/Pcs into a raw pcs quantity.
                idEl.dataset.caseQty = p ? (parseInt(p.case_qty) || 0) : 0;
                idEl.dataset.packQty = p ? (parseInt(p.pack_qty) || 0) : 0;
                const nameEl = document.getElementById('qr-product-name');
                if (nameEl) nameEl.textContent = p ? p.name : ('Product #' + productId);
                const destEl = document.getElementById('qr-destination');
                if (destEl) destEl.value = 'store';
                const casesEl = document.getElementById('qr-cases');
                if (casesEl) casesEl.value = '';
                const bundleEl = document.getElementById('qr-bundle');
                if (bundleEl) bundleEl.value = '';
                const pcsEl = document.getElementById('qr-pcs');
                if (pcsEl) pcsEl.value = '';
                const costEl = document.getElementById('qr-cost-price');
                if (costEl) costEl.value = p && p.cost_price ? p.cost_price : '';
                const supEl = document.getElementById('qr-supplier');
                if (supEl) supEl.value = '';
                const dateEl = document.getElementById('qr-restock-date');
                if (dateEl) dateEl.value = new Date().toISOString().slice(0, 10);
                const expEl = document.getElementById('qr-expiry');
                if (expEl) expEl.value = (p && (p.expiry_date || p.next_batch_expiry)) ? (p.expiry_date || p.next_batch_expiry).slice(0, 10) : '';
                _qrUpdateTotal();
                openModal('quick-restock-modal');
            }

            // Recomputes the read-only Quick Restock Total field from the Cases/Bundle/
            // Pcs inputs, using the product's case_qty/pack_qty stashed on qr-product-id
            // by openQuickRestockModal — same math as _ndUnitsToQty in New Delivery.
            function _qrUpdateTotal() {
                const idEl = document.getElementById('qr-product-id');
                if (!idEl) return;
                const caseQty = parseInt(idEl.dataset.caseQty) || 0;
                const packQty = parseInt(idEl.dataset.packQty) || 0;
                const cases = parseInt(document.getElementById('qr-cases')?.value) || 0;
                const bundle = parseInt(document.getElementById('qr-bundle')?.value) || 0;
                const pcs = parseInt(document.getElementById('qr-pcs')?.value) || 0;
                const totalEl = document.getElementById('qr-total');
                if (totalEl) totalEl.value = (cases * caseQty) + (bundle * packQty) + pcs;
                const hintEl = document.getElementById('qr-unit-hint');
                if (hintEl) {
                    const parts = [];
                    if (caseQty > 0) parts.push('1 case = ' + caseQty + ' pcs');
                    if (packQty > 0) parts.push('1 bundle = ' + packQty + ' pcs');
                    hintEl.textContent = parts.length ? parts.join(' · ') : 'No Case/Bundle sizes set for this product — enter Pcs only.';
                }
            }

            function submitQuickRestock() {
                const idEl = document.getElementById('qr-product-id');
                if (!idEl) return;
                const pid = parseInt(idEl.value);
                const caseQty = parseInt(idEl.dataset.caseQty) || 0;
                const packQty = parseInt(idEl.dataset.packQty) || 0;
                const cases = parseInt(document.getElementById('qr-cases')?.value) || 0;
                const bundle = parseInt(document.getElementById('qr-bundle')?.value) || 0;
                const pcs = parseInt(document.getElementById('qr-pcs')?.value) || 0;
                const qty = (cases * caseQty) + (bundle * packQty) + pcs;
                const destination = document.getElementById('qr-destination')?.value || 'store';
                const costPrice = document.getElementById('qr-cost-price')?.value || '';
                const supplierRef = (document.getElementById('qr-supplier')?.value || '').trim();
                const restockDate = document.getElementById('qr-restock-date')?.value || null;
                const expiryDate = document.getElementById('qr-expiry')?.value || null;
                if (!pid || !qty || qty < 1) {
                    toast('Enter a valid quantity', 'error');
                    return;
                }
                const btn = document.getElementById('qr-save-btn');
                setLoading(btn, true);
                apiPost('quick_restock', {
                    product_id: pid,
                    qty,
                    destination,
                    cost_price: costPrice,
                    supplier_ref: supplierRef,
                    restock_date: restockDate,
                    expiry_date: expiryDate
                }).then(r => {
                    setLoading(btn, false);
                    if (!r?.success) {
                        toast(r?.error || 'Error saving stock', 'error');
                        return;
                    }
                    toast('Stock added!', 'success');
                    closeModal('quick-restock-modal');
                    if (typeof loadWhProducts === 'function' && typeof cur_page !== 'undefined' && cur_page === 'warehouse') loadWhProducts(true);
                    if (typeof loadWhLog === 'function' && typeof cur_page !== 'undefined' && cur_page === 'warehouse') loadWhLog();
                    if (typeof loadInvProds === 'function') loadInvProds(true);
                    loadAlertBanner();
                }).catch(() => {
                    setLoading(btn, false);
                    toast('Network error saving stock', 'error');
                });
            }

            function onPulloutLocationChange() {
                const loc = document.getElementById('po-location').value || 'store';
                const custWrap = document.getElementById('po-reason-customer-return-wrap');
                const rtsWrap = document.getElementById('po-reason-return-to-supplier-wrap');
                if (custWrap) custWrap.style.display = loc === 'warehouse' ? 'none' : 'flex';
                if (rtsWrap) rtsWrap.style.display = loc === 'warehouse' ? 'flex' : 'none';
                // If the reason currently selected doesn't apply to the newly-picked
                // location (e.g. switching to Warehouse while Customer Return was
                // checked), fall back to Damaged on Delivery rather than leaving an
                // invalid/hidden radio checked.
                const checked = document.querySelector('input[name="po-reason"]:checked')?.value;
                const invalid = (loc === 'warehouse' && checked === 'CUSTOMER_RETURN') || (loc === 'store' && checked === 'RETURN_TO_SUPPLIER');
                if (invalid) {
                    const dmgRadio = document.querySelector('input[name="po-reason"][value="DAMAGE_ON_DELIVERY"]');
                    if (dmgRadio) dmgRadio.checked = true;
                }
                onPulloutReasonChange();
                _poUpdateTotal();
            }

            function onPulloutReasonChange() {
                const reason = document.querySelector('input[name="po-reason"]:checked')?.value;
                const returnWrap = document.getElementById('po-return-action-wrap');
                const rtsHintWrap = document.getElementById('po-rts-hint-wrap');
                if (returnWrap) returnWrap.style.display = reason === 'CUSTOMER_RETURN' ? 'block' : 'none';
                if (rtsHintWrap) rtsHintWrap.style.display = reason === 'RETURN_TO_SUPPLIER' ? 'block' : 'none';
            }

            function openPulloutModal(productId) {
                const p = findWhProdById(productId);
                const idEl = document.getElementById('po-product-id');
                if (!idEl) {
                    toast('Pull-out modal element not found', 'error');
                    return;
                }
                idEl.value = productId;
                // Stash this product's Case/Bundle sizes on the hidden id field so
                // _poUpdateTotal() can convert Cases/Bundle/Pcs into a raw pcs quantity.
                idEl.dataset.caseQty = p ? (parseInt(p.case_qty) || 0) : 0;
                idEl.dataset.packQty = p ? (parseInt(p.pack_qty) || 0) : 0;
                const nameEl = document.getElementById('po-product-name');
                if (nameEl) nameEl.textContent = p ? p.name : ('Product #' + productId);
                const locEl = document.getElementById('po-location');
                if (locEl) locEl.value = 'store';
                const casesEl = document.getElementById('po-cases');
                if (casesEl) casesEl.value = '';
                const bundleEl = document.getElementById('po-bundle');
                if (bundleEl) bundleEl.value = '';
                const pcsEl = document.getElementById('po-pcs');
                if (pcsEl) pcsEl.value = '';
                const dateEl = document.getElementById('po-date');
                if (dateEl) dateEl.value = new Date().toISOString().slice(0, 10);
                const noteEl = document.getElementById('po-note');
                if (noteEl) noteEl.value = '';
                const dmgRadio = document.querySelector('input[name="po-reason"][value="DAMAGE_ON_DELIVERY"]');
                if (dmgRadio) dmgRadio.checked = true;
                onPulloutLocationChange();
                openModal('pullout-modal');
            }

            // Recomputes the read-only Pull-out Total field from the Cases/Bundle/Pcs
            // inputs, using the product's case_qty/pack_qty stashed on po-product-id by
            // openPulloutModal — same math as _ndUnitsToQty in New Delivery.
            function _poUpdateTotal() {
                const idEl = document.getElementById('po-product-id');
                if (!idEl) return;
                const caseQty = parseInt(idEl.dataset.caseQty) || 0;
                const packQty = parseInt(idEl.dataset.packQty) || 0;
                const cases = parseInt(document.getElementById('po-cases')?.value) || 0;
                const bundle = parseInt(document.getElementById('po-bundle')?.value) || 0;
                const pcs = parseInt(document.getElementById('po-pcs')?.value) || 0;
                const totalEl = document.getElementById('po-total');
                if (totalEl) totalEl.value = (cases * caseQty) + (bundle * packQty) + pcs;
                const hintEl = document.getElementById('po-unit-hint');
                if (hintEl) {
                    const parts = [];
                    if (caseQty > 0) parts.push('1 case = ' + caseQty + ' pcs');
                    if (packQty > 0) parts.push('1 bundle = ' + packQty + ' pcs');
                    hintEl.textContent = parts.length ? parts.join(' · ') : 'No Case/Bundle sizes set for this product — enter Pcs only.';
                }
            }

            function submitPullout() {
                const idEl = document.getElementById('po-product-id');
                if (!idEl) return;
                const pid = parseInt(idEl.value);
                const caseQty = parseInt(idEl.dataset.caseQty) || 0;
                const packQty = parseInt(idEl.dataset.packQty) || 0;
                const cases = parseInt(document.getElementById('po-cases')?.value) || 0;
                const bundle = parseInt(document.getElementById('po-bundle')?.value) || 0;
                const pcs = parseInt(document.getElementById('po-pcs')?.value) || 0;
                const qty = (cases * caseQty) + (bundle * packQty) + pcs;
                const location = document.getElementById('po-location')?.value || 'store';
                const reasonCode = document.querySelector('input[name="po-reason"]:checked')?.value || 'DAMAGE_ON_DELIVERY';
                const returnAction = document.getElementById('po-return-action')?.value || 'restock';
                const pulloutDate = document.getElementById('po-date')?.value || null;
                const note = (document.getElementById('po-note')?.value || '').trim();
                if (!pid || !qty || qty < 1) {
                    toast('Enter a valid quantity', 'error');
                    return;
                }
                const btn = document.getElementById('po-save-btn');
                setLoading(btn, true);
                apiPost('adjust_stock_pullout', {
                    product_id: pid,
                    qty,
                    location,
                    reason_code: reasonCode,
                    return_action: returnAction,
                    pullout_date: pulloutDate,
                    note
                }).then(r => {
                    setLoading(btn, false);
                    if (!r?.success) {
                        toast(r?.error || 'Error submitting report', 'error');
                        return;
                    }
                    toast('Inventory adjustment logged!', 'success');
                    closeModal('pullout-modal');
                    if (typeof loadWhProducts === 'function' && typeof cur_page !== 'undefined' && cur_page === 'warehouse') loadWhProducts(true);
                    if (typeof loadWhLog === 'function' && typeof cur_page !== 'undefined' && cur_page === 'warehouse') loadWhLog();
                    if (typeof loadInvProds === 'function') loadInvProds(true);
                    loadAlertBanner();
                }).catch(() => {
                    setLoading(btn, false);
                    toast('Network error submitting report', 'error');
                });
            }

            // ── PRODUCT HISTORY MODAL ──
            let historyRows = [],
                historyFilteredList = [];

            function openHistoryModal() {
                document.getElementById('hist-q').value = '';
                document.getElementById('hist-date-from').value = '';
                document.getElementById('hist-date-to').value = '';
                apiGet('get_brands_suppliers').then(r => {
                    if (!r?.success) return;
                    const brandSel = document.getElementById('hist-brand');
                    const supSel = document.getElementById('hist-supplier');
                    if (brandSel) brandSel.innerHTML = '<option value="">All Brands</option>' + r.data.brands.map(b => '<option value="' + escapeHtml(b) + '">' + escapeHtml(b) + '</option>').join('');
                    if (supSel) supSel.innerHTML = '<option value="">All Suppliers</option>' + r.data.suppliers.map(s => '<option value="' + escapeHtml(s) + '">' + escapeHtml(s) + '</option>').join('');
                });
                loadHistory();
                openModal('history-modal');
            }

            function loadHistory() {
                const dateFrom = document.getElementById('hist-date-from')?.value || '';
                const dateTo = document.getElementById('hist-date-to')?.value || '';
                apiGet('get_product_history', {
                    date_from: dateFrom,
                    date_to: dateTo,
                    limit: 500
                }).then(r => {
                    if (!r?.success) return;
                    historyRows = r.data;
                    renderHistory();
                });
            }

            function renderHistory() {
                const q = (document.getElementById('hist-q')?.value || '').toLowerCase();
                const brand = document.getElementById('hist-brand')?.value || '';
                const supplier = document.getElementById('hist-supplier')?.value || '';
                const filtered = historyRows.filter(row => {
                    if (q && !(row.product_name || '').toLowerCase().includes(q) && !(row.barcode || '').toLowerCase().includes(q)) return false;
                    if (brand && row.brand !== brand) return false;
                    if (supplier && row.supplier !== supplier) return false;
                    return true;
                });
                historyFilteredList = filtered;
                const body = document.getElementById('history-body');
                const empty = document.getElementById('history-empty');
                if (!body) return;
                if (!filtered.length) {
                    body.innerHTML = '';
                    if (empty) empty.style.display = 'block';
                    return;
                }
                if (empty) empty.style.display = 'none';
                body.innerHTML = filtered.map(row => {
                    const isIn = (row.qty_in || 0) > 0;
                    const qty = isIn ? row.qty_in : row.qty_out;
                    const showBreakdown = (row.case_qty || row.pack_qty) && qty > 0;
                    const breakdownHTML = showBreakdown ?
                        '<div style="font-size:.68rem;color:var(--text3);font-weight:400;">' + formatUnitBreakdown(qty, row) + '</div>' : '';
                    const batchHTML = row.batch_id ?
                        '<span style="font-size:.74rem;color:var(--text3);" title="' + escapeHtml(row.batch_supplier || 'Delivery') + (row.batch_delivery_date ? ' · ' + row.batch_delivery_date.slice(0, 10) : '') + '">#' + row.batch_id + '</span>' :
                        '<span style="color:var(--text3);">—</span>';
                    return '<tr>' +
                        '<td style="font-size:.75rem;color:var(--text3);">' + fmtDate(row.created_at) + '</td>' +
                        '<td style="font-weight:600;">' + (row.product_name || '—') + '</td>' +
                        '<td style="font-size:.8rem;">' + (row.brand || '—') + '</td>' +
                        '<td style="font-size:.8rem;">' + (row.supplier || '—') + '</td>' +
                        '<td style="font-size:.78rem;color:var(--text3);">' + (row.restocking_date ? row.restocking_date.slice(0, 10) : '—') + '</td>' +
                        '<td style="font-size:.78rem;color:var(--text3);">' + (row.pullout_date ? row.pullout_date.slice(0, 10) : '—') + '</td>' +
                        '<td style="font-size:.78rem;color:var(--text3);">' + (row.delivery_date ? row.delivery_date.slice(0, 10) : '—') + '</td>' +
                        '<td>' + (row.type || '—') + '</td>' +
                        '<td class="move-in">' + (isIn ? '+' + row.qty_in + breakdownHTML : '') + '</td>' +
                        '<td class="move-out">' + (!isIn && row.qty_out ? '-' + row.qty_out + breakdownHTML : '') + '</td>' +
                        '<td>' + batchHTML + '</td>' +
                        '<td style="color:var(--text3);font-size:.82rem;">' + (row.note || '—') + '</td>' +
                        '<td style="font-size:.78rem;">' + (row.added_by || '—') + '</td>' +
                        '</tr>';
                }).join('');
            }

            function exportHistoryToExcel() {
                const headers = ['Date', 'Product', 'Brand', 'Supplier', 'Restocking Date', 'Pull-out Date', 'Delivery Date', 'Type', 'Qty In', 'Qty Out', 'Batch', 'Note', 'Added By'];
                const rows = historyFilteredList.map(row => [
                    fmtDate(row.created_at), row.product_name || '', row.brand || '', row.supplier || '',
                    row.restocking_date ? row.restocking_date.slice(0, 10) : '',
                    row.pullout_date ? row.pullout_date.slice(0, 10) : '',
                    row.delivery_date ? row.delivery_date.slice(0, 10) : '',
                    row.type || '', row.qty_in || 0, row.qty_out || 0, row.batch_id ? ('#' + row.batch_id) : '', row.note || '', row.added_by || ''
                ]);
                const stamp = new Date().toISOString().slice(0, 10);
                downloadRowsAsExcel(rows, headers, 'Product_History_' + stamp + '.xlsx', 'History');
            }

            function printHistoryReport() {
                if (!historyFilteredList.length) {
                    toast('Nothing to print for the current filter', 'warning');
                    return;
                }
                const rowsHtml = historyFilteredList.map(row =>
                    '<tr><td>' + fmtDate(row.created_at) + '</td><td>' + (row.product_name || '') + '</td><td>' + (row.brand || '') + '</td><td>' + (row.supplier || '') + '</td><td>' + (row.restocking_date ? row.restocking_date.slice(0, 10) : '') + '</td><td>' + (row.pullout_date ? row.pullout_date.slice(0, 10) : '') + '</td><td>' + (row.delivery_date ? row.delivery_date.slice(0, 10) : '') + '</td><td>' + (row.type || '') + '</td><td>' + (row.qty_in || 0) + '</td><td>' + (row.qty_out || 0) + '</td><td>' + (row.batch_id ? ('#' + row.batch_id) : '') + '</td><td>' + (row.note || '') + '</td><td>' + (row.added_by || '') + '</td></tr>'
                ).join('');
                const win = window.open('', '_blank');
                if (!win) {
                    toast('Pop-up blocked — allow pop-ups for printing', 'warning');
                    return;
                }
                win.document.write(
                    '<html><head><title>Product History Report</title><style>' +
                    'body{font-family:Arial,sans-serif;padding:24px;color:#1A1208;}' +
                    'h1{font-size:18px;margin-bottom:4px;}' +
                    'p{font-size:12px;color:#666;margin-bottom:16px;}' +
                    'table{width:100%;border-collapse:collapse;font-size:11px;}' +
                    'th,td{border:1px solid #ccc;padding:5px 7px;text-align:left;}' +
                    'th{background:#f0f0f0;}' +
                    '</style></head><body>' +
                    '<h1>Product History Report</h1>' +
                    '<p>Generated ' + new Date().toLocaleString() + ' — ' + historyFilteredList.length + ' record(s)</p>' +
                    '<table><thead><tr><th>Date</th><th>Product</th><th>Brand</th><th>Supplier</th><th>Restocking Date</th><th>Pull-out Date</th><th>Delivery Date</th><th>Type</th><th>Qty In</th><th>Qty Out</th><th>Batch</th><th>Note</th><th>Added By</th></tr></thead>' +
                    '<tbody>' + rowsHtml + '</tbody></table>' +
                    '</body></html>'
                );
                win.document.close();
                win.focus();
                setTimeout(() => win.print(), 300);
            }

            function openMoveModal(productId, type, target) {
                const sel = document.getElementById('move-product');
                if (sel) {
                    const prods = (typeof whProds !== 'undefined' && whProds.length) ? whProds :
                                  ((typeof invProds !== 'undefined' && invProds.length) ? invProds :
                                  ((typeof allProds !== 'undefined' && allProds.length) ? allProds : []));
                    sel.innerHTML = prods.map(p => {
                        const sq = p.store_quantity ?? p.quantity ?? 0;
                        const wq = p.warehouse_quantity ?? 0;
                        return '<option value="' + p.id + '"' + (p.id == productId ? ' selected' : '') + '>' + escapeHtml(p.name) + ' (Store: ' + sq + ' | WH: ' + wq + ')</option>';
                    }).join('');
                    if (productId) sel.value = productId;
                }
                const typeSel = document.getElementById('move-type');
                if (typeSel && type) typeSel.value = type;
                const targetSel = document.getElementById('move-target');
                if (targetSel && target) targetSel.value = target;
                const qtyEl = document.getElementById('move-qty');
                if (qtyEl) qtyEl.value = '';
                const noteEl = document.getElementById('move-note');
                if (noteEl) noteEl.value = '';
                const costEl = document.getElementById('move-cost-price');
                if (costEl) costEl.value = '';
                const expEl = document.getElementById('move-expiry-date');
                if (expEl) expEl.value = '';
                toggleMoveBatchFields();
                openModal('move-modal');
            }

            // Cost Price/Expiry only make sense for a stock-IN (it's opening a new
            // batch) — hidden for Stock Out, where FEFO just depletes existing batches.
            function toggleMoveBatchFields() {
                const isIn = (document.getElementById('move-type')?.value || 'in') === 'in';
                const box = document.getElementById('move-batch-fields');
                if (box) box.style.display = isIn ? 'grid' : 'none';
            }

            function saveMovement() {
                const pid = parseInt(document.getElementById('move-product')?.value);
                const type = document.getElementById('move-type')?.value || 'in';
                const target = document.getElementById('move-target')?.value || 'warehouse';
                const qty = parseInt(document.getElementById('move-qty')?.value);
                const note = document.getElementById('move-note')?.value.trim() || '';
                const costPrice = document.getElementById('move-cost-price')?.value || '';
                const expiryDate = document.getElementById('move-expiry-date')?.value || '';
                if (!pid || !qty || qty < 1) {
                    toast('Select product and enter quantity', 'error');
                    return;
                }
                const btn = document.getElementById('save-move-btn');
                setLoading(btn, true);
                apiPost('add_warehouse_movement', {
                    product_id: pid,
                    type,
                    target,
                    qty,
                    note,
                    cost_price: costPrice,
                    expiry_date: expiryDate
                }).then(r => {
                    setLoading(btn, false);
                    if (!r?.success) {
                        toast(r?.error || 'Error saving movement', 'error');
                        return;
                    }
                    toast('Stock movement saved!', 'success');
                    closeModal('move-modal');
                    if (typeof loadWhProducts === 'function' && typeof cur_page !== 'undefined' && cur_page === 'warehouse') loadWhProducts(true);
                    if (typeof loadWhLog === 'function' && typeof cur_page !== 'undefined' && cur_page === 'warehouse') loadWhLog();
                    if (typeof loadInvProds === 'function') loadInvProds(true);
                    loadAlertBanner();
                }).catch(() => {
                    setLoading(btn, false);
                    toast('Network error saving movement', 'error');
                });
            }

            // ── NEW DELIVERY MODAL: multi-product, one supplier drop-off ──
            let ndItemSeq = 0;
            // Persistently remembers which line item's product search box was last
            // focused/typed in, updated on every focus/input rather than only checked
            // live via document.activeElement at the moment a scan's Enter key fires —
            // a physical scanner burst can otherwise land right as a suggestion-list
            // mousedown or on-screen keyboard event momentarily shifts focus, which
            // used to make a perfectly-tapped field get rejected with
            // "Tap a product field first, then scan".
            let _ndFocusedRowId = null;

            function _ndGetProds() {
                if (cur_page === 'products' && typeof invProds !== 'undefined' && Array.isArray(invProds) && invProds.length > 0) return invProds;
                if (typeof whProds !== 'undefined' && Array.isArray(whProds) && whProds.length > 0) return whProds;
                if (typeof invProds !== 'undefined' && Array.isArray(invProds) && invProds.length > 0) return invProds;
                if (typeof allProds !== 'undefined' && Array.isArray(allProds) && allProds.length > 0) return allProds;
                return [];
            }

            function openNewDeliveryModal() {
                document.getElementById('nd-supplier').value = '';
                document.getElementById('nd-date').value = new Date().toISOString().slice(0, 10);
                document.getElementById('nd-note').value = '';
                document.getElementById('nd-items').innerHTML = '';
                ndItemSeq = 0;
                _ndFocusedRowId = null;
                addDeliveryLineItem();
                // First row is the sensible default target for a scan before the person
                // has tapped anything yet.
                _ndFocusedRowId = 'nd-item-' + ndItemSeq;
                // Suggestions drawn from suppliers already assigned to products — same
                // dedup approach used for the supplier filter elsewhere in the app —
                // so typing doesn't require remembering/retyping exact past spelling.
                const prods = _ndGetProds();
                const supplierList = document.getElementById('nd-supplier-list');
                if (supplierList) {
                    const suppliers = [...new Set(prods.map(p => p.supplier).filter(Boolean))].sort();
                    supplierList.innerHTML = suppliers.map(s => '<option value="' + s.replace(/"/g, '&quot;') + '"></option>').join('');
                }
                if (!prods.length && typeof apiGetProducts === 'function') {
                    apiGetProducts(false, fresh => {
                        if (fresh?.success && Array.isArray(fresh.data)) {
                            if (typeof whProds !== 'undefined') whProds = fresh.data;
                            if (typeof invProds !== 'undefined') invProds = fresh.data;
                            const sl = document.getElementById('nd-supplier-list');
                            if (sl) {
                                const sups = [...new Set(fresh.data.map(p => p.supplier).filter(Boolean))].sort();
                                sl.innerHTML = sups.map(s => '<option value="' + s.replace(/"/g, '&quot;') + '"></option>').join('');
                            }
                        }
                    });
                }
                openModal('new-delivery-modal');
            }

            // Renders the suggestion list for one line item's product search box,
            // filtering by name OR barcode substring match — the actual fix for
            // "scroll to find it" since a long product <select> has been replaced
            // entirely by this.
            function _ndFilterProducts(inputEl) {
                const row = inputEl.closest('.nd-item');
                _ndFocusedRowId = row?.id || null;
                const listEl = row?.querySelector('.nd-suggest');
                if (!listEl) return;
                const q = inputEl.value.trim().toLowerCase();
                // Empty query still shows a short list (rather than nothing) so tapping
                // into an empty box on a touchscreen gives you something to scroll,
                // matching how the old dropdown behaved before you'd typed anything.
                const prods = _ndGetProds();
                const matches = prods.filter(p =>
                    !q || p.name.toLowerCase().includes(q) || (p.barcode || '').toLowerCase().includes(q)
                ).slice(0, 8);
                if (!matches.length) {
                    listEl.innerHTML = '<div style="padding:8px 10px;font-size:.8rem;color:var(--text3);">No matching products</div>';
                } else {
                    listEl.innerHTML = matches.map(p => {
                        const sq = p.store_quantity ?? p.quantity ?? 0;
                        const wq = p.warehouse_quantity ?? 0;
                        return '<div class="nd-suggest-row" onmousedown="event.preventDefault();_ndSelectProduct(' + row.id.replace('nd-item-', '') + ',' + p.id + ')" ' +
                            'style="padding:8px 10px;font-size:.85rem;cursor:pointer;border-bottom:1px solid var(--border);">' +
                            '<div style="font-weight:600;">' + p.name + '</div>' +
                            '<div style="font-size:.72rem;color:var(--text3);">' + (p.barcode ? p.barcode + ' · ' : '') + 'Store: ' + sq + ' | WH: ' + wq + '</div>' +
                            '</div>';
                    }).join('');
                }
                listEl.style.display = 'block';
            }

            // onmousedown+preventDefault above fires the selection BEFORE this blur
            // handler's setTimeout closes the list — otherwise a plain click/blur race
            // would hide the suggestions right as the tap lands, and nothing gets picked.
            function _ndHideSuggestSoon(inputEl) {
                const row = inputEl.closest('.nd-item');
                const listEl = row?.querySelector('.nd-suggest');
                setTimeout(() => {
                    if (listEl) listEl.style.display = 'none';
                }, 150);
            }

            function _ndSelectProduct(itemId, productId) {
                const row = document.getElementById('nd-item-' + itemId);
                if (!row) return;
                const prods = _ndGetProds();
                const p = prods.find(x => x.id == productId);
                if (!p) return;
                row.querySelector('.nd-product-search').value = p.name;
                row.querySelector('.nd-product-id').value = p.id;
                const listEl = row.querySelector('.nd-suggest');
                if (listEl) listEl.style.display = 'none';

                // Stash this product's Case/Bundle sizes on the row so the Cases/Bundle
                // inputs below can be converted to a raw pcs total (see _ndUnitsToQty).
                const caseQty = parseInt(p.case_qty) || 0;
                const packQty = parseInt(p.pack_qty) || 0;
                row.dataset.caseQty = caseQty;
                row.dataset.packQty = packQty;
                const hintEl = row.querySelector('.nd-unit-hint');
                if (hintEl) {
                    const parts = [];
                    if (caseQty > 0) parts.push('1 case = ' + caseQty + ' pcs');
                    if (packQty > 0) parts.push('1 bundle = ' + packQty + ' pcs');
                    hintEl.textContent = parts.length ? parts.join(' · ') : 'No Case/Bundle sizes set for this product — enter Pcs only.';
                }
                const costInp = row.querySelector('.nd-cost');
                if (costInp && !costInp.value && p.cost_price) {
                    costInp.value = parseFloat(p.cost_price).toFixed(2);
                }
                _ndUpdateTotals(itemId);
            }

            function addDeliveryLineItem() {
                const id = ++ndItemSeq;
                const wrap = document.getElementById('nd-items');
                if (!wrap) return;
                const div = document.createElement('div');
                div.className = 'nd-item';
                div.id = 'nd-item-' + id;
                div.style.cssText = 'border:1px solid var(--border);border-radius:10px;padding:10px;';
                div.innerHTML =
                    '<div style="display:flex;gap:6px;align-items:flex-start;margin-bottom:8px;">' +
                    '<div style="position:relative;flex:1;">' +
                    '<div style="display:flex;gap:5px;align-items:center;">' +
                    '<input type="text" class="form-input nd-product-search" placeholder="Type product name, or scan barcode…" autocomplete="off" ' +
                    'oninput="_ndFilterProducts(this)" onfocus="_ndFilterProducts(this)" onblur="_ndHideSuggestSoon(this)" style="flex:1;min-width:0;"/>' +
                    '<button type="button" class="btn btn-secondary btn-sm nd-scan-camera-btn" onclick="openDeliveryLineBarcodeScan(' + id + ')" title="Scan product barcode with mobile camera" style="padding:0 9px;height:38px;display:inline-flex;align-items:center;justify-content:center;font-size:.85rem;flex-shrink:0;">Scan</button>' +
                    '</div>' +
                    '<input type="hidden" class="nd-product-id"/>' +
                    '<div class="nd-suggest" style="display:none;position:absolute;z-index:50;left:0;right:0;top:100%;margin-top:2px;background:var(--surface);border:1px solid var(--border);border-radius:8px;box-shadow:var(--shadow-lg);max-height:220px;overflow-y:auto;"></div>' +
                    '<div class="nd-unit-hint" style="font-size:.68rem;color:var(--text3);margin-top:3px;"></div>' +
                    '</div>' +
                    '<button type="button" onclick="removeDeliveryLineItem(' + id + ')" style="background:none;border:none;color:#dc2626;font-size:1.15rem;line-height:1;cursor:pointer;padding:8px 4px 2px;" title="Remove this product">✕</button>' +
                    '</div>' +
                    '<div style="font-size:.72rem;color:var(--text2);font-weight:700;margin:2px 0 4px;">Store</div>' +
                    '<div style="display:grid;grid-template-columns:1fr 1fr 1fr 1fr;gap:6px;">' +
                    '<div><label class="form-label" style="font-size:.66rem;">Cases</label><input type="number" class="form-input nd-st-cases" min="0" placeholder="0" oninput="_ndUpdateTotals(' + id + ')"/></div>' +
                    '<div><label class="form-label" style="font-size:.66rem;">Bundle</label><input type="number" class="form-input nd-st-bundle" min="0" placeholder="0" oninput="_ndUpdateTotals(' + id + ')"/></div>' +
                    '<div><label class="form-label" style="font-size:.66rem;">Pcs</label><input type="number" class="form-input nd-st-pcs" min="0" placeholder="0" oninput="_ndUpdateTotals(' + id + ')"/></div>' +
                    '<div><label class="form-label" style="font-size:.66rem;">Total</label><input type="text" class="form-input nd-st-total" readonly value="0" style="font-weight:700;background:var(--surface2);"/></div>' +
                    '</div>' +
                    '<div style="font-size:.72rem;color:var(--text2);font-weight:700;margin:10px 0 4px;">Warehouse</div>' +
                    '<div style="display:grid;grid-template-columns:1fr 1fr 1fr 1fr;gap:6px;">' +
                    '<div><label class="form-label" style="font-size:.66rem;">Cases</label><input type="number" class="form-input nd-wh-cases" min="0" placeholder="0" oninput="_ndUpdateTotals(' + id + ')"/></div>' +
                    '<div><label class="form-label" style="font-size:.66rem;">Bundle</label><input type="number" class="form-input nd-wh-bundle" min="0" placeholder="0" oninput="_ndUpdateTotals(' + id + ')"/></div>' +
                    '<div><label class="form-label" style="font-size:.66rem;">Pcs</label><input type="number" class="form-input nd-wh-pcs" min="0" placeholder="0" oninput="_ndUpdateTotals(' + id + ')"/></div>' +
                    '<div><label class="form-label" style="font-size:.66rem;">Total</label><input type="text" class="form-input nd-wh-total" readonly value="0" style="font-weight:700;background:var(--surface2);"/></div>' +
                    '</div>' +
                    '<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:8px;">' +
                    '<div><label class="form-label" style="font-size:.72rem;">Cost Price</label><input type="number" class="form-input nd-cost" min="0" step="0.01" placeholder="0.00"/></div>' +
                    '<div>' +
                    '<label class="form-label" style="font-size:.72rem;">Expiry Date <span style="font-weight:400;color:var(--text3);">(optional)</span></label>' +
                    '<div style="display:flex;gap:4px;position:relative;align-items:center;">' +
                    '<input type="text" class="form-input nd-expiry-display" id="nd-expiry-display-' + id + '" placeholder="MM/DD/YYYY" inputmode="numeric" maxlength="10" autocomplete="off" oninput="_ndFormatExpiryInput(this, ' + id + ')" onblur="_ndBlurExpiryInput(this, ' + id + ')" style="flex:1;min-width:0;" />' +
                    '<button type="button" class="btn btn-secondary btn-sm" onclick="_ndOpenDatePicker(' + id + ')" title="Pick a date" style="padding:0 8px;height:38px;display:inline-flex;align-items:center;justify-content:center;font-size:0.85rem;flex-shrink:0;">Date</button>' +
                    '<input type="date" class="nd-expiry-native" id="nd-expiry-native-' + id + '" style="position:absolute;opacity:0;pointer-events:none;width:1px;height:1px;right:0;bottom:0;" onchange="_ndSyncExpiryFromNative(this, ' + id + ')" tabindex="-1" />' +
                    '<input type="hidden" class="nd-expiry" id="nd-expiry-' + id + '" />' +
                    '</div>' +
                    '</div>' +
                    '</div>';
                wrap.appendChild(div);
            }

            function _ndFormatExpiryInput(el, id) {
                if (/^\d[\/\-]$/.test(el.value)) {
                    el.value = '0' + el.value.charAt(0) + '/';
                } else if (/^\d{2}\/\d[\/\-]$/.test(el.value)) {
                    el.value = el.value.slice(0, 3) + '0' + el.value.charAt(3) + '/';
                }
                _smartFormatDateInput(el, 'nd-expiry-' + id, 'nd-expiry-native-' + id);
            }

            function _ndBlurExpiryInput(el, id) {
                const val = (el.value || '').trim();
                if (!val) {
                    const hidden = document.getElementById('nd-expiry-' + id);
                    if (hidden) hidden.value = '';
                    const native = document.getElementById('nd-expiry-native-' + id);
                    if (native) native.value = '';
                    return;
                }
                const iso = parseAnyDateToIso(val);
                if (iso && iso.includes('-')) {
                    const [y, m, d] = iso.split('-');
                    el.value = m + '/' + d + '/' + y;
                    const hidden = document.getElementById('nd-expiry-' + id);
                    if (hidden) hidden.value = iso;
                    const native = document.getElementById('nd-expiry-native-' + id);
                    if (native) native.value = iso;
                }
            }

            function _ndOpenDatePicker(id) {
                const native = document.getElementById('nd-expiry-native-' + id);
                if (!native) return;
                const hidden = document.getElementById('nd-expiry-' + id);
                if (hidden && hidden.value) native.value = hidden.value;
                try {
                    if (typeof native.showPicker === 'function') {
                        native.showPicker();
                    } else {
                        native.click();
                    }
                } catch (e) {
                    try {
                        native.click();
                    } catch (err) {}
                }
            }

            function _ndSyncExpiryFromNative(nativeEl, id) {
                const iso = nativeEl?.value;
                if (!iso) return;
                const hidden = document.getElementById('nd-expiry-' + id);
                if (hidden) hidden.value = iso;
                const display = document.getElementById('nd-expiry-display-' + id);
                if (display && iso.includes('-')) {
                    const [y, m, d] = iso.split('-');
                    display.value = m + '/' + d + '/' + y;
                }
            }

            // Recomputes the read-only Store/Warehouse Total fields for one delivery
            // line item from its Cases/Bundle/Pcs inputs, using the SELECTED product's
            // case_qty/pack_qty (stashed on the row by _ndSelectProduct) — same
            // cases×caseQty + bundles×packQty + pcs math as splitQtyIntoUnits' inverse.
            // Falls back to 0 case/bundle size (so only Pcs counts) if no product has
            // been picked yet or it has no Bundle/Case tiers configured.
            function _ndUnitsToQty(row, casesEl, bundleEl, pcsEl) {
                const caseQty = parseInt(row.dataset.caseQty) || 0;
                const packQty = parseInt(row.dataset.packQty) || 0;
                const cases = parseInt(casesEl.value) || 0;
                const bundles = parseInt(bundleEl.value) || 0;
                const pcs = parseInt(pcsEl.value) || 0;
                return (cases * caseQty) + (bundles * packQty) + pcs;
            }

            function _ndUpdateTotals(id) {
                const row = document.getElementById('nd-item-' + id);
                if (!row) return;
                const stTotal = _ndUnitsToQty(row, row.querySelector('.nd-st-cases'), row.querySelector('.nd-st-bundle'), row.querySelector('.nd-st-pcs'));
                const whTotal = _ndUnitsToQty(row, row.querySelector('.nd-wh-cases'), row.querySelector('.nd-wh-bundle'), row.querySelector('.nd-wh-pcs'));
                const stTotalEl = row.querySelector('.nd-st-total');
                if (stTotalEl) stTotalEl.value = stTotal;
                const whTotalEl = row.querySelector('.nd-wh-total');
                if (whTotalEl) whTotalEl.value = whTotal;
            }

            function removeDeliveryLineItem(id) {
                const el = document.getElementById('nd-item-' + id);
                if (el) el.remove();
                // Always keep at least one line item so the form never looks empty/broken.
                if (!document.getElementById('nd-items').children.length) addDeliveryLineItem();
            }

            function saveNewDelivery() {
                const supplierRef = document.getElementById('nd-supplier').value.trim();
                const eventDate = document.getElementById('nd-date').value || null;
                const note = document.getElementById('nd-note').value.trim();
                const items = [];
                document.querySelectorAll('#nd-items .nd-item').forEach(row => {
                    const pid = parseInt(row.querySelector('.nd-product-id')?.value);
                    const qSt = _ndUnitsToQty(row, row.querySelector('.nd-st-cases'), row.querySelector('.nd-st-bundle'), row.querySelector('.nd-st-pcs'));
                    const qWh = _ndUnitsToQty(row, row.querySelector('.nd-wh-cases'), row.querySelector('.nd-wh-bundle'), row.querySelector('.nd-wh-pcs'));
                    const cost = row.querySelector('.nd-cost')?.value || '';
                    const hiddenExp = row.querySelector('.nd-expiry')?.value;
                    const displayExp = row.querySelector('.nd-expiry-display')?.value?.trim();
                    const expiry = hiddenExp || (displayExp ? (parseAnyDateToIso(displayExp) || displayExp) : '');
                    if (pid && (qWh + qSt) > 0) {
                        items.push({
                            product_id: pid,
                            qty_warehouse: qWh,
                            qty_store: qSt,
                            cost_price: cost,
                            expiry_date: expiry
                        });
                    }
                });
                if (!items.length) {
                    toast('Add at least one product with a quantity', 'error');
                    return;
                }
                const btn = document.getElementById('nd-save-btn');
                setLoading(btn, true);
                apiPost('add_delivery', {
                    supplier_ref: supplierRef,
                    event_date: eventDate,
                    note,
                    items
                }).then(r => {
                    setLoading(btn, false);
                    if (!r?.success) {
                        toast(r?.error || 'Error saving delivery', 'error');
                        return;
                    }
                    toast('Delivery saved — ' + (r.data?.items_saved ?? items.length) + ' product(s) added!', 'success');
                    closeModal('new-delivery-modal');
                    if (typeof loadWhProducts === 'function') loadWhProducts(true);
                    if (typeof loadWhLog === 'function') loadWhLog();
                    if (typeof loadInvProds === 'function') loadInvProds(true);
                    if (typeof renderProds === 'function') renderProds();
                    if (typeof loadProducts === 'function') loadProducts();
                    if (typeof loadAlertBanner === 'function') loadAlertBanner();
                });
            }

            // Show barcode modal for warehouse product — uses canvas for display (no SVG shown)
            function showProductBarcode(productId, barcode, name) {
                if (!barcode) {
                    toast('No barcode for this product', 'warning');
                    return;
                }
                const existing = document.getElementById('prod-bc-modal');
                if (existing) existing.remove();

                const overlay = document.createElement('div');
                overlay.id = 'prod-bc-modal';
                overlay.className = 'modal-overlay';
                document.body.appendChild(overlay);

                const modal = document.createElement('div');
                modal.className = 'modal';
                modal.style.cssText = 'max-width:340px;text-align:center;';
                overlay.appendChild(modal);

                const hdr = document.createElement('div');
                hdr.className = 'modal-header';
                const ttl = document.createElement('span');
                ttl.className = 'modal-title';
                ttl.textContent = '\uD83C\uDFF7\uFE0F ' + name;
                const hdrClose = document.createElement('button');
                hdrClose.className = 'modal-close';
                hdrClose.textContent = '\u2715';
                hdrClose.onclick = () => overlay.remove();
                hdr.appendChild(ttl);
                hdr.appendChild(hdrClose);
                modal.appendChild(hdr);

                // Loading placeholder
                const loadingEl = document.createElement('div');
                loadingEl.style.cssText = 'padding:24px;font-size:.83rem;color:var(--text3);';
                loadingEl.textContent = 'Rendering barcode…';
                modal.appendChild(loadingEl);

                const codeLabel = document.createElement('p');
                codeLabel.style.cssText = 'font-size:.75rem;color:var(--text3);margin-bottom:12px;';
                codeLabel.textContent = barcode;
                modal.appendChild(codeLabel);

                const btnRow = document.createElement('div');
                btnRow.style.cssText = 'display:flex;gap:8px;justify-content:center;';
                let whCanvas = null; // will be set after render

                const pBtn = document.createElement('button');
                pBtn.type = 'button';
                pBtn.className = 'btn btn-primary btn-sm';
                pBtn.textContent = '\uD83D\uDDB8 Print';
                pBtn.onclick = () => printWhBarcode(barcode, name);

                const dBtn = document.createElement('button');
                dBtn.type = 'button';
                dBtn.className = 'btn btn-secondary btn-sm';
                dBtn.textContent = '\u2B07\uFE0F Download';
                dBtn.onclick = () => {
                    if (!whCanvas) {
                        toast('Barcode still rendering', 'warning');
                        return;
                    }
                    const a = document.createElement('a');
                    a.download = 'barcode_' + barcode + '.png';
                    a.href = whCanvas.toDataURL('image/png');
                    a.click();
                    toast('Barcode downloaded!', 'success');
                };

                const cBtn = document.createElement('button');
                cBtn.type = 'button';
                cBtn.className = 'btn btn-secondary btn-sm';
                cBtn.textContent = 'Close';
                cBtn.onclick = () => overlay.remove();

                btnRow.appendChild(pBtn);
                btnRow.appendChild(dBtn);
                btnRow.appendChild(cBtn);
                modal.appendChild(btnRow);
                overlay.addEventListener('click', e => {
                    if (e.target === overlay) overlay.remove();
                });

                const renderBarcode = () => {
                    // Render into a hidden SVG, then rasterize to canvas for display
                    const tmpSvg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                    tmpSvg.style.cssText = 'position:absolute;left:-9999px;top:-9999px;';
                    document.body.appendChild(tmpSvg);
                    try {
                        JsBarcode(tmpSvg, barcode, BC_OPTS);
                    } catch (e) {
                        document.body.removeChild(tmpSvg);
                        loadingEl.textContent = 'Invalid barcode';
                        return;
                    }
                    svgToCanvasPng(tmpSvg, (png) => {
                        document.body.removeChild(tmpSvg);
                        if (!png) {
                            loadingEl.textContent = 'Render failed';
                            return;
                        }
                        const img = new Image();
                        img.onload = () => {
                            const canvas = document.createElement('canvas');
                            canvas.width = Math.round(img.naturalWidth / 2);
                            canvas.height = Math.round(img.naturalHeight / 2);
                            canvas.style.cssText = 'max-width:280px;height:auto;display:block;margin:0 auto 10px;border-radius:6px;image-rendering:crisp-edges;background:#fff;';
                            const ctx = canvas.getContext('2d');
                            ctx.imageSmoothingEnabled = false;
                            ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
                            whCanvas = canvas;
                            modal.replaceChild(canvas, loadingEl);
                        };
                        img.src = png;
                    });
                };

                setTimeout(() => {
                    overlay.classList.add('open');
                    ensureJsBarcodeLoaded().then(renderBarcode).catch(() => {
                        loadingEl.textContent = 'Barcode library failed to load';
                    });
                }, 30);
            }

            function downloadWhBarcodeSvg(barcode, svgEl) {
                // Legacy — now handled inline in showProductBarcode via canvas
                toast('Use the Download button in the barcode modal', 'default');
            }
            // Keep old name as alias
            function showProductQR(id, bc, name) {
                showProductBarcode(id, bc, name);
            }


            function downloadWhQR(barcode, name) {
                const canvas = document.getElementById('wh-qr-canvas');
                if (!canvas) return;
                const a = document.createElement('a');
                a.download = 'qr_' + barcode + '.png';
                a.href = canvas.toDataURL('image/png');
                a.click();
                toast('QR Downloaded!', 'success');
            }

            async function printWhBarcode(barcode, name) {
                barcode = String(barcode ?? '').trim();
                if (!barcode) {
                    toast('No barcode to print', 'warning');
                    return;
                }
                const win = window.open('', '_blank');
                if (!win) {
                    toast('Pop-up blocked — allow pop-ups for printing', 'warning');
                    return;
                }
                try {
                    await ensureJsBarcodeLoaded();
                } catch (e) {}
                if (typeof JsBarcode === 'undefined') {
                    win.close();
                    toast('Barcode library failed to load', 'error');
                    return;
                }
                const tmpSvg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                tmpSvg.style.cssText = 'position:absolute;left:-9999px;top:-9999px;width:300px;height:80px;';
                document.body.appendChild(tmpSvg);
                try {
                    JsBarcode(tmpSvg, barcode, BC_OPTS);
                } catch (e) {
                    document.body.removeChild(tmpSvg);
                    win.close();
                    toast('Invalid barcode value', 'error');
                    return;
                }
                svgToCanvasPng(tmpSvg, (png) => {
                    if (tmpSvg.parentNode) tmpSvg.parentNode.removeChild(tmpSvg);
                    if (!png) {
                        win.close();
                        toast('Could not render barcode', 'error');
                        return;
                    }
                    win.document.write(
                        '<!DOCTYPE html><html><head><title>' + receiptEsc(name || 'Barcode') + '</title>' +
                        '<style>*{margin:0;padding:0;box-sizing:border-box;}' +
                        'body{font-family:Arial,sans-serif;text-align:center;padding:20px;background:#fff;}' +
                        'h3{font-size:13px;margin-bottom:3px;}' +
                        'p{font-size:10px;color:#666;margin-bottom:8px;letter-spacing:.05em;font-family:monospace;}' +
                        'img{display:block;margin:0 auto;max-width:300px;image-rendering:crisp-edges;}' +
                        '@media print{@page{margin:8mm;}body{padding:10px;}}' +
                        '</style></head><body>' +
                        '<h3>' + receiptEsc(name || '') + '</h3>' +
                        '<p>' + receiptEsc(barcode) + '</p>' +
                        '<img src="' + png + '" alt="barcode"/>' +
                        receiptPrintScript() +
                        '</body></html>'
                    );
                    win.document.close();
                });
            }

            function printWhQR(bc, name) {
                printWhBarcode(bc, name);
            }

            // ════════════════════════════════════════════
            // MARKET BASKET ANALYSIS
            // ════════════════════════════════════════════
            function loadBasketAnalysis() {
                const support = (parseFloat(document.getElementById('mba-support')?.value) || 5) / 100;
                const conf = (parseFloat(document.getElementById('mba-conf')?.value) || 30) / 100;
                const resultEl = document.getElementById('mba-result');
                const statsEl = document.getElementById('mba-stats');
                if (resultEl) resultEl.innerHTML = '<div style="text-align:center;padding:30px;color:var(--text3);">Analyzing transactions…</div>';
                apiGet('get_basket_analysis', {
                    min_support: support,
                    min_conf: conf,
                    limit: 25
                }).then(r => {
                    if (!r?.success) {
                        toast('Error running basket analysis', 'error');
                        return;
                    }
                    const {
                        rules,
                        total_transactions,
                        total_rules,
                        message
                    } = r.data;

                    // Update stat cards
                    if (statsEl) {
                        statsEl.style.display = 'grid';
                        document.getElementById('mba-tx-count').textContent = total_transactions;
                        document.getElementById('mba-rules-count').textContent = total_rules || 0;
                        const topLift = rules.length ? rules[0].lift.toFixed(2) : '—';
                        document.getElementById('mba-top-lift').textContent = topLift;
                    }

                    if (!resultEl) return;

                    if (message || !rules.length) {
                        resultEl.innerHTML = '<div class="empty-state"><div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg></div><div class="empty-text">' +
                            (message || 'No association rules found. Try lowering the minimum support or confidence thresholds.') +
                            '</div></div>';
                        return;
                    }

                    // Build rules table
                    const rows = rules.map(rule => {
                        const liftColor = rule.lift >= 2 ? 'rgba(45,122,58,.12)' : rule.lift >= 1 ? 'rgba(244,160,36,.1)' : 'rgba(212,80,10,.08)';
                        const liftBorder = rule.lift >= 2 ? '#2d7a3a' : rule.lift >= 1 ? '#f4a024' : '#d4500a';
                        const liftLabel = rule.lift >= 2 ? 'Strong' : rule.lift >= 1 ? 'Positive' : 'Weak';
                        return '<tr style="background:' + liftColor + ';border-left:3px solid ' + liftBorder + ';">' +
                            '<td style="font-weight:700;">' + rule.antecedent + '</td>' +
                            '<td style="text-align:center;font-size:1.1rem;">→</td>' +
                            '<td style="font-weight:700;">' + rule.consequent + '</td>' +
                            '<td style="text-align:center;font-size:.88rem;">' + (rule.support * 100).toFixed(1) + '%</td>' +
                            '<td style="text-align:center;font-size:.88rem;font-weight:600;">' + (rule.confidence * 100).toFixed(1) + '%</td>' +
                            '<td style="text-align:center;"><span style="font-weight:700;">' + rule.lift.toFixed(2) + 'x</span></td>' +
                            '<td style="text-align:center;font-size:.8rem;">' + liftLabel + '</td>' +
                            '<td style="text-align:center;font-size:.8rem;color:var(--text3);">' + rule.co_occurrences + ' orders</td>' +
                            '</tr>';
                    }).join('');

                    resultEl.innerHTML =
                        '<div style="overflow-x:auto;">' +
                        '<table style="width:100%;border-collapse:collapse;">' +
                        '<thead><tr>' +
                        '<th style="text-align:left;">If customer buys…</th>' +
                        '<th></th>' +
                        '<th style="text-align:left;">They also buy…</th>' +
                        '<th title="% of transactions containing both items">Support</th>' +
                        '<th title="% of antecedent transactions that also have consequent">Confidence</th>' +
                        '<th title="How much more likely vs random chance (>1 = positive, >2 = strong)">Lift</th>' +
                        '<th>Strength</th>' +
                        '<th>Co-occurs</th>' +
                        '</tr></thead>' +
                        '<tbody>' + rows + '</tbody>' +
                        '</table></div>' +
                        '<div style="margin-top:14px;padding:14px;background:var(--surface2);border-radius:var(--r-sm);">' +
                        '<div style="font-weight:600;font-size:.85rem;margin-bottom:6px;">How to use these insights:</div>' +
                        '<div style="font-size:.8rem;color:var(--text2);line-height:1.7;">' +
                        '• <strong>Bundle deals</strong> — pair high-lift products for combo promotions<br>' +
                        '• <strong>Shelf placement</strong> — put strongly associated products near each other<br>' +
                        '• <strong>Cross-selling</strong> — suggest the consequent when a customer buys the antecedent<br>' +
                        '• <strong>Lift &gt; 2.0</strong> means customers are 2× more likely to buy those items together' +
                        '</div>' +
                        '</div>';
                });
            }

            // ════════════════════════════════════════════
            // ML PRODUCT COMBO RECOMMENDATIONS
            // ════════════════════════════════════════════
            async function loadCombos() {
                const resultEl = document.getElementById('combo-result');
                if (resultEl) resultEl.innerHTML = '<div style="text-align:center;padding:30px;color:var(--text3);">Fetching ML combo recommendations…</div>';

                const cartRaw = (document.getElementById('combo-cart')?.value || '').trim();
                const topN = parseInt(document.getElementById('combo-topn')?.value) || 5;
                const cartItems = cartRaw ? cartRaw.split(',').map(s => s.trim()).filter(Boolean) : [];

                const r = await apiPost('get_combo_recommendations', {
                    cart_items: cartItems,
                    top_n: topN
                });

                if (!resultEl) return;
                if (!r?.success) {
                    resultEl.innerHTML = '<div class="empty-state"><div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></div><div class="empty-text">' +
                        (r?.error || 'Could not reach ML API. Make sure pos-ml-api-johv.onrender.com is online.') +
                        '</div></div>';
                    return;
                }

                const data = r.data || {};
                // API returns 'recommendations'; local offline fallback returns 'combos' (also mirrored into
                // 'recommendations' server-side, but we read 'combos' first since its shape is different).
                const recs = (data.combos && data.combos.length) ? data.combos : (data.recommendations || []);
                const basedOn = data.based_on || [];
                const isLocal = data.source === 'local';

                const offlineBanner = isLocal ?
                    '<div style="background:rgba(244,160,36,.12);border:1.5px solid rgba(244,160,36,.4);border-radius:10px;padding:10px 14px;margin-bottom:12px;font-size:.83rem;color:#7a5500;"><strong>Offline mode:</strong> ' +
                    (data.message || 'ML API unreachable — showing combos computed from your own sales history.') + '</div>' :
                    '';

                if (!recs.length) {
                    resultEl.innerHTML = offlineBanner + '<div class="empty-state"><div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg></div>' +
                        '<div class="empty-text">No combo recommendations found. Make some sales transactions first, or try different cart items.</div></div>';
                    return;
                }

                const basedOnHtml = (basedOn.length && !isLocal) ?
                    '<div style="margin-bottom:12px;font-size:.82rem;color:var(--text2);">Based on: ' +
                    basedOn.map(i => '<strong>' + i + '</strong>').join(', ') + '</div>' :
                    '';

                const cards = recs.map((rec, idx) => {
                    const rank = idx + 1;

                    if (isLocal || (rec.item_a && rec.item_b)) {
                        // ── Local co-occurrence shape ──
                        const label = rec.label || (rec.item_a + ' + ' + rec.item_b);
                        const freqTag = rec.frequency !== undefined ?
                            '<span style="font-size:.75rem;font-weight:700;color:var(--accent2);background:rgba(244,160,36,.08);border-radius:6px;padding:2px 8px;">' + rec.frequency + '% of orders</span>' : '';
                        const cntTag = rec.co_occurrences !== undefined ?
                            '<span style="font-size:.75rem;color:var(--text3);">' + rec.co_occurrences + ' co-purchases</span>' : '';
                        return '<div style="display:flex;align-items:center;gap:12px;padding:12px 14px;border-radius:10px;background:var(--surface);border:1px solid var(--border);margin-bottom:8px;">' +
                            '<div style="font-size:1.5rem;font-weight:900;color:var(--text3);min-width:28px;text-align:center;">' + rank + '</div>' +
                            '<div style="flex:1;">' +
                            '<div style="font-weight:700;font-size:.95rem;">' + label + '</div>' +
                            '<div style="display:flex;gap:8px;margin-top:4px;flex-wrap:wrap;">' + freqTag + cntTag + '</div>' +
                            '</div>' +
                            '<div style="display:flex;align-items:center;justify-content:center;"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg></div>' +
                            '</div>';
                    }

                    // ── ML API shape ──
                    const name = rec.recommended_products ?? rec.product ?? (typeof rec === 'string' ? rec : JSON.stringify(rec));
                    const lift = rec.lift !== undefined ? parseFloat(rec.lift) : null;
                    const conf = rec.confidence !== undefined ? (parseFloat(rec.confidence) * 100).toFixed(1) + '%' : null;
                    const liftBg = lift >= 2 ? 'rgba(45,122,58,.1)' : lift >= 1 ? 'rgba(244,160,36,.08)' : 'rgba(212,80,10,.06)';
                    const liftColor = lift >= 2 ? 'var(--green)' : lift >= 1 ? 'var(--accent2)' : 'var(--danger)';
                    const liftTag = lift !== null ? '<span style="font-size:.75rem;font-weight:700;color:' + liftColor + ';background:' + liftBg + ';border-radius:6px;padding:2px 8px;">lift ' + lift.toFixed(2) + 'x</span>' : '';
                    const confTag = conf ? '<span style="font-size:.75rem;color:var(--text3);">conf ' + conf + '</span>' : '';
                    return '<div style="display:flex;align-items:center;gap:12px;padding:12px 14px;border-radius:10px;background:var(--surface);border:1px solid var(--border);margin-bottom:8px;">' +
                        '<div style="font-size:1.5rem;font-weight:900;color:var(--text3);min-width:28px;text-align:center;">' + rank + '</div>' +
                        '<div style="flex:1;">' +
                        '<div style="font-weight:700;font-size:.95rem;">' + name + '</div>' +
                        '<div style="display:flex;gap:8px;margin-top:4px;flex-wrap:wrap;">' + liftTag + confTag + '</div>' +
                        '</div>' +
                        '<div style="display:flex;align-items:center;justify-content:center;"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg></div>' +
                        '</div>';
                }).join('');

                resultEl.innerHTML = offlineBanner + basedOnHtml + cards +
                    '<div style="margin-top:10px;padding:10px 12px;background:var(--surface);border-radius:8px;border-left:3px solid var(--accent);font-size:.82rem;color:var(--text2);">' +
                    '<strong>How to use:</strong> Bundle these products together, create combo deals, or suggest them at checkout when the base item is in cart.' +
                    '</div>';
            }

            // ════════════════════════════════════════════
            // TRANSFER WAREHOUSE → STORE
            // ════════════════════════════════════════════
            let _allProdsForTransfer = [];

            function openTransferModal() {
                // Load all products for the dropdown
                apiGetProducts().then(r => {
                    if (!r?.success) return;
                    _allProdsForTransfer = r.data;
                    _populateTransferDropdown(-1);
                });
                document.getElementById('transfer-qty').value = '';
                document.getElementById('transfer-note').value = '';
                document.getElementById('transfer-wh-avail').textContent = '—';
                openModal('transfer-modal');
            }

            function openTransferModalFor(productId) {
                if (!_allProdsForTransfer.length) {
                    if (typeof invProds !== 'undefined' && invProds.length) {
                        _allProdsForTransfer = invProds;
                    } else if (typeof whProds !== 'undefined' && whProds.length) {
                        _allProdsForTransfer = whProds;
                    }
                }
                _populateTransferDropdown(productId);
                apiGetProducts().then(r => {
                    if (!r?.success || !Array.isArray(r.data)) return;
                    _allProdsForTransfer = r.data;
                    _populateTransferDropdown(productId);
                }).catch(() => {});
                const qtyEl = document.getElementById('transfer-qty');
                if (qtyEl) qtyEl.value = '';
                const noteEl = document.getElementById('transfer-note');
                if (noteEl) noteEl.value = '';
                openModal('transfer-modal');
            }

            function _populateTransferDropdown(selectedId) {
                const sel = document.getElementById('transfer-product');
                if (!sel) return;
                const prods = _allProdsForTransfer.length ? _allProdsForTransfer :
                              ((typeof invProds !== 'undefined' && invProds.length) ? invProds :
                              ((typeof whProds !== 'undefined' && whProds.length) ? whProds : []));
                sel.innerHTML = prods.map(p => {
                    const wq = p.warehouse_quantity !== undefined ? p.warehouse_quantity : 0;
                    return '<option value="' + p.id + '"' + (p.id == selectedId ? ' selected' : '') + '>' +
                        escapeHtml(p.name) + ' (WH: ' + wq + ')</option>';
                }).join('');
                if (selectedId) sel.value = selectedId;
                sel.onchange = _updateTransferAvail;
                _updateTransferAvail();
            }

            function _updateTransferAvail() {
                const sel = document.getElementById('transfer-product');
                if (!sel) return;
                const pid = parseInt(sel.value);
                const prods = _allProdsForTransfer.length ? _allProdsForTransfer :
                              ((typeof invProds !== 'undefined' && invProds.length) ? invProds :
                              ((typeof whProds !== 'undefined' && whProds.length) ? whProds : []));
                const p = prods.find(x => x.id == pid);
                const avail = p ? (p.warehouse_quantity !== undefined ? p.warehouse_quantity : 0) : 0;
                // Same case/bundle/pcs split already used on the Warehouse table itself —
                // reused here, not reimplemented, so the two displays can never drift apart.
                const units = p ? splitQtyIntoUnits(avail, p) : {
                    cases: 0,
                    bundles: 0,
                    pcs: 0
                };
                const setTxt = (id, val) => {
                    const e = document.getElementById(id);
                    if (e) e.textContent = val;
                };
                setTxt('transfer-wh-cases', units.cases || '—');
                setTxt('transfer-wh-bundles', units.bundles || '—');
                setTxt('transfer-wh-pcs', units.pcs || '—');
                const el = document.getElementById('transfer-wh-avail');
                if (el) el.textContent = avail + ' pcs';
            }

            function doTransfer() {
                const pid = parseInt(document.getElementById('transfer-product')?.value);
                const qty = parseInt(document.getElementById('transfer-qty')?.value);
                const note = document.getElementById('transfer-note')?.value.trim() || 'Transfer to store';
                if (!pid || !qty || qty < 1) {
                    toast('Select product and enter quantity', 'error');
                    return;
                }
                const btn = document.getElementById('transfer-save-btn');
                setLoading(btn, true);
                apiPost('transfer_to_store', {
                    product_id: pid,
                    qty,
                    note
                }).then(r => {
                    setLoading(btn, false);
                    if (!r?.success) {
                        toast(r?.error || 'Transfer failed', 'error');
                        return;
                    }
                    toast('Transferred to store shelf!', 'success');
                    closeModal('transfer-modal');
                    _allProdsForTransfer = [];
                    invalidateProdCache();
                    if (typeof loadWhProducts === 'function') {
                        loadWhProducts(true);
                        loadWhLog();
                    }
                    if (typeof loadInvProds === 'function') loadInvProds(true);
                }).catch(() => {
                    setLoading(btn, false);
                    toast('Network error during transfer', 'error');
                });
            }

            document.addEventListener('DOMContentLoaded', function() {
                dashInit();
                prodsInit();
                salesInit();
                analyticsInit();
                forecastInit();
                settingsInit();
                warehouseInit();
                checkShiftLock(); // "No Count, No Transaction" mandatory shift gate — runs on every protected page

                // ── QUIETLY WAKE UP THE ML API IN THE BACKGROUND ──
                // Render's free tier puts pos-ml-api-johv.onrender.com to sleep after a
                // period of no traffic, and the first request after that can take
                // 20-30s to respond while it spins back up. Rather than the user
                // eating that wait the moment they actually open Forecast/Combos,
                // fire a throwaway request the instant the app itself loads — by
                // the time they navigate there, the instance has had a head start.
                // Deliberately NOT awaited — this must never block or be visible to
                // the user, success or failure. Once per browser tab per 10 minutes
                // (not on every single page click) so it doesn't add needless load.
                (function warmMlApiInBackground() {
                    const lastWarm = parseInt(sessionStorage.getItem('_mlWarmAt') || '0', 10);
                    if (Date.now() - lastWarm < 10 * 60 * 1000) return;
                    const runWarm = () => {
                        sessionStorage.setItem('_mlWarmAt', String(Date.now()));
                        // Raw fetch on purpose, NOT apiGet() — apiGet() toasts on failure
                        // and redirects to login on a 401.
                        fetch(API_BASE + 'get_ml_stores').catch(() => {});
                    };
                    if ('requestIdleCallback' in window) requestIdleCallback(runWarm, { timeout: 3000 });
                    else setTimeout(runWarm, 2000);
                })();

                // Show & init draggable scanner on dashboard only
                const sf = document.getElementById('scanner-float');
                if (sf) {
                    if (typeof cur_page !== 'undefined' && cur_page === 'dashboard') {
                        sf.style.display = 'block';
                    }
                    initDraggableScanner();
                }

                // ── CART: NO-MOUSE KEYBOARD HOTKEY NAVIGATION ──────────────────────────
                // Active only while the Cart modal is open. ↑/↓ move the highlighted row
                // (and real focus) between qty boxes; ←/→ step that row's qty by 1;
                // typing a number while a qty box is focused edits it directly (native
                // input behavior — no extra code needed); Enter/H/E/C/X drive the
                // Process Payment / Hold / Held Carts / Clear / Exit terminal actions.
                (function initCartKeyboardNav() {
                    document.addEventListener('keydown', function(e) {
                        const cartModal = document.getElementById('cart-modal');
                        if (!cartModal || !cartModal.classList.contains('open')) return;

                        const active = document.activeElement;
                        const inQtyInput = !!(active && active.classList && active.classList.contains('cart-qty-input'));
                        const inCashInput = !!(active && active.id === 'cash-input');
                        const inPresetBtn = !!(active && active.classList && active.classList.contains('preset-btn'));
                        const isTypingField = !!(active && (active.tagName === 'INPUT' || active.tagName === 'TEXTAREA'));

                        // If user is focused on a fixed value button and types a number (0-9), redirect immediately into Cash Tendered
                        if (inPresetBtn && e.key >= '0' && e.key <= '9' && !e.ctrlKey && !e.metaKey && !e.altKey) {
                            const cashEl = document.getElementById('cash-input');
                            if (cashEl) {
                                e.preventDefault();
                                cashEl.focus();
                                cashEl.value = e.key;
                                calcChange();
                                return;
                            }
                        }

                        switch (e.key) {
                            case 'ArrowUp':
                                if (!cart.length) return;
                                e.preventDefault();
                                if (inPresetBtn) {
                                    // Step back up from presets into Cash Tendered
                                    const cashEl = document.getElementById('cash-input');
                                    if (cashEl) {
                                        cashEl.focus();
                                        cashEl.select();
                                    }
                                    break;
                                }
                                if (active && active.id === 'pay-btn') {
                                    // Step back up from Pay button to presets or cash input
                                    const activePreset = document.querySelector('#presets .preset-btn.active') || document.querySelector('#presets .preset-btn');
                                    if (activePreset) {
                                        activePreset.focus();
                                    } else {
                                        const cashEl = document.getElementById('cash-input');
                                        if (cashEl) {
                                            cashEl.focus();
                                            cashEl.select();
                                        }
                                    }
                                    break;
                                }
                                if (inCashInput) {
                                    // Step back up out of Cash Tendered into the last cart row.
                                    focusedCartIdx = cart.length - 1;
                                    focusCartQtyInput(cart[focusedCartIdx].product_id);
                                    renderCartFocusHighlight();
                                    break;
                                }
                                focusedCartIdx = focusedCartIdx <= 0 ? cart.length - 1 : focusedCartIdx - 1;
                                focusCartQtyInput(cart[focusedCartIdx].product_id);
                                renderCartFocusHighlight();
                                break;
                            case 'ArrowDown':
                                if (!cart.length) return;
                                e.preventDefault();
                                if (inCashInput) {
                                    // Move focus down from Cash Tendered to the active preset or first preset (fix money) button
                                    const targetPreset = document.querySelector('#presets .preset-btn.active') || document.querySelector('#presets .preset-btn');
                                    if (targetPreset) {
                                        targetPreset.focus();
                                    } else {
                                        const payBtn = document.getElementById('pay-btn');
                                        if (payBtn && !payBtn.disabled) payBtn.focus();
                                    }
                                    break;
                                }
                                if (inPresetBtn) {
                                    // Move focus down from presets to the Process Payment button if enabled
                                    const payBtn = document.getElementById('pay-btn');
                                    if (payBtn && !payBtn.disabled) {
                                        payBtn.focus();
                                    }
                                    break;
                                }
                                if (focusedCartIdx >= cart.length - 1) {
                                    // Done scanning/adjusting — hand off straight to Cash Tendered so
                                    // the cashier can type the amount and hit Enter with no mouse.
                                    focusedCartIdx = -1;
                                    renderCartFocusHighlight();
                                    focusCartCashTendered(true);
                                    break;
                                }
                                focusedCartIdx = focusedCartIdx + 1;
                                focusCartQtyInput(cart[focusedCartIdx].product_id);
                                renderCartFocusHighlight();
                                break;
                            case 'ArrowLeft':
                                if (inCashInput) return; // Allow normal cursor movement in cash input
                                if (inPresetBtn) {
                                    e.preventDefault();
                                    const presets = Array.from(document.querySelectorAll('#presets .preset-btn'));
                                    const currIdx = presets.indexOf(active);
                                    if (currIdx > 0) {
                                        presets[currIdx - 1].focus();
                                    } else if (presets.length) {
                                        presets[presets.length - 1].focus();
                                    }
                                    break;
                                }
                                if (focusedCartIdx < 0 || focusedCartIdx >= cart.length) return;
                                e.preventDefault();
                                changeQty(cart[focusedCartIdx].product_id, -1);
                                break;
                            case 'ArrowRight':
                                if (inCashInput) return; // Allow normal cursor movement in cash input
                                if (inPresetBtn) {
                                    e.preventDefault();
                                    const presets = Array.from(document.querySelectorAll('#presets .preset-btn'));
                                    const currIdx = presets.indexOf(active);
                                    if (currIdx >= 0 && currIdx < presets.length - 1) {
                                        presets[currIdx + 1].focus();
                                    } else if (presets.length) {
                                        presets[0].focus();
                                    }
                                    break;
                                }
                                if (focusedCartIdx < 0 || focusedCartIdx >= cart.length) return;
                                e.preventDefault();
                                changeQty(cart[focusedCartIdx].product_id, 1);
                                break;
                            case ' ':
                                if (inPresetBtn) {
                                    e.preventDefault();
                                    active.click();
                                    const cashEl = document.getElementById('cash-input');
                                    if (cashEl) {
                                        cashEl.focus();
                                        cashEl.select();
                                    }
                                    break;
                                }
                                break;
                            case 'Enter': {
                                // 1. CRITICAL: Never allow a barcode scanner burst to accidentally trigger payment
                                if (window._isScannerBurstActive || (Date.now() - (window._lastScannerCompletedTime || 0)) < 750) {
                                    e.preventDefault();
                                    return;
                                }
                                if (inPresetBtn) {
                                    e.preventDefault();
                                    active.click();
                                    const cashEl = document.getElementById('cash-input');
                                    if (cashEl) {
                                        cashEl.focus();
                                        cashEl.select();
                                    }
                                    break;
                                }
                                // 2. Quantity input: commit the updated quantity only, do NOT trigger payment
                                if (inQtyInput) {
                                    e.preventDefault();
                                    const pid = parseInt(active.id.replace('cart-qty-', ''));
                                    setQtyDirect(pid, active.value);
                                    focusCartCashTendered(true);
                                    break;
                                }
                                // 3. Payment: only allow deliberate Enter while in Cash Tendered or directly on Pay button
                                if (inCashInput || (active && active.id === 'pay-btn')) {
                                    e.preventDefault();
                                    const payBtn = document.getElementById('pay-btn');
                                    if (payBtn && !payBtn.disabled) processPayment();
                                }
                                break;
                            }
                            case 'h':
                            case 'H':
                                if (isTypingField) return;
                                e.preventDefault();
                                holdCurrentCart();
                                break;
                            case 'e':
                            case 'E':
                                if (isTypingField) return;
                                e.preventDefault();
                                toggleHeldCartsMenu();
                                break;
                            case 'c':
                            case 'C':
                                if (isTypingField) return;
                                e.preventDefault();
                                clearCart();
                                break;
                            case 'x':
                            case 'X':
                                if (isTypingField) return;
                                e.preventDefault();
                                closeModal('cart-modal');
                                break;
                        }
                    });

                    // Click outside the Held Carts dropdown to close it
                    document.addEventListener('click', function(e) {
                        const menu = document.getElementById('held-carts-menu');
                        const btn = document.getElementById('held-carts-btn');
                        if (!menu || menu.style.display === 'none') return;
                        if (!menu.contains(e.target) && !btn.contains(e.target)) menu.style.display = 'none';
                    });
                })();

                // ── ALL MODALS: NO-MOUSE SCROLL NAVIGATION ─────────────────────────────
                // Every other modal (Void Order, Add Product, Product History, etc.) can
                // overflow taller than the screen, and until now the only way to reach
                // the cut-off content was a mouse wheel or dragging the scrollbar. This
                // mirrors the Cart's own no-mouse philosophy for the rest of the app:
                // ↑/↓/PageUp/PageDown/Home/End scroll the open modal vertically, ←/→
                // scroll a wide table (Product History) horizontally. Skipped whenever
                // focus is in a text field so normal typing/cursor movement is never
                // hijacked, and skipped entirely for the Cart modal since its own arrows
                // already mean something else there (see initCartKeyboardNav above).
                (function initModalScrollNav() {
                    const SCROLL_KEYS = ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'PageUp', 'PageDown', 'Home', 'End'];
                    document.addEventListener('keydown', function(e) {
                        if (!SCROLL_KEYS.includes(e.key)) return;
                        const active = document.activeElement;
                        const isTypingField = !!(active && (
                            (active.tagName === 'INPUT' && !['checkbox', 'radio', 'button'].includes(active.type)) ||
                            active.tagName === 'TEXTAREA' || active.tagName === 'SELECT' || active.isContentEditable
                        ));
                        if (isTypingField) return;
                        const openModals = Array.from(document.querySelectorAll('.modal-overlay.open'));
                        const top = openModals[openModals.length - 1];
                        if (!top || top.id === 'cart-modal') return;
                        const modalBody = top.querySelector('.modal');
                        if (!modalBody) return;
                        // Prefer a wide table's own horizontal-scroll wrapper for ←/→ (e.g.
                        // Product History) over the modal's outer container, which usually
                        // has no horizontal overflow of its own.
                        const tableWrap = top.querySelector('.table-wrap');
                        const STEP = 70;
                        switch (e.key) {
                            case 'ArrowUp':
                                e.preventDefault();
                                modalBody.scrollBy({
                                    top: -STEP,
                                    behavior: 'smooth'
                                });
                                break;
                            case 'ArrowDown':
                                e.preventDefault();
                                modalBody.scrollBy({
                                    top: STEP,
                                    behavior: 'smooth'
                                });
                                break;
                            case 'ArrowLeft':
                                e.preventDefault();
                                (tableWrap && tableWrap.scrollWidth > tableWrap.clientWidth ? tableWrap : modalBody).scrollBy({
                                    left: -STEP,
                                    behavior: 'smooth'
                                });
                                break;
                            case 'ArrowRight':
                                e.preventDefault();
                                (tableWrap && tableWrap.scrollWidth > tableWrap.clientWidth ? tableWrap : modalBody).scrollBy({
                                    left: STEP,
                                    behavior: 'smooth'
                                });
                                break;
                            case 'PageUp':
                                e.preventDefault();
                                modalBody.scrollBy({
                                    top: -modalBody.clientHeight * 0.85,
                                    behavior: 'smooth'
                                });
                                break;
                            case 'PageDown':
                                e.preventDefault();
                                modalBody.scrollBy({
                                    top: modalBody.clientHeight * 0.85,
                                    behavior: 'smooth'
                                });
                                break;
                            case 'Home':
                                e.preventDefault();
                                modalBody.scrollTo({
                                    top: 0,
                                    behavior: 'smooth'
                                });
                                break;
                            case 'End':
                                e.preventDefault();
                                modalBody.scrollTo({
                                    top: modalBody.scrollHeight,
                                    behavior: 'smooth'
                                });
                                break;
                        }
                    });
                })();

                // ── PAGE-LEVEL SCROLL PANELS: NO-MOUSE SCROLL NAVIGATION ────────────────
                // Products (Warehouse), Recent Stock Movements (Warehouse), and Sales
                // History are no longer behind a collapse/expand toggle — they're always
                // fully visible now, which means they can run taller than the screen.
                // Each one is wrapped in a focusable .scroll-panel (tabindex="0"): Tab to
                // it, then ↑/↓/←/→/PageUp/PageDown/Home/End scroll that specific table in
                // every direction — no mouse or scrollbar needed. Skipped while typing in
                // a field so normal cursor movement is never hijacked.
                (function initScrollPanelNav() {
                    const SCROLL_KEYS = ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'PageUp', 'PageDown', 'Home', 'End'];
                    document.addEventListener('keydown', function(e) {
                        if (!SCROLL_KEYS.includes(e.key)) return;
                        const active = document.activeElement;
                        const isTypingField = !!(active && (
                            (active.tagName === 'INPUT' && !['checkbox', 'radio', 'button'].includes(active.type)) ||
                            active.tagName === 'TEXTAREA' || active.tagName === 'SELECT' || active.isContentEditable
                        ));
                        if (isTypingField) return;
                        const panel = active && active.closest ? active.closest('.scroll-panel') : null;
                        if (!panel) return;
                        const STEP = 70;
                        switch (e.key) {
                            case 'ArrowUp':
                                e.preventDefault();
                                panel.scrollBy({
                                    top: -STEP,
                                    behavior: 'smooth'
                                });
                                break;
                            case 'ArrowDown':
                                e.preventDefault();
                                panel.scrollBy({
                                    top: STEP,
                                    behavior: 'smooth'
                                });
                                break;
                            case 'ArrowLeft':
                                e.preventDefault();
                                panel.scrollBy({
                                    left: -STEP,
                                    behavior: 'smooth'
                                });
                                break;
                            case 'ArrowRight':
                                e.preventDefault();
                                panel.scrollBy({
                                    left: STEP,
                                    behavior: 'smooth'
                                });
                                break;
                            case 'PageUp':
                                e.preventDefault();
                                panel.scrollBy({
                                    top: -panel.clientHeight * 0.85,
                                    behavior: 'smooth'
                                });
                                break;
                            case 'PageDown':
                                e.preventDefault();
                                panel.scrollBy({
                                    top: panel.clientHeight * 0.85,
                                    behavior: 'smooth'
                                });
                                break;
                            case 'Home':
                                e.preventDefault();
                                panel.scrollTo({
                                    top: 0,
                                    behavior: 'smooth'
                                });
                                break;
                            case 'End':
                                e.preventDefault();
                                panel.scrollTo({
                                    top: panel.scrollHeight,
                                    behavior: 'smooth'
                                });
                                break;
                        }
                    });
                })();


                // Physical scanners act as keyboards: they type chars fast then send Enter or Tab,
                // or emit a fast burst followed by silence (scanners configured without a suffix).
                // We intercept all variants here and route to the correct handler per page/context.
                (function initGlobalHIDScanner() {
                    let _buf = '';
                    let _lastKey = 0;
                    let _fastStreak = 0; // consecutive keystrokes arriving faster than HID_SPEED_MS
                    let _firstKeyTime = 0;
                    let _autoSubmitTimer = null;
                    let _burstTargetInput = null;
                    let _burstPreValue = '';
                    const HID_SPEED_MS = 120; // relaxed to 120ms for Bluetooth LE, USB HID, & wireless dongles
                    const HID_MIN_LEN = 3; // minimum barcode length to accept

                    window._isScannerBurstActive = false;
                    window._lastScannerCompletedTime = 0;

                    // Fields where manual typing is the field's own primary purpose
                    const MANUAL_ENTRY_FIELD_IDS = new Set([
                        'dash-manual-bc', 'prod-scan-manual',
                        'new-cat-input', 'p-barcode',
                        'qr-cases', 'qr-bundle', 'qr-pcs',
                        'po-cases', 'po-bundle', 'po-pcs',
                        'search-inp', 'prod-search',
                        'cd-value', 'cd-reason',
                    ]);
                    const MANUAL_ENTRY_FIELD_CLASSES = [
                        'nd-product-search',
                        'nd-st-cases', 'nd-st-bundle', 'nd-st-pcs',
                        'nd-wh-cases', 'nd-wh-bundle', 'nd-wh-pcs',
                    ];
                    const isPureManualField = (el) => {
                        if (!el) return false;
                        if (MANUAL_ENTRY_FIELD_IDS.has(el.id)) return true;
                        return MANUAL_ENTRY_FIELD_CLASSES.some(c => el.classList?.contains(c));
                    };

                    // Intercept in the CAPTURE phase on window so scanner events run BEFORE
                    // any document/element listeners, especially initCartKeyboardNav!
                    window.addEventListener('keydown', function(e) {
                        // Auth pages (login, signup, forgot, reset, landing, activate) have no
                        // barcode-scanner context. Bail out immediately so the burst
                        // detector never misinterprets fast typing.
                        const isApp = (typeof window.isAppPage !== 'undefined' ? window.isAppPage : (typeof isAppPage !== 'undefined' ? isAppPage : (typeof cur_page !== 'undefined' && !['login', 'signup', 'forgot', 'reset', 'landing', 'activate'].includes(cur_page))));
                        if (!isApp) return;
                        const now = Date.now();
                        const active = document.activeElement;
                        const inCartOrQty = !!(active && (active.id === 'cash-input' || active.classList?.contains('cart-qty-input')));
                        const inSearchInp = !!(active && active.id === 'search-inp');
                        const isEditable = active && (active.tagName === 'INPUT' || active.tagName === 'TEXTAREA' || active.tagName === 'SELECT' || active.isContentEditable);

                        const fast = (now - _lastKey) < HID_SPEED_MS;
                        _lastKey = now;
                        _fastStreak = fast ? _fastStreak + 1 : 0;
                        if (!fast && _buf.length === 0) {
                            _firstKeyTime = now;
                        }
                        const looksLikeScanner = _fastStreak >= 2;

                        if (looksLikeScanner) {
                            window._isScannerBurstActive = true;
                        }

                        // Handle trailing Enter or Tab from barcode scanner
                        if (e.key === 'Enter' || e.key === 'Tab') {
                            clearTimeout(_autoSubmitTimer);
                            const code = _buf.trim();
                            const wasScanner = looksLikeScanner || _fastStreak >= 1 || (code.length >= HID_MIN_LEN && (now - _firstKeyTime) < (code.length * 130));

                            if (wasScanner && code.length >= HID_MIN_LEN) {
                                // CRITICAL: Stop propagation so initCartKeyboardNav NEVER gets this Enter!
                                e.preventDefault();
                                e.stopPropagation();
                                e.stopImmediatePropagation();

                                // If characters leaked into Cash Tendered, Qty, or Search bar, restore clean value
                                if (_burstTargetInput) {
                                    _burstTargetInput.value = _burstPreValue;
                                    if (_burstTargetInput.id === 'cash-input' && typeof calcChange === 'function') {
                                        calcChange();
                                    } else if (_burstTargetInput.id === 'search-inp' && typeof filterProds === 'function') {
                                        filterProds();
                                        hideDashSearchSuggestSoon();
                                    }
                                }

                                window._lastScannerCompletedTime = Date.now();
                                window._isScannerBurstActive = false;
                                _buf = '';
                                _fastStreak = 0;
                                _burstTargetInput = null;

                                routeHIDScan(code);
                                return;
                            }

                            // If not a scanner burst, reset buffer and let normal Enter pass
                            _buf = '';
                            _fastStreak = 0;
                            _burstTargetInput = null;
                            window._isScannerBurstActive = false;
                            return;
                        }

                        if (e.key.length === 1) {
                            // On the very first keystroke of a potential burst, record the focused input
                            if (_buf.length === 0) {
                                _burstTargetInput = isEditable ? active : null;
                                _burstPreValue = _burstTargetInput ? (_burstTargetInput.value || '') : '';
                            }

                            // If user is in cash-input or cart-qty and rapid burst starts:
                            // Immediately restore pre-burst value and suppress keyboard leak!
                            if (inCartOrQty && (looksLikeScanner || fast)) {
                                e.preventDefault();
                                e.stopPropagation();
                                e.stopImmediatePropagation();
                                if (_burstTargetInput && _burstTargetInput.value !== _burstPreValue) {
                                    _burstTargetInput.value = _burstPreValue;
                                    if (_burstTargetInput.id === 'cash-input' && typeof calcChange === 'function') {
                                        calcChange();
                                    }
                                }
                            } else if (isEditable && looksLikeScanner && !isPureManualField(active)) {
                                e.preventDefault();
                                e.stopPropagation();
                                e.stopImmediatePropagation();
                            }

                            _buf += e.key;

                            // Scanners with NO suffix configured: auto-submit after 85ms of silence
                            // following a fast streak.
                            clearTimeout(_autoSubmitTimer);
                            if (looksLikeScanner && _buf.length >= HID_MIN_LEN) {
                                _autoSubmitTimer = setTimeout(() => {
                                    const code = _buf.trim();
                                    if (code && code.length >= HID_MIN_LEN) {
                                        if (_burstTargetInput) {
                                            _burstTargetInput.value = _burstPreValue;
                                            if (_burstTargetInput.id === 'cash-input' && typeof calcChange === 'function') {
                                                calcChange();
                                            }
                                        }
                                        window._lastScannerCompletedTime = Date.now();
                                        window._isScannerBurstActive = false;
                                        _buf = '';
                                        _fastStreak = 0;
                                        _burstTargetInput = null;
                                        routeHIDScan(code);
                                    }
                                }, 110);
                            }
                        } else if (e.key !== 'Shift') {
                            clearTimeout(_autoSubmitTimer);
                            if (!fast) {
                                _buf = '';
                                _fastStreak = 0;
                                _burstTargetInput = null;
                                window._isScannerBurstActive = false;
                            }
                        }
                    }, true);

                    let _lastRoutedBarcode = '';
                    let _lastRoutedTime = 0;
                    const SCAN_DEBOUNCE_MS = 320;

                    function routeHIDScan(barcode) {
                        // Defense-in-depth: auth pages (login, signup, forgot, reset, landing)
                        // have no scanner context — never attempt a product lookup from typed
                        // text. The isAppPage guard in the keydown handler above is the
                        // primary gate; this one catches any programmatic calls too.
                        if (cur_page === 'login' || cur_page === 'signup' || cur_page === 'forgot' || cur_page === 'reset' || cur_page === 'landing') return;
                        // 1. Remove non-printable ASCII control characters (\x00-\x1F, \x7F)
                        barcode = String(barcode || '').replace(/[\x00-\x1F\x7F]/g, '');
                        // 2. Remove common AIM symbology prefixes (e.g. ]C1, ]E0, ]Q1, ]e0, etc.)
                        barcode = barcode.replace(/^\][a-zA-Z0-9]{2}/, '');
                        // 3. Normalise: strip leading/trailing whitespace
                        barcode = barcode.trim();
                        if (!barcode) return;

                        // 4. DEBOUNCE: Suppress hardware scanner double-trigger bounce of the identical code within 320ms
                        const now = Date.now();
                        if (barcode === _lastRoutedBarcode && (now - _lastRoutedTime) < SCAN_DEBOUNCE_MS) {
                            return;
                        }
                        _lastRoutedBarcode = barcode;
                        _lastRoutedTime = now;

                        // 0. Scanning receipt barcode (format ORD-XXXXXX) jumps straight into Void flow
                        if (/^ORD-[A-Z0-9]{4,}$/i.test(barcode)) {
                            openVoidOrderModal(barcode.toUpperCase());
                            return;
                        }

                        // 1. If the New Delivery modal is open, fill whichever line item's search box has focus
                        const ndModal = document.getElementById('new-delivery-modal');
                        if (ndModal && ndModal.classList.contains('open')) {
                            const active = document.activeElement;
                            let targetRowId = null;
                            if (active && active.classList && active.classList.contains('nd-product-search')) {
                                targetRowId = active.closest('.nd-item')?.id;
                            } else if (_ndFocusedRowId && document.getElementById(_ndFocusedRowId)) {
                                targetRowId = _ndFocusedRowId;
                            }
                            if (targetRowId) {
                                apiGet('get_product_by_barcode', {
                                    barcode
                                }).then(r => {
                                    if (!r?.success) {
                                        toast('Product not found: ' + barcode, 'error');
                                        return;
                                    }
                                    const p = r.data;
                                    if (typeof invProds !== 'undefined' && !invProds.find(x => x.id == p.id)) invProds.push(p);
                                    if (typeof whProds !== 'undefined' && !whProds.find(x => x.id == p.id)) whProds.push(p);
                                    const itemId = parseInt(targetRowId.replace('nd-item-', ''));
                                    _ndSelectProduct(itemId, p.id);
                                    toast('Scanned: ' + p.name, 'success');
                                });
                                return;
                            }
                            toast('Tap a product field first, then scan', 'warning');
                            return;
                        }

                        // 2. If product modal is open (add/edit) → fill barcode field
                        const prodModal = document.getElementById('prod-modal');
                        if (prodModal && prodModal.classList.contains('open')) {
                            const inp = document.getElementById('p-barcode');
                            if (inp) {
                                inp.value = barcode;
                                inp.dispatchEvent(new Event('input'));
                                toast('Barcode scanned into field', 'success');
                            }
                            return;
                        }

                        // 3. Products catalog page: if no modal is open, search product and open it
                        if (cur_page === 'products' && !document.querySelector('.modal-overlay.open')) {
                            const searchInp = document.getElementById('prod-search');
                            if (searchInp) {
                                searchInp.value = barcode;
                                searchInp.dispatchEvent(new Event('input'));
                            }
                            apiGet('get_product_by_barcode', {
                                barcode
                            }).then(r => {
                                if (!r?.success) {
                                    toast('Product not found: ' + barcode, 'error');
                                    return;
                                }
                                const p = r.data;
                                toast('Found product: ' + p.name, 'success');
                                if (typeof openProductModal === 'function') {
                                    openProductModal(p.id);
                                }
                            });
                            return;
                        }

                        // 4. On the Warehouse page with nothing else open: log delivery for scanned product
                        if (cur_page === 'warehouse' && !document.querySelector('.modal-overlay.open')) {
                            apiGet('get_product_by_barcode', {
                                barcode
                            }).then(r => {
                                if (!r?.success) {
                                    toast('Product not found: ' + barcode, 'error');
                                    return;
                                }
                                const p = r.data;
                                if (!whProds.find(x => x.id == p.id)) whProds.push(p);
                                openNewDeliveryModal();
                                _ndSelectProduct(1, p.id);
                                const supplierEl = document.getElementById('nd-supplier');
                                if (supplierEl && p.supplier) supplierEl.value = p.supplier;
                                toast('Scanned into New Delivery: ' + p.name, 'success');
                            });
                            return;
                        }

                        // 5. Default ── add to cart (works on dashboard from anywhere, and continuously in cart)
                        function handleAddProductToCart(p) {
                            if (!allProds.find(x => x.id == p.id)) allProds.push(p);
                            const addQty = typeof scanUnitQty === 'function' ? scanUnitQty(p) : 1;
                            const ex = cart.find(c => c.product_id === p.id && (c.stock_source || 'store') === 'store');
                            const addSuccess = addToCart(p.id, addQty);
                            if (addSuccess !== false) {
                                if (typeof updateScanCartCount === 'function') updateScanCartCount();
                                if (typeof playScanBeep === 'function') playScanBeep();
                                const finalQty = ex ? ex.qty : addQty;
                                toast(p.name + ' ×' + finalQty + ' in cart', 'success');
                                const cartModalEl = document.getElementById('cart-modal');
                                if (cartModalEl && !cartModalEl.classList.contains('open')) {
                                    openModal('cart-modal');
                                }
                            }
                        }

                        // Try local in-memory products FIRST for instant zero-latency response!
                        const cleanBc = barcode.trim().toLowerCase();
                        const localP = (Array.isArray(allProds) ? allProds : []).find(x => 
                            String(x.barcode || '').trim().toLowerCase() === cleanBc ||
                            String(x.pack_barcode || '').trim().toLowerCase() === cleanBc ||
                            String(x.case_barcode || '').trim().toLowerCase() === cleanBc
                        );
                        if (localP) {
                            handleAddProductToCart(localP);
                            return;
                        }

                        // Otherwise query server
                        apiGet('get_product_by_barcode', {
                            barcode
                        }).then(r => {
                            if (!r?.success) {
                                toast('Product not found: ' + barcode, 'error');
                                return;
                            }
                            handleAddProductToCart(r.data);
                        });
                    }

                    // Expose so other code can trigger a scan programmatically if needed
                    window.routeHIDScan = routeHIDScan;
                    window.triggerHIDScan = routeHIDScan;
                })();

                // ── GLOBAL KEYBOARD SHORTCUTS (page-aware) ─────────────────────────────
                // The Cart already has its own dedicated key handler (initCartKeyboardNav,
                // above) for when the Cart modal itself is open. This handler covers the
                // rest of the app: one key per page for the action a cashier/owner reaches
                // for most on that screen — most importantly "V" for Void, on both the
                // Dashboard and the Sales page, per request. Never fires while typing in a
                // field, while any modal is already open (so it can't fire "underneath"
                // a modal and do something unexpected), or alongside Ctrl/Cmd/Alt combos
                // (so browser/OS shortcuts are never hijacked).
                (function initGlobalShortcuts() {
                    const SHORTCUTS = {
                        dashboard: [{
                                key: 'v',
                                label: 'V',
                                desc: 'Void an order',
                                action: () => openVoidOrderModal()
                            },
                            {
                                key: 'o',
                                label: 'O',
                                desc: 'Open Cart',
                                action: () => openModal('cart-modal')
                            },
                            {
                                key: 'enter',
                                label: 'Enter',
                                desc: 'Open Cart & Tender Cash',
                                action: () => {
                                    if (cart.length > 0) openModal('cart-modal');
                                }
                            },
                            {
                                key: '/',
                                label: '/',
                                desc: 'Focus product search',
                                action: () => document.getElementById('search-inp')?.focus()
                            },
                        ],
                        products: [{
                                key: 'n',
                                label: 'N',
                                desc: 'Add a new product',
                                action: () => openAddModal()
                            },
                            {
                                key: '/',
                                label: '/',
                                desc: 'Focus product search',
                                action: () => document.getElementById('prod-search')?.focus()
                            },
                        ],
                        warehouse: [{
                                key: 'n',
                                label: 'N',
                                desc: 'New stock movement',
                                action: () => openMoveModal()
                            },
                            {
                                key: 'p',
                                label: 'P',
                                desc: 'Print all barcodes',
                                action: () => openPrintAllModal()
                            },
                            {
                                key: 'h',
                                label: 'H',
                                desc: 'Product history',
                                action: () => openHistoryModal()
                            },
                            {
                                key: '/',
                                label: '/',
                                desc: 'Focus warehouse search',
                                action: () => document.getElementById('wh-search')?.focus()
                            },
                        ],
                        sales: [{
                                key: 'v',
                                label: 'V',
                                desc: 'Void an order',
                                action: () => openVoidOrderModal()
                            },
                            {
                                key: '/',
                                label: '/',
                                desc: 'Focus by date filter',
                                action: () => document.getElementById('date-range-btn')?.click()
                            },
                        ],
                    };
                    // Inside the Cart itself, once it's open: H=Hold, E=Held carts, C=Clear,
                    // X=Close, Enter=Charge, arrows=navigate/adjust qty (see
                    // initCartKeyboardNav above) — listed here too so "?" shows the whole
                    // picture even though that handler runs separately.
                    const CART_SHORTCUTS = [{
                            label: 'H',
                            desc: 'Hold current cart'
                        },
                        {
                            label: 'E',
                            desc: 'Show held carts'
                        },
                        {
                            label: 'C',
                            desc: 'Clear cart'
                        },
                        {
                            label: 'X',
                            desc: 'Close cart'
                        },
                        {
                            label: '↑ / ↓',
                            desc: 'Move between cart lines'
                        },
                        {
                            label: '← / →',
                            desc: 'Adjust highlighted line qty'
                        },
                        {
                            label: 'Enter',
                            desc: 'Charge / confirm'
                        },
                    ];

                    function currentShortcuts() {
                        return SHORTCUTS[cur_page] || [];
                    }

                    document.addEventListener('keydown', function(e) {
                        const active = document.activeElement;
                        const isTypingField = !!(active && (
                            active.tagName === 'INPUT' || active.tagName === 'TEXTAREA' ||
                            active.tagName === 'SELECT' || active.isContentEditable
                        ));
                        if (isTypingField) return;
                        if (e.ctrlKey || e.metaKey || e.altKey) return;

                        if (e.key === '?') {
                            e.preventDefault();
                            showShortcutsHelp();
                            return;
                        }

                        // Every other shortcut is suppressed while any modal is open — the
                        // Cart's own handler covers the Cart modal; other modals (Add
                        // Product, Void Order, etc.) are plain forms and shouldn't have a
                        // page-level shortcut fire underneath them.
                        if (document.querySelector('.modal-overlay.open')) return;

                        const match = currentShortcuts().find(s => s.key === e.key.toLowerCase());
                        if (match) {
                            e.preventDefault();
                            match.action();
                        }
                    });

                    // Builds/opens a small help overlay listing whatever shortcuts apply to
                    // the page currently open, plus the Cart's own set for reference — no
                    // static HTML needed, it's assembled the first time it's used.
                    window.showShortcutsHelp = function() {
                        let modal = document.getElementById('shortcuts-help-modal');
                        if (!modal) {
                            modal = document.createElement('div');
                            modal.id = 'shortcuts-help-modal';
                            modal.className = 'modal-overlay';
                            modal.innerHTML = '<div class="modal" style="max-width:380px;">' +
                                '<div class="modal-header"><span class="modal-title">Keyboard Shortcuts</span><button class="modal-close" onclick="closeModal(\'shortcuts-help-modal\')">✕</button></div>' +
                                '<div id="shortcuts-help-body"></div>' +
                                '</div>';
                            document.body.appendChild(modal);
                            modal.addEventListener('click', e => {
                                if (e.target === modal) closeModal('shortcuts-help-modal');
                            });
                        }
                        const row = (label, desc) =>
                            '<div style="display:flex;align-items:center;justify-content:space-between;padding:7px 0;border-bottom:1px solid var(--border);">' +
                            '<kbd style="background:var(--surface2);border:1px solid var(--border);border-radius:6px;padding:2px 8px;font-size:.78rem;font-weight:700;">' + label + '</kbd>' +
                            '<span style="font-size:.83rem;color:var(--text2);">' + desc + '</span></div>';
                        let html = '<div style="font-size:.72rem;font-weight:700;color:var(--text3);text-transform:uppercase;margin:10px 0 4px;">This Page</div>';
                        const pageList = currentShortcuts();
                        html += pageList.length ? pageList.map(s => row(s.label, s.desc)).join('') : '<div style="font-size:.82rem;color:var(--text3);padding:6px 0;">No shortcuts on this page</div>';
                        html += '<div style="font-size:.72rem;font-weight:700;color:var(--text3);text-transform:uppercase;margin:14px 0 4px;">Inside the Cart</div>';
                        html += CART_SHORTCUTS.map(s => row(s.label, s.desc)).join('');
                        html += row('?', 'Show this help');
                        document.getElementById('shortcuts-help-body').innerHTML = html;
                        openModal('shortcuts-help-modal');
                    };

                    // Small persistent discovery button — bottom-left, clear of the toast
                    // stack, pending-sync badge, and scanner float which all live on the
                    // right side. Only shown on pages that actually have shortcuts.
                    if (currentShortcuts().length) {
                        const helpBtn = document.createElement('button');
                        helpBtn.type = 'button';
                        helpBtn.title = 'Keyboard shortcuts (?)';
                        helpBtn.textContent = '?';
                        helpBtn.style.cssText = 'position:fixed;bottom:22px;left:20px;z-index:500;background:var(--surface);color:var(--text2);border:1.5px solid var(--border);font-weight:700;font-size:.82rem;padding:9px 14px;border-radius:99px;box-shadow:var(--shadow-lg);cursor:pointer;';
                        helpBtn.onclick = () => window.showShortcutsHelp();
                        document.body.appendChild(helpBtn);
                    }
                })();

                // ────────────────────────────────────────────────────────────────────────
            });

            // ════════════════════════════════════════════════
            // SERVICE WORKER (real same-origin worker: sw.php)
            // Caches product photos/logo, and the CDN scanning/printing/export
            // libraries, ON THE DEVICE after first view — so scanning, receipt/
            // barcode-label printing, and image loading keep working even if the
            // tab is reloaded with no connection. Also turns a genuine network
            // failure on any ?api= call into the {success:false,error:'Offline'}
            // response isOfflineResult() already expects, so the offline sale
            // queue (queuePendingSale/flushPendingSales) engages reliably instead
            // of only when fetch() happens to throw on its own.
            // sw.php previously did not exist as a file at all, so this
            // registration silently failed on every load and none of the above
            // ever actually ran — that's the fix here, not new behavior.
            // ════════════════════════════════════════════════
            // PWA SERVICE WORKER REGISTRATION & INSTALL LOGIC
            // ════════════════════════════════════════════════
            (function() {
                if (!('serviceWorker' in navigator)) return;
                if (location.protocol !== 'https:' && location.hostname !== 'localhost') return;
                const regPromise = navigator.serviceWorker.register('sw.js', { scope: './' })
                    .catch(() => navigator.serviceWorker.register('sw.php', { scope: './' }))
                    .catch(() => navigator.serviceWorker.register('index.php?pwa=sw', { scope: './' }))
                    .catch(() => {});
                regPromise.then(reg => {
                    if (reg) {
                        reg.update();
                        if (reg.waiting) {
                            reg.waiting.postMessage('skipWaiting');
                        }
                    }
                }).catch(() => {});
            })();

            let deferredPwaPrompt = null;
            window.addEventListener('beforeinstallprompt', (e) => {
                e.preventDefault();
                deferredPwaPrompt = e;
                const btn = document.getElementById('pwa-install-btn');
                if (btn) btn.style.display = 'inline-flex';
                const mobBtn = document.getElementById('mob-pwa-install-btn');
                if (mobBtn) mobBtn.style.display = 'flex';
                const banner = document.getElementById('pwa-install-banner');
                if (banner && !sessionStorage.getItem('pwa_banner_dismissed')) {
                    banner.style.display = 'flex';
                }
            });

            window.addEventListener('appinstalled', () => {
                deferredPwaPrompt = null;
                const btn = document.getElementById('pwa-install-btn');
                if (btn) btn.style.display = 'none';
                const mobBtn = document.getElementById('mob-pwa-install-btn');
                if (mobBtn) mobBtn.style.display = 'none';
                const banner = document.getElementById('pwa-install-banner');
                if (banner) banner.style.display = 'none';
                if (typeof toast === 'function') toast('App installed successfully to your device!', 'success');
            });

            function dismissInstallBanner() {
                const banner = document.getElementById('pwa-install-banner');
                if (banner) banner.style.display = 'none';
                sessionStorage.setItem('pwa_banner_dismissed', '1');
            }

            function promptInstallPwa() {
                if (deferredPwaPrompt) {
                    deferredPwaPrompt.prompt();
                    deferredPwaPrompt.userChoice.then((choiceResult) => {
                        if (choiceResult.outcome === 'accepted') {
                            if (typeof toast === 'function') toast('Installing ProCast...', 'info');
                        }
                        deferredPwaPrompt = null;
                        const btn = document.getElementById('pwa-install-btn');
                        if (btn) btn.style.display = 'none';
                        const mobBtn = document.getElementById('mob-pwa-install-btn');
                        if (mobBtn) mobBtn.style.display = 'none';
                        const banner = document.getElementById('pwa-install-banner');
                        if (banner) banner.style.display = 'none';
                    });
                } else {
                    const isIos = /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;
                    if (isIos) {
                        alert('To install on your iPhone or iPad:\n1. Tap the Share button (square with arrow up) at the bottom of Safari.\n2. Scroll down and tap "Add to Home Screen".');
                    } else {
                        alert('To install as an app:\nOpen your browser menu (⋮) and tap "Install app" or "Add to Home screen".');
                    }
                }
            }