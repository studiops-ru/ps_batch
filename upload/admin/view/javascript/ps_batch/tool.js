(function ($) {
    'use strict';

    var C = window.PS_BATCH || {};
    var T = C.text || {};
    var form = document.getElementById('psb-form');
    if (!form) {
        return;
    }
    var cur = C.currency || {left: '', right: '', decimals: 2};
    var nf = new Intl.NumberFormat(C.locale, {minimumFractionDigits: 0, maximumFractionDigits: 2});
    var groups = {};
    (C.groups || []).forEach(function (g) {
        groups[g.id] = g.name;
    });

    var picked = {cat: {names: {}, order: []}, man: {names: {}, order: []}};
    var checked = {};
    var list = null;
    var selection = 'filter';
    var previewSig = null;
    var previewChanged = 0;
    var lastPreview = null;
    var quickChain = Promise.resolve();
    var listSeq = 0;
    var listSig = null;
    var reasonText = {};
    var onlyWarn = false;
    var running = false;
    var presets = C.presets || [];
    var fileState = null;
    var pendingMap = null;
    var journalOffset = 0;
    var applyBtn = document.getElementById('psb-apply');
    var applyText = applyBtn ? applyBtn.querySelector('span').textContent : '';
    var exportBtn = document.getElementById('psb-export');

    function t(key) {
        var s = T[key] !== undefined ? String(T[key]) : key;
        for (var i = 1; i < arguments.length; i++) {
            s = s.replace('%s', arguments[i]);
        }
        return s;
    }

    function esc(s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }

    function int(n) {
        return nf.format(n || 0);
    }

    function money(v) {
        if (v === null || v === undefined) {
            return t('none');
        }
        return (cur.left ? cur.left : '') + nf.format(v) + (cur.right ? ' ' + cur.right : '');
    }

    function date(d) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(d || '');
        return m ? m[3] + '.' + m[2] + '.' + m[1] : d;
    }

    function term(ds, de) {
        var parts = [];
        if (ds && ds !== '0000-00-00') {
            parts.push(t('date_from', date(ds)));
        }
        if (de && de !== '0000-00-00') {
            parts.push(t('date_to', date(de)));
        }
        return parts.length ? parts.join(' ') : t('no_term');
    }

    function colName(i) {
        var s = '';
        i = i + 1;
        while (i > 0) {
            var m = (i - 1) % 26;
            s = String.fromCharCode(65 + m) + s;
            i = Math.floor((i - 1) / 26);
        }
        return s;
    }

    function alertHtml(type, text) {
        return '<div class="alert alert-' + type + '">' + esc(text) + '</div>';
    }

    function spinner() {
        return '<p class="text-muted"><i class="fa fa-spinner fa-spin"></i> ' + esc(t('loading')) + '</p>';
    }

    function parse(r) {
        return r.text().then(function (txt) {
            try {
                return JSON.parse(txt);
            } catch (e) {
                throw new Error(t('net_error'));
            }
        });
    }

    function post(url, body) {
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(body || {})
        }).then(parse, function () {
            throw new Error(t('net_error'));
        });
    }

    function topAlert(type, text) {
        var box = document.getElementById('psb-alert');
        box.innerHTML = '<div class="alert alert-' + type + ' alert-dismissible"><button type="button" aria-label="' + esc(t('close_notice')) + '" class="psb-dismiss" data-bs-dismiss="alert" data-dismiss="alert">&times;</button>' + esc(text) + '</div>';
    }

    function radio(name) {
        var el = form.querySelector('input[name="' + name + '"]:checked');
        return el ? el.value : '';
    }

    function setRadio(name, value) {
        var el = form.querySelector('input[name="' + name + '"][value="' + String(value).replace(/"/g, '') + '"]');
        if (!el || el.disabled) {
            return;
        }
        el.checked = true;
        var group = el.closest('[data-toggle="buttons"]');
        if (group) {
            Array.prototype.forEach.call(group.querySelectorAll('.btn'), function (b) {
                b.classList.remove('active');
            });
            el.parentNode.classList.add('active');
        }
    }

    if (C.oc4) {
        form.addEventListener('change', function (event) {
            var input = event.target;
            if (input.type === 'radio' && input.closest('[data-toggle="buttons"]')) {
                setRadio(input.name, input.value);
            }
        });
    }

    function checkbox(name) {
        var el = form.querySelector('input[name="' + name + '"]');
        return !!(el && el.checked);
    }

    function setCheckbox(name, on) {
        var el = form.querySelector('input[name="' + name + '"]');
        if (el) {
            el.checked = !!on;
        }
    }

    function values(name) {
        return Array.prototype.map.call(form.querySelectorAll('input[name="' + name + '"]:checked'), function (el) {
            return parseInt(el.value, 10);
        });
    }

    function val(id) {
        var el = document.getElementById(id);
        return el ? el.value : '';
    }

    function setVal(id, v) {
        var el = document.getElementById(id);
        if (el) {
            el.value = v === null || v === undefined ? '' : v;
        }
    }

    function source() {
        return radio('source') || 'filter';
    }

    function selectedLacks() {
        return Array.from(form.querySelectorAll('input[name="f_lack"]:checked'), function (el) { return el.value; });
    }

    function setLacks(value) {
        var selected = Array.isArray(value) ? value : [value];
        form.querySelectorAll('input[name="f_lack"]').forEach(function (el) {
            el.checked = selected.indexOf(el.value) >= 0;
        });
    }

    function filter() {
        return {
            categories: picked.cat.order.slice(),
            subcategories: document.getElementById('psb-subcategories').checked,
            manufacturers: picked.man.order.slice(),
            search: val('psb-search'),
            price_min: val('psb-price-min'),
            price_max: val('psb-price-max'),
            status: radio('f_status'),
            stock: radio('f_stock'),
            special: radio('f_special'),
            special_group: parseInt(val('psb-special-group'), 10) || C.defaultGroup,
            quantity_min: val('psb-quantity-min'),
            quantity_max: val('psb-quantity-max'),
            lack: selectedLacks()
        };
    }

    function target() {
        return radio('target') || 'price';
    }

    function mode() {
        var tg = target();
        if (tg === 'price' || tg === 'option') {
            return 'change';
        }
        return source() === 'file' ? 'set' : (radio('mode') || 'set');
    }

    function section() {
        return radio('section') || 'prices';
    }

    function fileNeedsValue() {
        if (section() === 'prices') {
            return true;
        }
        return !!(C.editor && C.editor.usesFile && C.editor.usesFile(section()));
    }

    function action() {
        if (section() !== 'prices' && C.editor) {
            return C.editor.action(section());
        }
        return {
            target: target(),
            mode: mode(),
            op: radio('op'),
            value: val('psb-value'),
            price_for: radio('price_for') || 'all',
            groups: values('groups'),
            missing: radio('missing'),
            date_start: val('psb-date-start'),
            date_end: val('psb-date-end'),
            priority: val('psb-priority'),
            quantity: val('psb-quantity'),
            existing: radio('existing'),
            scope: mode() === 'delete' ? radio('scope_delete') : radio('scope_change'),
            change_price: checkbox('change_price'),
            change_dates: checkbox('change_dates'),
            qty_filter: val('psb-qty-filter'),
            cascade_special: checkbox('cascade_special'),
            cascade_discount: checkbox('cascade_discount'),
            option_id: parseInt(val('psb-option'), 10) || 0,
            keep_zero: checkbox('keep_zero'),
            rounding: {precision: radio('round_precision'), mode: radio('round_mode'), pretty: radio('round_pretty')}
        };
    }

    function fileMap() {
        return {
            token: fileState ? fileState.token : '',
            key: parseInt(val('psb-file-key'), 10) || 0,
            price: parseInt(val('psb-file-price'), 10) || 0,
            field: val('psb-file-field'),
            header: document.getElementById('psb-file-header').checked
        };
    }

    function request() {
        var src = source();
        return {
            source: src,
            filter: src === 'filter' ? filter() : {},
            selection: src === 'filter' ? selection : 'filter',
            ids: src === 'filter' && selection === 'checked' ? Object.keys(checked).map(Number) : [],
            file: src === 'file' ? fileMap() : null,
            action: action()
        };
    }

    function sync() {
        var src = source();
        if (src === 'file' && target() === 'option') {
            setRadio('target', 'price');
        }
        var tg = target();
        var md = mode();
        var changePrice = checkbox('change_price');
        var changeDates = checkbox('change_dates');
        var pf = radio('price_for') || 'all';
        var sec = section();
        Array.prototype.forEach.call(document.querySelectorAll('.psb .psb-when'), function (el) {
            var ts = el.getAttribute('data-target');
            var ms = el.getAttribute('data-mode');
            var ss = el.getAttribute('data-source');
            var fs = el.getAttribute('data-for');
            var ds = el.getAttribute('data-section');
            var ok = (!ts || ts.split(' ').indexOf(tg) >= 0) && (!ms || ms.split(' ').indexOf(md) >= 0) && (!ss || ss.split(' ').indexOf(src) >= 0)
                && (!fs || tg !== 'price' || fs.split(' ').indexOf(pf) >= 0) && (!ds || ds === sec);
            if (ok && (tg === 'special' || tg === 'discount') && md === 'change') {
                if ((el.classList.contains('psb-formula') || el.classList.contains('psb-rounding')) && !changePrice) {
                    ok = false;
                }
                if (el.classList.contains('psb-dates') && !changeDates) {
                    ok = false;
                }
            }
            el.classList.toggle('hidden', !ok);
        });
        var restrict = (tg === 'special' || tg === 'discount') && md === 'set' && src !== 'file';
        ['add', 'addp', 'round'].forEach(function (op) {
            var input = form.querySelector('input[name="op"][value="' + op + '"]');
            if (!input) {
                return;
            }
            input.disabled = restrict;
            input.parentNode.classList.toggle('disabled', restrict);
            if (restrict && input.checked) {
                setRadio('op', 'subp');
            }
        });
        var valueInput = document.getElementById('psb-value');
        valueInput.disabled = radio('op') === 'round';
        var pretty = radio('round_pretty') !== 'no' && tg !== 'option';
        Array.prototype.forEach.call(form.querySelectorAll('input[name="round_precision"]'), function (el) {
            el.disabled = pretty;
            el.parentNode.classList.toggle('text-muted', pretty);
        });
        var valueRow = document.getElementById('psb-file-value');
        if (valueRow) {
            valueRow.classList.toggle('hidden', !fileNeedsValue());
            var valueLabel = valueRow.querySelector('label');
            if (valueLabel) {
                valueLabel.textContent = sec === 'prices' ? valueLabel.getAttribute('data-price') : t('file_value');
            }
        }
        if (C.editor) {
            C.editor.show(sec);
        }
    }

    function pickOtherGroup() {
        var boxes = Array.prototype.slice.call(form.querySelectorAll('input[name="groups"]'));
        var on = boxes.filter(function (el) {
            return el.checked;
        });
        if (on.length !== 1 || parseInt(on[0].value, 10) !== C.defaultGroup) {
            return;
        }
        var others = boxes.filter(function (el) {
            return parseInt(el.value, 10) !== C.defaultGroup;
        });
        on[0].checked = false;
        if (others.length === 1) {
            others[0].checked = true;
        }
    }

    function clearErrors() {
        Array.prototype.forEach.call(document.querySelectorAll('.psb .has-error'), function (el) {
            el.classList.remove('has-error');
        });
        Array.prototype.forEach.call(document.querySelectorAll('.psb .psb-error-text'), function (el) {
            el.textContent = '';
        });
    }

    function showErrors(fields) {
        Object.keys(fields || {}).forEach(function (key) {
            var box = Array.prototype.filter.call(document.querySelectorAll('.psb .psb-error-text[data-error="' + key + '"]'), function (el) {
                return !el.closest('.hidden');
            })[0];
            if (box) {
                box.textContent = fields[key];
                var group = box.closest('.form-group');
                if (group) {
                    group.classList.add('has-error');
                }
            }
        });
        if (fields && fields.priority) {
            $('#psb-advanced').collapse('show');
        }
        if (fields && (fields.price_min || fields.price_max || fields.quantity_min || fields.quantity_max)) {
            $('#psb-more').collapse('show');
        }
        var first = document.querySelector('.psb .has-error');
        if (first) {
            first.scrollIntoView({block: 'center'});
        }
    }

    function setApply(n) {
        previewChanged = n;
        if (exportBtn) {
            exportBtn.disabled = previewSig === null || running;
        }
        if (!applyBtn) {
            return;
        }
        applyBtn.disabled = !(n > 0) || running;
        applyBtn.querySelector('span').textContent = n > 0 ? t('apply_count', int(n)) : applyText;
    }

    function dropConfirm() {
        var run = document.getElementById('psb-run');
        if (run.querySelector('.psb-confirm')) {
            run.innerHTML = '';
        }
    }

    function stalePreview() {
        if (previewSig === null) {
            return;
        }
        previewSig = null;
        setApply(0);
        dropConfirm();
        var res = document.getElementById('psb-result');
        if (res.innerHTML && !res.querySelector('.psb-stale')) {
            res.insertAdjacentHTML('afterbegin', '<div class="alert alert-warning psb-stale">' + esc(t('need_preview')) + '</div>');
        }
    }

    function moreCount() {
        var n = 0;
        ['psb-search', 'psb-price-min', 'psb-price-max', 'psb-quantity-min', 'psb-quantity-max'].forEach(function (id) {
            n += val(id).trim() !== '' ? 1 : 0;
        });
        n += selectedLacks().length;
        ['f_status', 'f_stock', 'f_special'].forEach(function (name) {
            n += radio(name) !== 'any' && radio(name) !== '' ? 1 : 0;
        });
        var badge = document.getElementById('psb-more-count');
        if (badge) {
            badge.textContent = n ? String(n) : '';
            badge.classList.toggle('hidden', !n);
        }
    }

    function markListStale() {
        var box = document.getElementById('psb-products');
        if (!list || listSig === null) {
            return;
        }
        var note = box.querySelector('.psb-list-stale');
        var stale = JSON.stringify(filter()) !== listSig;
        if (stale && !note) {
            box.insertAdjacentHTML('afterbegin', '<div class="alert alert-warning psb-list-stale"><i class="fa fa-exclamation-triangle"></i> ' + esc(t('list_stale')) + '</div>');
        } else if (!stale && note) {
            box.removeChild(note);
        }
    }

    function invalidate() {
        if (running) {
            return;
        }
        moreCount();
        markListStale();
        if (previewSig !== null && JSON.stringify(request()) !== previewSig) {
            stalePreview();
        }
    }

    function renderPicked(kind) {
        var box = document.getElementById(kind === 'cat' ? 'psb-cats' : 'psb-mans');
        var p = picked[kind];
        box.innerHTML = p.order.map(function (id) {
            return '<div class="psb-chip" data-id="' + id + '"><button type="button" class="btn btn-link btn-xs psb-chip-remove" title="' + esc(t('remove')) + '"><i class="fa fa-minus-circle"></i></button> ' + esc(p.names[id]) + '</div>';
        }).join('');
    }

    function addPicked(kind, id, name) {
        id = parseInt(id, 10);
        var p = picked[kind];
        if (isNaN(id) || p.order.indexOf(id) >= 0) {
            return;
        }
        p.order.push(id);
        p.names[id] = name;
        renderPicked(kind);
        invalidate();
    }

    function removePicked(kind, id) {
        var p = picked[kind];
        p.order = p.order.filter(function (x) {
            return x !== id;
        });
        delete p.names[id];
        renderPicked(kind);
        invalidate();
    }

    function picker(kind, inputId) {
        var $input = $('#' + inputId);
        var names = {};
        $input.autocomplete({
            source: function (request, response) {
                post(C.urls.lookup, {type: kind === 'cat' ? 'category' : 'manufacturer', q: request}).then(function (j) {
                    var items = j.items || [];
                    items.forEach(function (i) {
                        names[i.id] = i.name;
                    });
                    response(items.map(function (i) {
                        return {label: esc(i.name), value: i.id};
                    }));
                }).catch(function () {
                    response([]);
                });
            },
            select: function (item) {
                $input.val('');
                addPicked(kind, item.value, names[item.value]);
            }
        });
        document.getElementById(kind === 'cat' ? 'psb-cats' : 'psb-mans').addEventListener('click', function (e) {
            var btn = e.target.closest('.psb-chip-remove');
            if (btn) {
                removePicked(kind, parseInt(btn.parentNode.getAttribute('data-id'), 10));
            }
        });
    }

    function checkedCount() {
        return Object.keys(checked).length;
    }

    function renderSelectionInfo() {
        var box = document.querySelector('#psb-products .psb-applyto');
        if (!box || !list) {
            return;
        }
        box.innerHTML = '<strong>' + esc(t('apply_to')) + '</strong> '
            + '<label class="radio-inline"><input type="radio" name="psb_selection" value="filter"' + (selection === 'filter' ? ' checked' : '') + '> ' + esc(t('all_found', int(list.total))) + '</label>'
            + '<label class="radio-inline"><input type="radio" name="psb_selection" value="checked"' + (selection === 'checked' ? ' checked' : '') + (checkedCount() ? '' : ' disabled') + '> ' + esc(t('only_checked', int(checkedCount()))) + '</label>'
            + (checkedCount() ? ' <button type="button" class="btn btn-link btn-xs psb-uncheck">' + esc(t('uncheck_all')) + '</button>' : '');
    }

    function pager(page, pages, attr) {
        if (pages <= 1) {
            return '';
        }
        var html = '<div class="psb-pager">';
        html += '<button type="button" class="btn btn-default btn-sm" ' + attr + '="' + (page - 1) + '"' + (page <= 1 ? ' disabled' : '') + '>' + esc(t('page_prev')) + '</button> ';
        for (var p = Math.max(1, page - 3); p <= Math.min(pages, page + 3); p++) {
            html += '<button type="button" class="btn btn-sm ' + (p === page ? 'btn-primary' : 'btn-default') + '" ' + attr + '="' + p + '">' + p + '</button> ';
        }
        html += '<button type="button" class="btn btn-default btn-sm" ' + attr + '="' + (page + 1) + '"' + (page >= pages ? ' disabled' : '') + '>' + esc(t('page_next')) + '</button>';
        html += ' <span class="text-muted">' + esc(t('page_of', int(page), int(pages))) + '</span></div>';
        return html;
    }

    function groupCell(byGroup) {
        var lines = [];
        Object.keys(byGroup || {}).forEach(function (g) {
            var d = byGroup[g];
            var bits = [];
            if (d.price !== undefined) {
                bits.push(esc(money(d.price)));
            }
            if (d.special !== undefined) {
                bits.push(esc(t('special_short')) + ' ' + esc(money(d.special)));
            }
            lines.push('<div class="psb-row-line"><span class="text-muted">' + esc(groups[g] || ('#' + g)) + ':</span> ' + bits.join(' · ') + '</div>');
        });
        return lines.length ? lines.join('') : '<span class="text-muted">' + esc(t('none')) + '</span>';
    }

    function editable(r, field, text, cls) {
        if (!C.canModify) {
            return '<td' + (cls ? ' class="' + cls + '"' : '') + '>' + esc(text) + '</td>';
        }
        return '<td class="psb-cell' + (cls ? ' ' + cls : '') + '" tabindex="0" data-id="' + r.id + '" data-field="' + field + '" data-value="' + esc(r[field]) + '" title="' + esc(t('quick_hint')) + '">' + esc(text) + '</td>';
    }

    function productRow(r, on) {
        var statusBtn = C.canModify
            ? '<button type="button" class="btn btn-link btn-xs psb-status" data-id="' + r.id + '" data-value="' + (r.status ? 0 : 1) + '" title="' + esc(t(r.status ? 'quick_off' : 'quick_on')) + '"><i class="fa ' + (r.status ? 'fa-toggle-on text-success' : 'fa-toggle-off text-muted') + '"></i></button> '
            : '';
        return '<tr data-row="' + r.id + '"' + (r.status ? '' : ' class="psb-off"') + '>'
            + '<td class="psb-check"><input type="checkbox" class="psb-check-row" value="' + r.id + '"' + (on ? ' checked' : '') + '></td>'
            + '<td class="psb-namecell">' + statusBtn + '<a href="' + esc(C.productUrl + r.id) + '" target="_blank" rel="noopener">' + esc(r.name || ('#' + r.id)) + '</a>'
            + (r.status ? '' : ' <span class="label label-default">' + esc(t('disabled')) + '</span>')
            + (C.canModify ? ' <button type="button" class="btn btn-link btn-xs psb-rename" data-id="' + r.id + '" title="' + esc(t('quick_rename')) + '"><i class="fa fa-pencil"></i></button>' : '') + '</td>'
            + editable(r, 'model', r.model) + editable(r, 'sku', r.sku) + '<td>' + esc(r.manufacturer) + '</td>'
            + editable(r, 'price', money(r.price), 'text-right psb-nowrap')
            + '<td class="psb-groups">' + groupCell(r.groups) + '</td>'
            + editable(r, 'quantity', r.quantity, 'text-right') + '</tr>';
    }

    function quickSave(id, field, value, done) {
        quickChain = quickChain.then(function () {
            return post(C.urls.quick, {id: id, field: field, value: value}).then(function (j) {
                if (j.error) {
                    topAlert('danger', j.error);
                    done(null);
                    return;
                }
                if (j.journal) {
                    renderJournal(j.journal, false);
                    journalOffset = j.journal.length;
                }
                if (j.changed) {
                    var notes = (j.warn || []).map(function (w) {
                        return '<div class="text-warning"><i class="fa fa-exclamation-triangle"></i> ' + esc(w) + '</div>';
                    }).join('');
                    document.getElementById('psb-alert').innerHTML = '<div class="alert alert-success alert-dismissible"><button type="button" aria-label="' + esc(t('close_notice')) + '" class="psb-dismiss" data-bs-dismiss="alert" data-dismiss="alert">&times;</button><i class="fa fa-check-circle"></i> ' + esc(t('quick_saved')) + ' <button type="button" class="btn btn-default btn-xs psb-undo" data-batch="' + j.batch + '"><i class="fa fa-undo"></i> ' + esc(t('undo')) + '</button>' + notes + '</div>';
                    stalePreview();
                } else if (j.skipped) {
                    topAlert('warning', t('quick_skipped'));
                }
                done(j.row || null);
            }).catch(function (e) {
                topAlert('danger', e.message);
                done(null);
            });
        });
    }

    function redrawRow(id, row) {
        var tr = document.querySelector('#psb-products tr[data-row="' + id + '"]');
        if (!tr || !row) {
            return;
        }
        var holder = document.createElement('tbody');
        holder.innerHTML = productRow(row, !!checked[id]);
        var fresh = holder.firstElementChild;
        tr.className = fresh.className;
        Array.prototype.slice.call(fresh.children).forEach(function (td, i) {
            var old = tr.children[i];
            if (old && !old.querySelector('.psb-cell-input')) {
                tr.replaceChild(td, old);
            }
        });
    }

    function quickEdit(cell) {
        if (cell.querySelector('input') || running) {
            return;
        }
        var id = parseInt(cell.getAttribute('data-id'), 10);
        var field = cell.getAttribute('data-field');
        var old = cell.getAttribute('data-value');
        var shown = cell.innerHTML;
        cell.innerHTML = '<input type="text" class="form-control input-sm psb-cell-input" aria-label="' + esc(t('quick_hint')) + '" title="' + esc(t('quick_hint')) + '">';
        var input = cell.querySelector('input');
        input.value = old;
        input.focus();
        input.select();
        var cancel = function () {
            cell.innerHTML = shown;
        };
        var save = function () {
            if (input.value.trim() === String(old).trim()) {
                cancel();
                return;
            }
            input.disabled = true;
            quickSave(id, field, input.value, function (row) {
                if (row) {
                    cell.innerHTML = '';
                    redrawRow(id, row);
                    return;
                }
                input.disabled = false;
                input.focus();
            });
        };
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                e.stopPropagation();
                save();
            } else if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                cancel();
            }
        });
        input.addEventListener('blur', function () {
            if (!input.disabled && input.value.trim() === String(old).trim()) {
                cancel();
            } else {
                input.classList.add('psb-cell-dirty');
            }
        });
    }

    function renderProducts(j) {
        var box = document.getElementById('psb-products');
        list = j;
        if (!j.total) {
            box.innerHTML = alertHtml('info', t('no_products')) + (checkedCount() ? '<div class="psb-applyto"></div>' : '');
            renderSelectionInfo();
            return;
        }
        var html = '<div class="psb-found"><strong>' + esc(t('found', int(j.total))) + '</strong>'
            + (j.empty ? ' <span class="text-warning"><i class="fa fa-exclamation-triangle"></i> ' + esc(t('all_warning')) + '</span>' : '') + '</div>';
        html += '<div class="psb-applyto"></div>';
        html += '<div class="table-responsive" tabindex="0" role="region" aria-labelledby="psb-selection-title"><table class="table table-bordered table-hover table-condensed psb-table"><thead><tr>'
            + '<th class="psb-check"><input type="checkbox" class="psb-check-page" title="' + esc(t('check_page')) + '"></th>'
            + '<th>' + esc(t('col_name')) + '</th><th>' + esc(t('col_model')) + '</th><th>' + esc(t('col_sku')) + '</th><th>' + esc(t('col_manufacturer')) + '</th>'
            + '<th class="text-right">' + esc(t('col_price')) + '</th><th>' + esc(t('col_groups')) + '</th>'
            + '<th class="text-right">' + esc(t('col_quantity')) + '</th></tr></thead><tbody>';
        var all = true;
        j.rows.forEach(function (r) {
            var on = !!checked[r.id];
            all = all && on;
            html += productRow(r, on);
        });
        html += '</tbody></table></div>' + pager(j.page, j.pages, 'data-page');
        box.innerHTML = html;
        box.querySelector('.psb-check-page').checked = all && j.rows.length > 0;
        renderSelectionInfo();
    }

    function typedFilter() {
        if (source() !== 'filter') {
            return null;
        }
        var out = {};
        if (val('psb-cat-input').trim() !== '') {
            out.cat_input = t('typed_not_chosen');
        }
        if (val('psb-man-input').trim() !== '') {
            out.man_input = t('typed_not_chosen');
        }
        return Object.keys(out).length ? out : null;
    }

    function loadProducts(page) {
        var box = document.getElementById('psb-products');
        var f = filter();
        var seq = ++listSeq;
        clearErrors();
        var typed = typedFilter();
        if (typed) {
            showErrors(typed);
            return;
        }
        box.innerHTML = spinner();
        post(C.urls.products, {filter: f, page: page || 1}).then(function (j) {
            if (seq !== listSeq) {
                return;
            }
            if (j.error) {
                box.innerHTML = alertHtml('danger', j.error);
                if (j.fields) {
                    showErrors(j.fields);
                }
                return;
            }
            listSig = JSON.stringify(f);
            renderProducts(j);
        }).catch(function (e) {
            if (seq === listSeq) {
                box.innerHTML = alertHtml('danger', e.message);
            }
        });
    }

    function rowsText(items) {
        if (!items || !items.length) {
            return '<span class="text-muted">' + esc(t('none')) + '</span>';
        }
        return items.map(function (r) {
            if (r.t === 'o') {
                return '<div class="psb-row-line">' + esc(r.o) + ' · ' + esc(r.v) + ': <strong>' + esc(r.s) + ' ' + esc(money(r.p)) + '</strong></div>';
            }
            var kind = r.t === 's' ? t('special_short') : t('from_qty', r.q || 1);
            return '<div class="psb-row-line">' + esc(groups[r.g] || ('#' + r.g)) + ' · ' + esc(kind) + ': <strong>' + esc(money(r.p)) + '</strong>'
                + ' <span class="text-muted">· ' + esc(term(r.ds, r.de)) + '</span></div>';
        }).join('');
    }

    function groupLines(d) {
        var from = '';
        var to = '';
        (d.groups || []).forEach(function (l) {
            var name = esc(groups[l.g] || ('#' + l.g)) + ': ';
            from += '<div class="psb-row-line">' + name + esc(money(l.from)) + (l.own ? '' : ' <span class="text-muted">' + esc(t('main_price')) + '</span>') + '</div>';
            if (l.skip) {
                to += '<div class="psb-row-line">' + name + '<span class="text-muted">' + esc(t('group_skip', reasonText[l.skip] || l.skip)) + '</span></div>';
                return;
            }
            var diff = l.from > 0 ? (l.to - l.from) / l.from * 100 : 0;
            to += '<div class="psb-row-line">' + name + '<strong>' + esc(money(l.to)) + '</strong> <span class="text-muted psb-nowrap">' + (diff > 0 ? '+' : '') + esc(nf.format(diff)) + ' %</span></div>';
        });
        if ((d.rows_from && d.rows_from.length) || (d.rows_to && d.rows_to.length)) {
            from += rowsText(d.rows_from);
            to += rowsText(d.rows_to);
        }
        return [from, to];
    }

    function tokens(s) {
        return String(s === null || s === undefined ? '' : s).replace(/\x01([a-z]+)/g, function (m, w) {
            return t('v_' + w);
        });
    }

    function lineLabel(k) {
        var rest = String(k).slice(2);
        if (String(k).slice(0, 2) === 'n:') {
            return tokens(rest);
        }
        var parts = rest.split('#');
        return t('f_' + parts[0]) + (parts[1] ? ' (' + parts[1] + ')' : '');
    }

    function linesCells(d) {
        var from = '';
        var to = '';
        (d.lines || []).forEach(function (l) {
            var label = '<span class="text-muted">' + esc(lineLabel(l.k)) + ':</span> ';
            from += '<div class="psb-row-line">' + label + esc(tokens(l.from)) + '</div>';
            to += '<div class="psb-row-line">' + label + '<strong>' + esc(tokens(l.to)) + '</strong></div>';
        });
        return [from, to];
    }

    function isEdit(kind) {
        return ['field', 'text', 'seo', 'link', 'attribute', 'reward', 'options', 'image', 'copy'].indexOf(kind) >= 0;
    }

    function cells(kind, d) {
        d = d || {};
        if (isEdit(kind)) {
            return linesCells(d);
        }
        if (kind === 'group') {
            return groupLines(d);
        }
        if (kind === 'price') {
            var from = esc(money(d.from));
            var to = '<strong>' + esc(money(d.to)) + '</strong>';
            if ((d.rows_from && d.rows_from.length) || (d.rows_to && d.rows_to.length)) {
                from += rowsText(d.rows_from);
                to += rowsText(d.rows_to);
            }
            return [from, to];
        }
        return [rowsText(d.from), d.to && d.to.length ? rowsText(d.to) : '<span class="text-muted">' + esc(t('deleted')) + '</span>'];
    }

    function previewTable(rows, kind) {
        var html = '<div class="table-responsive" tabindex="0" role="region" aria-labelledby="psb-preview-title"><table class="table table-bordered table-condensed psb-table"><thead><tr><th>' + esc(t('col_name')) + '</th>';
        if (kind === 'price') {
            html += '<th>' + esc(t('col_model')) + '</th><th class="text-right">' + esc(t('col_was')) + '</th><th class="text-right">' + esc(t('col_will')) + '</th><th class="text-right">' + esc(t('col_diff')) + '</th>';
        } else if (isEdit(kind)) {
            html += '<th>' + esc(t('col_model')) + '</th><th>' + esc(t('col_was')) + '</th><th>' + esc(t('col_will')) + '</th>';
        } else if (kind === 'group') {
            html += '<th>' + esc(t('col_model')) + '</th><th class="text-right">' + esc(t('col_main')) + '</th><th>' + esc(t('col_was')) + '</th><th>' + esc(t('col_will')) + '</th>';
        } else {
            html += '<th class="text-right">' + esc(t('col_base')) + '</th><th>' + esc(t('col_was')) + '</th><th>' + esc(t('col_will')) + '</th>';
        }
        html += '</tr></thead><tbody>';
        rows.forEach(function (r) {
            var d = r.display || {};
            var c = cells(kind, d);
            var warn = r.warn && (isEdit(kind) ? r.warn.length > 0 : (r.warn.indexOf('big') >= 0 || r.warn.indexOf('worse') >= 0 || r.warn.indexOf('rows_not_below') >= 0));
            html += '<tr' + (warn ? ' class="warning"' : '') + '><td><a href="' + esc(C.productUrl + r.id) + '" target="_blank" rel="noopener">' + esc(r.name) + '</a></td>';
            if (kind === 'price') {
                var diff = d.from > 0 ? (d.to - d.from) / d.from * 100 : 0;
                html += '<td>' + esc(r.model) + '</td><td class="text-right">' + c[0] + '</td><td class="text-right">' + c[1] + '</td>'
                    + '<td class="text-right psb-nowrap">' + (diff > 0 ? '+' : '') + esc(nf.format(diff)) + ' %</td>';
            } else if (isEdit(kind)) {
                html += '<td>' + esc(r.model) + '</td><td class="psb-diff">' + c[0] + '</td><td class="psb-diff">' + c[1] + '</td>';
            } else if (kind === 'group') {
                html += '<td>' + esc(r.model) + '</td><td class="text-right psb-nowrap">' + esc(money(d.price)) + '</td><td>' + c[0] + '</td><td>' + c[1] + '</td>';
            } else {
                html += '<td class="text-right psb-nowrap">' + esc(money(d.price)) + '</td><td>' + c[0] + '</td><td>' + c[1] + '</td>';
            }
            html += '</tr>';
        });
        return html + '</tbody></table></div>';
    }

    function importBlock(m) {
        if (!m) {
            return '';
        }
        var html = '<div class="well well-sm psb-import"><strong>' + esc(t('import_title', m.name)) + '</strong><ul>'
            + '<li>' + esc(t('import_rows', int(m.rows))) + '</li>'
            + '<li class="text-success">' + esc(t('import_matched', int(m.matched))) + '</li>';
        if (m.not_found_count) {
            html += '<li class="text-danger">' + esc(t('import_not_found', int(m.not_found_count))) + ' <span class="text-muted">' + esc(m.not_found.map(function (x) {
                return x.key;
            }).slice(0, 15).join(', ')) + (m.not_found_count > 15 ? '…' : '') + '</span></li>';
        }
        if (m.ambiguous_count) {
            html += '<li class="text-warning">' + esc(t('import_ambiguous', int(m.ambiguous_count))) + ' <span class="text-muted">' + esc(m.ambiguous.map(function (x) {
                return x.key;
            }).slice(0, 15).join(', ')) + '</span></li>';
        }
        if (m.bad_count) {
            html += '<li class="text-warning">' + esc(t('import_bad', int(m.bad_count))) + ' <span class="text-muted">' + esc(m.bad.map(function (x) {
                return t('import_line', x.line) + ' «' + x.value + '»';
            }).slice(0, 10).join(', ')) + '</span></li>';
        }
        if (m.duplicates) {
            html += '<li class="text-warning">' + esc(t('import_duplicates', int(m.duplicates))) + '</li>';
        }
        return html + '</ul></div>';
    }

    function renderPreview(j, a) {
        var kind = j.kind || a.target;
        lastPreview = {data: j, kind: kind};
        reasonText = j.reason_text || {};
        var html = importBlock(j.import);
        html += '<div class="psb-summary"><strong>' + esc(t('preview_total', int(j.total))) + '</strong> — '
            + '<span class="text-success">' + esc(t('preview_changed', int(j.changed))) + '</span>, '
            + esc(t('preview_same', int(j.same))) + ', '
            + '<span' + (j.skipped ? ' class="text-danger"' : '') + '>' + esc(t('preview_skipped', int(j.skipped))) + '</span></div>';
        if (j.empty) {
            html += '<div class="alert alert-warning"><i class="fa fa-exclamation-triangle"></i> ' + esc(t('all_warning')) + '</div>';
        }
        if (j.danger) {
            html += '<div class="alert alert-danger"><i class="fa fa-exclamation-circle"></i> ' + esc(t('danger_' + j.danger)) + '</div>';
        }
        if (j.rounded && Object.keys(j.rounded).length && !isEdit(kind)) {
            html += '<div class="alert alert-info"><i class="fa fa-info-circle"></i> ' + esc(t('rounded_note')) + '</div>';
        }
        if (j.triggers && j.triggers.length && !isEdit(kind)) {
            html += '<div class="alert alert-info"><i class="fa fa-info-circle"></i> ' + esc(t('triggers', j.triggers.join(', '))) + '</div>';
        }
        if (!j.changed) {
            html += alertHtml('info', t('preview_nothing'));
        }
        Object.keys(j.warn || {}).forEach(function (code) {
            if (j.warn_text && j.warn_text[code]) {
                html += '<div class="alert alert-warning"><i class="fa fa-exclamation-triangle"></i> ' + esc(String(j.warn_text[code]).replace('%s', int(j.warn[code]))) + '</div>';
            }
        });
        var reasons = Object.keys(j.reasons || {});
        if (reasons.length) {
            html += '<ul class="psb-reasons">' + reasons.map(function (code) {
                return '<li>' + esc((j.reason_text && j.reason_text[code]) || code) + ': ' + esc(int(j.reasons[code])) + '</li>';
            }).join('') + '</ul>';
        }
        var rows = onlyWarn ? (j.warn_rows || []) : (j.rows || []);
        if ((j.rows && j.rows.length) || (j.warn_rows && j.warn_rows.length)) {
            html += '<div class="psb-preview-head"><h4>' + esc(onlyWarn ? t('preview_warn_rows', rows.length) : t('preview_rows', rows.length)) + '</h4>';
            if (j.warn_rows && j.warn_rows.length) {
                html += '<label class="checkbox-inline"><input type="checkbox" id="psb-only-warn"' + (onlyWarn ? ' checked' : '') + '> ' + esc(t('only_warn')) + '</label>';
            }
            html += '</div>' + previewTable(rows, kind);
            if (j.changed > rows.length && !onlyWarn) {
                html += '<p class="text-muted">' + esc(t('preview_more', int(j.changed - rows.length))) + '</p>';
            }
        }
        if (j.skipped_rows && j.skipped_rows.length) {
            html += '<details class="psb-skipped"><summary>' + esc(t('skipped_title', j.skipped_rows.length)) + '</summary><table class="table table-condensed psb-table"><thead><tr><th>'
                + esc(t('col_name')) + '</th><th>' + esc(t('col_reason')) + '</th></tr></thead><tbody>';
            j.skipped_rows.forEach(function (r) {
                html += '<tr><td><a href="' + esc(C.productUrl + r.id) + '" target="_blank" rel="noopener">' + esc(r.name) + '</a></td><td>' + esc((j.reason_text && j.reason_text[r.reason]) || r.reason) + '</td></tr>';
            });
            html += '</tbody></table></details>';
        }
        document.getElementById('psb-result').innerHTML = html;
    }

    function progressHtml(label, done, total) {
        var pct = total > 0 ? Math.min(100, Math.round(done / total * 100)) : 0;
        return '<div class="progress"><div class="progress-bar progress-bar-striped active" role="progressbar" style="width:' + pct + '%">' + pct + '%</div></div>'
            + '<p>' + esc(label) + '</p>';
    }

    function setRunning(on) {
        running = on;
        var prev = document.getElementById('psb-preview');
        if (prev) {
            prev.disabled = on;
        }
        if (applyBtn) {
            applyBtn.disabled = on || !(previewChanged > 0);
        }
        if (exportBtn) {
            exportBtn.disabled = on || previewSig === null;
        }
        Array.prototype.forEach.call(document.querySelectorAll('.psb-undo'), function (b) {
            b.disabled = on;
        });
    }

    function loop(url, batch, onStep, onDone, onFail, tries) {
        post(url, {batch: batch}).then(function (j) {
            if (j.error) {
                onFail(j.error);
                return;
            }
            onStep(j);
            if (j.finished) {
                onDone(j);
            } else {
                loop(url, batch, onStep, onDone, onFail, 0);
            }
        }).catch(function (e) {
            if ((tries || 0) < 3) {
                setTimeout(function () {
                    loop(url, batch, onStep, onDone, onFail, (tries || 0) + 1);
                }, 2000);
            } else {
                onFail(e.message);
            }
        });
    }

    function stoppedHtml(err, done, total, batch) {
        return '<div class="alert alert-danger"><p><i class="fa fa-exclamation-triangle"></i> ' + esc(err) + '</p><p>' + esc(t('stopped', int(done), int(total))) + '</p>'
            + (C.canModify ? '<button type="button" class="btn btn-primary btn-sm psb-resume" data-batch="' + batch + '"><i class="fa fa-play"></i> ' + esc(t('resume')) + '</button> '
                + '<button type="button" class="btn btn-default btn-sm psb-undo" data-batch="' + batch + '"><i class="fa fa-undo"></i> ' + esc(t('undo_done_part')) + '</button>' : '')
            + '</div>';
    }

    function finishApply(batch, last) {
        var run = document.getElementById('psb-run');
        post(C.urls.finish, {batch: batch}).then(function (f) {
            previewSig = null;
            setRunning(false);
            setApply(0);
            if (f.error) {
                run.innerHTML = alertHtml('danger', f.error);
                return;
            }
            var html = '<div class="alert alert-success"><i class="fa fa-check-circle"></i> ' + esc(t('done', int(f.changed), int(f.same), int(f.skipped)))
                + (f.changed > 0 && C.canModify ? ' <button type="button" class="btn btn-default btn-sm psb-undo" data-batch="' + batch + '"><i class="fa fa-undo"></i> ' + esc(t('undo_this')) + '</button>' : '') + '</div>';
            if (f.adjusted) {
                html += alertHtml('info', t('adjusted', int(f.adjusted)));
            }
            run.innerHTML = html;
            document.getElementById('psb-result').innerHTML = '';
            renderJournal(f.journal || [], false);
            if (list && source() === 'filter') {
                loadProducts(list.page);
            }
        }).catch(function (e) {
            setRunning(false);
            run.innerHTML = stoppedHtml(e.message, last ? last.done : 0, last ? last.total : 0, batch);
        });
    }

    function runSteps(batch, done, total) {
        var run = document.getElementById('psb-run');
        var last = {done: done, total: total};
        setRunning(true);
        run.innerHTML = progressHtml(t('progress', int(done), int(total)), done, total);
        loop(C.urls.step, batch, function (s) {
            last = s;
            run.innerHTML = progressHtml(t('progress', int(s.done), int(s.total)), s.done, s.total);
        }, function () {
            finishApply(batch, last);
        }, function (err) {
            setRunning(false);
            run.innerHTML = stoppedHtml(err, last.done, last.total, batch);
            refreshJournal();
        }, 0);
    }

    function startApply(req) {
        var run = document.getElementById('psb-run');
        setRunning(true);
        run.innerHTML = spinner();
        post(C.urls.start, req).then(function (j) {
            if (j.error) {
                if (j.fields) {
                    showErrors(j.fields);
                }
                run.innerHTML = alertHtml('danger', j.error);
                setRunning(false);
                return;
            }
            runSteps(j.batch, 0, j.total);
        }).catch(function (e) {
            setRunning(false);
            run.innerHTML = alertHtml('danger', e.message);
        });
    }

    function undo(batch) {
        if (running || !window.confirm(t('undo_confirm'))) {
            return;
        }
        var run = document.getElementById('psb-run');
        setRunning(true);
        run.innerHTML = spinner();
        run.scrollIntoView({block: 'center'});
        var onStep = function (s) {
            run.innerHTML = progressHtml(t('undo_progress', int(s.done), int(s.total)), s.done, s.total);
        };
        var onFail = function (err) {
            setRunning(false);
            run.innerHTML = alertHtml('danger', err);
            refreshJournal();
        };
        var onDone = function (s) {
            setRunning(false);
            var html = '<div class="alert alert-success"><i class="fa fa-undo"></i> ' + esc(t('undo_done', int(s.restored))) + '</div>';
            if (s.conflicts) {
                html += alertHtml('warning', t('undo_conflicts', int(s.conflicts)));
            }
            run.innerHTML = html;
            if (s.journal) {
                renderJournal(s.journal, false);
            } else {
                refreshJournal();
            }
            if (list && source() === 'filter') {
                loadProducts(list.page);
            }
        };
        post(C.urls.undoStart, {batch: batch}).then(function (j) {
            if (j.error) {
                onFail(j.error);
                return;
            }
            onStep(j);
            loop(C.urls.undoStep, batch, onStep, onDone, onFail, 0);
        }).catch(function (e) {
            onFail(e.message);
        });
    }

    function journalRow(r) {
        var res = [t('res_changed', int(r.changed))];
        if (r.skipped) {
            res.push(t('res_skipped', int(r.skipped)));
        }
        if (r.adjusted) {
            res.push(t('res_adjusted', int(r.adjusted)));
        }
        if (r.restored) {
            res.push(t('res_restored', int(r.restored)));
        }
        if (r.conflicts) {
            res.push(t('res_conflicts', int(r.conflicts)));
        }
        var cls = {applied: 'success', undone: 'default', partial: 'warning', interrupted: 'danger', interrupted_undo: 'danger', running: 'info', undoing: 'info', empty: 'default'}[r.status] || 'default';
        return '<tr data-batch="' + r.batch + '"><td class="psb-nowrap">' + esc(r.date) + '</td><td>' + esc(r.user) + '</td><td>' + esc(r.summary) + '</td><td>' + esc(res.join(', ')) + '</td>'
            + '<td><span class="label label-' + cls + '">' + esc(r.status_text) + '</span></td><td class="psb-nowrap">'
            + (r.changed ? '<button type="button" class="btn btn-link btn-xs psb-details" data-batch="' + r.batch + '"><i class="fa fa-list"></i> ' + esc(t('details')) + '</button> ' : '')
            + (r.changed ? '<a class="btn btn-link btn-xs" href="' + esc(r.export) + '"><i class="fa fa-download"></i> ' + esc(t('download')) + '</a> ' : '')
            + (r.can_resume ? '<button type="button" class="btn btn-primary btn-xs psb-resume" data-batch="' + r.batch + '" data-done="' + r.done + '" data-total="' + r.total + '"' + (running ? ' disabled' : '') + '><i class="fa fa-play"></i> ' + esc(t('resume')) + '</button> ' : '')
            + (r.can_undo ? '<button type="button" class="btn btn-default btn-xs psb-undo" data-batch="' + r.batch + '"' + (running ? ' disabled' : '') + '><i class="fa fa-undo"></i> ' + esc(t('undo')) + '</button>' : '')
            + '</td></tr>';
    }

    function renderJournal(rows, append) {
        var box = document.getElementById('psb-journal');
        var more = document.getElementById('psb-journal-more');
        if (!append) {
            journalOffset = 0;
            if (!rows.length) {
                box.innerHTML = '<p class="text-muted">' + esc(t('journal_empty')) + '</p>';
                more.classList.add('hidden');
                return;
            }
            box.innerHTML = '<div class="table-responsive" tabindex="0" role="region" aria-labelledby="psb-journal-title"><table class="table table-bordered table-condensed psb-table"><thead><tr><th>' + esc(t('col_date')) + '</th><th>' + esc(t('col_user'))
                + '</th><th>' + esc(t('col_summary')) + '</th><th>' + esc(t('col_result')) + '</th><th>' + esc(t('col_status')) + '</th><th></th></tr></thead><tbody></tbody></table></div>';
        }
        var tbody = box.querySelector('tbody');
        if (tbody) {
            tbody.insertAdjacentHTML('beforeend', rows.map(journalRow).join(''));
        }
        journalOffset += rows.length;
        more.classList.toggle('hidden', rows.length < (C.journalPage || 30));
    }

    function refreshJournal() {
        post(C.urls.journal, {offset: 0}).then(function (j) {
            if (j.journal) {
                renderJournal(j.journal, false);
            }
        }).catch(function () {});
    }

    function loadDetails(batch, page, holder) {
        holder.innerHTML = spinner();
        post(C.urls.journalItems, {batch: batch, page: page}).then(function (j) {
            if (j.error) {
                holder.innerHTML = alertHtml('danger', j.error);
                return;
            }
            var html = '<table class="table table-condensed psb-table psb-items"><thead><tr><th>' + esc(t('col_name')) + '</th><th>' + esc(t('col_was')) + '</th><th>'
                + esc(t('col_will')) + '</th><th>' + esc(t('col_undo')) + '</th></tr></thead><tbody>';
            j.rows.forEach(function (r) {
                var c = cells(j.kind, r.display);
                html += '<tr><td><a href="' + esc(C.productUrl + r.id) + '" target="_blank" rel="noopener">' + esc(r.name) + '</a> <span class="text-muted">' + esc(r.model) + '</span></td>'
                    + '<td>' + c[0] + '</td><td>' + c[1] + '</td><td class="text-muted">' + esc((j.state_text && j.state_text[r.state]) || '') + '</td></tr>';
            });
            html += '</tbody></table>' + pager(j.page, j.pages, 'data-items-page');
            holder.innerHTML = html;
            holder.setAttribute('data-batch', batch);
        }).catch(function (e) {
            holder.innerHTML = alertHtml('danger', e.message);
        });
    }

    function renderPresets(selected) {
        var sel = document.getElementById('psb-preset');
        var first = sel.options[0];
        sel.innerHTML = '';
        sel.appendChild(first);
        presets.forEach(function (p) {
            var o = document.createElement('option');
            o.value = p.id;
            o.textContent = p.name;
            if (String(p.id) === String(selected)) {
                o.selected = true;
            }
            sel.appendChild(o);
        });
        var del = document.getElementById('psb-preset-delete');
        if (del) {
            del.disabled = !sel.value;
        }
    }

    function resetFilter() {
        picked.cat = {names: {}, order: []};
        picked.man = {names: {}, order: []};
        renderPicked('cat');
        renderPicked('man');
        document.getElementById('psb-subcategories').checked = true;
        ['psb-search', 'psb-price-min', 'psb-price-max', 'psb-quantity-min', 'psb-quantity-max'].forEach(function (id) {
            setVal(id, '');
        });
        setLacks([]);
        setRadio('f_status', 'any');
        setRadio('f_stock', 'any');
        setRadio('f_special', 'any');
        setVal('psb-special-group', C.defaultGroup);
        checked = {};
        selection = 'filter';
        list = null;
        document.getElementById('psb-products').innerHTML = '';
    }

    function fillColumns(state, map) {
        var cols = state.columns;
        var header = map.header;
        var first = state.sample[0] || [];
        ['psb-file-key', 'psb-file-price'].forEach(function (id) {
            var sel = document.getElementById(id);
            sel.innerHTML = '';
            for (var i = 0; i < cols; i++) {
                var o = document.createElement('option');
                o.value = i;
                o.textContent = colName(i) + (header && first[i] ? ' — ' + first[i] : '');
                sel.appendChild(o);
            }
        });
        setVal('psb-file-key', map.key);
        setVal('psb-file-price', map.price);
        setVal('psb-file-field', map.field);
        document.getElementById('psb-file-header').checked = !!header;
    }

    function renderFile(state) {
        var info = document.getElementById('psb-file-info');
        var html = '<div class="alert alert-success psb-file-ok"><i class="fa fa-file-excel-o"></i> ' + esc(t('file_loaded', state.name, int(state.rows))) + '</div>';
        html += '<div class="table-responsive" tabindex="0" role="region" aria-labelledby="psb-selection-title"><table class="table table-bordered table-condensed psb-table psb-sample"><thead><tr><th>#</th>';
        for (var i = 0; i < state.columns; i++) {
            html += '<th>' + colName(i) + '</th>';
        }
        html += '</tr></thead><tbody>';
        state.sample.forEach(function (row, n) {
            html += '<tr><td class="text-muted">' + (n + 1) + '</td>';
            for (var i = 0; i < state.columns; i++) {
                html += '<td>' + esc(row[i] !== undefined ? row[i] : '') + '</td>';
            }
            html += '</tr>';
        });
        info.innerHTML = html + '</tbody></table></div><p class="help-block">' + esc(t('file_sample', state.sample.length, int(state.rows))) + '</p>';
        var map = pendingMap || {key: state.guess.key, price: state.guess.price, field: state.guess.field, header: state.guess.header};
        pendingMap = null;
        fillColumns(state, map);
        document.getElementById('psb-file-map').classList.remove('hidden');
    }

    function upload() {
        var input = document.getElementById('psb-file');
        var info = document.getElementById('psb-file-info');
        if (!input.files || !input.files.length) {
            info.innerHTML = alertHtml('warning', t('file_choose'));
            return;
        }
        var fd = new FormData();
        fd.append('file', input.files[0]);
        info.innerHTML = spinner();
        fetch(C.urls.upload, {method: 'POST', credentials: 'same-origin', body: fd}).then(parse, function () {
            throw new Error(t('net_error'));
        }).then(function (j) {
            if (j.error) {
                fileState = null;
                info.innerHTML = alertHtml('danger', j.error);
                stalePreview();
                return;
            }
            fileState = j;
            renderFile(j);
            invalidate();
        }).catch(function (e) {
            fileState = null;
            info.innerHTML = alertHtml('danger', e.message);
            stalePreview();
        });
    }

    function applyPreset(p) {
        var data = p.data || {};
        var f = data.filter || {};
        var a = data.action || {};
        var labels = data.labels || {};
        resetFilter();
        setRadio('source', data.source === 'file' ? 'file' : 'filter');
        if (data.source === 'file' && data.file) {
            pendingMap = {key: data.file.key || 0, price: data.file.price || 0, field: data.file.field || 'model', header: !!data.file.header};
            if (fileState) {
                fillColumns(fileState, pendingMap);
                pendingMap = null;
            }
        }
        (f.categories || []).forEach(function (id) {
            addPicked('cat', id, (labels.categories && labels.categories[id]) || ('#' + id));
        });
        (f.manufacturers || []).forEach(function (id) {
            addPicked('man', id, parseInt(id, 10) === 0 ? t('no_manufacturer') : ((labels.manufacturers && labels.manufacturers[id]) || ('#' + id)));
        });
        document.getElementById('psb-subcategories').checked = f.subcategories !== false;
        setVal('psb-search', f.search);
        setVal('psb-price-min', f.price_min);
        setVal('psb-price-max', f.price_max);
        setVal('psb-quantity-min', f.quantity_min);
        setVal('psb-quantity-max', f.quantity_max);
        setLacks(f.lack);
        setRadio('f_status', f.status || 'any');
        setRadio('f_stock', f.stock || 'any');
        setRadio('f_special', f.special || 'any');
        if (f.special_group) {
            setVal('psb-special-group', f.special_group);
        }
        if (f.search || f.price_min || f.price_max || f.quantity_min || f.quantity_max || selectedLacks().length || (f.status && f.status !== 'any') || (f.stock && f.stock !== 'any') || (f.special && f.special !== 'any')) {
            $('#psb-more').collapse('show');
        }
        setRadio('section', a.section || 'prices');
        if (a.section && a.section !== 'prices' && C.editor) {
            C.editor.restore(a);
            sync();
            previewSig = null;
            setApply(0);
            dropConfirm();
            document.getElementById('psb-result').innerHTML = '';
            moreCount();
            topAlert('info', t(data.source === 'file' ? 'preset_loaded_file' : 'preset_loaded', p.name));
            return;
        }
        setRadio('target', a.target || 'price');
        setRadio('price_for', a.price_for === 'groups' ? 'groups' : 'all');
        setRadio('missing', a.missing === 'skip' ? 'skip' : 'create');
        setRadio('mode', a.mode && (a.target === 'special' || a.target === 'discount') ? a.mode : 'set');
        sync();
        setRadio('op', a.op || 'addp');
        setVal('psb-value', a.value);
        Array.prototype.forEach.call(form.querySelectorAll('input[name="groups"]'), function (el) {
            el.checked = (a.groups || [C.defaultGroup]).map(String).indexOf(el.value) >= 0;
        });
        setVal('psb-date-start', a.date_start);
        setVal('psb-date-end', a.date_end);
        setVal('psb-priority', a.priority || 1);
        setVal('psb-quantity', a.quantity || 1);
        setVal('psb-qty-filter', a.qty_filter);
        var optSel = document.getElementById('psb-option');
        setVal('psb-option', a.option_id || 0);
        if (a.option_id && optSel.value !== String(a.option_id)) {
            var missing = document.createElement('option');
            missing.value = a.option_id;
            missing.textContent = t('option_missing', a.option_id);
            optSel.appendChild(missing);
            optSel.value = String(a.option_id);
            topAlert('warning', t('option_missing_alert'));
        }
        setCheckbox('keep_zero', a.keep_zero !== false);
        setRadio('existing', a.existing || 'replace');
        if (a.mode === 'delete') {
            setRadio('scope_delete', a.scope || 'all');
        } else {
            setRadio('scope_change', a.scope || 'current');
        }
        setCheckbox('change_price', a.change_price !== false);
        setCheckbox('change_dates', !!a.change_dates);
        setCheckbox('cascade_special', !!a.cascade_special);
        setCheckbox('cascade_discount', !!a.cascade_discount);
        var r = a.rounding || {};
        if (r.precision) {
            setRadio('round_precision', r.precision);
        }
        if (r.mode) {
            setRadio('round_mode', r.mode);
        }
        if (r.pretty) {
            setRadio('round_pretty', r.pretty);
        }
        sync();
        previewSig = null;
        setApply(0);
        dropConfirm();
        document.getElementById('psb-result').innerHTML = '';
        moreCount();
        topAlert('info', t(data.source === 'file' ? 'preset_loaded_file' : 'preset_loaded', p.name));
    }

    C.api = {t: t, esc: esc, post: post, invalidate: invalidate, sync: sync, topAlert: topAlert, form: form, source: source, section: section};

    picker('cat', 'psb-cat-input');
    picker('man', 'psb-man-input');

    document.getElementById('psb-no-man').addEventListener('click', function () {
        addPicked('man', 0, t('no_manufacturer'));
    });

    document.getElementById('psb-show').addEventListener('click', function () {
        loadProducts(1);
    });

    document.getElementById('psb-search').addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            loadProducts(1);
        }
    });

    document.getElementById('psb-reset').addEventListener('click', function () {
        resetFilter();
        invalidate();
    });

    document.getElementById('psb-upload').addEventListener('click', upload);
    document.getElementById('psb-file').addEventListener('change', function () {
        fileState = null;
        document.getElementById('psb-file-map').classList.add('hidden');
        document.getElementById('psb-file-info').innerHTML = '';
        stalePreview();
        if (this.files && this.files.length) {
            upload();
        }
    });

    document.getElementById('psb-products').addEventListener('click', function (e) {
        var quickCell = e.target.closest('.psb-cell');
        if (quickCell) {
            quickEdit(quickCell);
            return;
        }
        var statusBtn = e.target.closest('.psb-status');
        if (statusBtn) {
            var sid = parseInt(statusBtn.getAttribute('data-id'), 10);
            quickSave(sid, 'status', statusBtn.getAttribute('data-value'), function (row) {
                redrawRow(sid, row);
            });
            return;
        }
        var rename = e.target.closest('.psb-rename');
        if (rename) {
            var rid = parseInt(rename.getAttribute('data-id'), 10);
            var link = rename.parentNode.querySelector('a');
            var name = window.prompt(t('quick_rename'), link ? link.textContent : '');
            if (name !== null && link && name.trim() !== '' && name.trim() !== link.textContent.trim()) {
                quickSave(rid, 'name', name, function (row) {
                    redrawRow(rid, row);
                });
            }
            return;
        }
        var pageBtn = e.target.closest('[data-page]');
        if (pageBtn && !pageBtn.disabled) {
            loadProducts(parseInt(pageBtn.getAttribute('data-page'), 10));
            return;
        }
        if (e.target.closest('.psb-uncheck')) {
            checked = {};
            selection = 'filter';
            Array.prototype.forEach.call(document.querySelectorAll('#psb-products .psb-check-row, #psb-products .psb-check-page'), function (el) {
                el.checked = false;
            });
            renderSelectionInfo();
            invalidate();
        }
    });

    document.getElementById('psb-products').addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target.classList.contains('psb-cell')) {
            e.preventDefault();
            quickEdit(e.target);
        }
    });

    document.getElementById('psb-products').addEventListener('change', function (e) {
        var el = e.target;
        if (el.classList.contains('psb-check-row')) {
            if (el.checked) {
                checked[el.value] = true;
            } else {
                delete checked[el.value];
            }
        } else if (el.classList.contains('psb-check-page')) {
            Array.prototype.forEach.call(document.querySelectorAll('#psb-products .psb-check-row'), function (row) {
                row.checked = el.checked;
                if (el.checked) {
                    checked[row.value] = true;
                } else {
                    delete checked[row.value];
                }
            });
        } else if (el.name === 'psb_selection') {
            selection = el.value;
        } else {
            return;
        }
        if (el.classList.contains('psb-check-row') || el.classList.contains('psb-check-page')) {
            if (!checkedCount()) {
                selection = 'filter';
            } else if (el.checked) {
                selection = 'checked';
            }
        }
        renderSelectionInfo();
        invalidate();
    });

    form.addEventListener('change', function (e) {
        if (e.target.name === 'price_for' && e.target.value === 'groups') {
            pickOtherGroup();
        }
        if (['target', 'mode', 'change_price', 'change_dates', 'round_pretty', 'source', 'op', 'price_for', 'section'].indexOf(e.target.name) >= 0) {
            sync();
        }
        invalidate();
    });
    form.addEventListener('input', invalidate);
    $(form).on('change', '.psb-seg input', function () {
        sync();
        invalidate();
    });

    document.getElementById('psb-result').addEventListener('change', function (e) {
        if (e.target.id === 'psb-only-warn' && lastPreview) {
            onlyWarn = e.target.checked;
            var keepStale = document.querySelector('#psb-result .psb-stale');
            renderPreview(lastPreview.data, {target: lastPreview.kind});
            if (keepStale) {
                document.getElementById('psb-result').insertAdjacentHTML('afterbegin', keepStale.outerHTML);
            }
        }
    });

    document.getElementById('psb-preview').addEventListener('click', function () {
        var req = request();
        var res = document.getElementById('psb-result');
        clearErrors();
        document.getElementById('psb-run').innerHTML = '';
        var typed = typedFilter();
        if (typed) {
            showErrors(typed);
            res.innerHTML = alertHtml('danger', t('typed_not_chosen'));
            previewSig = null;
            setApply(0);
            return;
        }
        if (req.source === 'file' && !fileState) {
            res.innerHTML = alertHtml('warning', t('file_first'));
            return;
        }
        res.innerHTML = spinner();
        onlyWarn = false;
        post(C.urls.preview, req).then(function (j) {
            if (j.error) {
                if (j.fields) {
                    showErrors(j.fields);
                }
                res.innerHTML = alertHtml('danger', j.error) + importBlock(j.import);
                previewSig = null;
                setApply(0);
                return;
            }
            previewSig = JSON.stringify(req);
            renderPreview(j, req.action);
            setApply(j.changed);
            invalidate();
        }).catch(function (e) {
            res.innerHTML = alertHtml('danger', e.message);
        });
    });

    if (exportBtn) {
        exportBtn.addEventListener('click', function () {
            if (previewSig === null || JSON.stringify(request()) !== previewSig) {
                invalidate();
                return;
            }
            var f = document.getElementById('psb-export-form');
            f.action = C.urls.previewExport;
            f.querySelector('input[name="payload"]').value = JSON.stringify(request());
            f.submit();
        });
    }

    if (applyBtn) {
        applyBtn.addEventListener('click', function () {
            var req = request();
            if (previewSig === null || JSON.stringify(req) !== previewSig) {
                invalidate();
                return;
            }
            var run = document.getElementById('psb-run');
            var danger = lastPreview && lastPreview.data && lastPreview.data.danger;
            run.innerHTML = '<div class="alert ' + (danger ? 'alert-danger' : 'alert-warning') + ' psb-confirm"><p><i class="fa fa-question-circle"></i> ' + esc(t('confirm', int(previewChanged))) + '</p>'
                + (danger ? '<p><strong>' + esc(t('danger_' + danger)) + '</strong></p>' : '')
                + (lastPreview && lastPreview.data && lastPreview.data.empty ? '<p><strong>' + esc(t('all_warning')) + '</strong></p>' : '')
                + '<button type="button" class="btn ' + (danger ? 'btn-danger' : 'btn-primary') + ' psb-yes">' + esc(t('yes_apply')) + '</button> '
                + '<button type="button" class="btn btn-default psb-no">' + esc(t('cancel')) + '</button></div>';
            run.querySelector('.psb-yes').focus();
            run.querySelector('.psb-yes').addEventListener('click', function () {
                if (previewSig === null || JSON.stringify(request()) !== previewSig) {
                    run.innerHTML = '';
                    invalidate();
                    return;
                }
                startApply(req);
            });
            run.querySelector('.psb-no').addEventListener('click', function () {
                run.innerHTML = '';
            });
        });
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.psb-undo');
        if (btn && !btn.disabled) {
            undo(parseInt(btn.getAttribute('data-batch'), 10));
            return;
        }
        var res = e.target.closest('.psb-resume');
        if (res && !res.disabled && !running) {
            document.getElementById('psb-run').scrollIntoView({block: 'center'});
            runSteps(parseInt(res.getAttribute('data-batch'), 10), parseInt(res.getAttribute('data-done') || '0', 10), parseInt(res.getAttribute('data-total') || '0', 10));
            return;
        }
        var det = e.target.closest('.psb-details');
        if (det) {
            var row = det.closest('tr');
            var next = row.nextElementSibling;
            if (next && next.classList.contains('psb-details-row')) {
                next.parentNode.removeChild(next);
                return;
            }
            row.insertAdjacentHTML('afterend', '<tr class="psb-details-row"><td colspan="6"><div class="psb-details-box"></div></td></tr>');
            loadDetails(parseInt(det.getAttribute('data-batch'), 10), 1, row.nextElementSibling.querySelector('.psb-details-box'));
            return;
        }
        var ip = e.target.closest('[data-items-page]');
        if (ip && !ip.disabled) {
            var holder = ip.closest('.psb-details-box');
            loadDetails(parseInt(holder.getAttribute('data-batch'), 10), parseInt(ip.getAttribute('data-items-page'), 10), holder);
        }
    });

    document.getElementById('psb-journal-more').addEventListener('click', function () {
        post(C.urls.journal, {offset: journalOffset}).then(function (j) {
            if (j.journal) {
                renderJournal(j.journal, true);
            }
        }).catch(function (e) {
            topAlert('danger', e.message);
        });
    });

    window.addEventListener('beforeunload', function (e) {
        if (running) {
            e.preventDefault();
            e.returnValue = t('leave');
            return e.returnValue;
        }
    });

    document.getElementById('psb-preset').addEventListener('change', function () {
        var id = this.value;
        var del = document.getElementById('psb-preset-delete');
        if (del) {
            del.disabled = !id;
        }
        presets.forEach(function (p) {
            if (String(p.id) === id) {
                applyPreset(p);
            }
        });
    });

    var saveBtn = document.getElementById('psb-preset-save');
    if (saveBtn) {
        saveBtn.addEventListener('click', function () {
            var sel = document.getElementById('psb-preset');
            var currentName = sel.value ? sel.options[sel.selectedIndex].textContent : '';
            var name = window.prompt(t('preset_name'), currentName);
            if (name === null || !name.trim()) {
                return;
            }
            name = name.trim();
            var exists = presets.some(function (p) {
                return p.name === name;
            });
            if (exists && name !== currentName && !window.confirm(t('preset_overwrite', name))) {
                return;
            }
            var map = fileMap();
            var data = {source: source(), filter: filter(), action: action(), labels: {categories: picked.cat.names, manufacturers: picked.man.names},
                file: {key: map.key, price: map.price, field: map.field, header: map.header}};
            post(C.urls.presetSave, {name: name, data: data}).then(function (j) {
                if (j.error) {
                    topAlert('danger', j.error);
                    return;
                }
                presets = j.presets || [];
                renderPresets(j.id);
                topAlert('success', j.success);
            }).catch(function (e) {
                topAlert('danger', e.message);
            });
        });
    }

    var delBtn = document.getElementById('psb-preset-delete');
    if (delBtn) {
        delBtn.addEventListener('click', function () {
            var sel = document.getElementById('psb-preset');
            if (!sel.value || !window.confirm(t('preset_delete', sel.options[sel.selectedIndex].textContent))) {
                return;
            }
            post(C.urls.presetDelete, {id: parseInt(sel.value, 10)}).then(function (j) {
                if (j.error) {
                    topAlert('danger', j.error);
                    return;
                }
                presets = j.presets || [];
                renderPresets('');
                topAlert('success', j.success);
            }).catch(function (e) {
                topAlert('danger', e.message);
            });
        });
    }

    renderPresets('');
    renderJournal(C.journal || [], false);
    sync();
})(jQuery);
