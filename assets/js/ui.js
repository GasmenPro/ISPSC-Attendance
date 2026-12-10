/* ISPSC Attendance — small shared behaviours (no dependencies except Bootstrap's Modal).
   1) <form data-confirm="Question?" data-confirm-label="Delete subject"> asks first in an accessible dialog.
   2) <input data-filter-table="#tableId"> filters table rows as you type and announces the count. */
(function () {
    var dlg, ok, msg, ttl, pending, opener;

    function build() {
        var wrap = document.createElement('div');
        wrap.innerHTML =
            '<div class="modal fade" id="uiConfirm" tabindex="-1" aria-labelledby="uiConfirmTitle" aria-hidden="true">' +
            '<div class="modal-dialog modal-dialog-centered"><div class="modal-content">' +
            '<div class="modal-header"><h2 class="modal-title" id="uiConfirmTitle">Please confirm</h2>' +
            '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>' +
            '<div class="modal-body"><p class="mb-0" id="uiConfirmMsg"></p></div>' +
            '<div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>' +
            '<button type="button" class="btn btn-danger" id="uiConfirmOk">Confirm</button></div>' +
            '</div></div></div>';
        document.body.appendChild(wrap.firstChild);
        var el = document.getElementById('uiConfirm');
        dlg = new bootstrap.Modal(el);
        ok = document.getElementById('uiConfirmOk');
        msg = document.getElementById('uiConfirmMsg');
        ttl = document.getElementById('uiConfirmTitle');
        ok.addEventListener('click', function () {
            if (!pending) return;
            var f = pending; pending = null; f.dataset.confirmed = '1';
            ok.disabled = true;
            if (f.requestSubmit) f.requestSubmit(); else f.submit();
        });
        el.addEventListener('hidden.bs.modal', function () {
            ok.disabled = false; pending = null;
            if (opener && document.contains(opener)) opener.focus();
        });
        el.addEventListener('shown.bs.modal', function () { document.querySelector('#uiConfirm .btn-outline-secondary').focus(); });
    }

    document.addEventListener('submit', function (e) {
        var f = e.target;
        if (!f.dataset || !f.dataset.confirm || f.dataset.confirmed) return;
        if (!window.bootstrap) return;           // without Bootstrap JS the server still protects the action
        e.preventDefault();
        if (!dlg) build();
        pending = f; opener = document.activeElement;
        ttl.textContent = f.dataset.confirmLabel || 'Please confirm';
        ok.textContent = f.dataset.confirmLabel || 'Confirm';
        msg.textContent = f.dataset.confirm;
        dlg.show();
    });

    /* Tables: <table data-enhance data-page-size="10">. A header <th data-sort="text|num"> becomes a sort button
       (aria-sort kept in sync); an <input data-filter-table="#id"> filters; rows are paged. A cell's
       data-sort attribute, when present, is the value sorted on. Works with no JS: the full table stays. */
    function enhance(table) {
        var body = table.tBodies[0]; if (!body) return;
        var rows = Array.prototype.slice.call(body.rows), size = parseInt(table.getAttribute('data-page-size'), 10) || 0;
        var st = { col: -1, dir: 1, q: '', page: 1 };
        var filterInp = document.querySelector('[data-filter-table="#' + table.id + '"]');
        var wrap = table.closest('.table-wrap') || table, pager = null, info = null, prev = null, next = null;
        var ths = Array.prototype.slice.call(table.tHead ? table.tHead.rows[0].cells : []);
        ths.forEach(function (th, i) {
            var kind = th.getAttribute('data-sort'); if (!kind) return;
            var btn = document.createElement('button'); btn.type = 'button'; btn.className = 'th-sort';
            btn.innerHTML = th.innerHTML + ' <i class="fas fa-sort" aria-hidden="true"></i>';
            th.textContent = ''; th.appendChild(btn); th.setAttribute('aria-sort', 'none');
            btn.addEventListener('click', function () {
                st.dir = st.col === i ? -st.dir : 1; st.col = i; st.page = 1;
                ths.forEach(function (t, j) { if (t.hasAttribute('data-sort')) {
                    t.setAttribute('aria-sort', j === i ? (st.dir > 0 ? 'ascending' : 'descending') : 'none');
                    var ic = t.querySelector('i'); if (ic) ic.className = 'fas ' + (j === i ? (st.dir > 0 ? 'fa-sort-up' : 'fa-sort-down') : 'fa-sort'); } });
                render(true);
            });
        });
        function val(tr, i, kind) {
            var c = tr.cells[i], v = c ? (c.getAttribute('data-sort') !== null ? c.getAttribute('data-sort') : c.textContent) : '';
            v = v.trim(); return kind === 'num' ? (parseFloat(v.replace(/[^0-9.\-]/g, '')) || 0) : v.toLowerCase();
        }
        if (size) {
            pager = document.createElement('nav'); pager.className = 'pager'; pager.setAttribute('aria-label', 'Table pages');
            info = document.createElement('span'); info.className = 'pager-info'; info.setAttribute('role', 'status'); info.setAttribute('aria-live', 'polite');
            prev = document.createElement('button'); prev.type = 'button'; prev.className = 'btn btn-outline-secondary btn-sm'; prev.textContent = 'Previous';
            next = document.createElement('button'); next.type = 'button'; next.className = 'btn btn-outline-secondary btn-sm'; next.textContent = 'Next';
            pager.appendChild(info); pager.appendChild(prev); pager.appendChild(next);
            wrap.parentNode.insertBefore(pager, wrap.nextSibling);
            prev.addEventListener('click', function () { st.page--; render(); });
            next.addEventListener('click', function () { st.page++; render(); });
        }
        function render(sorted) {
            var q = st.q, list = rows.filter(function (tr) { return !q || tr.textContent.toLowerCase().indexOf(q) !== -1; });
            if (st.col >= 0) {
                var kind = ths[st.col].getAttribute('data-sort'), d = st.dir;
                list.sort(function (x, y) { var a = val(x, st.col, kind), b = val(y, st.col, kind); return (a < b ? -1 : a > b ? 1 : 0) * d; });
            }
            var pages = size ? Math.max(1, Math.ceil(list.length / size)) : 1;
            st.page = Math.min(Math.max(st.page, 1), pages);
            var from = size ? (st.page - 1) * size : 0, to = size ? from + size : list.length;
            rows.forEach(function (tr) { tr.hidden = true; });
            list.forEach(function (tr, i) { body.appendChild(tr); tr.hidden = !(i >= from && i < to); });
            if (pager) {
                pager.hidden = list.length <= size;
                info.textContent = list.length ? 'Showing ' + (from + 1) + '–' + Math.min(to, list.length) + ' of ' + list.length : '';
                prev.disabled = st.page <= 1; next.disabled = st.page >= pages;
            }
            if (filterInp) {
                var live = document.getElementById(filterInp.getAttribute('data-filter-status'));
                if (live) live.textContent = q ? (list.length + ' of ' + rows.length + ' match') : '';
                var none = document.getElementById(filterInp.getAttribute('data-filter-empty'));
                if (none) none.hidden = list.length !== 0;
            }
        }
        if (filterInp) filterInp.addEventListener('input', function () { st.q = filterInp.value.trim().toLowerCase(); st.page = 1; render(); });
        render();
    }
    document.querySelectorAll('table[data-enhance]').forEach(enhance);
})();

/* 3) Password helpers.
   <input data-pw-rules="#rulesList" data-pw-meter="#meterId" data-pw-confirm="#confirmId" data-pw-match="#matchStatus">
   Rules: <li data-rule="len|upper|lower|num"> get class "ok" when met.
   <button data-toggle-pw="#inputId"> shows or hides the password. */
(function () {
    var tests = { len: function (v) { return v.length >= 6; }, upper: function (v) { return /[A-Z]/.test(v); },
                  lower: function (v) { return /[a-z]/.test(v); }, num: function (v) { return /[0-9]/.test(v); } };
    function bind(inp) {
        var list = document.querySelector(inp.getAttribute('data-pw-rules') || ''),
            meter = document.querySelector(inp.getAttribute('data-pw-meter') || ''),
            conf = document.querySelector(inp.getAttribute('data-pw-confirm') || ''),
            match = document.querySelector(inp.getAttribute('data-pw-match') || '');
        function run() {
            var v = inp.value, met = 0, total = 0;
            if (list) list.querySelectorAll('[data-rule]').forEach(function (li) {
                var ok = tests[li.getAttribute('data-rule')](v); li.classList.toggle('ok', ok);
                var s = li.querySelector('.sr'); if (s) s.textContent = ok ? ' (met)' : ' (not met yet)';
                total++; if (ok) met++;
            });
            if (meter) {
                var bar = meter.firstElementChild; if (bar) { bar.style.width = (total ? met / total * 100 : 0) + '%'; bar.style.background = met <= 1 ? 'var(--bad)' : met < total ? 'var(--warn)' : 'var(--ok)'; }
            }
            if (conf && match) {
                if (!conf.value) match.textContent = '';
                else { var same = conf.value === v; match.textContent = same ? 'Passwords match.' : 'Passwords do not match yet.'; match.style.color = same ? 'var(--ok)' : 'var(--bad)'; }
            }
        }
        inp.addEventListener('input', run); if (conf) conf.addEventListener('input', run); run();
    }
    document.querySelectorAll('[data-pw-rules], [data-pw-confirm]').forEach(bind);
    document.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('[data-toggle-pw]'); if (!b) return;
        var inp = document.querySelector(b.getAttribute('data-toggle-pw')); if (!inp) return;
        var show = inp.type === 'password'; inp.type = show ? 'text' : 'password';
        b.setAttribute('aria-pressed', show ? 'true' : 'false');
        b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        var i = b.querySelector('i'); if (i) i.className = 'fas ' + (show ? 'fa-eye-slash' : 'fa-eye');
    });
})();
