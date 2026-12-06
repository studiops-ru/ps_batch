(function ($) {
    'use strict';

    var C = window.PS_BATCH;
    if (!C || !C.api) {
        return;
    }
    var api = C.api;
    var t = api.t;
    var esc = api.esc;
    var post = api.post;
    var box = document.getElementById('psb-editor');
    var dict = null;
    var loading = null;
    var forms = {};
    var uid = 0;
    var NUMBER_OPS = ['set', 'add', 'sub', 'mul', 'div', 'addp', 'subp'];

    function next() {
        uid += 1;
        return 'psb-e' + uid;
    }

    function load() {
        if (!loading) {
            loading = post(C.urls.dict, {}).then(function (j) {
                if (j.error) {
                    throw new Error(j.error);
                }
                dict = j;
                return j;
            }).catch(function (e) {
                loading = null;
                throw e;
            });
        }
        return loading;
    }

    function group(label, html, error) {
        return '<div class="form-group"><label class="col-sm-2 control-label">' + esc(label) + '</label><div class="col-sm-10">' + html
            + (error ? '<div class="psb-error-text" data-error="' + error + '"></div>' : '') + '</div></div>';
    }

    function options(items, value, placeholder) {
        var html = placeholder ? '<option value="">' + esc(placeholder) + '</option>' : '';
        items.forEach(function (i) {
            html += '<option value="' + esc(i.id) + '"' + (String(i.id) === String(value) ? ' selected' : '') + '>' + esc(i.name) + '</option>';
        });
        return html;
    }

    function radios(name, items, value) {
        return items.map(function (i) {
            return '<div class="radio"><label><input type="radio" name="' + name + '" value="' + esc(i.id) + '"' + (String(i.id) === String(value) ? ' checked' : '') + '> ' + esc(i.name) + '</label></div>';
        }).join('');
    }

    function checks(name, items, values) {
        var on = (values || []).map(String);
        return items.map(function (i) {
            return '<label class="checkbox-inline"><input type="checkbox" name="' + name + '" value="' + esc(i.id) + '"' + (on.indexOf(String(i.id)) >= 0 ? ' checked' : '') + '> ' + esc(i.name) + '</label>';
        }).join('');
    }

    function picked(root, name) {
        return Array.prototype.map.call(root.querySelectorAll('input[name="' + name + '"]:checked'), function (el) {
            return el.value;
        });
    }

    function radioValue(root, name) {
        var el = root.querySelector('input[name="' + name + '"]:checked');
        return el ? el.value : '';
    }

    function setChecks(root, name, values) {
        var on = (values || []).map(String);
        Array.prototype.forEach.call(root.querySelectorAll('input[name="' + name + '"]'), function (el) {
            el.checked = on.indexOf(el.value) >= 0;
        });
    }

    function setRadioIn(root, name, value) {
        var el = root.querySelector('input[name="' + name + '"][value="' + String(value).replace(/"/g, '') + '"]');
        if (el) {
            el.checked = true;
        }
    }

    function languagesBlock(name) {
        var list = dict.languages.map(function (l) {
            return {id: l.id, name: l.name};
        });
        var preset = list.some(function (l) {
            return l.id === C.languageId;
        }) ? C.languageId : (list[0] ? list[0].id : 0);
        var html = checks(name, list, list.length < 2 && list[0] ? [list[0].id] : [preset]);
        if (list.length < 2) {
            return '<div class="hidden">' + html + '</div><div class="psb-error-text" data-error="languages"></div>';
        }
        return group(t('languages'), html, 'languages');
    }

    function pickerBlock(root, input, chips, typeOf, single, onChange) {
        var $input = $(input);
        var names = {};
        var order = [];
        function draw() {
            chips.innerHTML = order.map(function (id) {
                return '<div class="psb-chip" data-id="' + id + '"><button type="button" class="btn btn-link btn-xs psb-chip-remove" title="' + esc(t('remove')) + '"><i class="fa fa-minus-circle"></i></button> ' + esc(names[id]) + '</div>';
            }).join('');
            if (onChange) {
                onChange();
            }
        }
        $input.autocomplete({
            source: function (request, response) {
                post(C.urls.lookup, {type: typeOf(), q: request}).then(function (j) {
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
                var id = parseInt(item.value, 10);
                if (single) {
                    order = [];
                }
                if (order.indexOf(id) < 0) {
                    order.push(id);
                }
                $input.val('');
                draw();
                api.invalidate();
            }
        });
        chips.addEventListener('click', function (e) {
            var btn = e.target.closest('.psb-chip-remove');
            if (btn) {
                var id = parseInt(btn.parentNode.getAttribute('data-id'), 10);
                order = order.filter(function (x) {
                    return x !== id;
                });
                draw();
                api.invalidate();
            }
        });
        return {
            ids: function () {
                return order.slice();
            },
            names: function () {
                var out = {};
                order.forEach(function (id) {
                    out[id] = names[id];
                });
                return out;
            },
            set: function (ids, labels) {
                order = (ids || []).map(function (x) {
                    return parseInt(x, 10);
                });
                order.forEach(function (id) {
                    names[id] = (labels && labels[id]) || ('#' + id);
                });
                draw();
            },
            clear: function () {
                order = [];
                draw();
            }
        };
    }

    function opSelect(ops, value) {
        return '<select class="form-control psb-e-op">' + options(ops.map(function (o) {
            return {id: o, name: t('op_' + o)};
        }), value) + '</select>';
    }

    function textValueHtml(op, c, big) {
        c = c || {};
        if (op === 'clear') {
            return '';
        }
        if (op === 'replace') {
            return '<div class="psb-edit-value"><input type="text" class="form-control psb-e-find" placeholder="' + esc(t('ph_find')) + '" value="' + esc(c.find) + '"></div>'
                + '<div class="psb-edit-value"><input type="text" class="form-control psb-e-to" placeholder="' + esc(t('ph_to')) + '" value="' + esc(c.to) + '"></div>'
                + '<label class="checkbox-inline"><input type="checkbox" class="psb-e-case"' + (c['case'] ? ' checked' : '') + '> ' + esc(t('ignore_case')) + '</label>';
        }
        var value = c.value === undefined || c.value === null ? '' : c.value;
        return '<div class="psb-edit-value">' + (big
            ? '<textarea class="form-control psb-e-value" rows="4" placeholder="' + esc(t('ph_value')) + '">' + esc(value) + '</textarea>'
            : '<input type="text" class="form-control psb-e-value" placeholder="' + esc(t('ph_value')) + '" value="' + esc(value) + '">') + '</div>';
    }

    function readRow(row) {
        var get = function (cls) {
            var el = row.querySelector(cls);
            return el ? el.value : '';
        };
        var cs = row.querySelector('.psb-e-case');
        return {op: get('.psb-e-op'), value: get('.psb-e-value'), find: get('.psb-e-find'), to: get('.psb-e-to'), 'case': !!(cs && cs.checked)};
    }

    function rowsWidget(root, drawRow) {
        var list = root.querySelector('.psb-e-rows');
        function renumber() {
            Array.prototype.forEach.call(list.querySelectorAll('.psb-edit-row'), function (r, i) {
                var err = r.querySelector('.psb-error-text');
                if (err) {
                    err.setAttribute('data-error', 'change_' + i);
                }
            });
        }
        function add(data) {
            var row = document.createElement('div');
            row.className = 'psb-edit-row';
            list.appendChild(row);
            drawRow(row, data || {});
            renumber();
            return row;
        }
        root.querySelector('.psb-e-add').addEventListener('click', function () {
            add();
            api.invalidate();
        });
        list.addEventListener('click', function (e) {
            var del = e.target.closest('.psb-e-del');
            if (del) {
                list.removeChild(del.closest('.psb-edit-row'));
                if (!list.querySelector('.psb-edit-row')) {
                    add();
                }
                renumber();
                api.invalidate();
            }
        });
        return {
            add: add,
            rows: function () {
                return Array.prototype.slice.call(list.querySelectorAll('.psb-edit-row'));
            },
            reset: function (items) {
                list.innerHTML = '';
                (items && items.length ? items : [{}]).forEach(function (i) {
                    add(i);
                });
            }
        };
    }

    var DEL = '<button type="button" class="btn btn-link psb-e-del" title="' + esc(t('remove')) + '"><i class="fa fa-minus-circle"></i></button><div class="psb-error-text"></div>';
    var ROWS = '<div class="psb-e-rows"></div><button type="button" class="btn btn-link btn-sm psb-link psb-e-add"><i class="fa fa-plus-circle"></i> ' + esc(t('add_row')) + '</button><div class="psb-error-text" data-error="changes"></div>';

    function fieldLabel(f) {
        return f.custom ? f.name : t('f_' + f.name);
    }

    function fieldOptions(value) {
        var groups = ['main', 'stock', 'size', 'codes', 'other', 'custom'];
        var html = '<option value="">' + esc(t('choose_field')) + '</option>';
        groups.forEach(function (g) {
            var items = dict.fields.filter(function (f) {
                return f.group === g;
            });
            if (!items.length) {
                return;
            }
            html += '<optgroup label="' + esc(t('field_group_' + g)) + '">' + items.map(function (f) {
                return '<option value="' + esc(f.name) + '"' + (f.name === value ? ' selected' : '') + '>' + esc(fieldLabel(f)) + '</option>';
            }).join('') + '</optgroup>';
        });
        return html;
    }

    function buildData() {
        var el = document.createElement('div');
        el.innerHTML = group(t('fields_label'), ROWS);
        var drawRow = function (row, c) {
            var field = c.field || '';
            var def = dict.fields.filter(function (f) {
                return f.name === field;
            })[0];
            var html = '<select class="form-control psb-e-field">' + fieldOptions(field) + '</select>';
            if (def) {
                if (def.type === 'number') {
                    var ops = NUMBER_OPS.slice();
                    if (api.source() === 'file') {
                        ops.push('file');
                    }
                    var op = c.op && ops.indexOf(c.op) >= 0 ? c.op : 'set';
                    html += opSelect(ops, op);
                    if (op !== 'file') {
                        html += '<div class="psb-edit-value"><input type="text" inputmode="decimal" class="form-control psb-e-value" value="' + esc(c.value === undefined || c.value === null ? '' : c.value) + '"></div>';
                    }
                } else if (def.type === 'text') {
                    var top = c.op || 'set';
                    var textOps = def.required ? ['set', 'append', 'prepend', 'replace'] : ['set', 'append', 'prepend', 'replace', 'clear'];
                    html += opSelect(textOps, top) + textValueHtml(top, c, false);
                } else if (def.type === 'bool') {
                    html += '<select class="form-control psb-e-value">' + options([{id: '1', name: t(def.on_off ? 'v_on' : 'v_yes')}, {id: '0', name: t(def.on_off ? 'v_off' : 'v_no')}], c.value, t('choose_value')) + '</select>';
                } else if (def.type === 'date') {
                    html += '<input type="date" class="form-control psb-e-value" value="' + esc(c.value || '') + '">';
                } else {
                    var items = (dict[def.list] || []).slice();
                    if (def.none) {
                        items.unshift({id: 0, name: t('v_none')});
                    }
                    html += '<select class="form-control psb-e-value">' + options(items, c.value, t('choose_value')) + '</select>';
                }
                if ((dict.one_c || []).indexOf(field) >= 0) {
                    html += '<span class="text-warning psb-inline-label"><i class="fa fa-exclamation-triangle"></i> ' + esc(t('from_1c_note')) + '</span>';
                }
            }
            row.innerHTML = html + DEL;
        };
        var widget = rowsWidget(el, drawRow);
        $(api.form).on('change', 'input[name="source"]', function () {
            widget.rows().forEach(function (row) {
                var c = readRow(row);
                c.field = row.querySelector('.psb-e-field').value;
                drawRow(row, c);
            });
            renumberAll(el);
            api.sync();
        });
        el.addEventListener('change', function (e) {
            var row = e.target.closest('.psb-edit-row');
            if (row && e.target.classList.contains('psb-e-field')) {
                drawRow(row, {field: e.target.value});
                renumberAll(el);
            } else if (row && e.target.classList.contains('psb-e-op')) {
                var c = readRow(row);
                c.field = row.querySelector('.psb-e-field').value;
                drawRow(row, c);
                renumberAll(el);
                api.sync();
            }
        });
        widget.reset();
        return {
            el: el,
            usesFile: function () {
                return widget.rows().some(function (r) {
                    var op = r.querySelector('.psb-e-op');
                    return !!op && op.value === 'file';
                });
            },
            action: function () {
                return {section: 'data', target: 'field', changes: widget.rows().map(function (r) {
                    var c = readRow(r);
                    c.field = r.querySelector('.psb-e-field').value;
                    return c;
                })};
            },
            restore: function (a) {
                widget.reset(a.changes);
            }
        };
    }

    function renumberAll(el) {
        Array.prototype.forEach.call(el.querySelectorAll('.psb-edit-row'), function (r, i) {
            var err = r.querySelector('.psb-error-text');
            if (err) {
                err.setAttribute('data-error', 'change_' + i);
            }
        });
    }

    function tokensHelp() {
        return '<p class="help-block psb-tokens">' + esc(t('tokens_help')) + ' <code>{name}</code> <code>{model}</code> <code>{sku}</code> <code>{manufacturer}</code> <code>{category}</code> <code>{price}</code></p>';
    }

    function buildTexts() {
        var name = next();
        var el = document.createElement('div');
        el.innerHTML = group(t('text_kind'), radios(name, [{id: 'text', name: t('text_kind_text')}, {id: 'seo', name: t('text_kind_seo')}], 'text'))
            + languagesBlock(name + 'l')
            + '<div class="psb-e-text">' + group(t('fields_label'), ROWS + tokensHelp()) + '</div>'
            + '<div class="psb-e-seo hidden">'
            + (dict.stores.length > 1 ? group(t('stores'), checks(name + 's', dict.stores, [0]), 'stores') : '<div class="hidden">' + checks(name + 's', dict.stores, [0]) + '</div><div class="psb-error-text" data-error="stores"></div>')
            + group(t('entry_seo_op'), radios(name + 'o', ['generate', 'regenerate', 'replace', 'clear'].map(function (o) {
                return {id: o, name: t('seo_' + o)};
            }), 'generate'))
            + '<div class="psb-e-template">' + group(t('entry_template'), '<input type="text" class="form-control psb-e-tpl" value="{name}">' + tokensHelp()) + '</div>'
            + '<div class="psb-e-redirect hidden">' + group(t('entry_redirect'), '<label class="checkbox-inline"><input type="checkbox" class="psb-e-redir" checked> ' + esc(t('seo_redirect')) + '</label><p class="help-block">' + esc(t('help_redirect')) + '</p>') + '</div>'
            + '<div class="psb-e-sfind hidden">' + group(t('op_replace'), '<div class="psb-edit-row"><div class="psb-edit-value"><input type="text" class="form-control psb-e-sf" placeholder="' + esc(t('ph_find')) + '"></div><div class="psb-edit-value"><input type="text" class="form-control psb-e-st" placeholder="' + esc(t('ph_to')) + '"></div></div>', 'find') + '</div>'
            + '</div>';
        var ops = ['set', 'fill', 'append', 'prepend', 'replace', 'clear'];
        var drawRow = function (row, c) {
            var field = c.field || 'name';
            var allowed = field === 'name' ? ops.slice(0, 5) : ops;
            var op = c.op && allowed.indexOf(c.op) >= 0 ? c.op : allowed[0];
            row.innerHTML = '<select class="form-control psb-e-field">' + options(dict.text_fields.map(function (f) {
                return {id: f, name: t('f_' + f)};
            }), field) + '</select>' + opSelect(allowed, op) + textValueHtml(op, c, field === 'description') + DEL;
        };
        var widget = rowsWidget(el.querySelector('.psb-e-text'), drawRow);
        var lastField = null;
        el.addEventListener('focusin', function (e) {
            if (e.target.classList.contains('psb-e-value') || e.target.classList.contains('psb-e-tpl')) {
                lastField = e.target;
            }
        });
        el.addEventListener('click', function (e) {
            var token = e.target.closest('.psb-tokens code');
            if (!token) {
                return;
            }
            var input = lastField && el.contains(lastField) ? lastField : el.querySelector('.psb-e-text:not(.hidden) .psb-e-value, .psb-e-seo:not(.hidden) .psb-e-tpl');
            if (!input) {
                return;
            }
            var at = typeof input.selectionStart === 'number' ? input.selectionStart : input.value.length;
            input.value = input.value.slice(0, at) + token.textContent + input.value.slice(at);
            input.focus();
            input.dispatchEvent(new Event('input', {bubbles: true}));
        });
        var kind = function () {
            return radioValue(el, name) || 'text';
        };
        var seoOp = function () {
            return radioValue(el, name + 'o') || 'generate';
        };
        var refresh = function () {
            el.querySelector('.psb-e-text').classList.toggle('hidden', kind() !== 'text');
            el.querySelector('.psb-e-seo').classList.toggle('hidden', kind() !== 'seo');
            el.querySelector('.psb-e-template').classList.toggle('hidden', seoOp() === 'replace' || seoOp() === 'clear');
            el.querySelector('.psb-e-sfind').classList.toggle('hidden', seoOp() !== 'replace');
            el.querySelector('.psb-e-redirect').classList.toggle('hidden', seoOp() === 'generate');
        };
        el.addEventListener('change', function (e) {
            var row = e.target.closest('.psb-edit-row');
            if (row && (e.target.classList.contains('psb-e-field') || e.target.classList.contains('psb-e-op'))) {
                var c = readRow(row);
                c.field = row.querySelector('.psb-e-field').value;
                drawRow(row, c);
                renumberAll(el.querySelector('.psb-e-text'));
            }
            refresh();
        });
        widget.reset();
        return {
            el: el,
            action: function () {
                var languages = picked(el, name + 'l');
                if (kind() === 'seo') {
                    return {section: 'texts', target: 'seo', languages: languages, stores: picked(el, name + 's'), seo_op: seoOp(),
                        template: el.querySelector('.psb-e-tpl').value, find: el.querySelector('.psb-e-sf').value, to: el.querySelector('.psb-e-st').value,
                        redirect: el.querySelector('.psb-e-redir').checked ? 1 : 0};
                }
                return {section: 'texts', target: 'text', languages: languages, changes: widget.rows().map(function (r) {
                    var c = readRow(r);
                    c.field = r.querySelector('.psb-e-field').value;
                    return c;
                })};
            },
            restore: function (a) {
                setRadioIn(el, name, a.target === 'seo' ? 'seo' : 'text');
                setChecks(el, name + 'l', a.languages);
                if (a.target === 'seo') {
                    setChecks(el, name + 's', a.stores);
                    setRadioIn(el, name + 'o', a.seo_op || 'generate');
                    el.querySelector('.psb-e-tpl').value = a.template || '{name}';
                    el.querySelector('.psb-e-sf').value = a.find || '';
                    el.querySelector('.psb-e-st').value = a.to || '';
                    el.querySelector('.psb-e-redir').checked = a.redirect === undefined || !!a.redirect;
                } else {
                    widget.reset(a.changes);
                }
                refresh();
            }
        };
    }

    function buildLinks() {
        var name = next();
        var el = document.createElement('div');
        var links = dict.links.map(function (l) {
            return {id: l.name, name: l.title || t('f_link_' + l.name)};
        });
        el.innerHTML = group(t('entry_link'), '<select class="form-control psb-e-link psb-lack">' + options(links, 'category') + '</select>', 'link')
            + group(t('entry_link_op'), '<div class="psb-e-ops"></div>', 'link_op')
            + '<div class="psb-e-values">' + group(t('entry_link_values'), '<input type="text" class="form-control psb-e-input" placeholder="' + esc(t('ph_search')) + '"><div class="well well-sm psb-picked psb-e-chips"></div><div class="psb-e-stores"></div>', 'ids') + '</div>'
            + '<div class="psb-e-layout hidden">' + group(t('entry_layout'), '<select class="form-control psb-e-layout-id psb-lack">' + options(dict.layouts, '', t('choose_value')) + '</select>', 'layout_id') + '</div>';
        var def = function () {
            var v = el.querySelector('.psb-e-link').value;
            return dict.links.filter(function (l) {
                return l.name === v;
            })[0];
        };
        var pick = pickerBlock(el, el.querySelector('.psb-e-input'), el.querySelector('.psb-e-chips'), function () {
            var list = def().list;
            return {categories: 'category', products: 'product', filters: 'filter', downloads: 'download'}[list] || 'none';
        }, false);
        var localItems = function (d) {
            if (d.list === 'stores') {
                return dict.stores;
            }
            if (d.items) {
                return Object.keys(d.items).map(function (id) {
                    return {id: id, name: d.items[id]};
                });
            }
            return null;
        };
        var redraw = function (op) {
            var d = def();
            var current = op || d.ops[0];
            el.querySelector('.psb-e-ops').innerHTML = radios(name, d.ops.map(function (o) {
                return {id: o, name: t('link_op_' + o)};
            }), current);
            var local = localItems(d);
            el.querySelector('.psb-e-input').classList.toggle('hidden', !!local);
            el.querySelector('.psb-e-chips').classList.toggle('hidden', !!local);
            el.querySelector('.psb-e-stores').innerHTML = local ? checks(name + 's', local, []) : '';
            el.querySelector('.psb-e-layout').classList.toggle('hidden', d.name !== 'layout');
            refresh();
        };
        var refresh = function () {
            el.querySelector('.psb-e-values').classList.toggle('hidden', radioValue(el, name) === 'clear' && def().name !== 'layout');
            el.querySelector('.psb-e-layout').classList.toggle('hidden', !(def().name === 'layout' && radioValue(el, name) === 'set'));
        };
        el.addEventListener('change', function (e) {
            if (e.target.classList.contains('psb-e-link')) {
                pick.clear();
                redraw();
            } else {
                refresh();
            }
        });
        redraw();
        return {
            el: el,
            action: function () {
                var d = def();
                return {section: 'links', target: 'link', link: d.name, link_op: radioValue(el, name), ids: localItems(d) ? picked(el, name + 's') : pick.ids(),
                    labels: pick.names(), layout_id: el.querySelector('.psb-e-layout-id').value};
            },
            restore: function (a) {
                el.querySelector('.psb-e-link').value = a.link || 'category';
                redraw(a.link_op);
                if (localItems(def())) {
                    setChecks(el, name + 's', a.ids);
                } else {
                    pick.set(a.ids, a.labels);
                }
                el.querySelector('.psb-e-layout-id').value = a.layout_id || '';
                refresh();
            }
        };
    }

    function attributeOptions(value) {
        var html = '<option value="">' + esc(t('choose_attribute')) + '</option>';
        var grp = null;
        dict.attributes.forEach(function (a) {
            if (a.group !== grp) {
                html += (grp !== null ? '</optgroup>' : '') + '<optgroup label="' + esc(a.group) + '">';
                grp = a.group;
            }
            html += '<option value="' + a.id + '"' + (String(a.id) === String(value) ? ' selected' : '') + '>' + esc(a.name) + '</option>';
        });
        return html + (grp !== null ? '</optgroup>' : '');
    }

    function buildAttrs() {
        var name = next();
        var el = document.createElement('div');
        el.innerHTML = (dict.attributes.length ? '' : '<div class="alert alert-info">' + esc(t('no_attributes_site')) + '</div>')
            + languagesBlock(name + 'l') + group(t('attrs_label'), ROWS);
        var drawRow = function (row, c) {
            var op = c.op || 'set';
            row.innerHTML = '<select class="form-control psb-e-attr">' + attributeOptions(c.attribute_id) + '</select>'
                + '<select class="form-control psb-e-op">' + options(['set', 'fill', 'replace', 'clear'].map(function (o) {
                    return {id: o, name: t('attr_op_' + o)};
                }), op) + '</select>' + textValueHtml(op, c, false) + DEL;
        };
        var widget = rowsWidget(el, drawRow);
        el.addEventListener('change', function (e) {
            var row = e.target.closest('.psb-edit-row');
            if (row && e.target.classList.contains('psb-e-op')) {
                var c = readRow(row);
                c.attribute_id = row.querySelector('.psb-e-attr').value;
                drawRow(row, c);
                renumberAll(el);
            }
        });
        widget.reset();
        return {
            el: el,
            action: function () {
                return {section: 'attrs', target: 'attribute', languages: picked(el, name + 'l'), changes: widget.rows().map(function (r) {
                    var c = readRow(r);
                    c.attribute_id = r.querySelector('.psb-e-attr').value;
                    return c;
                })};
            },
            restore: function (a) {
                setChecks(el, name + 'l', a.languages);
                widget.reset(a.changes);
            }
        };
    }

    function buildOptions() {
        var name = next();
        var el = document.createElement('div');
        el.innerHTML = (dict.options.length ? '' : '<div class="alert alert-info">' + esc(t('no_options_site')) + '</div>')
            + '<p class="help-block psb-lead psb-e-idshelp">' + esc(t('help_options_ids')) + '</p>'
            + group(t('entry_option'), '<select class="form-control psb-e-option psb-lack">' + options(dict.options, '', t('choose_value')) + '</select>', 'option_id')
            + group(t('entry_link_op'), radios(name, ['edit', 'add', 'remove'].map(function (o) {
                return {id: o, name: t('option_mode_' + o)};
            }), 'edit'), 'option_mode')
            + '<div class="psb-e-wholebox hidden">' + group(t('entry_option_remove'), radios(name + 'w', [{id: 'selected', name: t('option_remove_selected')}, {id: 'whole', name: t('option_remove_whole')}], 'selected')) + '</div>'
            + '<div class="psb-e-values">' + group(t('entry_option_values'), '<div class="psb-e-list"></div><p class="help-block psb-e-allhint">' + esc(t('help_option_values')) + '</p>', 'value_ids') + '</div>'
            + '<div class="psb-e-edit">' + group(t('fields_label'), ROWS) + '</div>'
            + '<div class="psb-e-new hidden">'
            + '<div class="psb-e-textval hidden">' + group(t('entry_text_value'), '<input type="text" class="form-control psb-e-text">') + '</div>'
            + group(t('option_field_required'), '<label class="checkbox-inline"><input type="checkbox" class="psb-e-required"> ' + esc(t('option_required')) + '</label>')
            + group(t('option_data'), '<div class="psb-edit-row">'
                + '<label>' + esc(t('option_field_quantity')) + ' <input type="number" min="0" class="form-control psb-num psb-e-d-quantity" value="0"></label>'
                + '<label class="checkbox-inline"><input type="checkbox" class="psb-e-d-subtract"> ' + esc(t('option_field_subtract')) + '</label></div>'
                + ['price', 'points', 'weight'].map(function (f) {
                    return '<div class="psb-edit-row"><label>' + esc(t('option_field_' + f)) + ' <select class="form-control psb-e-d-' + f + '-p"><option value="+">+</option><option value="-">−</option></select></label> <input type="text" inputmode="decimal" class="form-control psb-num psb-e-d-' + f + '" value="0"><div class="psb-error-text" data-error="data_' + f + '"></div></div>';
                }).join(''))
            + '</div>';
        var mode = function () {
            return radioValue(el, name) || 'edit';
        };
        var option = function () {
            return parseInt(el.querySelector('.psb-e-option').value, 10) || 0;
        };
        var type = function () {
            var id = option();
            var o = dict.options.filter(function (x) {
                return x.id === id;
            })[0];
            return o ? o.type : '';
        };
        var isList = function () {
            return ['select', 'radio', 'checkbox', 'image'].indexOf(type()) >= 0;
        };
        var refresh = function () {
            el.querySelector('.psb-e-edit').classList.toggle('hidden', mode() !== 'edit');
            el.querySelector('.psb-e-new').classList.toggle('hidden', mode() !== 'add');
            el.querySelector('.psb-e-textval').classList.toggle('hidden', isList() || !option());
            var whole = mode() === 'remove' && radioValue(el, name + 'w') === 'whole';
            el.querySelector('.psb-e-idshelp').classList.toggle('hidden', mode() !== 'edit');
            el.querySelector('.psb-e-wholebox').classList.toggle('hidden', mode() !== 'remove' || !isList());
            el.querySelector('.psb-e-values').classList.toggle('hidden', !isList() || whole);
            el.querySelector('.psb-e-allhint').classList.toggle('hidden', mode() !== 'edit');
        };
        var valuesSeq = 0;
        var loadValues = function (selected) {
            var id = option();
            var list = el.querySelector('.psb-e-list');
            var seq = ++valuesSeq;
            list.innerHTML = '';
            if (!id) {
                return Promise.resolve();
            }
            return post(C.urls.lookup, {type: 'option_value', option_id: id}).then(function (j) {
                if (seq === valuesSeq) {
                    list.innerHTML = checks(name + 'v', j.items || [], selected || []);
                }
            }).catch(function (e) {
                api.topAlert('danger', e.message);
            });
        };
        var drawRow = function (row, c) {
            var field = c.field || 'quantity';
            var html = '<select class="form-control psb-e-field">' + options(['quantity', 'price', 'points', 'weight', 'subtract', 'required'].map(function (f) {
                return {id: f, name: t('option_field_' + f)};
            }), field) + '</select>';
            if (field === 'subtract' || field === 'required') {
                html += '<select class="form-control psb-e-value">' + options([{id: '1', name: t('v_yes')}, {id: '0', name: t('v_no')}], c.value, t('choose_value')) + '</select>';
            } else {
                html += opSelect(NUMBER_OPS, c.op || 'set') + '<div class="psb-edit-value"><input type="text" inputmode="decimal" class="form-control psb-e-value" value="' + esc(c.value === undefined || c.value === null ? '' : c.value) + '"></div>';
            }
            row.innerHTML = html + DEL;
        };
        var widget = rowsWidget(el.querySelector('.psb-e-edit'), drawRow);
        el.addEventListener('change', function (e) {
            var row = e.target.closest('.psb-edit-row');
            if (row && e.target.classList.contains('psb-e-field')) {
                drawRow(row, {field: e.target.value});
                renumberAll(el.querySelector('.psb-e-edit'));
            }
            if (e.target.classList.contains('psb-e-option')) {
                loadValues();
            }
            refresh();
        });
        widget.reset();
        refresh();
        var num = function (cls) {
            return el.querySelector(cls).value;
        };
        return {
            el: el,
            action: function () {
                var wholeOption = mode() === 'remove' && (radioValue(el, name + 'w') === 'whole' || !isList());
                return {section: 'options', target: 'options', option_id: option(), option_mode: mode(), whole: wholeOption, value_ids: wholeOption ? [] : picked(el, name + 'v'),
                    changes: mode() === 'edit' ? widget.rows().map(function (r) {
                        var c = readRow(r);
                        c.field = r.querySelector('.psb-e-field').value;
                        return c;
                    }) : [],
                    required: el.querySelector('.psb-e-required').checked,
                    text_value: el.querySelector('.psb-e-text').value,
                    data: {quantity: num('.psb-e-d-quantity'), subtract: el.querySelector('.psb-e-d-subtract').checked,
                        price: num('.psb-e-d-price'), price_prefix: num('.psb-e-d-price-p'),
                        points: num('.psb-e-d-points'), points_prefix: num('.psb-e-d-points-p'),
                        weight: num('.psb-e-d-weight'), weight_prefix: num('.psb-e-d-weight-p')}};
            },
            restore: function (a) {
                el.querySelector('.psb-e-option').value = a.option_id || '';
                setRadioIn(el, name, a.option_mode || 'edit');
                setRadioIn(el, name + 'w', a.whole ? 'whole' : 'selected');
                loadValues(a.value_ids).then(function () {
                    api.invalidate();
                });
                if (a.changes && a.changes.length) {
                    widget.reset(a.changes);
                }
                el.querySelector('.psb-e-required').checked = !!a.required;
                el.querySelector('.psb-e-text').value = a.text_value || '';
                var d = a.data || {};
                ['quantity', 'price', 'points', 'weight'].forEach(function (f) {
                    el.querySelector('.psb-e-d-' + f).value = d[f] === undefined ? 0 : d[f];
                });
                ['price', 'points', 'weight'].forEach(function (f) {
                    el.querySelector('.psb-e-d-' + f + '-p').value = d[f + '_prefix'] || '+';
                });
                el.querySelector('.psb-e-d-subtract').checked = !!d.subtract;
                refresh();
            }
        };
    }

    function buildImages() {
        var name = next();
        var el = document.createElement('div');
        el.innerHTML = group(t('entry_link_op'), radios(name, ['main_set', 'main_first', 'main_clear', 'add', 'remove', 'replace', 'clear'].map(function (o) {
            return {id: o, name: t('image_' + o)};
        }), 'main_set'), 'image_op')
            + '<div class="psb-e-paths">' + group(t('entry_images'), '<div class="psb-e-list"></div><button type="button" class="btn btn-link btn-sm psb-link psb-e-more"><i class="fa fa-plus-circle"></i> ' + esc(t('add_image')) + '</button><p class="help-block">' + esc(t('help_images')) + '</p>', 'paths') + '</div>';
        var list = el.querySelector('.psb-e-list');
        var addPath = function (value) {
            var id = next();
            var row = document.createElement('div');
            row.className = 'psb-image-row';
            row.innerHTML = '<input type="text" id="' + id + '" class="form-control psb-e-path" placeholder="catalog/…" value="' + esc(value || '') + '">'
                + '<a id="' + id + 't" class="hidden"><img src="" alt=""></a>'
                + '<button type="button" class="btn btn-default psb-e-browse" data-target="' + id + '"><i class="fa fa-folder-open"></i> ' + esc(t('browse')) + '</button>'
                + '<button type="button" class="btn btn-link psb-e-pathdel" title="' + esc(t('remove')) + '"><i class="fa fa-minus-circle"></i></button>';
            list.appendChild(row);
        };
        var op = function () {
            return radioValue(el, name) || 'main_set';
        };
        var refresh = function () {
            el.querySelector('.psb-e-paths').classList.toggle('hidden', ['main_first', 'main_clear', 'clear'].indexOf(op()) >= 0);
            el.querySelector('.psb-e-more').classList.toggle('hidden', op() === 'main_set');
        };
        el.addEventListener('change', refresh);
        el.addEventListener('click', function (e) {
            if (e.target.closest('.psb-e-more')) {
                addPath('');
                return;
            }
            var del = e.target.closest('.psb-e-pathdel');
            if (del) {
                list.removeChild(del.closest('.psb-image-row'));
                if (!list.children.length) {
                    addPath('');
                }
                api.invalidate();
                return;
            }
            var browse = e.target.closest('.psb-e-browse');
            if (browse) {
                var id = browse.getAttribute('data-target');
                if (C.oc4) {
                    var picker = document.createElement('button');
                    picker.type = 'button';
                    picker.dataset.ocToggle = 'image';
                    picker.dataset.ocTarget = '#' + id;
                    picker.dataset.ocThumb = '#' + id + 't';
                    browse.parentNode.appendChild(picker);
                    picker.click();
                    picker.remove();
                    return;
                }
                $('#modal-image').remove();
                $.ajax({url: C.imagesUrl + '&target=' + id + '&thumb=' + id + 't', dataType: 'html', success: function (html) {
                    $('body').append('<div id="modal-image" class="modal">' + html + '</div>');
                    $('#modal-image').modal('show');
                    $('#modal-image').on('hidden.bs.modal', function () {
                        api.invalidate();
                    });
                }});
            }
        });
        addPath('');
        refresh();
        return {
            el: el,
            action: function () {
                return {section: 'images', target: 'image', image_op: op(), paths: Array.prototype.map.call(list.querySelectorAll('.psb-e-path'), function (i) {
                    return i.value;
                })};
            },
            restore: function (a) {
                setRadioIn(el, name, a.image_op || 'main_set');
                list.innerHTML = '';
                (a.paths && a.paths.length ? a.paths : ['']).forEach(addPath);
                refresh();
            }
        };
    }

    function buildRewards() {
        var name = next();
        var el = document.createElement('div');
        var groups = (C.groups || []).map(function (g) {
            return {id: g.id, name: g.name};
        });
        el.innerHTML = group(t('entry_groups'), checks(name + 'g', groups, [C.defaultGroup]), 'groups')
            + group(t('entry_reward_op'), '<div class="psb-edit-row"><select class="form-control psb-e-rop">' + options(['set', 'add', 'sub', 'mul', 'div', 'addp', 'subp', 'pricep', 'clear'].map(function (o) {
                return {id: o, name: t('reward_' + o)};
            }), 'set') + '</select><input type="text" inputmode="decimal" class="form-control psb-num psb-e-rval"></div><p class="help-block">' + esc(t('help_reward')) + '</p>', 'reward_value');
        var refresh = function () {
            el.querySelector('.psb-e-rval').classList.toggle('hidden', el.querySelector('.psb-e-rop').value === 'clear');
        };
        el.addEventListener('change', refresh);
        refresh();
        return {
            el: el,
            action: function () {
                return {section: 'rewards', target: 'reward', groups: picked(el, name + 'g'), reward_op: el.querySelector('.psb-e-rop').value, reward_value: el.querySelector('.psb-e-rval').value};
            },
            restore: function (a) {
                setChecks(el, name + 'g', a.groups);
                el.querySelector('.psb-e-rop').value = a.reward_op || 'set';
                el.querySelector('.psb-e-rval').value = a.reward_value || '';
                refresh();
            }
        };
    }

    function buildCopy() {
        var name = next();
        var el = document.createElement('div');
        var groups = ['category', 'attribute', 'option', 'gallery', 'special', 'discount', 'reward', 'related', 'store', 'layout', 'filter', 'download'].map(function (g) {
            return {id: g, name: t('f_link_' + (g === 'option' ? 'pov' : g))};
        });
        var fieldList = dict.copy_fields.map(function (f) {
            var def = dict.fields.filter(function (x) {
                return x.name === f;
            })[0];
            return {id: f, name: def ? fieldLabel(def) : t('f_' + f)};
        });
        el.innerHTML = group(t('entry_donor'), '<input type="text" class="form-control psb-e-input" placeholder="' + esc(t('ph_search')) + '"><div class="well well-sm psb-picked psb-e-chips"></div>', 'donor_id')
            + group(t('entry_copy_mode'), radios(name, [{id: 'replace', name: t('copy_replace')}, {id: 'add', name: t('copy_add')}], 'replace'))
            + group(t('entry_copy_groups'), checks(name + 'g', groups, []), 'copy_groups')
            + '<div class="psb-e-prune hidden">' + group(t('entry_prune_options'), '<label class="checkbox-inline"><input type="checkbox" class="psb-e-prune-on"> ' + esc(t('prune_options')) + '</label><p class="help-block">' + esc(t('help_prune_options')) + '</p>') + '</div>'
            + group(t('entry_copy_fields'), checks(name + 'f', fieldList, []))
            + group(t('entry_copy_desc'), checks(name + 'd', dict.text_fields.map(function (f) {
                return {id: f, name: t('f_' + f)};
            }), []));
        var pick = pickerBlock(el, el.querySelector('.psb-e-input'), el.querySelector('.psb-e-chips'), function () {
            return 'product';
        }, true);
        var pruneAllowed = function () {
            return radioValue(el, name) === 'replace' && picked(el, name + 'g').indexOf('option') >= 0;
        };
        var pruneOn = function () {
            return pruneAllowed() && el.querySelector('.psb-e-prune-on').checked;
        };
        var refreshPrune = function () {
            el.querySelector('.psb-e-prune').classList.toggle('hidden', !pruneAllowed());
        };
        el.addEventListener('change', refreshPrune);
        return {
            el: el,
            action: function () {
                return {section: 'copy', target: 'copy', donor_id: pick.ids()[0] || 0, donor_label: pick.names(), copy_mode: radioValue(el, name), copy_groups: picked(el, name + 'g'), fields: picked(el, name + 'f'), desc: picked(el, name + 'd'),
                    prune_options: pruneOn() ? 1 : 0};
            },
            restore: function (a) {
                pick.set(a.donor_id ? [a.donor_id] : [], a.donor_label);
                setRadioIn(el, name, a.copy_mode || 'replace');
                setChecks(el, name + 'g', a.copy_groups);
                setChecks(el, name + 'f', a.fields);
                setChecks(el, name + 'd', a.desc);
                el.querySelector('.psb-e-prune-on').checked = !!a.prune_options;
                refreshPrune();
            }
        };
    }

    var builders = {data: buildData, texts: buildTexts, links: buildLinks, attrs: buildAttrs, options: buildOptions, images: buildImages, rewards: buildRewards, copy: buildCopy};

    function ensure(section) {
        if (!forms[section] && builders[section]) {
            forms[section] = builders[section]();
            forms[section].el.setAttribute('data-form', section);
            box.appendChild(forms[section].el);
        }
        return forms[section];
    }

    function toggle(section) {
        Object.keys(forms).forEach(function (key) {
            forms[key].el.classList.toggle('hidden', key !== section);
        });
    }

    C.editor = {
        show: function (section) {
            if (section === 'prices') {
                toggle('');
                return;
            }
            if (dict) {
                ensure(section);
                toggle(section);
                return;
            }
            box.innerHTML = '<p class="text-muted psb-e-loading"><i class="fa fa-spinner fa-spin"></i> ' + esc(t('loading')) + '</p>';
            load().then(function () {
                var wait = box.querySelector('.psb-e-loading');
                if (wait) {
                    box.removeChild(wait);
                }
                var current = api.section();
                if (current !== 'prices') {
                    ensure(current);
                }
                toggle(current);
                api.invalidate();
            }).catch(function (e) {
                var wait = box.querySelector('.psb-e-loading');
                if (wait) {
                    box.removeChild(wait);
                }
                api.topAlert('danger', e.message);
            });
        },
        usesFile: function (section) {
            return !!(forms[section] && forms[section].usesFile && forms[section].usesFile());
        },
        action: function (section) {
            if (!dict || !forms[section]) {
                return {section: section, target: {data: 'field', texts: 'text', links: 'link', attrs: 'attribute', options: 'options', images: 'image', rewards: 'reward', copy: 'copy'}[section]};
            }
            return forms[section].action();
        },
        restore: function (a) {
            load().then(function () {
                var form = ensure(a.section);
                if (form) {
                    form.restore(a);
                    toggle(a.section);
                    api.invalidate();
                }
            });
        }
    };
    api.sync();
}(jQuery));
