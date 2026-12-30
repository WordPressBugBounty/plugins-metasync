/**
 * Settings Transfer (export/import plugin settings between sites).
 *
 * All server responses are rendered with .text() only; imported setting
 * values are untrusted and must never enter the DOM as HTML.
 */
(function ($) {
    'use strict';

    function cfg() {
        return window.metasyncSettingsTransfer || {};
    }

    function selectedGroups($scope) {
        var groups = [];
        ($scope || $('#metasync-st-groups')).find('.metasync-st-group:checked').each(function () {
            groups.push($(this).val());
        });
        return groups;
    }

    function updatePreset(preset) {
        var $groups = $('#metasync-st-groups');
        if (preset === 'all') {
            $groups.find('.metasync-st-group').prop('checked', true);
        } else if (preset === 'recommended') {
            $groups.find('.metasync-st-group').each(function () {
                $(this).prop('checked', $(this).data('default-on') === 1 || $(this).attr('data-default-on') === '1');
            });
        }
        $('#metasync-st-custom').prop('open', preset === 'custom');
        refreshExportButton();
    }

    function refreshSelectionCount() {
        var $all = $('#metasync-st-groups .metasync-st-group');
        var selected = selectedGroups().length;
        $('#metasync-st-selection-count').text(selected + ' of ' + $all.length + ' settings groups selected.');
    }

    function flash($el, ok, message) {
        // Errors render into the live status region right under the action
        // button and PERSIST until the next action: a parse failure that
        // fades away after six seconds reads as "nothing happened". Only
        // success notes auto-fade.
        var $status = $el.children('.metasync-st-status').first();
        var $target = $status.length ? $status : $el;
        var line = stEl('p', message, { margin: '8px 0 0 0' });
        line.style.color = ok ? 'var(--dashboard-success, #10b981)' : '#d63638';
        $target.empty().append(line);
        if (ok) {
            window.setTimeout(function () {
                $(line).fadeOut(400, function () { $(line).remove(); });
            }, 6000);
        }
    }

    function refreshExportButton() {
        var hasGroups = selectedGroups().length > 0;
        $('#metasync-st-generate').prop('disabled', !hasGroups);
        $('#metasync-st-download').toggle(hasGroups && $('#metasync-st-download').attr('href') !== '#');
        refreshSelectionCount();
    }
    $('#metasync-st-preset').on('change', function () {
        updatePreset($(this).val());
    });
    $('#metasync-st-groups').on('change', '.metasync-st-group', function () {
        $('#metasync-st-preset').val('custom');
        $('#metasync-st-custom').prop('open', true);
        $('#metasync-st-download').attr('href', '#').hide();
        refreshExportButton();
    });
    $('#metasync-st-import-file').on('change', function () {
        var file = this.files && this.files.length ? this.files[0].name : 'No file selected';
        $('#metasync-st-file-name').text(file);
        if (this.files && this.files.length) {
            $('#metasync-st-import-token').val('');
        }
    });
    $('#metasync-st-import-token').on('input', function () {
        if ($(this).val()) {
            $('#metasync-st-import-file').val('');
            $('#metasync-st-file-name').text('No file selected');
        }
    });
    updatePreset($('#metasync-st-preset').val() || 'recommended');

    // ------------------------------------------------------------------
    // Export
    // ------------------------------------------------------------------
    $('#metasync-st-generate').on('click', function () {
        var $btn = $(this).prop('disabled', true);
        $.post(cfg().ajaxUrl, {
            action: 'metasync_settings_transfer_export',
            nonce: cfg().nonce,
            groups: selectedGroups()
        }).done(function (res) {
            if (res && res.success) {
                $('#metasync-st-token').val(res.data.token);
                $('#metasync-st-token-wrap').show();
                var url = cfg().fileExportUrl + (cfg().fileExportUrl.indexOf('?') === -1 ? '?' : '&') + $.param(
                    selectedGroups().map(function (g) { return { name: 'groups[]', value: g }; })
                );
                $('#metasync-st-download').attr('href', url).show();
                flash($('#metasync-st-export'), true, 'Token generated (' + res.data.size_kb + ' KB).');
            } else {
                flash($('#metasync-st-export'), false, (res && res.data && res.data.message) || 'Export failed.');
            }
        }).fail(function () {
            flash($('#metasync-st-export'), false, 'Export request failed.');
        }).always(function () {
            $btn.prop('disabled', false);
        });
    });

    $('#metasync-st-copy').on('click', function () {
        var token = $('#metasync-st-token').val();
        if (!token) {
            return;
        }
        $('#metasync-st-token').trigger('select');
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(token).then(function () {
                flash($('#metasync-st-export'), true, 'Token copied to clipboard.');
            });
        } else {
            document.execCommand('copy');
            flash($('#metasync-st-export'), true, 'Token copied.');
        }
    });

    // ------------------------------------------------------------------
    // Import: parse + preview
    // ------------------------------------------------------------------
    var previewInFlight = false;

    function setPreviewLoading(isLoading) {
        var button = document.getElementById('metasync-st-preview');
        var $button = $(button);
        if (!button) {
            return;
        }
        if (isLoading) {
            button.setAttribute('disabled', 'disabled');
        } else {
            button.removeAttribute('disabled');
        }
        $button.toggleClass('metasync-st-loading', isLoading)
            .attr('aria-busy', isLoading ? 'true' : 'false');
        $button.find('.metasync-st-preview-label').text(isLoading ? 'Parsing…' : 'Parse & preview');
    }

    $('#metasync-st-preview').on('click', function () {
        if (previewInFlight) {
            return;
        }
        previewInFlight = true;
        $('#metasync-st-import').children('.metasync-st-status').empty();
        setPreviewLoading(true);
        var fd = new FormData();
        fd.append('action', 'metasync_settings_transfer_preview');
        fd.append('nonce', cfg().nonce);
        var token = $('#metasync-st-import-token').val();
        var fileInput = document.getElementById('metasync-st-import-file');
        if (fileInput && fileInput.files && fileInput.files.length > 0) {
            fd.append('file', fileInput.files[0]);
        } else if (token && token.trim() !== '') {
            fd.append('token', token);
        } else {
            flash($('#metasync-st-import'), false, 'Paste a token or choose a .json file first.');
            previewInFlight = false;
            setPreviewLoading(false);
            return;
        }

        $.ajax({
            url: cfg().ajaxUrl,
            method: 'POST',
            data: fd,
            processData: false,
            contentType: false,
            timeout: 30000
        }).done(function (res) {
            if (res && res.success) {
                renderPreview(res.data);
            } else {
                var msg = (res && res.data && res.data.message) || 'The token could not be parsed.';
                if (res && res.data && res.data.code === 'metasync_st_truncated') {
                    msg += ' The token was changed somewhere between the two sites (clipboard or chat app). Copy it again, or use the .json file instead.';
                }
                flash($('#metasync-st-import'), false, msg);
            }
        }).fail(function (xhr, textStatus) {
            if (textStatus === 'timeout') {
                flash($('#metasync-st-import'), false, 'Preview request timed out. Please try again or upload the .json file instead.');
            } else {
                flash($('#metasync-st-import'), false, 'Preview request failed.');
            }
        }).always(function () {
            previewInFlight = false;
            setPreviewLoading(false);
        });
    });

    function valueLabel(value) {
        if (value === null || value === undefined) {
            return '(not set)';
        }
        if (typeof value === 'boolean') {
            return value ? 'on' : 'off';
        }
        if (Array.isArray(value)) {
            return value.length + ' item(s): ' + value.slice(0, 8).join(', ') + (value.length > 8 ? ', …' : '');
        }
        if (typeof value === 'object') {
            try {
                return JSON.stringify(value);
            } catch (e) {
                return '(object)';
            }
        }
        return String(value) === '' ? '(empty)' : String(value);
    }

    function settingLabel(diff) {
        if (diff.label) {
            return diff.label;
        }
        var key = diff.field === '(value)' ? diff.grouping : diff.field;
        var labels = {
            metasync_sitemap_enabled: 'Enable XML Sitemap',
            metasync_sitemap_auto_update: 'Automatically update XML Sitemap',
            metasync_sitemap_virtual_mode: 'Use virtual XML Sitemap',
            metasync_disable_wp_sitemap: 'Disable WordPress core sitemap',
            seo_priority: 'SEO priority',
            open_external_links: 'Open external links in a new tab',
            hide_dashboard_framework: 'Hide dashboard framework'
        };
        if (labels[key]) {
            return labels[key];
        }
        return String(key).replace(/^metasync_/, '').replace(/[_-]+/g, ' ')
            .replace(/\b\w/g, function (letter) { return letter.toUpperCase(); });
    }

    /**
     * Build a DOM element whose text content is set through textContent
     * (the safe sink for tainted strings: never parsed as HTML). All
     * remote-derived (untrusted) text must land here, never in append
     * arguments built by string concatenation.
     */
    function stEl(tag, text, styles) {
        var el = document.createElement(tag);
        if (text !== undefined && text !== null) {
            el.textContent = String(text);
        }
        if (styles) {
            $(el).css(styles);
        }
        return el;
    }

    function renderPreview(data) {
        var $wrap = $('#metasync-st-preview-wrap').empty().show();
        $('#metasync-st-result-wrap').empty().hide();

        var source = data.source || {};
        var header = stEl('p', null, { 'font-size': '12px' });
        var strong = stEl('strong', 'Exported from ' + (source.site_url || 'an unknown site'));
        header.appendChild(strong);
        header.appendChild(stEl('span', ' on ' + (source.exported_at || 'unknown date') +
            ' - plugin ' + (source.plugin_version || '?') + '. Source metadata is unverified.'));
        $wrap.append(header);

        if (data.newer_version) {
            $wrap.append(stEl('p', 'Heads-up: the export came from plugin version ' + data.newer_version +
                '; settings this version does not know are skipped (' + (data.unknown_keys || 0) + ' key(s)).',
                { color: '#d63638' }));
        }

        var list = stEl('div');
        (data.preview || []).forEach(function (group) {
            if (group.absent) {
                return; // group not in this export: nothing to show
            }
            var label = stEl('label', null, { display: 'block', 'margin-bottom': '6px' });
            var box = document.createElement('input');
            box.type = 'checkbox';
            box.className = 'metasync-st-apply-group';
            box.value = group.id;
            box.checked = !!group.default_on && !group.locked;
            label.appendChild(box);
            label.appendChild(stEl('span', ' ' + group.label + ' - ' +
                group.changed + ' will change, ' + group.new + ' new, ' +
                group.identical + ' identical' +
                (group.dropped ? ', ' + group.dropped + ' unknown skipped' : '')));
            list.appendChild(label);

            if (group.diffs && group.diffs.length > 0) {
                var details = stEl('details', null, { margin: '0 0 6px 18px', 'font-size': '12px' });
                details.appendChild(stEl('summary', 'Show changes'));
                var table = stEl('table', null, { 'border-collapse': 'collapse', width: '100%' });
                group.diffs.slice(0, 100).forEach(function (diff) {
                    var row = document.createElement('tr');
                    [settingLabel(diff), valueLabel(diff.old), '→', valueLabel(diff.new)].forEach(function (cellText, cellIndex) {
                        var cell = stEl('td', cellText, { padding: '2px 8px 2px 0' });
                        cell.className = [
                            'metasync-st-diff-label',
                            'metasync-st-diff-old',
                            'metasync-st-diff-arrow',
                            'metasync-st-diff-new'
                        ][cellIndex];
                        row.appendChild(cell);
                    });
                    table.appendChild(row);
                });
                details.appendChild(table);
                list.appendChild(details);
            }

            if (group.locked) {
                list.appendChild(stEl('p', 'Locked: this site has a whitelabel settings lock. Enter the whitelabel password below to import branding.',
                    { margin: '0 0 10px 18px', color: '#d63638', 'font-size': '12px' }));
            }
        });
        $wrap.append(list);

        if ((data.preview || []).some(function (g) { return g.locked; })) {
            var p = stEl('p', null, { margin: '10px 0' });
            var password = document.createElement('input');
            password.type = 'password';
            password.id = 'metasync-st-wl-password';
            password.placeholder = 'Whitelabel settings password (this site)';
            password.autocomplete = 'off';
            $(password).css('width', '100%');
            p.appendChild(password);
            $wrap.append(p);
        }

        var apply = document.createElement('button');
        apply.type = 'button';
        apply.className = 'button button-primary';
        apply.textContent = 'Apply import';
        $(apply).on('click', applyImport.bind(null, data.preview_id));
        var cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'button';
        cancel.textContent = 'Cancel';
        $(cancel).on('click', function () {
            $wrap.empty().hide();
        });
        $wrap.append(apply);
        $wrap[0].appendChild(document.createTextNode(' '));
        $wrap.append(cancel);
        $wrap.data('previewId', data.preview_id);
    }

    function applyImport(previewId) {
        var groups = [];
        $('#metasync-st-preview-wrap .metasync-st-apply-group:checked').each(function () {
            groups.push($(this).val());
        });
        if (groups.length === 0) {
            flash($('#metasync-st-import'), false, 'Select at least one group to import.');
            return;
        }
        var payload = {
            action: 'metasync_settings_transfer_apply',
            nonce: cfg().nonce,
            preview_id: previewId,
            groups: groups
        };
        var password = $('#metasync-st-wl-password').val();
        if (password !== undefined && password !== '') {
            payload.whitelabel_password = password;
        }

        var $apply = $('#metasync-st-preview-wrap button.button-primary').prop('disabled', true);
        $.post(cfg().ajaxUrl, payload).done(function (res) {
            if (res && res.success) {
                renderResult(res.data);
            } else {
                flash($('#metasync-st-import'), false, (res && res.data && res.data.message) || 'The import failed.');
            }
        }).fail(function () {
            flash($('#metasync-st-import'), false, 'Apply request failed.');
        }).always(function () {
            $apply.prop('disabled', false);
        });
    }

    function renderResult(report) {
        var $wrap = $('#metasync-st-result-wrap').empty().show();
        $('#metasync-st-preview-wrap').empty().hide();

        var list = stEl('ul');
        Object.keys(report.groups || {}).forEach(function (groupId) {
            var g = report.groups[groupId] || {};
            var status = typeof g.status === 'string' ? g.status : 'unknown';
            var text = status.charAt(0).toUpperCase() + status.slice(1) + ': ' + groupId;
            if (g.changed || g.new || g.skipped) {
                text += ' (' + (g.changed || 0) + ' changed, ' + (g.new || 0) + ' new' +
                    (g.skipped ? ', ' + g.skipped + ' skipped' : '') + ')';
            }
            if (g.detail) {
                text += ' - ' + g.detail;
            }
            list.appendChild(stEl('li', text));
        });
        $wrap.append(list);
        $wrap.append(stEl('p', 'Reminder: this site still needs its own connection to Search Atlas - API keys never import.',
            { 'font-size': '12px' }));

        if (report.snapshot_id) {
            $('#metasync-st-undo').prop('disabled', false);
            var undo = document.createElement('button');
            undo.type = 'button';
            undo.className = 'button';
            undo.textContent = 'Undo this import';
            $(undo).on('click', function () {
                undoImport(report.snapshot_id);
            });
            $wrap.append(undo);
        }
    }

    // ------------------------------------------------------------------
    // Undo
    // ------------------------------------------------------------------
    function undoImport(snapshotId) {
        $.post(cfg().ajaxUrl, {
            action: 'metasync_settings_transfer_undo',
            nonce: cfg().nonce,
            snapshot_id: snapshotId || ''
        }).done(function (res) {
            if (res && res.success) {
                $('#metasync-st-result-wrap').empty().hide();
                flash($('#metasync-st-import'), true,
                    'Import undone: ' + res.data.restored + ' option group(s) restored. Reload the page to see the restored settings.');
            } else {
                flash($('#metasync-st-import'), false, (res && res.data && res.data.message) || 'Undo failed.');
            }
        }).fail(function () {
            flash($('#metasync-st-import'), false, 'Undo request failed.');
        });
    }

    $('#metasync-st-undo').on('click', function () {
        undoImport('');
    });
})(jQuery);
