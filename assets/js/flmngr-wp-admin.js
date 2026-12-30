(function($) {
    'use strict';

    if (typeof FlmngrWPConfig === 'undefined') {
        return;
    }

    var cfg = FlmngrWPConfig;
    // Translations come from languages/file-editor-<locale>-<md5>.json via wp_set_script_translations().
    function t(text) {
        if (window.wp && wp.i18n && typeof wp.i18n.__ === 'function') {
            return wp.i18n.__(text, 'file-editor');
        }
        return text;
    }
    var defaultStartPath = cfg.defaultPath || '/';
    var currentPath = defaultStartPath;
    var currentDirReadOnly = false;
    var currentItems = [];
    var currentFilter = 'all';
    var searchQuery = '';

    function isReadOnlyCorePath(p) {
        var s = String(p || '/');
        while (s.length > 1 && s.charAt(s.length - 1) === '/') {
            s = s.slice(0, -1);
        }
        return s === '/wp-admin' || s === '/wp-includes' ||
               s.indexOf('/wp-admin/') === 0 || s.indexOf('/wp-includes/') === 0;
    }

    // Multi-tab editor state (pinned '__files__' tab + arbitrary open files)
    var openEditorTabs = [];
    var activeTabId = '__files__';
    var restoringWorkspace = false;
    var workspaceStorageKey = cfg.prefix + ':workspace:' + String(cfg.rootLabel || '');
    var cmInstance = null;
    var isProgrammaticCmSet = false;
    var editorLineWrap = true;
    var editorLightTheme = cfg.editorTheme !== 'dark';
    var editorSyntaxTheme = cfg.syntaxTheme || 'default';
    var editorFullscreen = false;

    var activeArchivePath = null;
    var activeMediaList = [];
    var activeMediaIdx = -1;
    var currentMediaPath = null;
    var promptResolve = null;
    var promptPolicyResolve = null;
    var promptSelectedPolicy = null;
    var folderSizes = {};
    var searchMatches = [];
    var searchIdx = -1;
    var searchCaseSensitive = false;
    var searchMarks = [];
    var noticeTimer = null;

    function readWorkspaceState() {
        try {
            var state = JSON.parse(window.localStorage.getItem(workspaceStorageKey) || 'null');
            if (!state || typeof state !== 'object') return null;
            var path = typeof state.path === 'string' && state.path.charAt(0) === '/' && state.path.indexOf('..') === -1 ? state.path : defaultStartPath;
            return {
                path: path,
                tabs: Array.isArray(state.tabs) ? state.tabs.filter(function(path) { return typeof path === 'string' && path && path !== '__files__'; }) : [],
                active: typeof state.active === 'string' ? state.active : '__files__'
            };
        } catch (e) {
            return null;
        }
    }

    function saveWorkspaceState() {
        if (restoringWorkspace) return;
        try {
            window.localStorage.setItem(workspaceStorageKey, JSON.stringify({
                path: currentPath,
                tabs: openEditorTabs.map(function(tab) { return tab.path; }),
                active: activeTabId
            }));
        } catch (e) {}
    }

    function showNotice(message, tone) {
        if (!message) return;
        var $box = $('#flmngr-notice');
        $box.removeClass('is-error is-success is-info').addClass('is-' + (tone || 'info'));
        $('#flmngr-notice-text').text(message);
        $box.removeAttr('hidden');
        if (noticeTimer) clearTimeout(noticeTimer);
        noticeTimer = setTimeout(function() { $box.attr('hidden', true); }, 5500);
    }

    function hideNotice() {
        $('#flmngr-notice').attr('hidden', true);
    }

    function extractAjaxError(xhr, res, fallback) {
        if (res && res.data && res.data.message) return res.data.message;
        if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
            return xhr.responseJSON.data.message;
        }
        return fallback || t('Request failed');
    }

    function postDownload(actionName, params) {
        var $form = $('<form>', {
            method: 'POST',
            action: cfg.ajaxUrl,
            style: 'display:none;'
        });
        $form.append($('<input>', { type: 'hidden', name: 'action', value: actionName }));
        $form.append($('<input>', { type: 'hidden', name: 'nonce', value: cfg.nonce }));
        if (params) {
            Object.keys(params).forEach(function(key) {
                $form.append($('<input>', { type: 'hidden', name: key, value: params[key] }));
            });
        }
        $('body').append($form);
        $form.trigger('submit');
        setTimeout(function() { $form.remove(); }, 1000);
    }

    function formatArchiveTimestamp() {
        var d = new Date();
        var pad = function(n) { return n < 10 ? '0' + n : String(n); };
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + '_' +
               pad(d.getHours()) + '-' + pad(d.getMinutes()) + '-' + pad(d.getSeconds());
    }

    function buildDefaultArchiveName(paths, explicitFolderName) {
        if (explicitFolderName) {
            return explicitFolderName + '.zip';
        }
        if (paths && paths.length === 1) {
            var targetPath = paths[0];
            var found = currentItems.filter(function(it) { return it.path === targetPath; })[0];
            if (found && found.type === 'folder') {
                return found.name + '.zip';
            }
        }
        return (cfg.siteSlug || 'wordpress-site') + '-' + formatArchiveTimestamp() + '.zip';
    }

    var CODE_EXTS = ['php','phtml','js','mjs','jsx','ts','tsx','css','scss','html','htm','json','md','txt','sql','xml','svg','htaccess','ini','env','yml','yaml','log','conf'];
    var BINARY_EXTS = ['png','jpg','jpeg','gif','webp','avif','ico','bmp','tiff','tif','psd','mp3','wav','ogg','weba','m4a','aac','flac','opus','wma','mp4','m4v','webm','ogv','mov','mkv','avi','wmv','flv','zip','tar','gz','tgz','bz2','xz','7z','rar','pdf','doc','docx','xls','xlsx','ppt','pptx','woff','woff2','ttf','otf','eot','exe','dll','so','dylib','bin','dat','db','sqlite','sqlite3','phar','wasm','pyc','class','o','a','swf','fla','mo'];
    var IMG_EXTS = ['png','jpg','jpeg','gif','webp','svg','avif','ico','bmp'];
    var AUDIO_EXTS = ['mp3','wav','ogg','weba','m4a','aac','flac'];
    var VIDEO_EXTS = ['mp4','m4v','webm','ogv','mov'];

    function isCodeExt(ext, name) {
        return CODE_EXTS.indexOf(ext) !== -1 || (name && name.charAt(0) === '.');
    }
    function isBinaryItem(ext, isBinaryFlag) {
        if (isBinaryFlag) return true;
        return !!ext && BINARY_EXTS.indexOf(String(ext).toLowerCase()) !== -1;
    }
    function isEditableTextItem(ext, name, isBinaryFlag) {
        return !isBinaryItem(ext, isBinaryFlag);
    }
    function isImgExt(ext) { return IMG_EXTS.indexOf(ext) !== -1; }
    function isAudioExt(ext) { return AUDIO_EXTS.indexOf(ext) !== -1; }
    function isVideoExt(ext) { return VIDEO_EXTS.indexOf(ext) !== -1; }
    function isMediaExt(ext) { return isImgExt(ext) || isAudioExt(ext) || isVideoExt(ext); }

    function formatSize(bytes) {
        if (bytes === 0) return '0 ' + t('B');
        if (!bytes) return '—';
        var units = ['B', 'KB', 'MB', 'GB'].map(t);
        var i = Math.floor(Math.log(bytes) / Math.log(1024));
        return (bytes / Math.pow(1024, i)).toFixed(i === 0 ? 0 : 1) + ' ' + units[i];
    }

    function escapeHtml(str) {
        return String(str).replace(/[&<>"']/g, function(m) {
            return { '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[m];
        });
    }

    function showPromptModal(opts) {
        $('#flmngr-prompt-title').text(opts.title || t('Confirmation'));
        $('#flmngr-prompt-desc').text(opts.desc || '');
        if (opts.input) {
            $('#flmngr-prompt-input').show().val(opts.defaultValue || '');
        } else {
            $('#flmngr-prompt-input').hide().val('');
        }
        $('#flmngr-prompt-cancel').toggle(!opts.hideCancel);
        $('#flmngr-prompt-ok').text(opts.okLabel || t('Apply'));
        $('#flmngr-conflict-actions').prop('hidden', !opts.conflictActions);
        $('#flmngr-prompt-ok').prop('hidden', false).prop('disabled', false);
        promptSelectedPolicy = opts.conflictActions ? 'skip' : null;
        $('#flmngr-conflict-actions input[type="radio"]').prop('checked', false);
        if (opts.conflictActions) $('#flmngr-conflict-actions input[value="skip"]').prop('checked', true);
        $('#flmngr-conflict-help').text(opts.conflictActions ? t('Skip existing files') : '').prop('hidden', !opts.conflictActions);
        $('#flmngr-prompt-modal').removeAttr('hidden');
        if (opts.input) {
            setTimeout(function() { $('#flmngr-prompt-input').trigger('focus').trigger('select'); }, 20);
        }
        promptResolve = opts.onConfirm;
        promptPolicyResolve = opts.onPolicy;
    }

    function closePromptModal() {
        $('#flmngr-prompt-modal').attr('hidden', true);
        $('#flmngr-prompt-cancel').show();
        promptResolve = null;
        promptPolicyResolve = null;
        promptSelectedPolicy = null;
        $('#flmngr-conflict-actions').prop('hidden', true);
        $('#flmngr-prompt-ok').prop('hidden', false).prop('disabled', false);
        $('#flmngr-conflict-help').prop('hidden', true).text('');
    }

    /* ---------------- Sidebar Folder Tree ---------------- */
    var treeNodesByParent = {};
    var expandedTreePaths = { '/': true };
    var treeHasBootstrapped = false;

    function cacheTreeLevel(parentPath, folders) {
        var list = (folders || []).map(function(node) {
            return {
                name: node.name,
                path: node.path,
                protectedSys: !!node.protected,
                readOnly: !!node.readOnly || isReadOnlyCorePath(node.path),
                hasChildren: !!node.hasChildren
            };
        });
        treeNodesByParent[parentPath] = list;
        (folders || []).forEach(function(node) {
            if (!treeHasBootstrapped && parentPath === '/' && (node.path === '/wp-content' || node.name === 'wp-content') && node.children && node.children.length) {
                expandedTreePaths[node.path] = true;
            }
            if (node.children && node.children.length) {
                cacheTreeLevel(node.path, node.children);
            }
        });
    }

    function ensureTreeChildren(path, done) {
        if (Object.prototype.hasOwnProperty.call(treeNodesByParent, path)) {
            if (typeof done === 'function') done();
            return;
        }
        $.post(cfg.ajaxUrl, {
            action: cfg.prefix + '_dir_tree',
            nonce: cfg.nonce,
            path: path,
            depth: 1
        }).done(function(res) {
            if (res.success) {
                cacheTreeLevel(path, res.data.folders || []);
                renderTreeFromCache();
            }
            if (typeof done === 'function') done();
        });
    }

    function syncTreeToPath(path) {
        var target = path || '/';
        expandedTreePaths['/'] = true;
        if (target === '/') {
            renderTreeFromCache();
            return;
        }
        var parts = target.split('/').filter(Boolean);
        var acc = '';
        parts.forEach(function(part) {
            acc += '/' + part;
            expandedTreePaths[acc] = true;
            ensureTreeChildren(acc);
        });
        renderTreeFromCache();
    }

    function loadFolderTree() {
        treeNodesByParent = {};
        $.post(cfg.ajaxUrl, {
            action: cfg.prefix + '_dir_tree',
            nonce: cfg.nonce,
            path: '/',
            depth: 2
        }).done(function(res) {
            if (!res.success) return;
            cacheTreeLevel('/', res.data.folders || []);
            treeHasBootstrapped = true;
            syncTreeToPath(currentPath);
        });
    }

    function renderTreeFromCache() {
        var $tree = $('#flmngr-folder-tree').empty();
        $tree.append(
            '<button type="button" class="flmngr-tree-item flmngr-tree-root ' + (currentPath === '/' ? 'is-active' : '') + '" data-path="/" data-protected="1">' +
            '<span class="dashicons dashicons-admin-home"></span><span class="flmngr-tree-label">' + t('Site root') + '</span></button>'
        );
        renderTreeBranch($tree, '/', 1);
        updateLayoutHeights();
    }

    function renderTreeBranch($container, parentPath, level) {
        var nodes = treeNodesByParent[parentPath] || [];
        nodes.forEach(function(node) {
            var active = currentPath === node.path ? 'is-active' : '';
            var isExpanded = !!expandedTreePaths[node.path];
            var pad = 8 + (level - 1) * 14;
            var toggleHtml = node.hasChildren
                ? '<span class="flmngr-tree-chevron dashicons ' + (isExpanded ? 'dashicons-arrow-down-alt2' : 'dashicons-arrow-right-alt2') + '" data-toggle-path="' + escapeHtml(node.path) + '" title="' + t(isExpanded ? 'Collapse' : 'Expand') + '"></span>'
                : '<span class="flmngr-tree-spacer"></span>';
            var folderIcon = isExpanded || active ? 'dashicons-open-folder' : 'dashicons-category';
            var $btn = $(
                '<button type="button" class="flmngr-tree-item ' + active + '" data-path="' + escapeHtml(node.path) + '" data-name="' + escapeHtml(node.name) + '" data-protected="' + (node.protectedSys ? '1' : '0') + '" data-readonly="' + (node.readOnly ? '1' : '0') + '" data-has-children="' + (node.hasChildren ? '1' : '0') + '" style="padding-left:' + pad + 'px;">' +
                toggleHtml +
                '<span class="dashicons ' + folderIcon + '"></span><span class="flmngr-tree-label">' + escapeHtml(node.name) + '</span></button>'
            );
            $container.append($btn);
            if (isExpanded && treeNodesByParent[node.path] && treeNodesByParent[node.path].length) {
                renderTreeBranch($container, node.path, level + 1);
            }
        });
    }

    var sidebarHeightRaf = null;
    function updateLayoutHeights() {
        if (sidebarHeightRaf) return;
        sidebarHeightRaf = window.requestAnimationFrame(function() {
            sidebarHeightRaf = null;
            var sidebar = document.querySelector('.flmngr-sidebar');
            if (sidebar) {
                if (window.innerWidth <= 960) {
                    sidebar.style.maxHeight = 'none';
                } else {
                    var rect = sidebar.getBoundingClientRect();
                    var topEdge = Math.max(44, rect.top);
                    var available = Math.max(280, window.innerHeight - topEdge - 16);
                    sidebar.style.maxHeight = available + 'px';
                }
            }
            var dialog = document.getElementById('flmngr-code-dialog');
            if (dialog && !dialog.classList.contains('is-fullscreen')) {
                var edRect = dialog.getBoundingClientRect();
                if (edRect.width > 0) {
                    var edAvail = Math.max(460, window.innerHeight - Math.max(44, edRect.top) - 18);
                    dialog.style.height = edAvail + 'px';
                }
            } else if (dialog) {
                dialog.style.height = '';
            }
        });
    }

    function updateReadOnlyState() {
        $('#flmngr-file-input, #flmngr-new-folder, #flmngr-new-file').prop('disabled', currentDirReadOnly);
        $('#flmngr-upload-label').toggleClass('is-disabled', currentDirReadOnly)
            .attr('title', currentDirReadOnly ? t('wp-admin and wp-includes are read-only') : '');
        $('#flmngr-dropzone').toggleClass('is-disabled', currentDirReadOnly)
            .attr('title', currentDirReadOnly ? t('wp-admin and wp-includes are read-only') : t('Drop files here or click to upload to the current folder'));
        $('#flmngr-dropzone .flmngr-dropzone-text').text(currentDirReadOnly ? t('Read only') : t('Drop files here'));
        $('#flmngr-archive-extract-here, #flmngr-archive-extract-sub').prop('disabled', currentDirReadOnly);
        updateSelectionState();
    }

    /* ---------------- Directory Listing & Filters ---------------- */
    function loadDirectory(path) {
        currentPath = path || '/';
        saveWorkspaceState();
        currentDirReadOnly = isReadOnlyCorePath(currentPath);
        hideRowMenu();
        renderBreadcrumbs();
        updateReadOnlyState();
        syncTreeToPath(currentPath);

        $.post(cfg.ajaxUrl, {
            action: cfg.prefix + '_list_dir',
            nonce: cfg.nonce,
            path: currentPath
        }).done(function(res) {
            if (res.success) {
                currentDirReadOnly = !!res.data.readOnly || isReadOnlyCorePath(currentPath);
                currentItems = res.data.items || [];
                renderBreadcrumbs();
                updateReadOnlyState();
                renderFilteredFiles();
                if (res.data.truncated) {
                    showNotice(t('This folder contains more than ') + cfg.scanLimit.toLocaleString('en-US') + t(' items; only part of the list is shown.'), 'info');
                }
                updateLayoutHeights();
            } else {
                showNotice(extractAjaxError(null, res, t('Could not load the directory')), 'error');
            }
        }).fail(function(xhr) {
            showNotice(extractAjaxError(xhr, null, t('Directory loading failed')), 'error');
        });
    }

    function restoreWorkspace(state) {
        if (!state) return;
        restoringWorkspace = true;
        var tabs = state.tabs.slice(0, 50);
        var index = 0;
        function openNext() {
            if (index >= tabs.length) {
                restoringWorkspace = false;
                var active = state.active === '__files__' || !findEditorTab(state.active) ? '__files__' : state.active;
                switchTab(active);
                saveWorkspaceState();
                return;
            }
            var path = tabs[index++];
            openCodeEditor(path, { restore: true, done: openNext });
        }
        loadDirectory(state.path || defaultStartPath);
        openNext();
    }

    function renderBreadcrumbs() {
        var $bc = $('#flmngr-breadcrumbs').empty();
        var $trail = $('<div class="flmngr-bc-trail"></div>');
        var isRoot = currentPath === '/';

        $trail.append(
            '<button type="button" class="flmngr-bc-btn js-nav-dir' + (isRoot ? ' is-current' : '') + '" data-path="/"' + (isRoot ? ' aria-current="page"' : '') + '>' +
            '<span class="dashicons dashicons-admin-home"></span>' +
            '<span>' + t('Site root') + '</span>' +
            '</button>'
        );

        if (!isRoot) {
            var parts = currentPath.split('/').filter(Boolean);
            var acc = '';
            parts.forEach(function(part, idx) {
                acc += '/' + part;
                var isLast = idx === parts.length - 1;
                $trail.append('<span class="flmngr-bc-sep dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>');
                $trail.append(
                    '<button type="button" class="flmngr-bc-btn js-nav-dir' + (isLast ? ' is-current' : '') + '" data-path="' + escapeHtml(acc) + '"' + (isLast ? ' aria-current="page"' : '') + '>' +
                    (isLast ? '<span class="dashicons dashicons-open-folder"></span>' : '') +
                    '<span>' + escapeHtml(part) + '</span>' +
                    '</button>'
                );
            });
        }

        if (currentDirReadOnly) {
            $trail.append(
                '<span class="flmngr-bc-readonly" title="' + t('wp-admin and wp-includes are read-only: viewing, searching, and downloading are allowed') + '">' +
                '<span class="dashicons dashicons-lock"></span>' +
                '<span>' + t('Read only') + '</span>' +
                '</span>'
            );
        }

        $bc.append($trail);

    }

    function getFilteredItems() {
        var q = searchQuery.trim().toLowerCase();
        return currentItems.filter(function(item) {
            if (q && item.name.toLowerCase().indexOf(q) === -1) return false;
            if (currentFilter === 'code') return item.type === 'folder' || isCodeExt(item.ext, item.name);
            if (currentFilter === 'archives') return item.type === 'folder' || item.ext === 'zip';
            if (currentFilter === 'media') return item.type === 'folder' || isMediaExt(item.ext);
            return true;
        });
    }

    function getItemIconClass(item) {
        if (item.type === 'folder') return 'dashicons-category flmngr-ico-folder';
        if (item.ext === 'zip') return 'dashicons-archive flmngr-ico-zip';
        if (isImgExt(item.ext)) return 'dashicons-format-image flmngr-ico-media';
        if (isAudioExt(item.ext)) return 'dashicons-format-audio flmngr-ico-media';
        if (isVideoExt(item.ext)) return 'dashicons-format-video flmngr-ico-media';
        if (isCodeExt(item.ext, item.name)) return 'dashicons-editor-code flmngr-ico-code';
        return 'dashicons-media-default flmngr-ico-file';
    }

    function renderFilteredFiles() {
        var $tbody = $('#flmngr-file-list').empty();
        var items = getFilteredItems();
        $('#flmngr-item-count').text(items.length + (items.length === 1 ? ' ' + t('item') : ' ' + t('items')));

        if (currentPath !== '/') {
            var parent = currentPath.split('/').slice(0, -1).join('/') || '/';
            $tbody.append(
                '<tr class="flmngr-row-up" data-type="up" data-path="' + escapeHtml(parent) + '">' +
                '<td></td>' +
                '<td colspan="4"><button type="button" class="js-nav-dir flmngr-name-link" data-path="' + escapeHtml(parent) + '" title="' + t('Go up one level') + '"><span class="dashicons dashicons-arrow-up-alt2"></span> <span>' + t('Up') + '</span></button></td>' +
                '</tr>'
            );
        }

        if (!items.length) {
            $tbody.append('<tr><td colspan="5" style="text-align:center;padding:24px;color:#646970;">' + t('This folder is empty or no items match your search') + '</td></tr>');
            updateSelectionState();
            return;
        }

        items.forEach(function(item) {
            var iconCls = getItemIconClass(item);
            var safePath = escapeHtml(item.path);
            var safeName = escapeHtml(item.name);
            var isReadOnly = !!item.readOnly || isReadOnlyCorePath(item.path);
            var isProtected = !!item.protected || isReadOnly;
            var isBinary = !!item.isBinary || isBinaryItem(item.ext, false);
            var sizeLabel = t('Folder');
            if (item.type === 'folder') {
                if (folderSizes[item.path]) {
                    sizeLabel = formatSize(folderSizes[item.path].bytes) + ' (' + folderSizes[item.path].files + ' ' + t('files') + ')';
                }
            } else {
                sizeLabel = formatSize(item.size);
            }

            var lockTitle = isReadOnly
                ? t('Read only: items in wp-admin and wp-includes cannot be edited, renamed, or deleted')
                : t('System item: protected from deletion and renaming; code editing is allowed');
            var lockHtml = isProtected
                ? ' <span class="flmngr-protected-icon dashicons dashicons-lock" title="' + escapeHtml(lockTitle) + '" aria-label="' + t(isReadOnly ? 'Read only' : 'System item') + '"></span>'
                : '';

            $tbody.append(
                '<tr class="flmngr-file-row" data-type="' + item.type + '" data-path="' + safePath + '" data-name="' + safeName + '" data-ext="' + escapeHtml(item.ext) + '" data-protected="' + (isProtected ? '1' : '0') + '" data-readonly="' + (isReadOnly ? '1' : '0') + '" data-binary="' + (isBinary ? '1' : '0') + '">' +
                '<th scope="row" class="check-column"><input type="checkbox" class="js-row-check" value="' + safePath + '" /></th>' +
                '<td><div class="flmngr-name-cell"><span class="dashicons ' + iconCls + '"></span><span class="flmngr-item-name">' + safeName + '</span>' + lockHtml + '</div></td>' +
                '<td class="flmngr-num flmngr-size-cell">' + escapeHtml(sizeLabel) + '</td>' +
                '<td class="flmngr-num">' + escapeHtml(item.modifiedAt) + '</td>' +
                '<td class="flmngr-actions-cell" style="text-align:right;"><button type="button" class="flmngr-dots-btn js-open-row-menu" aria-label="' + t('Actions') + '" title="' + t('Actions') + '">&#8942;</button></td>' +
                '</tr>'
            );
        });
        updateSelectionState();
    }

    /* ---------------- 3-Dot & Right-Click Context Menu ---------------- */
    function hideRowMenu() {
        $('#flmngr-row-menu').attr('hidden', true).empty();
    }

    function copyToClipboard(value) {
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(value).then(function() {
                showNotice(t('Copied to clipboard'), 'success');
            }).catch(function() {
                showNotice(t('Could not copy to clipboard'), 'error');
            });
            return;
        }
        var $input = $('<textarea readonly>').val(value).css({ position: 'fixed', opacity: 0 }).appendTo('body');
        $input[0].select();
        var copied = document.execCommand('copy');
        $input.remove();
        showNotice(t(copied ? 'Copied to clipboard' : 'Could not copy to clipboard'), copied ? 'success' : 'error');
    }

    function openContextMenu(meta, anchor) {
        var path = meta.path;
        var name = meta.name || (path === '/' ? t('Site root') : path.split('/').pop());
        var type = meta.type;
        var ext  = String(meta.ext || '');
        var isRoot = path === '/';
        var isReadOnly = !!meta.readOnly || isReadOnlyCorePath(path);
        var isProtected = !!meta.protectedSys || isReadOnly || isRoot;
        var $menu = $('#flmngr-row-menu').empty();

        var items = [];
        if (type === 'folder') {
            items.push({ label: t('Open folder'), icon: 'dashicons-open-folder', action: 'open-folder' });
            if (!isReadOnly) {
                items.push({ label: t('New folder'), icon: 'dashicons-category', action: 'create-item', createType: 'folder', defaultName: 'new-folder' });
                items.push({ label: t('New file'), icon: 'dashicons-media-text', action: 'create-item', createType: 'file', defaultName: 'new-file.txt' });
            }
            items.push({ label: t('Calculate size'), icon: 'dashicons-chart-pie', action: 'folder-size' });
            if (!isRoot) {
                items.push({ label: t('Download ZIP'), icon: 'dashicons-download', action: 'download-folder-zip' });
                if (cfg.features.archiveManager && !isReadOnly && !currentDirReadOnly) {
                    items.push({ label: t('Create ZIP archive'), icon: 'dashicons-archive', action: 'pack-single' });
                }
            }
        } else {
            if (isMediaExt(ext) && cfg.features.mediaPreview) {
                items.push({ label: t('Preview'), icon: 'dashicons-visibility', action: 'preview' });
            }
            if (isEditableTextItem(ext, name, meta.isBinary) && cfg.features.codeEditor) {
                items.push({ label: t(isReadOnly ? 'View file (read only)' : 'Edit file'), icon: 'dashicons-editor-code', action: 'edit-code' });
            }
            if (ext === 'zip' && cfg.features.archiveManager) {
                items.push({ label: t('View archive contents'), icon: 'dashicons-list-view', action: 'inspect-zip' });
                if (!isReadOnly && !currentDirReadOnly) {
                    items.push({ label: t('Extract to folder'), icon: 'dashicons-archive', action: 'extract-sub' });
                    items.push({ label: t('Extract here'), icon: 'dashicons-archive', action: 'extract-here' });
                }
            }
            items.push({ label: t('Download file'), icon: 'dashicons-download', action: 'download' });
        }
        items.push({ label: t('Copy'), icon: 'dashicons-admin-page', action: 'copy-submenu', submenu: true });
        if (!isRoot && !isProtected) {
            items.push({ label: t('Duplicate'), icon: 'dashicons-admin-page', action: 'duplicate' });
        }
        if (!isRoot && !isProtected) {
            items.push({ label: t('Rename'), icon: 'dashicons-edit', action: 'rename' });
            items.push({ label: t('Delete'), icon: 'dashicons-trash', action: 'delete', danger: true });
        }

        items.forEach(function(mi) {
            if (mi.submenu) {
                var relativePath = path === '/' ? '/' : path.replace(/^\/+/, '');
                var encodedPath = relativePath === '/' ? '/' : '/' + relativePath.split('/').map(encodeURIComponent).join('/');
                if (type === 'folder' && encodedPath !== '/') encodedPath += '/';
                var fullUrl = String(cfg.rootUrl || '').replace(/\/$/, '') + encodedPath;
                var relativeUrl = new URL(fullUrl, window.location.href).pathname;
                var $group = $('<div class="flmngr-menu-group"></div>');
                var $toggle = $('<button type="button" class="flmngr-menu-item flmngr-menu-submenu-toggle" aria-haspopup="true" aria-expanded="false"><span class="dashicons dashicons-admin-page"></span><span>' + mi.label + '</span><span class="dashicons dashicons-arrow-right-alt2"></span></button>');
                var $submenu = $('<div class="flmngr-menu-submenu" hidden></div>');
                [
                    { label: t('Name'), value: name },
                    { label: t('Relative link'), value: relativeUrl },
                    { label: t('Absolute URL'), value: fullUrl }
                ].forEach(function(copyItem) {
                    $submenu.append($('<button type="button" class="flmngr-menu-item flmngr-menu-copy-item"></button>').text(copyItem.label).attr('data-copy-value', copyItem.value));
                });
                $toggle.on('click', function(e) {
                    e.stopPropagation();
                    var expanded = !$submenu.prop('hidden');
                    $submenu.prop('hidden', expanded);
                    $toggle.attr('aria-expanded', expanded ? 'false' : 'true');
                });
                $group.append($toggle, $submenu);
                $menu.append($group);
            } else {
                var $el = $(
                    '<button type="button" class="flmngr-menu-item' + (mi.danger ? ' is-danger' : '') + '" data-action="' + mi.action + '" data-type="' + escapeHtml(type) + '" data-path="' + escapeHtml(path) + '" data-name="' + escapeHtml(name) + '" data-ext="' + escapeHtml(ext) + '">' +
                    '<span class="dashicons ' + mi.icon + '"></span><span>' + mi.label + '</span></button>'
                );
                if (mi.createType) {
                    $el.attr({ 'data-type': mi.createType, 'data-name': mi.defaultName });
                }
                $menu.append($el);
            }
        });

        $menu.removeAttr('hidden');
        var menuWidth = $menu.outerWidth();
        var menuHeight = $menu.outerHeight();
        var top, left;
        if (anchor && typeof anchor.clientX === 'number') {
            top = Math.min(window.innerHeight - menuHeight - 12, Math.max(12, anchor.clientY));
            left = Math.min(window.innerWidth - menuWidth - 12, Math.max(12, anchor.clientX));
        } else {
            top = Math.min(window.innerHeight - menuHeight - 12, anchor.bottom + 4);
            left = Math.max(12, anchor.right - menuWidth);
        }
        $menu.css({ top: top + 'px', left: left + 'px' });
        $menu.find('.flmngr-menu-submenu').each(function() {
            var $submenu = $(this);
            var $group = $submenu.parent();
            $submenu.prop('hidden', false).css('visibility', 'hidden');
            var submenuWidth = $submenu.outerWidth();
            var submenuHeight = $submenu.outerHeight();
            $submenu.prop('hidden', true).css('visibility', '');
            if (left + menuWidth + submenuWidth > window.innerWidth) {
                $group.addClass('flmngr-submenu-left');
            }
            if (top + $group.position().top + submenuHeight > window.innerHeight) {
                $group.addClass('flmngr-submenu-bottom');
            }
        });
    }

    function openRowMenu($btn, $row) {
        openContextMenu({
            path: $row.data('path'),
            name: $row.data('name'),
            type: $row.data('type'),
            ext: $row.data('ext'),
            protectedSys: String($row.attr('data-protected')) === '1',
            readOnly: String($row.attr('data-readonly')) === '1',
            isBinary: String($row.attr('data-binary')) === '1'
        }, $btn[0].getBoundingClientRect());
    }

    function openItemByDefault($row) {
        var type = $row.data('type');
        var path = $row.data('path');
        var name = $row.data('name');
        var ext  = String($row.data('ext') || '');
        var isBinary = String($row.attr('data-binary')) === '1';

        if (type === 'up' || type === 'folder') {
            loadDirectory(path);
            return;
        }
        if (isMediaExt(ext) && cfg.features.mediaPreview) {
            openMediaPreview(path, name, ext);
            return;
        }
        if (ext === 'zip' && cfg.features.archiveManager) {
            openArchiveInspector(path, name);
            return;
        }
        if (isEditableTextItem(ext, name, isBinary) && cfg.features.codeEditor) {
            openCodeEditor(path);
            return;
        }
        triggerSingleDownload(path);
    }

    function triggerSingleDownload(path) {
        postDownload(cfg.prefix + '_download_file', { path: path });
    }

    function getSelectedPaths() {
        return $('.js-row-check:checked').map(function() { return $(this).val(); }).get();
    }

    function updateSelectionState() {
        var count = getSelectedPaths().length;
        $('#flmngr-download-zip, #flmngr-delete-selected').prop('disabled', count === 0);
        $('#flmngr-pack-zip').prop('disabled', count === 0 || currentDirReadOnly);
    }

    function showConflictPrompt(title, description, onPolicy) {
        showPromptModal({
            title: title,
            desc: description,
            input: false,
            conflictActions: true,
            onPolicy: onPolicy
        });
    }

    function doAjaxUpload(fileList, policy) {
        policy = policy || 'prompt';
        var fd = new FormData();
        fd.append('action', cfg.prefix + '_upload_files');
        fd.append('nonce', cfg.nonce);
        fd.append('path', currentPath);
        fd.append('policy', policy);
        for (var i = 0; i < fileList.length; i++) {
            fd.append('files[]', fileList[i]);
            fd.append('file_mtimes[' + i + ']', fileList[i].lastModified || 0);
        }
        $.ajax({
            url: cfg.ajaxUrl,
            type: 'POST',
            data: fd,
            processData: false,
            contentType: false
        }).done(function(res) {
            if (!res.success) {
                showNotice(extractAjaxError(null, res, t('File upload failed')), 'error');
                return;
            }
            var data = res.data || {};
            if (data.conflicts && data.conflicts.length && policy === 'prompt') {
                showConflictPrompt(t('Files already exist'), t('Files already exist in ') + currentPath + ': ' + data.conflicts.join(', '), function(nextPolicy) {
                    doAjaxUpload(fileList, nextPolicy);
                });
                return;
            } else if (data.errors && data.errors.length) {
                showNotice(data.errors.join(' · '), 'error');
            } else if (data.uploaded && data.uploaded.length) {
                showNotice(t('Files uploaded: ') + data.uploaded.length + ((data.skipped || 0) ? '; ' + t('Files skipped: ') + data.skipped : ''), 'success');
            } else if (data.skipped) {
                showNotice(t('Files skipped: ') + data.skipped, 'info');
            }
            loadDirectory(currentPath);
            loadFolderTree();
        }).fail(function(xhr) {
            showNotice(extractAjaxError(xhr, null, t('File upload failed')), 'error');
        });
    }

    function uploadFileList(fileList) {
        if (!fileList || !fileList.length) return;
        fileList = Array.prototype.slice.call(fileList);
        if (currentDirReadOnly) {
            showNotice(t('wp-admin and wp-includes are read-only: file uploads are not allowed.'), 'error');
            return;
        }
        var existingNames = {};
        currentItems.forEach(function(it) { existingNames[it.name] = true; });
        var conflicts = [];
        for (var i = 0; i < fileList.length; i++) {
            if (existingNames[fileList[i].name]) {
                conflicts.push(fileList[i].name);
            }
        }
        if (conflicts.length > 0) {
            showConflictPrompt(t('Files already exist'), t('Files already exist in ') + currentPath + ': ' + conflicts.slice(0, 8).join(', ') + (conflicts.length > 8 ? ' ...' : ''), function(policy) {
                doAjaxUpload(fileList, policy);
            });
            return;
        }
        doAjaxUpload(fileList, 'prompt');
    }

    /* ---------------- Embedded Multi-Tab CodeMirror Editor ---------------- */
    function findEditorTab(tabId) {
        for (var i = 0; i < openEditorTabs.length; i++) {
            if (openEditorTabs[i].path === tabId) return openEditorTabs[i];
        }
        return null;
    }

    function syncActiveEditorTabToMemory() {
        if (activeTabId === '__files__') return;
        var tab = findEditorTab(activeTabId);
        if (!tab || !cmInstance || !cmInstance.codemirror) return;
        var cm = cmInstance.codemirror;
        tab.content = cm.getValue();
        tab.isDirty = tab.content !== tab.savedContent;
        tab.history = cm.getHistory();
        tab.cursor = cm.getCursor();
        tab.scrollInfo = cm.getScrollInfo();
    }

    function updateSaveButton(tab) {
        if (!tab) return;
        $('#flmngr-editor-save').toggleClass('button-primary', !!tab.isDirty)
            .prop('disabled', !tab.writable || !!tab.readOnly || !!tab.saving);
    }

    function renderTabsBar() {
        var $bar = $('#flmngr-tabs-bar').empty();
        var filesActive = activeTabId === '__files__';
        $bar.append(
            '<button type="button" class="flmngr-tab-btn ' + (filesActive ? 'is-active' : '') + '" data-tab-id="__files__" role="tab" aria-selected="' + (filesActive ? 'true' : 'false') + '">' +
            '<span class="dashicons dashicons-portfolio"></span>' +
            '<span>' + t('File List') + '</span>' +
            '</button>'
        );

        openEditorTabs.forEach(function(tab) {
            var isAct = activeTabId === tab.path;
            var iconCls = getItemIconClass({ type: 'file', name: tab.name, ext: tab.ext });
            $bar.append(
                '<div class="flmngr-tab-wrap ' + (isAct ? 'is-active' : '') + '">' +
                '<button type="button" class="flmngr-tab-btn ' + (isAct ? 'is-active' : '') + '" data-tab-id="' + escapeHtml(tab.path) + '" title="' + escapeHtml(tab.path) + '" role="tab" aria-selected="' + (isAct ? 'true' : 'false') + '">' +
                '<span class="dashicons ' + iconCls + '"></span>' +
                '<span class="flmngr-tab-title">' + escapeHtml(tab.name) + '</span>' +
                (tab.isDirty ? '<span class="flmngr-tab-dirty" title="' + t('Unsaved changes') + '">&#9679;</span>' : '') +
                '</button>' +
                '<button type="button" class="flmngr-tab-close" data-close-tab="' + escapeHtml(tab.path) + '" title="' + t('Close tab') + '" aria-label="' + t('Close tab') + '">&times;</button>' +
                '</div>'
            );
        });
    }

    function applyEditorFullscreen(enabled) {
        editorFullscreen = !!enabled;
        var $dialog = $('#flmngr-code-dialog');
        var $btn = $('#flmngr-editor-fullscreen');
        $dialog.toggleClass('is-fullscreen', editorFullscreen);
        if ($btn.length) {
            $btn.toggleClass('is-active', editorFullscreen);
            $btn.find('.dashicons')
                .toggleClass('dashicons-fullscreen-alt', !editorFullscreen)
                .toggleClass('dashicons-fullscreen-exit-alt', editorFullscreen);
            $btn.find('span:last').text(t(editorFullscreen ? 'Exit full screen' : 'Full screen'));
        }
        updateLayoutHeights();
        if (cmInstance && cmInstance.codemirror) {
            setTimeout(function() { cmInstance.codemirror.refresh(); }, 40);
        }
    }

    function clearSearchMarks() {
        searchMarks.forEach(function(m) {
            if (m && typeof m.clear === 'function') m.clear();
        });
        searchMarks = [];
    }

    function applySearchMarks() {
        clearSearchMarks();
        if (!cmInstance || !cmInstance.codemirror || !searchMatches.length) return;
        var cm = cmInstance.codemirror;
        cm.operation(function() {
            searchMatches.forEach(function(m, i) {
                var from = cm.posFromIndex(m.start);
                var to = cm.posFromIndex(m.end);
                var cls = i === searchIdx ? 'flmngr-cm-match flmngr-cm-match-active' : 'flmngr-cm-match';
                searchMarks.push(cm.markText(from, to, { className: cls }));
            });
        });
    }

    function updateSearchCounter() {
        var total = searchMatches.length;
        var cur = total > 0 && searchIdx >= 0 ? (searchIdx + 1) : 0;
        $('#flmngr-find-count').text(cur + ' / ' + total);
    }

    function focusSearchMatch(idx) {
        if (!searchMatches.length) {
            searchIdx = -1;
            updateSearchCounter();
            return;
        }
        searchIdx = ((idx % searchMatches.length) + searchMatches.length) % searchMatches.length;
        applySearchMarks();
        updateSearchCounter();

        var match = searchMatches[searchIdx];
        if (cmInstance && cmInstance.codemirror) {
            var cm = cmInstance.codemirror;
            var from = cm.posFromIndex(match.start);
            var to = cm.posFromIndex(match.end);
            cm.setSelection(from, to, { scroll: false });
            cm.scrollIntoView({ from: from, to: to }, 90);
        } else {
            var ta = document.getElementById('flmngr-code-textarea');
            if (ta) {
                ta.focus();
                ta.setSelectionRange(match.start, match.end);
            }
        }
    }

    function recomputeSearch(jumpToMatch) {
        var query = String($('#flmngr-find-input').val() || '');
        searchMatches = [];
        clearSearchMarks();

        if (!query) {
            searchIdx = -1;
            updateSearchCounter();
            return;
        }

        var text = cmInstance && cmInstance.codemirror
            ? cmInstance.codemirror.getValue()
            : String($('#flmngr-code-textarea').val() || '');

        var hay = searchCaseSensitive ? text : text.toLowerCase();
        var needle = searchCaseSensitive ? query : query.toLowerCase();
        var pos = 0;

        while (pos <= hay.length) {
            var foundAt = hay.indexOf(needle, pos);
            if (foundAt === -1) break;
            searchMatches.push({ start: foundAt, end: foundAt + needle.length });
            pos = foundAt + Math.max(1, needle.length);
        }

        if (!searchMatches.length) {
            searchIdx = -1;
            updateSearchCounter();
            return;
        }

        if (jumpToMatch || searchIdx < 0 || searchIdx >= searchMatches.length) {
            searchIdx = 0;
        }

        if (jumpToMatch) {
            focusSearchMatch(searchIdx);
        } else {
            applySearchMarks();
            updateSearchCounter();
        }
    }

    function toggleSearchPanel(forceOpen) {
        var $panel = $('#flmngr-search-panel');
        var shouldOpen = typeof forceOpen === 'boolean' ? forceOpen : $panel.is('[hidden]');
        if (shouldOpen) {
            $panel.removeAttr('hidden');
            $('#flmngr-editor-find').addClass('is-active');
            if (cmInstance && cmInstance.codemirror) {
                var sel = cmInstance.codemirror.getSelection();
                if (sel && sel.indexOf('\n') === -1 && !$('#flmngr-find-input').val()) {
                    $('#flmngr-find-input').val(sel);
                }
            }
            setTimeout(function() {
                $('#flmngr-find-input').trigger('focus').trigger('select');
                recomputeSearch(true);
            }, 20);
        } else {
            $panel.attr('hidden', true);
            $('#flmngr-editor-find').removeClass('is-active');
            clearSearchMarks();
            if (cmInstance && cmInstance.codemirror) {
                cmInstance.codemirror.focus();
            }
        }
    }

    function replaceCurrentMatch() {
        var activeTab = activeTabId !== '__files__' ? findEditorTab(activeTabId) : null;
        if (activeTab && (!activeTab.writable || activeTab.readOnly)) {
            return;
        }
        if (!searchMatches.length || searchIdx < 0) {
            recomputeSearch(true);
            return;
        }
        var match = searchMatches[searchIdx];
        var replacement = String($('#flmngr-replace-input').val() || '');
        if (cmInstance && cmInstance.codemirror) {
            var cm = cmInstance.codemirror;
            var from = cm.posFromIndex(match.start);
            var to = cm.posFromIndex(match.end);
            cm.replaceRange(replacement, from, to);
        } else {
            var ta = document.getElementById('flmngr-code-textarea');
            if (ta) {
                var val = ta.value;
                ta.value = val.slice(0, match.start) + replacement + val.slice(match.end);
            }
        }
        var nextIdx = searchIdx;
        recomputeSearch(false);
        if (searchMatches.length) {
            focusSearchMatch(nextIdx % searchMatches.length);
        }
    }

    function replaceAllMatches() {
        var activeTab = activeTabId !== '__files__' ? findEditorTab(activeTabId) : null;
        if (activeTab && (!activeTab.writable || activeTab.readOnly)) {
            return;
        }
        var query = String($('#flmngr-find-input').val() || '');
        if (!query || !searchMatches.length) return;
        var replacement = String($('#flmngr-replace-input').val() || '');
        var count = searchMatches.length;

        if (cmInstance && cmInstance.codemirror) {
            var cm = cmInstance.codemirror;
            cm.operation(function() {
                for (var i = searchMatches.length - 1; i >= 0; i--) {
                    var m = searchMatches[i];
                    cm.replaceRange(replacement, cm.posFromIndex(m.start), cm.posFromIndex(m.end));
                }
            });
        } else {
            var ta = document.getElementById('flmngr-code-textarea');
            if (ta) {
                var out = ta.value;
                for (var j = searchMatches.length - 1; j >= 0; j--) {
                    var m2 = searchMatches[j];
                    out = out.slice(0, m2.start) + replacement + out.slice(m2.end);
                }
                ta.value = out;
            }
        }

        $('#flmngr-editor-status').text(t('Matches replaced: ') + count);
        recomputeSearch(false);
    }

    function ensureCodeMirrorReady() {
        if (cmInstance && cmInstance.codemirror) {
            return;
        }
        var textarea = document.getElementById('flmngr-code-textarea');
        if (!textarea || !window.wp || !wp.codeEditor) {
            return;
        }
        var settings = $.extend(true, {}, cfg.codeMirror || {}, {
            codemirror: {
                mode: 'text/plain',
                lineNumbers: true,
                lineWrapping: editorLineWrap,
                indentUnit: 4,
                extraKeys: {
                    'F11': function() { toggleFullscreen(); },
                    'Esc': function() {
                        if (!$('#flmngr-search-panel').is('[hidden]') && document.activeElement && $(document.activeElement).closest('#flmngr-search-panel').length) {
                            toggleSearchPanel(false);
                        } else if (activeTabId !== '__files__') {
                            closeEditorTab(activeTabId, false);
                        }
                    },
                    'Ctrl-F': function() { toggleSearchPanel(true); },
                    'Cmd-F': function() { toggleSearchPanel(true); },
                    'Ctrl-H': function() { toggleSearchPanel(true); },
                    'Cmd-H': function() { toggleSearchPanel(true); },
                    'Ctrl-S': function() { saveActiveCodeFile(); },
                    'Cmd-S': function() { saveActiveCodeFile(); }
                }
            }
        });
        cmInstance = wp.codeEditor.initialize(textarea, settings);
        var CM = cmInstance.codemirror.constructor;
        if (CM && CM.defineMode && (!CM.modes || !CM.modes.twig)) {
            CM.defineMode('twig', function(config) {
                var htmlMode = CM.getMode(config, CM.modes && CM.modes.htmlmixed ? 'htmlmixed' : 'text/html');
                var keywords = /^(?:and|as|autoescape|block|break|continue|defined|else|elseif|endautoescape|endblock|endfor|endif|endmacro|endset|extends|false|filter|for|from|if|import|in|include|is|macro|not|null|or|raw|same\s+as|set|spaceless|true|use|verbatim|with)$/;
                return {
                    startState: function() {
                        return { html: CM.startState(htmlMode), twig: false, twigComment: false, quote: null, escaped: false };
                    },
                    copyState: function(state) {
                        return { html: CM.copyState(htmlMode, state.html), twig: state.twig, twigComment: state.twigComment, quote: state.quote, escaped: state.escaped };
                    },
                    token: function(stream, state) {
                        if (state.twigComment) {
                            if (stream.match(/^-?#}/)) state.twigComment = false;
                            else stream.next();
                            return 'comment';
                        }
                        if (state.twig) {
                            if (state.quote) {
                                while (!stream.eol()) {
                                    var ch = stream.next();
                                    if (ch === state.quote && !state.escaped) { state.quote = null; break; }
                                    state.escaped = ch === '\\' && !state.escaped;
                                    if (ch !== '\\') state.escaped = false;
                                }
                                return 'string';
                            }
                            if (stream.match(/^-?}}|^-?%}/)) {
                                state.twig = false;
                                return 'twig-bracket';
                            }
                            if (stream.eatSpace()) return null;
                            var ch = stream.peek();
                            if (ch === '"' || ch === "'") { state.quote = stream.next(); return 'string'; }
                            if (stream.match(/^\d+(?:\.\d+)?/)) return 'number';
                            if (stream.match(/^[a-zA-Z_][\w-]*/)) {
                                var word = stream.current();
                                if (keywords.test(word)) return 'keyword';
                                if (/^(?:loop|self|_context|_charset)$/.test(word)) return 'variable-2';
                                return 'variable';
                            }
                            if (stream.match(/^(?:===|!==|==|!=|<=|>=|\.\.|\?\?|\?:|=>|\+|-|\*|\/|~|=|<|>|\||\?|:|\.|,|\[|\]|\(|\))/)) return 'operator';
                            stream.next();
                            return null;
                        }
                        if (stream.match(/^\{#-?/)) { state.twigComment = true; return 'comment'; }
                        if (stream.match(/^(?:\{\{\-?|\{%\-?)/)) {
                            state.twig = true;
                            return 'twig-bracket';
                        }
                        var source = stream.string;
                        var nextTwig = /\{[{%#]-?/.exec(source.slice(stream.pos));
                        if (nextTwig) stream.string = source.slice(0, stream.pos + nextTwig.index);
                        var style = htmlMode.token(stream, state.html);
                        stream.string = source;
                        return style;
                    }
                };
            });
        }
        if (CM && CM.defineMIME && CM.modes && CM.modes.twig) CM.defineMIME('text/x-twig', 'twig');
        cmInstance.codemirror.on('change', function() {
            if (isProgrammaticCmSet || activeTabId === '__files__') return;
            var tab = findEditorTab(activeTabId);
            if (tab) {
                tab.content = cmInstance.codemirror.getValue();
                var nowDirty = tab.content !== tab.savedContent;
                if (tab.isDirty !== nowDirty) {
                    tab.isDirty = nowDirty;
                    renderTabsBar();
                }
                updateSaveButton(tab);
                $('#flmngr-editor-status').text(nowDirty ? t('Modified') : '');
            }
            if (!$('#flmngr-search-panel').is('[hidden]')) {
                recomputeSearch(false);
            }
        });
    }

    function switchTab(tabId) {
        if (activeTabId !== tabId) {
            syncActiveEditorTabToMemory();
        }
        activeTabId = tabId;
        saveWorkspaceState();

        if (tabId === '__files__') {
            if (editorFullscreen) {
                applyEditorFullscreen(false);
                if (document.fullscreenElement) {
                    document.exitFullscreen().catch(function() {});
                }
            }
            $('#flmngr-tab-editor').attr('hidden', true).removeClass('is-active');
            $('#flmngr-tab-files').removeAttr('hidden').addClass('is-active');
            renderTabsBar();
            updateLayoutHeights();
            return;
        }

        var tab = findEditorTab(tabId);
        if (!tab) {
            switchTab('__files__');
            return;
        }

        var isReadOnlyTab = !tab.writable || !!tab.readOnly;
        $('#flmngr-tab-files').attr('hidden', true).removeClass('is-active');
        $('#flmngr-tab-editor').removeAttr('hidden').addClass('is-active');
        $('#flmngr-code-dialog')
            .removeClass('flmngr-syntax-default flmngr-syntax-one-dark flmngr-syntax-dracula flmngr-syntax-monokai flmngr-syntax-nord flmngr-syntax-solarized-light')
            .addClass('flmngr-syntax-' + editorSyntaxTheme)
            .toggleClass('is-light', editorLightTheme);
        $('#flmngr-editor-filename').text(tab.path);
        $('#flmngr-editor-protected')
            .prop('hidden', !(tab.protectedSys || tab.readOnly))
            .attr(
                'title',
                tab.readOnly
                    ? t('File in wp-admin / wp-includes is read-only: editing and saving are disabled')
                    : t('System file protected from deletion and renaming; editing is protected by a .bak.php backup and automatic rollback')
            );
        $('#flmngr-editor-save').prop('hidden', isReadOnlyTab);
        updateSaveButton(tab);
        $('#flmngr-replace-input, #flmngr-replace-one, #flmngr-replace-all').prop('hidden', isReadOnlyTab);
        $('#flmngr-editor-status').text(isReadOnlyTab ? t('Read only') : (tab.isDirty ? t('Modified') : ''));
        $('#flmngr-editor-changes').prop('hidden', isReadOnlyTab);
        renderLastEdit(tab);
        renderLockWarning(tab);
        renderFavoriteButton();

        renderTabsBar();
        ensureCodeMirrorReady();

        if (cmInstance && cmInstance.codemirror) {
            var cm = cmInstance.codemirror;
            isProgrammaticCmSet = true;
            cm.setOption('mode', tab.mime);
            applyLinting(tab);
            cm.setOption('readOnly', isReadOnlyTab);
            cm.setValue(tab.content);
            cm.setHistory(tab.history || { done: [], undone: [] });
            if (tab.cursor) {
                cm.setCursor(tab.cursor);
            }
            if (tab.scrollInfo) {
                cm.scrollTo(tab.scrollInfo.left, tab.scrollInfo.top);
            }
            isProgrammaticCmSet = false;
            setTimeout(function() {
                updateLayoutHeights();
                cm.refresh();
                cm.focus();
                if (!$('#flmngr-search-panel').is('[hidden]')) {
                    recomputeSearch(false);
                }
            }, 30);
        } else {
            $('#flmngr-code-textarea').val(tab.content);
        }
    }

    function closeEditorTab(path, force) {
        var idx = -1;
        for (var i = 0; i < openEditorTabs.length; i++) {
            if (openEditorTabs[i].path === path) {
                idx = i;
                break;
            }
        }
        if (idx === -1) return;

        syncActiveEditorTabToMemory();
        var tab = openEditorTabs[idx];
        if (!force && tab.isDirty) {
            showPromptModal({
                title: t('Unsaved changes'),
                desc: t('The file "') + tab.name + t('" has been modified. Close the tab without saving?'),
                input: false,
                okLabel: t('Close'),
                onConfirm: function() {
                    closeEditorTab(path, true);
                }
            });
            return;
        }

        openEditorTabs.splice(idx, 1);
        releaseFileLock(path);
        if (activeTabId === path) {
            if (openEditorTabs.length > 0) {
                var nextTab = openEditorTabs[Math.min(idx, openEditorTabs.length - 1)];
                switchTab(nextTab.path);
            } else {
                switchTab('__files__');
            }
        } else {
            renderTabsBar();
            saveWorkspaceState();
        }
    }

    function openCodeEditor(path, options) {
        options = options || {};
        var existing = findEditorTab(path);
        if (existing) {
            if (!options.restore) addRecentFile(existing.path);
            if (!options.restore) switchTab(existing.path);
            if (options.done) options.done(true);
            return;
        }

        $.post(cfg.ajaxUrl, {
            action: cfg.prefix + '_editor_read',
            nonce: cfg.nonce,
            path: path
        }).done(function(res) {
            if (!res.success) {
                if (!options.restore) showNotice(extractAjaxError(null, res, t('Could not open the file')), 'error');
                if (options.done) options.done(false);
                return;
            }
            var data = res.data;
            var newTab = {
                path: data.path,
                name: data.name,
                ext: data.ext,
                mime: data.mime,
                writable: !!data.writable && !data.readonly && !isReadOnlyCorePath(data.path),
                readOnly: !!data.readonly || isReadOnlyCorePath(data.path),
                protectedSys: !!data.protected,
                content: data.content,
                savedContent: data.content,
                baseHash: data.hash || '',
                lastEdit: data.last_edit || null,
                lock: data.lock || null,
                isDirty: false,
                cursor: { line: 0, ch: 0 },
                scrollInfo: { left: 0, top: 0 }
            };
            openEditorTabs.push(newTab);
            if (!options.restore) addRecentFile(newTab.path);
            // Take the edit lock and learn about other editors without waiting for the next beat.
            if (window.wp && wp.heartbeat && wp.heartbeat.connectNow) wp.heartbeat.connectNow();
            if (!options.restore) switchTab(newTab.path);
            else saveWorkspaceState();
            if (options.done) options.done(true);
        }).fail(function(xhr) {
            if (!options.restore) showNotice(extractAjaxError(xhr, null, t('Could not read the file')), 'error');
            if (options.done) options.done(false);
        });
    }

    // ---------- 1.38: recently changed, favorites/recent, quick open, linting, edit locks ----------

    function parentDir(path) {
        var p = String(path || '/').replace(/\/+$/, '');
        var idx = p.lastIndexOf('/');
        return idx > 0 ? p.slice(0, idx) : '/';
    }

    function extOfPath(path) {
        var name = String(path || '').split('/').pop();
        var dot = name.lastIndexOf('.');
        return dot > 0 ? name.slice(dot + 1).toLowerCase() : '';
    }

    var sideListsKey = 'flmngr-lists-' + (cfg.siteSlug || 'site') + '-' + (cfg.currentUser || '');

    function loadSideLists() {
        try {
            var data = JSON.parse(window.localStorage.getItem(sideListsKey) || '{}');
            return {
                recent: Array.isArray(data.recent) ? data.recent.filter(function(p) { return typeof p === 'string'; }) : [],
                fav: Array.isArray(data.fav) ? data.fav.filter(function(p) { return typeof p === 'string'; }) : []
            };
        } catch (e) {
            return { recent: [], fav: [] };
        }
    }

    function saveSideLists(lists) {
        try {
            window.localStorage.setItem(sideListsKey, JSON.stringify(lists));
        } catch (e) {}
    }

    function addRecentFile(path) {
        var lists = loadSideLists();
        lists.recent = [path].concat(lists.recent.filter(function(p) { return p !== path; })).slice(0, 15);
        saveSideLists(lists);
        renderSideLists();
    }

    function isFavorite(path) {
        return loadSideLists().fav.indexOf(path) !== -1;
    }

    function toggleFavorite(path) {
        var lists = loadSideLists();
        if (lists.fav.indexOf(path) !== -1) {
            lists.fav = lists.fav.filter(function(p) { return p !== path; });
        } else {
            lists.fav = lists.fav.concat([path]).slice(-50);
        }
        saveSideLists(lists);
        renderSideLists();
        renderFavoriteButton();
    }

    function renderFavoriteButton() {
        var on = activeTabId !== '__files__' && isFavorite(activeTabId);
        $('#flmngr-editor-fav')
            .attr('aria-pressed', on ? 'true' : 'false')
            .attr('title', on ? t('Remove from favorites') : t('Add to favorites'))
            .find('.dashicons').toggleClass('dashicons-star-filled', on).toggleClass('dashicons-star-empty', !on);
    }

    function renderSideLists() {
        var lists = loadSideLists();
        function fill($box, paths, removable) {
            $box.empty();
            if (!paths.length) {
                $('<div class="flmngr-side-empty"></div>').text(removable ? t('Star a file in the editor to add it here.') : t('Opened files appear here.')).appendTo($box);
                return;
            }
            paths.forEach(function(p) {
                var $row = $('<div class="flmngr-side-item"></div>');
                $('<button type="button" class="flmngr-side-open"></button>')
                    .attr('data-path', p).attr('title', p)
                    .append($('<span class="flmngr-side-name"></span>').text(p.split('/').pop()))
                    .append($('<span class="flmngr-side-dir"></span>').text(parentDir(p)))
                    .appendTo($row);
                if (removable) {
                    $('<button type="button" class="flmngr-icon-only flmngr-side-remove"></button>')
                        .attr('data-path', p).attr('title', t('Remove from favorites')).attr('aria-label', t('Remove from favorites'))
                        .append('<span class="dashicons dashicons-no-alt"></span>')
                        .appendTo($row);
                }
                $box.append($row);
            });
        }
        fill($('#flmngr-fav-list'), lists.fav, true);
        fill($('#flmngr-recent-list'), lists.recent, false);
    }

    // Opens a path from a list: text files in the editor, anything else in its folder.
    function openPathSmart(path) {
        var ext = extOfPath(path);
        if (isEditableTextItem(ext, path.split('/').pop(), false)) {
            openCodeEditor(path);
        } else {
            switchTab('__files__');
            loadDirectory(parentDir(path));
        }
    }

    // --- Recently changed files ---

    function openRecentModal() {
        $('#flmngr-recent-path').text(currentPath);
        $('#flmngr-recent-modal').removeAttr('hidden');
        runRecentSearch();
    }

    function closeRecentModal() {
        $('#flmngr-recent-modal').attr('hidden', true);
    }

    function runRecentSearch() {
        var days = parseInt($('#flmngr-recent-days').val(), 10) || 7;
        var path = $('#flmngr-recent-path').text() || currentPath;
        $('#flmngr-recent-go').prop('disabled', true);
        $('#flmngr-recent-status').text(t('Searching...'));
        $('#flmngr-recent-results').empty();
        $.post(cfg.ajaxUrl, { action: cfg.prefix + '_recent_files', nonce: cfg.nonce, path: path, days: days }).done(function(res) {
            if (!res.success) {
                $('#flmngr-recent-status').text(extractAjaxError(null, res, t('Search failed')));
                return;
            }
            var data = res.data;
            var $box = $('#flmngr-recent-results');
            var suspicious = 0;
            data.results.forEach(function(r) {
                if (r.suspicious) suspicious++;
                var $row = $('<button type="button" class="flmngr-recent-row"></button>').attr('data-path', r.path);
                $('<span class="flmngr-recent-date"></span>').text(formatDateTime(r.mtime)).appendTo($row);
                var $name = $('<span class="flmngr-recent-path"></span>').text(r.path);
                if (r.suspicious) {
                    $name.append($('<span class="flmngr-flag flmngr-flag-danger"></span>').text(t('code in uploads')));
                } else if (r.exec) {
                    $name.append($('<span class="flmngr-flag"></span>').text(t('code')));
                }
                $name.appendTo($row);
                $('<span class="flmngr-recent-size"></span>').text(formatSize(r.size)).appendTo($row);
                $box.append($row);
            });
            var status = t('Changed files: ') + data.total + (data.total > data.results.length ? ' (' + t('newest shown: ') + data.results.length + ')' : '') +
                ', ' + t('files checked: ') + data.scanned + '.';
            if (suspicious) status += ' ' + t('Executable files in uploads are a common sign of a hacked site — check them first.');
            if (data.stopped === 'files') status += ' ' + t('The file limit was reached; search in a smaller folder.');
            if (data.stopped === 'time') status += ' ' + t('The time limit was reached; search in a smaller folder.');
            if (data.stopped === 'results') status += ' ' + t('Too many changed files; choose a shorter period or a smaller folder.');
            if (!data.total) status = t('No files were changed in this period.') + ' ' + t('files checked: ') + data.scanned + '.';
            $('#flmngr-recent-status').text(status);
        }).fail(function(xhr) {
            $('#flmngr-recent-status').text(extractAjaxError(xhr, null, t('Search failed')));
        }).always(function() {
            $('#flmngr-recent-go').prop('disabled', false);
        });
    }

    // --- Quick open (Ctrl+P) ---

    var quickIndex = null;
    var quickIndexTime = 0;
    var quickSelected = 0;
    var quickItems = [];

    function openQuickOpen() {
        $('#flmngr-quick-modal').removeAttr('hidden');
        $('#flmngr-quick-input').val('');
        renderQuickResults();
        setTimeout(function() { $('#flmngr-quick-input').trigger('focus'); }, 20);
        if (!quickIndex || Date.now() - quickIndexTime > 120000) {
            $('#flmngr-quick-status').text(t('Loading the file list...'));
            $.post(cfg.ajaxUrl, { action: cfg.prefix + '_file_index', nonce: cfg.nonce }).done(function(res) {
                if (!res.success) {
                    $('#flmngr-quick-status').text(extractAjaxError(null, res, t('Could not load the file list')));
                    return;
                }
                quickIndex = res.data.paths;
                quickIndexTime = Date.now();
                $('#flmngr-quick-status').text(res.data.stopped ? t('Only part of the files is listed: the site is too large.') : '');
                renderQuickResults();
            }).fail(function(xhr) {
                $('#flmngr-quick-status').text(extractAjaxError(xhr, null, t('Could not load the file list')));
            });
        }
    }

    function closeQuickOpen() {
        $('#flmngr-quick-modal').attr('hidden', true);
    }

    function quickSearch(query) {
        var q = String(query || '').toLowerCase().trim();
        if (!q) {
            var lists = loadSideLists();
            var seen = {};
            return lists.fav.concat(lists.recent).filter(function(p) {
                if (seen[p]) return false;
                seen[p] = true;
                return true;
            }).slice(0, 50);
        }
        if (!quickIndex) return [];
        var parts = q.split(/\s+/);
        var scored = [];
        for (var i = 0; i < quickIndex.length; i++) {
            var path = quickIndex[i];
            var lower = path.toLowerCase();
            var ok = true;
            for (var k = 0; k < parts.length; k++) {
                if (lower.indexOf(parts[k]) === -1) { ok = false; break; }
            }
            if (!ok) continue;
            var base = lower.slice(lower.lastIndexOf('/') + 1);
            var score = base === parts[0] ? 4 : (base.indexOf(parts[0]) === 0 ? 3 : (base.indexOf(parts[0]) !== -1 ? 2 : 1));
            scored.push({ p: path, s: score });
        }
        scored.sort(function(a, b) { return b.s - a.s || a.p.length - b.p.length || (a.p < b.p ? -1 : 1); });
        return scored.slice(0, 50).map(function(x) { return x.p; });
    }

    function renderQuickResults() {
        var query = String($('#flmngr-quick-input').val() || '');
        quickItems = quickSearch(query);
        quickSelected = 0;
        var $box = $('#flmngr-quick-results').empty();
        if (!quickItems.length) {
            $('<div class="flmngr-side-empty"></div>').text(query ? (quickIndex ? t('Nothing found.') : t('Loading the file list...')) : t('Type part of a file name or path.')).appendTo($box);
            return;
        }
        quickItems.forEach(function(p, idx) {
            $('<button type="button" class="flmngr-quick-item"></button>')
                .toggleClass('is-selected', idx === 0)
                .attr('data-idx', idx)
                .append($('<span class="flmngr-side-name"></span>').text(p.split('/').pop()))
                .append($('<span class="flmngr-side-dir"></span>').text(parentDir(p)))
                .appendTo($box);
        });
    }

    function moveQuickSelection(delta) {
        if (!quickItems.length) return;
        quickSelected = (quickSelected + delta + quickItems.length) % quickItems.length;
        var $items = $('#flmngr-quick-results .flmngr-quick-item').removeClass('is-selected');
        var el = $items.eq(quickSelected).addClass('is-selected').get(0);
        if (el && el.scrollIntoView) el.scrollIntoView({ block: 'nearest' });
    }

    function openQuickSelection(idx) {
        var path = quickItems[typeof idx === 'number' ? idx : quickSelected];
        if (!path) return;
        closeQuickOpen();
        openPathSmart(path);
    }

    // --- Linting with the linters bundled with WordPress (JSHint, CSSLint, JSONLint, HTMLHint) ---

    function lintOptionFor(tab) {
        var ext = tab.ext || extOfPath(tab.path);
        var cmCfg = cfg.codeMirror || {};
        if (tab.mime === 'text/javascript' && (ext === 'js' || ext === 'mjs') && window.JSHINT) {
            return { options: $.extend({ esversion: 11 }, cmCfg.jshint || {}) };
        }
        if (tab.mime === 'text/css' && window.CSSLint) {
            return { options: $.extend({}, cmCfg.csslint || {}) };
        }
        if (tab.mime === 'application/json' && window.jsonlint) {
            return true;
        }
        if (tab.mime === 'text/html' && window.HTMLHint) {
            var rules = $.extend({}, cmCfg.htmlhint || {});
            delete rules.kses; // Needs a custom rule only loaded on post screens.
            return { options: rules };
        }
        return false;
    }

    function applyLinting(tab) {
        if (!cmInstance || !cmInstance.codemirror) return;
        var cm = cmInstance.codemirror;
        var lint = tab ? lintOptionFor(tab) : false;
        var gutters = (cm.getOption('gutters') || []).filter(function(g) { return g !== 'CodeMirror-lint-markers'; });
        if (lint) gutters.push('CodeMirror-lint-markers');
        cm.setOption('lint', false); // Clear markers of the previous file first.
        cm.setOption('gutters', gutters);
        if (lint) cm.setOption('lint', lint);
    }

    // --- "Someone else is editing this file" (Heartbeat) ---

    function renderLockWarning(tab) {
        var $el = $('#flmngr-editor-lock');
        if (!tab || !tab.lock || !tab.lock.user) {
            $el.prop('hidden', true).text('');
            return;
        }
        var text = tab.lock.user + ' ' + t('is editing this file now') + ' (' + t('since') + ' ' + formatDateTime(tab.lock.since) + '). ' + t('Your changes may conflict.');
        $el.text(text).attr('title', text).prop('hidden', false);
    }

    function releaseFileLock(path) {
        if (!path || path === '__files__') return;
        $.post(cfg.ajaxUrl, { action: cfg.prefix + '_lock_release', nonce: cfg.nonce, path: path });
    }

    // ---------- 1.37: diff, history, last edit, search in files ----------

    function formatDateTime(iso) {
        if (!iso) return '';
        var d = new Date(iso);
        if (isNaN(d.getTime())) return String(iso);
        try {
            return d.toLocaleString(cfg.locale ? String(cfg.locale).replace('_', '-') : undefined);
        } catch (e) {
            return d.toLocaleString();
        }
    }

    // Line diff: common prefix/suffix + LCS on the rest (falls back to "replace all" when too big).
    function diffLines(oldText, newText) {
        var A = String(oldText).split('\n');
        var B = String(newText).split('\n');
        var ops = [];
        var pre = 0;
        while (pre < A.length && pre < B.length && A[pre] === B[pre]) pre++;
        var suf = 0;
        while (suf < A.length - pre && suf < B.length - pre && A[A.length - 1 - suf] === B[B.length - 1 - suf]) suf++;

        var i, j;
        for (i = 0; i < pre; i++) ops.push({ t: ' ', a: i + 1, b: i + 1, text: A[i] });

        var a2 = A.slice(pre, A.length - suf);
        var b2 = B.slice(pre, B.length - suf);
        var n = a2.length, m = b2.length;

        if (n * m > 4000000) {
            for (i = 0; i < n; i++) ops.push({ t: '-', a: pre + i + 1, text: a2[i] });
            for (j = 0; j < m; j++) ops.push({ t: '+', b: pre + j + 1, text: b2[j] });
        } else {
            var w = m + 1;
            var L = new Uint32Array((n + 1) * w);
            for (i = n - 1; i >= 0; i--) {
                for (j = m - 1; j >= 0; j--) {
                    L[i * w + j] = a2[i] === b2[j] ? L[(i + 1) * w + j + 1] + 1 : Math.max(L[(i + 1) * w + j], L[i * w + j + 1]);
                }
            }
            i = 0; j = 0;
            while (i < n || j < m) {
                if (i < n && j < m && a2[i] === b2[j]) {
                    ops.push({ t: ' ', a: pre + i + 1, b: pre + j + 1, text: a2[i] }); i++; j++;
                } else if (j < m && (i >= n || L[i * w + j + 1] > L[(i + 1) * w + j])) {
                    ops.push({ t: '+', b: pre + j + 1, text: b2[j] }); j++;
                } else {
                    ops.push({ t: '-', a: pre + i + 1, text: a2[i] }); i++;
                }
            }
        }

        for (i = 0; i < suf; i++) {
            ops.push({ t: ' ', a: A.length - suf + i + 1, b: B.length - suf + i + 1, text: A[A.length - suf + i] });
        }
        return ops;
    }

    function renderDiffHtml(ops, context) {
        context = typeof context === 'number' ? context : 3;
        var show = new Array(ops.length);
        var adds = 0, dels = 0, k, d;
        for (k = 0; k < ops.length; k++) {
            if (ops[k].t === ' ') continue;
            if (ops[k].t === '+') adds++; else dels++;
            for (d = Math.max(0, k - context); d <= Math.min(ops.length - 1, k + context); d++) show[d] = true;
        }
        if (!adds && !dels) {
            return { html: '<div class="flmngr-diff-empty">' + escapeHtml(t('No differences.')) + '</div>', adds: 0, dels: 0 };
        }
        var rows = [];
        var hidden = 0;
        function flushHidden() {
            if (hidden > 0) {
                rows.push('<tr class="is-skip"><td colspan="4">⋯ ' + escapeHtml(t('unchanged lines: ')) + hidden + '</td></tr>');
                hidden = 0;
            }
        }
        for (k = 0; k < ops.length; k++) {
            var op = ops[k];
            if (!show[k]) { hidden++; continue; }
            flushHidden();
            var cls = op.t === '+' ? 'is-add' : (op.t === '-' ? 'is-del' : '');
            rows.push('<tr class="' + cls + '"><td class="flmngr-diff-no">' + (op.a || '') + '</td><td class="flmngr-diff-no">' + (op.b || '') +
                '</td><td class="flmngr-diff-sign">' + (op.t === ' ' ? '' : op.t) + '</td><td>' + escapeHtml(op.text) + '</td></tr>');
        }
        flushHidden();
        return { html: '<table class="flmngr-diff-table"><tbody>' + rows.join('') + '</tbody></table>', adds: adds, dels: dels };
    }

    var diffModalActions = [];

    /**
     * opts: title, desc, leftLabel, rightLabel, left, right (strings, or right === null for no diff),
     *       buttons: [{ label, primary, danger, action }] (each closes the dialog first).
     */
    function openDiffModal(opts) {
        $('#flmngr-diff-title').text(opts.title || t('Changes'));
        $('#flmngr-diff-desc').text(opts.desc || '').prop('hidden', !opts.desc);
        $('#flmngr-diff-left-label').text(opts.leftLabel || '');
        $('#flmngr-diff-right-label').text(opts.rightLabel || '');
        if (typeof opts.left === 'string' && typeof opts.right === 'string') {
            var res = renderDiffHtml(diffLines(opts.left, opts.right), 3);
            $('#flmngr-diff-view').html(res.html).prop('hidden', false);
            $('#flmngr-diff-stats').text('+' + res.adds + ' / −' + res.dels);
            $('.flmngr-diff-legend').prop('hidden', false);
        } else {
            $('#flmngr-diff-view').empty().prop('hidden', true);
            $('.flmngr-diff-legend').prop('hidden', true);
        }
        diffModalActions = opts.buttons && opts.buttons.length ? opts.buttons : [{ label: t('Close'), primary: true }];
        var $foot = $('#flmngr-diff-actions').empty();
        diffModalActions.forEach(function(btn, idx) {
            $('<button type="button" class="button"></button>')
                .toggleClass('button-primary', !!btn.primary)
                .toggleClass('flmngr-btn-danger', !!btn.danger)
                .attr('data-idx', idx)
                .text(btn.label)
                .appendTo($foot);
        });
        $('#flmngr-diff-modal').removeAttr('hidden');
        $foot.find('.button-primary').first().trigger('focus');
    }

    function closeDiffModal() {
        $('#flmngr-diff-modal').attr('hidden', true);
        $('#flmngr-diff-view').empty();
        diffModalActions = [];
    }

    // Replaces the content of a tab; for the active tab through CodeMirror, so it can be undone.
    function setTabContent(tab, content) {
        if (activeTabId === tab.path && cmInstance && cmInstance.codemirror) {
            cmInstance.codemirror.setValue(content); // The change handler updates tab.content / isDirty.
            return;
        }
        tab.content = content;
        tab.isDirty = tab.content !== tab.savedContent;
        renderTabsBar();
    }

    function currentTabContent(tab) {
        if (activeTabId === tab.path && cmInstance && cmInstance.codemirror) {
            return cmInstance.codemirror.getValue();
        }
        return tab.content;
    }

    function needsSavePreview(tab) {
        var mode = cfg.diffBeforeSave || 'protected';
        return mode === 'all' || (mode === 'protected' && !!tab.protectedSys);
    }

    function renderLastEdit(tab) {
        var $el = $('#flmngr-editor-lastedit');
        if (!tab || !tab.lastEdit || !tab.lastEdit.ts) {
            $el.prop('hidden', true).text('');
            return;
        }
        var text = t('Last change: ') + (tab.lastEdit.user || '?') + ', ' + formatDateTime(tab.lastEdit.ts);
        $el.text(text).attr('title', text).prop('hidden', false);
    }

    function showUnsavedChanges() {
        var tab = findEditorTab(activeTabId);
        if (!tab) return;
        var content = currentTabContent(tab);
        var buttons = [{ label: t('Close') }];
        if (content !== tab.savedContent && tab.writable && !tab.readOnly) {
            buttons.push({ label: t('Discard changes'), danger: true, action: function() { setTabContent(tab, tab.savedContent); } });
            buttons.push({ label: t('Save'), primary: true, action: function() { saveActiveCodeFile(false, true); } });
        }
        openDiffModal({
            title: t('Unsaved changes') + ': ' + tab.name,
            leftLabel: t('Saved version'),
            rightLabel: t('In the editor'),
            left: tab.savedContent,
            right: content,
            buttons: buttons
        });
    }

    function showSaveConflict(tab, data) {
        var hasServer = typeof data.server_content === 'string';
        openDiffModal({
            title: t('The file was changed on the server'),
            desc: t('The file was changed on the server after you opened it (FTP, deploy, another tab or user).') + ' ' +
                (hasServer ? t('Below: what changed on the server since you opened the file.') : t('The file is too large to show the changes.')),
            leftLabel: t('When you opened it'),
            rightLabel: t('On the server now'),
            left: tab.savedContent,
            right: hasServer ? data.server_content : null,
            buttons: [
                { label: t('Cancel') },
                hasServer ? {
                    label: t('Load the server version'),
                    action: function() {
                        // Your text stays in the undo history (Ctrl+Z).
                        tab.savedContent = data.server_content;
                        tab.baseHash = data.server_hash || '';
                        setTabContent(tab, data.server_content);
                        updateSaveButton(tab);
                        showNotice(t('The server version was loaded. Press Ctrl+Z to get your text back.'), 'info');
                    }
                } : null,
                { label: t('Overwrite with my version'), danger: true, action: function() { saveActiveCodeFile(true, true); } }
            ].filter(Boolean)
        });
    }

    var historyTabPath = null;

    function historyActionLabel(action) {
        var labels = {
            edit_save: 'Edited', edit_rollback: 'Rolled back after a PHP error', upload: 'Uploaded',
            create_file: 'Created', rename: 'Renamed', duplicate: 'Duplicated', download: 'Downloaded', delete: 'Deleted'
        };
        if (labels[action]) return t(labels[action]);
        if (String(action).indexOf('blocked_') === 0) return t('Blocked');
        return action;
    }

    function openHistoryModal() {
        var tab = findEditorTab(activeTabId);
        if (!tab) return;
        historyTabPath = tab.path;
        $('#flmngr-history-title').text(t('File history') + ': ' + tab.path);
        $('#flmngr-history-backups, #flmngr-history-entries').html('<div class="flmngr-history-empty">' + escapeHtml(t('Loading...')) + '</div>');
        $('#flmngr-history-modal').removeAttr('hidden');
        $.post(cfg.ajaxUrl, { action: cfg.prefix + '_history_list', nonce: cfg.nonce, path: tab.path }).done(function(res) {
            if (!res.success) {
                $('#flmngr-history-backups, #flmngr-history-entries').empty();
                showNotice(extractAjaxError(null, res, t('Could not load the history')), 'error');
                return;
            }
            var data = res.data;
            var $b = $('#flmngr-history-backups').empty();
            if (!data.backups.length) {
                $b.append($('<div class="flmngr-history-empty"></div>').text(t('No backups yet. A backup is created before each save if backups are enabled in the settings.')));
            }
            data.backups.forEach(function(bk) {
                var $row = $('<div class="flmngr-history-row"></div>');
                $('<div class="flmngr-history-main"></div>')
                    .append($('<div></div>').text(formatDateTime(bk.time)))
                    .append($('<div class="flmngr-history-meta"></div>').text(formatSize(bk.size)))
                    .appendTo($row);
                $('<button type="button" class="button flmngr-history-view"></button>')
                    .attr('data-id', bk.id).attr('data-time', bk.time)
                    .text(t('Compare and restore'))
                    .appendTo($row);
                $b.append($row);
            });
            var $e = $('#flmngr-history-entries').empty();
            if (!data.entries.length) {
                $e.append($('<div class="flmngr-history-empty"></div>').text(t('No actions recorded for this file.')));
            }
            data.entries.forEach(function(en) {
                $('<div class="flmngr-history-row"></div>')
                    .append($('<div class="flmngr-history-main"></div>')
                        .append($('<div></div>').text(historyActionLabel(en.action) + ' — ' + (en.user || '?')))
                        .append($('<div class="flmngr-history-meta"></div>').text(formatDateTime(en.ts) + (en.details ? ' · ' + en.details : ''))))
                    .appendTo($e);
            });
        }).fail(function(xhr) {
            $('#flmngr-history-backups, #flmngr-history-entries').empty();
            showNotice(extractAjaxError(xhr, null, t('Could not load the history')), 'error');
        });
    }

    function closeHistoryModal() {
        $('#flmngr-history-modal').attr('hidden', true);
        historyTabPath = null;
    }

    function compareBackup(id, time) {
        var tab = findEditorTab(historyTabPath);
        if (!tab) return;
        $.post(cfg.ajaxUrl, { action: cfg.prefix + '_backup_read', nonce: cfg.nonce, path: tab.path, id: id }).done(function(res) {
            if (!res.success) {
                showNotice(extractAjaxError(null, res, t('Could not read the backup')), 'error');
                return;
            }
            var backup = res.data.content;
            var canRestore = tab.writable && !tab.readOnly;
            openDiffModal({
                title: t('Backup from ') + formatDateTime(time),
                desc: canRestore ? t('Restoring saves this version as the current file (the current version is backed up first).') : t('The file is read-only.'),
                leftLabel: t('Backup'),
                rightLabel: t('In the editor now'),
                left: backup,
                right: currentTabContent(tab),
                buttons: [
                    { label: t('Close') },
                    canRestore ? {
                        label: t('Restore this version'),
                        primary: true,
                        action: function() {
                            closeHistoryModal();
                            if (activeTabId !== tab.path) switchTab(tab.path);
                            setTabContent(tab, backup);
                            saveActiveCodeFile(false, true);
                        }
                    } : null
                ].filter(Boolean)
            });
        }).fail(function(xhr) {
            showNotice(extractAjaxError(xhr, null, t('Could not read the backup')), 'error');
        });
    }

    function highlightMatches(text, query, matchCase) {
        if (!query) return escapeHtml(text);
        var hay = matchCase ? text : text.toLowerCase();
        var needle = matchCase ? query : query.toLowerCase();
        var out = '', pos = 0, idx;
        while (needle && (idx = hay.indexOf(needle, pos)) !== -1) {
            out += escapeHtml(text.slice(pos, idx)) + '<mark>' + escapeHtml(text.slice(idx, idx + needle.length)) + '</mark>';
            pos = idx + needle.length;
        }
        return out + escapeHtml(text.slice(pos));
    }

    function openContentSearch() {
        $('#flmngr-csearch-path').text(currentPath);
        $('#flmngr-csearch-modal').removeAttr('hidden');
        setTimeout(function() { $('#flmngr-csearch-input').trigger('focus').trigger('select'); }, 20);
    }

    function closeContentSearch() {
        $('#flmngr-csearch-modal').attr('hidden', true);
    }

    function runContentSearch() {
        var query = String($('#flmngr-csearch-input').val() || '');
        var matchCase = $('#flmngr-csearch-case').is(':checked');
        var searchPath = $('#flmngr-csearch-path').text() || currentPath;
        if (query.length < 2) {
            $('#flmngr-csearch-status').text(t('Enter from 2 to 200 characters to search.'));
            return;
        }
        $('#flmngr-csearch-go').prop('disabled', true);
        $('#flmngr-csearch-status').text(t('Searching...'));
        $('#flmngr-csearch-results').empty();
        $.post(cfg.ajaxUrl, { action: cfg.prefix + '_search_content', nonce: cfg.nonce, path: searchPath, query: query, 'case': matchCase ? 1 : 0 }).done(function(res) {
            if (!res.success) {
                $('#flmngr-csearch-status').text(extractAjaxError(null, res, t('Search failed')));
                return;
            }
            var data = res.data;
            var files = {};
            var order = [];
            data.results.forEach(function(r) {
                if (!files[r.path]) { files[r.path] = []; order.push(r.path); }
                files[r.path].push(r);
            });
            var $box = $('#flmngr-csearch-results');
            order.forEach(function(p) {
                $('<div class="flmngr-csearch-file"></div>').text(p + ' (' + files[p].length + ')').appendTo($box);
                files[p].forEach(function(r) {
                    $('<button type="button" class="flmngr-csearch-hit"></button>')
                        .attr('data-path', r.path).attr('data-line', r.line)
                        .append($('<span class="flmngr-csearch-line"></span>').text(r.line))
                        .append($('<span class="flmngr-csearch-text"></span>').html(highlightMatches(r.preview, query, matchCase)))
                        .appendTo($box);
                });
            });
            var status = t('Matches: ') + data.results.length + ', ' + t('files: ') + order.length + ', ' + t('files checked: ') + data.scanned + '.';
            if (data.stopped === 'results') status += ' ' + t('Only the first matches are shown; refine the search.');
            if (data.stopped === 'files') status += ' ' + t('The file limit was reached; search in a smaller folder.');
            if (data.stopped === 'time') status += ' ' + t('The time limit was reached; search in a smaller folder.');
            $('#flmngr-csearch-status').text(status);
        }).fail(function(xhr) {
            $('#flmngr-csearch-status').text(extractAjaxError(xhr, null, t('Search failed')));
        }).always(function() {
            $('#flmngr-csearch-go').prop('disabled', false);
        });
    }

    function openSearchHit(path, line, query, matchCase) {
        closeContentSearch();
        openCodeEditor(path, {
            done: function(ok) {
                if (!ok) return;
                setTimeout(function() {
                    if (!cmInstance || !cmInstance.codemirror || activeTabId !== path) return;
                    var cm = cmInstance.codemirror;
                    var ln = Math.max(0, Math.min(cm.lineCount() - 1, line - 1));
                    var text = cm.getLine(ln) || '';
                    var idx = matchCase ? text.indexOf(query) : text.toLowerCase().indexOf(query.toLowerCase());
                    if (idx >= 0) cm.setSelection({ line: ln, ch: idx }, { line: ln, ch: idx + query.length });
                    else cm.setCursor({ line: ln, ch: 0 });
                    cm.scrollIntoView({ line: ln, ch: 0 }, 150);
                    cm.focus();
                }, 80);
            }
        });
    }

    function saveActiveCodeFile(force, skipPreview) {
        // Called from click/keyboard handlers with an event object: only a literal true forces.
        force = force === true;
        skipPreview = skipPreview === true;
        if (activeTabId === '__files__') return;
        var tab = findEditorTab(activeTabId);
        if (!tab) return;
        if (!tab.writable || tab.readOnly) {
            showNotice(t('The file is read-only. Saving changes is not allowed.'), 'error');
            return;
        }
        if (tab.saving) return;
        var content = cmInstance && cmInstance.codemirror ? cmInstance.codemirror.getValue() : $('#flmngr-code-textarea').val();
        tab.content = content;
        // Show the changes first when the settings ask for it (system files by default).
        if (!force && !skipPreview && needsSavePreview(tab) && content !== tab.savedContent) {
            openDiffModal({
                title: t('Save changes?') + ' ' + tab.name,
                desc: tab.protectedSys ? t('This is a WordPress system file. Check the changes before saving.') : '',
                leftLabel: t('Saved version'),
                rightLabel: t('Will be saved'),
                left: tab.savedContent,
                right: content,
                buttons: [
                    { label: t('Cancel') },
                    { label: t('Save'), primary: true, action: function() { saveActiveCodeFile(false, true); } }
                ]
            });
            return;
        }
        tab.saving = true;
        updateSaveButton(tab);
        $('#flmngr-editor-status').text(t('Saving...'));
        $.post(cfg.ajaxUrl, {
            action: cfg.prefix + '_editor_save',
            nonce: cfg.nonce,
            path: tab.path,
            content: content,
            base_hash: tab.baseHash || '',
            force: force ? 1 : 0
        }).done(function(res) {
            if (res.success) {
                tab.savedContent = content;
                if (res.data.hash) tab.baseHash = res.data.hash;
                tab.lastEdit = { ts: new Date().toISOString(), user: cfg.currentUser || '', action: 'edit_save' };
                if (activeTabId === tab.path) renderLastEdit(tab);
                tab.saving = false;
                tab.isDirty = tab.content !== tab.savedContent;
                renderTabsBar();
                if (activeTabId === tab.path) {
                    updateSaveButton(tab);
                }
                var note = t('Saved (') + res.data.bytes + ' ' + t('B') + (res.data.backup ? t(', backup created') : '') + ')';
                if (res.data.healthcheck === 'unverified') {
                    note += ' · ' + t('health check not completed');
                    showNotice(t('The file was saved, but the site health check could not be completed, so a PHP error would not have been rolled back automatically. Check the site manually.') + (res.data.healthcheck_detail ? ' (' + res.data.healthcheck_detail + ')' : ''), 'error');
                }
                if (activeTabId === tab.path) {
                    $('#flmngr-editor-status').text(tab.isDirty ? t('Modified') : note);
                }
                loadDirectory(currentPath);
            } else {
                tab.saving = false;
                var msg = extractAjaxError(null, res, t('Could not save the file'));
                if (activeTabId === tab.path) {
                    updateSaveButton(tab);
                    $('#flmngr-editor-status').text(msg);
                }
                showNotice(msg, 'error');
            }
        }).fail(function(xhr) {
            tab.saving = false;
            var isConflict = xhr && xhr.status === 409 && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.conflict;
            if (isConflict) {
                updateSaveButton(tab);
                if (activeTabId === tab.path) {
                    $('#flmngr-editor-status').text(t('Modified'));
                    showSaveConflict(tab, xhr.responseJSON.data);
                    return;
                }
            }
            var msg = extractAjaxError(xhr, null, t('Could not save the file'));
            if (activeTabId === tab.path) {
                updateSaveButton(tab);
                $('#flmngr-editor-status').text(msg);
            }
            showNotice(msg, 'error');
        });
    }

    function toggleFullscreen() {
        var dialog = document.getElementById('flmngr-code-dialog');
        if (!dialog) return;
        var next = !dialog.classList.contains('is-fullscreen');
        applyEditorFullscreen(next);
        if (!next && document.fullscreenElement) {
            document.exitFullscreen().catch(function() {});
        } else if (next && dialog.requestFullscreen) {
            dialog.requestFullscreen().catch(function() {});
        }
    }

    /* ---------------- Media Preview (Images, Audio, Video) ---------------- */
    function openMediaPreview(path, name, ext) {
        activeMediaList = getFilteredItems().filter(function(it) {
            return it.type === 'file' && isMediaExt(it.ext);
        });
        activeMediaIdx = -1;
        for (var i = 0; i < activeMediaList.length; i++) {
            if (activeMediaList[i].path === path) {
                activeMediaIdx = i;
                break;
            }
        }
        renderMediaStage(path, name, ext);
        $('#flmngr-media-modal').removeAttr('hidden');
    }

    function renderMediaStage(path, name, ext) {
        currentMediaPath = path;
        var streamUrl = cfg.ajaxUrl + '?action=' + cfg.prefix + '_media_stream&nonce=' + encodeURIComponent(cfg.nonce) + '&path=' + encodeURIComponent(path);
        var counterText = (activeMediaList.length > 0 && activeMediaIdx >= 0)
            ? ((activeMediaIdx + 1) + ' / ' + activeMediaList.length)
            : '1 / 1';

        $('#flmngr-media-filename').text(name);
        $('#flmngr-media-counter').text(counterText);
        $('#flmngr-media-counter-foot').text(counterText);
        $('#flmngr-media-prev').prop('disabled', activeMediaIdx <= 0);
        $('#flmngr-media-next').prop('disabled', activeMediaIdx < 0 || activeMediaIdx >= activeMediaList.length - 1);

        var $stage = $('#flmngr-media-stage').empty();
        if (isImgExt(ext)) {
            $stage.append($('<img />', { src: streamUrl, alt: name, class: 'flmngr-media-img' }));
        } else if (isAudioExt(ext)) {
            $stage.append($('<audio />', { src: streamUrl, controls: true, autoplay: true, class: 'flmngr-media-audio' }));
        } else if (isVideoExt(ext)) {
            $stage.append($('<video />', { src: streamUrl, controls: true, autoplay: true, playsinline: true, class: 'flmngr-media-video' }));
        }
    }

    function navigateMedia(delta) {
        if (!activeMediaList.length) return;
        var nextIdx = activeMediaIdx + delta;
        if (nextIdx < 0 || nextIdx >= activeMediaList.length) return;
        activeMediaIdx = nextIdx;
        var item = activeMediaList[activeMediaIdx];
        renderMediaStage(item.path, item.name, item.ext);
    }

    /* ---------------- Archive Inspector ---------------- */
    function openArchiveInspector(path, name) {
        activeArchivePath = path;
        $('#flmngr-archive-title').text(t('Archive: ') + (name || path));
        $('#flmngr-archive-entries').html('<div style="padding:20px;text-align:center;color:#646970;">' + t('Reading archive...') + '</div>');
        $('#flmngr-archive-modal').removeAttr('hidden');

        $.post(cfg.ajaxUrl, {
            action: cfg.prefix + '_archive_list',
            nonce: cfg.nonce,
            path: path
        }).done(function(res) {
            if (!res.success) {
                $('#flmngr-archive-entries').html('<div style="padding:20px;text-align:center;color:#b32d2e;">' + escapeHtml(extractAjaxError(null, res, t('Could not read the archive'))) + '</div>');
                return;
            }
            var entries = res.data.entries || [];
            var $box = $('#flmngr-archive-entries').empty();
            if (!entries.length) {
                $box.html('<div style="padding:20px;text-align:center;color:#646970;">' + t('The archive is empty') + '</div>');
                return;
            }
            entries.forEach(function(e) {
                $box.append(
                    '<div class="flmngr-archive-entry">' +
                    '<span class="flmngr-archive-name">' + escapeHtml(e.name) + '</span>' +
                    '<span class="flmngr-num">' + (e.is_dir ? t('Folder') : formatSize(e.size)) + '</span>' +
                    '</div>'
                );
            });
        });
    }

    function extractArchive(path, intoSubfolder, policy) {
        policy = policy || 'prompt';
        if (currentDirReadOnly) {
            showNotice(t('wp-admin and wp-includes are read-only: archives cannot be extracted there.'), 'error');
            return;
        }
        $.post(cfg.ajaxUrl, {
            action: cfg.prefix + '_archive_extract',
            nonce: cfg.nonce,
            path: path,
            target: currentPath,
            subfolder: intoSubfolder ? 1 : 0,
            policy: policy
        }).done(function(res) {
            if (!res.success) {
                showNotice(extractAjaxError(null, res, t('Could not extract the archive')), 'error');
                return;
            }
            if (res.data && res.data.conflicts && res.data.conflicts.length && policy === 'prompt') {
                $('#flmngr-archive-modal').attr('hidden', true);
                showConflictPrompt(t('Files already exist'), t('Existing files found: ') + res.data.conflict_count + t(' files, for example: ') + res.data.conflicts.slice(0, 5).join(', '), function(nextPolicy) {
                    extractArchive(path, intoSubfolder, nextPolicy);
                });
                return;
            }
            $('#flmngr-archive-modal').attr('hidden', true);
            showNotice(t('Files extracted: ') + (res.data ? res.data.extracted : 0) + (res.data && res.data.skipped ? '; ' + t('Files skipped: ') + res.data.skipped : ''), 'success');
            loadDirectory(currentPath);
            loadFolderTree();
        }).fail(function(xhr) {
            showNotice(extractAjaxError(xhr, null, t('Could not extract the archive')), 'error');
        });
    }

    /* ---------------- Events ---------------- */
    $(document).ready(function() {
        if ($('#flmngr-file-list').length) {
            updateLayoutHeights();
            loadFolderTree();
            var workspaceState = readWorkspaceState();
            if (workspaceState) restoreWorkspace(workspaceState);
            else loadDirectory(defaultStartPath);
            window.addEventListener('resize', updateLayoutHeights);
            window.addEventListener('scroll', updateLayoutHeights, { passive: true });
        }

        $('#flmngr-notice-close').on('click', hideNotice);
        $('#flmngr-refresh-tree').on('click', loadFolderTree);

        $(document).on('click', '.flmngr-tab-btn', function() {
            var targetTab = $(this).attr('data-tab-id');
            if (targetTab) {
                switchTab(targetTab);
            }
        });

        $(document).on('click', '.flmngr-tab-close', function(e) {
            e.preventDefault();
            e.stopPropagation();
            var path = $(this).attr('data-close-tab');
            if (path) {
                closeEditorTab(path, false);
            }
        });

        $(document).on('mousedown', '.flmngr-tab-btn', function(e) {
            if (e.which === 2) {
                var targetTab = $(this).attr('data-tab-id');
                if (targetTab && targetTab !== '__files__') {
                    e.preventDefault();
                    closeEditorTab(targetTab, false);
                }
            }
        });

        $(document).on('click', '.flmngr-tree-chevron', function(e) {
            e.preventDefault();
            e.stopPropagation();
            var targetPath = $(this).attr('data-toggle-path');
            if (!targetPath) return;
            if (expandedTreePaths[targetPath]) {
                delete expandedTreePaths[targetPath];
                renderTreeFromCache();
            } else {
                expandedTreePaths[targetPath] = true;
                ensureTreeChildren(targetPath, renderTreeFromCache);
            }
        });

        $(document).on('click', '.flmngr-tree-item, .js-nav-dir', function(e) {
            e.preventDefault();
            var targetPath = $(this).attr('data-path') || '/';
            expandedTreePaths[targetPath] = true;
            if (activeTabId !== '__files__') {
                switchTab('__files__');
            }
            loadDirectory(targetPath);
        });

        $(document).on('click', '.flmngr-file-row, .flmngr-row-up', function(e) {
            if ($(e.target).closest('input, th.check-column, .js-open-row-menu, .flmngr-actions-cell, .js-nav-dir').length) {
                return;
            }
            e.preventDefault();
            openItemByDefault($(this));
        });

        $(document).on('click', '.js-open-row-menu', function(e) {
            e.stopPropagation();
            var $row = $(this).closest('tr');
            openRowMenu($(this), $row);
        });

        $(document).on('contextmenu', '.flmngr-file-row', function(e) {
            e.preventDefault();
            e.stopPropagation();
            var $row = $(this);
            openContextMenu({
                path: $row.data('path'),
                name: $row.data('name'),
                type: $row.data('type'),
                ext: $row.data('ext'),
                protectedSys: String($row.attr('data-protected')) === '1',
                readOnly: String($row.attr('data-readonly')) === '1',
                isBinary: String($row.attr('data-binary')) === '1'
            }, { clientX: e.clientX, clientY: e.clientY });
        });

        $(document).on('contextmenu', '.flmngr-tree-item', function(e) {
            e.preventDefault();
            e.stopPropagation();
            var targetPath = $(this).attr('data-path') || '/';
            var targetName = $(this).attr('data-name') || (targetPath === '/' ? t('Site root') : targetPath.split('/').pop());
            openContextMenu({
                path: targetPath,
                name: targetName,
                type: 'folder',
                ext: '',
                protectedSys: String($(this).attr('data-protected')) === '1',
                readOnly: String($(this).attr('data-readonly')) === '1'
            }, { clientX: e.clientX, clientY: e.clientY });
        });

        $(document).on('click', '.flmngr-menu-item', function(e) {
            e.stopPropagation();
            if ($(this).hasClass('flmngr-menu-submenu-toggle')) return;
            if ($(this).hasClass('flmngr-menu-copy-item')) {
                copyToClipboard($(this).attr('data-copy-value') || '');
                hideRowMenu();
                return;
            }
            var action = $(this).data('action');
            var path   = $(this).data('path');
            var name   = $(this).data('name');
            var ext    = String($(this).data('ext') || '');
            var itemType = String($(this).data('type') || '');
            hideRowMenu();

            if (action === 'create-item') {
                var parentPath = path;
                var createType = itemType;
                showPromptModal({
                    title: t(createType === 'folder' ? 'New folder' : 'New file'),
                    desc: t('Create in directory ') + parentPath,
                    input: true,
                    defaultValue: name,
                    okLabel: t('Create'),
                    onConfirm: function(newName) {
                        if (!newName) return;
                        $.post(cfg.ajaxUrl, {
                            action: cfg.prefix + '_create_item',
                            nonce: cfg.nonce,
                            parent: parentPath,
                            name: newName,
                            type: createType
                        }).done(function(res) {
                            if (!res.success) {
                                showNotice(extractAjaxError(null, res, t('Could not create the item')), 'error');
                                return;
                            }
                            loadDirectory(parentPath);
                            loadFolderTree();
                            if (createType === 'file' && cfg.features.codeEditor) openCodeEditor(res.data.path);
                        }).fail(function(xhr) {
                            showNotice(extractAjaxError(xhr, null, t('Could not create the item')), 'error');
                        });
                    }
                });
            } else if (action === 'open-folder') {
                if (activeTabId !== '__files__') switchTab('__files__');
                loadDirectory(path);
            } else if (action === 'duplicate') {
                $.post(cfg.ajaxUrl, {
                    action: cfg.prefix + '_duplicate_item',
                    nonce: cfg.nonce,
                    path: path
                }).done(function(res) {
                    if (!res.success) {
                        showNotice(extractAjaxError(null, res, t('Could not duplicate the item')), 'error');
                        return;
                    }
                    showNotice(t('Item duplicated: ') + res.data.name, 'success');
                    loadDirectory(currentPath);
                    loadFolderTree();
                }).fail(function(xhr) {
                    showNotice(extractAjaxError(xhr, null, t('Could not duplicate the item')), 'error');
                });
            } else if (action === 'folder-size') {
                var $targetRow = $('.flmngr-file-row').filter(function() { return $(this).attr('data-path') === path; });
                $targetRow.find('.flmngr-size-cell').text(t('Calculating...'));
                $.post(cfg.ajaxUrl, {
                    action: cfg.prefix + '_folder_size',
                    nonce: cfg.nonce,
                    path: path
                }).done(function(res) {
                    if (!res.success) return;
                    folderSizes[path] = res.data;
                    renderFilteredFiles();
                    showPromptModal({
                    title: t('Folder size: ') + (path === '/' ? t('Site root') : res.data.name),
                    desc: t('Total size: ') + formatSize(res.data.bytes) + ' (' + res.data.bytes + ' ' + t('B') + ')' + t(' · Files: ') + res.data.files + t(' · Subfolders: ') + res.data.folders + (res.data.truncated ? t(' · Scan limited to the first ') + cfg.scanLimit.toLocaleString('en-US') + t(' items') : ''),
                        input: false,
                        hideCancel: true,
                    okLabel: t('OK')
                    });
                });
            } else if (action === 'download-folder-zip') {
                postDownload(cfg.prefix + '_download_batch_zip', { paths: JSON.stringify([path]) });
            } else if (action === 'pack-single') {
                var parentDir = String(path).split('/').slice(0, -1).join('/') || '/';
                var defaultName = buildDefaultArchiveName([path], itemType === 'folder' ? name : null);
                showPromptModal({
                    title: t('Create ZIP archive'),
                    desc: t('Creating archive: ') + name,
                    input: true,
                    defaultValue: defaultName,
                    okLabel: t('Archive'),
                    onConfirm: function(archiveName) {
                        if (!archiveName) return;
                        $.post(cfg.ajaxUrl, {
                            action: cfg.prefix + '_archive_create',
                            nonce: cfg.nonce,
                            parent: parentDir,
                            archive_name: archiveName,
                            paths: [path]
                        }).done(function(res) {
                            if (!res.success) showNotice(extractAjaxError(null, res, t('Could not create the archive')), 'error');
                            else loadDirectory(currentPath);
                        }).fail(function(xhr) {
                            showNotice(extractAjaxError(xhr, null, t('Could not create the archive')), 'error');
                        });
                    }
                });
            }
            else if (action === 'preview') openMediaPreview(path, name, ext);
            else if (action === 'edit-code') openCodeEditor(path);
            else if (action === 'inspect-zip') openArchiveInspector(path, name);
            else if (action === 'extract-sub') extractArchive(path, true, 'prompt');
            else if (action === 'extract-here') extractArchive(path, false, 'prompt');
            else if (action === 'download') triggerSingleDownload(path);
            else if (action === 'rename') {
                showPromptModal({
                    title: t('Rename'),
                    desc: t('New name for ') + name,
                    input: true,
                    defaultValue: name,
                    okLabel: t('Save'),
                    onConfirm: function(val) {
                        if (!val) return;
                        $.post(cfg.ajaxUrl, {
                            action: cfg.prefix + '_rename_item',
                            nonce: cfg.nonce,
                            path: path,
                            new_name: val
                        }).done(function(res) {
                            if (!res.success) {
                                showNotice(extractAjaxError(null, res, t('Could not rename the item')), 'error');
                                return;
                            }
                            var nextDir = currentPath;
                            if (currentPath === path) {
                                nextDir = res.data.path || currentPath;
                            }
                            loadDirectory(nextDir);
                            loadFolderTree();
                        }).fail(function(xhr) {
                            showNotice(extractAjaxError(xhr, null, t('Could not rename the item')), 'error');
                        });
                    }
                });
            } else if (action === 'delete') {
                showPromptModal({
                    title: t('Delete item'),
                    desc: t('Delete "') + name + t('" permanently?'),
                    input: false,
                    okLabel: t('Delete'),
                    onConfirm: function() {
                        $.post(cfg.ajaxUrl, {
                            action: cfg.prefix + '_delete_items',
                            nonce: cfg.nonce,
                            paths: [path]
                        }).done(function(res) {
                            if (!res.success) {
                                showNotice(extractAjaxError(null, res, t('Could not delete the item')), 'error');
                                return;
                            }
                            if (res.data && res.data.blocked && res.data.blocked.length) {
                                showNotice(t('Protected system paths were not deleted: ') + res.data.blocked.join(', '), 'error');
                            }
                            var nextDir = (currentPath === path || currentPath.indexOf(path + '/') === 0)
                                ? (String(path).split('/').slice(0, -1).join('/') || '/')
                                : currentPath;
                            loadDirectory(nextDir);
                            loadFolderTree();
                        }).fail(function(xhr) {
                            showNotice(extractAjaxError(xhr, null, t('Deletion was blocked')), 'error');
                        });
                    }
                });
            }
        });

        $(document).on('click contextmenu', function(e) {
            if (!$(e.target).closest('#flmngr-row-menu').length) {
                hideRowMenu();
            }
        });

        $('#flmngr-search-input').on('input', function() {
            searchQuery = $(this).val() || '';
            renderFilteredFiles();
        });

        $('.flmngr-tab').on('click', function() {
            $('.flmngr-tab').removeClass('is-active');
            $(this).addClass('is-active');
            currentFilter = $(this).data('filter');
            renderFilteredFiles();
        });

        $(document).on('change', '.js-row-check, #flmngr-select-all', function() {
            if (this.id === 'flmngr-select-all') {
                $('.js-row-check').prop('checked', this.checked);
            }
            updateSelectionState();
        });

        $('#flmngr-file-input').on('change', function() {
            uploadFileList(this.files);
            this.value = '';
        });

        var dz = document.getElementById('flmngr-dropzone');
        if (dz) {
            dz.addEventListener('dragover', function(e) {
                e.preventDefault();
                if (!currentDirReadOnly) dz.classList.add('is-dragover');
            });
            dz.addEventListener('dragleave', function() { dz.classList.remove('is-dragover'); });
            dz.addEventListener('drop', function(e) {
                e.preventDefault();
                dz.classList.remove('is-dragover');
                if (currentDirReadOnly) {
                    showNotice(t('wp-admin and wp-includes are read-only: file uploads are not allowed.'), 'error');
                    return;
                }
                uploadFileList(e.dataTransfer.files);
            });
        }

        $('#flmngr-new-folder, #flmngr-new-file').on('click', function() {
            if (currentDirReadOnly) {
                showNotice(t('wp-admin and wp-includes are read-only: creating files and folders is not allowed.'), 'error');
                return;
            }
            var isFolder = this.id === 'flmngr-new-folder';
            showPromptModal({
                title: t(isFolder ? 'New folder' : 'New file'),
                desc: t('Create in directory ') + currentPath,
                input: true,
                defaultValue: isFolder ? 'new-folder' : 'snippet.php',
                okLabel: t('Create'),
                onConfirm: function(name) {
                    if (!name) return;
                    $.post(cfg.ajaxUrl, {
                        action: cfg.prefix + '_create_item',
                        nonce: cfg.nonce,
                        parent: currentPath,
                        name: name,
                        type: isFolder ? 'folder' : 'file'
                    }).done(function(res) {
                        if (!res.success) {
                            showNotice(extractAjaxError(null, res, t('Could not create the item')), 'error');
                            return;
                        }
                        loadDirectory(currentPath);
                        if (isFolder) loadFolderTree();
                        if (!isFolder && cfg.features.codeEditor) {
                            openCodeEditor(res.data.path);
                        }
                    }).fail(function(xhr) {
                        showNotice(extractAjaxError(xhr, null, t('Could not create the item')), 'error');
                    });
                }
            });
        });

        $('#flmngr-download-zip').on('click', function() {
            var paths = getSelectedPaths();
            if (!paths.length) return;
            postDownload(cfg.prefix + '_download_batch_zip', { paths: JSON.stringify(paths) });
        });

        $('#flmngr-pack-zip').on('click', function() {
            if (currentDirReadOnly) {
                showNotice(t('wp-admin and wp-includes are read-only: archives cannot be created there.'), 'error');
                return;
            }
            var paths = getSelectedPaths();
            if (!paths.length) return;
            var defaultArchive = buildDefaultArchiveName(paths);
            showPromptModal({
                title: t('Create ZIP archive'),
                desc: t('Selected items: ') + paths.length,
                input: true,
                defaultValue: defaultArchive,
                okLabel: t('Archive'),
                onConfirm: function(name) {
                    if (!name) return;
                    $.post(cfg.ajaxUrl, {
                        action: cfg.prefix + '_archive_create',
                        nonce: cfg.nonce,
                        parent: currentPath,
                        archive_name: name,
                        paths: paths
                    }).done(function(res) {
                        if (!res.success) showNotice(extractAjaxError(null, res, t('Could not create the archive')), 'error');
                        else loadDirectory(currentPath);
                    }).fail(function(xhr) {
                        showNotice(extractAjaxError(xhr, null, t('Could not create the archive')), 'error');
                    });
                }
            });
        });

        $('#flmngr-delete-selected').on('click', function() {
            var paths = getSelectedPaths();
            if (!paths.length) return;
            var protectedNames = [];
            var deletable = [];
            paths.forEach(function(p) {
                var found = currentItems.filter(function(it) { return it.path === p; })[0];
                if (found && found.protected) {
                    protectedNames.push(found.name);
                } else {
                    deletable.push(p);
                }
            });
            if (!deletable.length) {
                showNotice(t('Selected WordPress system files/directories are protected from deletion. You can edit their code in the editor tab.'), 'error');
                return;
            }
            var desc = t('Items to delete: ') + deletable.length;
            if (protectedNames.length) {
                desc += t('. Protected system paths will be skipped (') + protectedNames.join(', ') + ').';
            }
            showPromptModal({
                title: t('Delete selected items'),
                desc: desc,
                input: false,
                okLabel: t('Delete'),
                onConfirm: function() {
                    $.post(cfg.ajaxUrl, {
                        action: cfg.prefix + '_delete_items',
                        nonce: cfg.nonce,
                        paths: deletable
                    }).done(function(res) {
                        if (!res.success) {
                            showNotice(extractAjaxError(null, res, t('Could not delete the items')), 'error');
                            return;
                        }
                        if (res.data && res.data.blocked && res.data.blocked.length) {
                            showNotice(t('Protected system paths were skipped: ') + res.data.blocked.join(', '), 'info');
                        }
                        loadDirectory(currentPath);
                        loadFolderTree();
                    }).fail(function(xhr) {
                        showNotice(extractAjaxError(xhr, null, t('Could not delete the items')), 'error');
                    });
                }
            });
        });

        $('#flmngr-prompt-form').on('submit', function(e) {
            e.preventDefault();
            var val = $('#flmngr-prompt-input').val();
            var policyCb = promptPolicyResolve;
            var policy = promptSelectedPolicy;
            var cb = promptResolve;
            closePromptModal();
            if (typeof policyCb === 'function' && policy) policyCb(policy);
            else if (typeof cb === 'function') cb(val);
        });
        $('#flmngr-conflict-actions').on('change', 'input[name="flmngr-conflict-policy"]', function() {
            promptSelectedPolicy = this.value;
            $('#flmngr-conflict-help').text(t($(this).attr('data-conflict-help'))).prop('hidden', false);
        });
        $('#flmngr-prompt-modal').on('mouseenter focusin', '#flmngr-conflict-actions label', function() {
            var $radio = $(this).find('input[type="radio"]');
            $('#flmngr-conflict-help').text(t($radio.attr('data-conflict-help'))).prop('hidden', false);
        }).on('mouseleave focusout', '#flmngr-conflict-actions label', function(e) {
            var selected = $('#flmngr-conflict-actions input:checked').attr('data-conflict-help');
            $('#flmngr-conflict-help').text(selected ? t(selected) : '').prop('hidden', !selected);
        });
        $('#flmngr-prompt-cancel, #flmngr-prompt-cancel-x').on('click', closePromptModal);

        $('#flmngr-archive-extract-here').on('click', function() {
            if (activeArchivePath) extractArchive(activeArchivePath, false, 'prompt');
        });
        $('#flmngr-archive-extract-sub').on('click', function() {
            if (activeArchivePath) extractArchive(activeArchivePath, true, 'prompt');
        });

        $('#flmngr-editor-save').on('click', saveActiveCodeFile);
        $('#flmngr-editor-find').on('click', function() { toggleSearchPanel(); });
        $('#flmngr-find-close').on('click', function() { toggleSearchPanel(false); });
        $('#flmngr-find-input').on('input', function() { recomputeSearch(true); });
        $('#flmngr-find-input').on('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                focusSearchMatch(e.shiftKey ? searchIdx - 1 : searchIdx + 1);
            }
        });
        $('#flmngr-replace-input').on('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                replaceCurrentMatch();
            }
        });
        $('#flmngr-find-prev').on('click', function() { focusSearchMatch(searchIdx - 1); });
        $('#flmngr-find-next').on('click', function() { focusSearchMatch(searchIdx + 1); });
        $('#flmngr-find-case').on('click', function() {
            searchCaseSensitive = !searchCaseSensitive;
            $(this).toggleClass('is-active', searchCaseSensitive);
            recomputeSearch(true);
        });
        $('#flmngr-replace-one').on('click', replaceCurrentMatch);
        $('#flmngr-replace-all').on('click', replaceAllMatches);

        $('#flmngr-editor-fullscreen').on('click', toggleFullscreen);
        $('#flmngr-editor-wrap').on('click', function() {
            editorLineWrap = !editorLineWrap;
            if (cmInstance && cmInstance.codemirror) {
                cmInstance.codemirror.setOption('lineWrapping', editorLineWrap);
            }
        });
        document.addEventListener('fullscreenchange', function() {
            if (!document.fullscreenElement && editorFullscreen) {
                applyEditorFullscreen(false);
            }
        });

        $('#flmngr-media-download').on('click', function() {
            if (currentMediaPath) {
                triggerSingleDownload(currentMediaPath);
            }
        });
        $('#flmngr-media-prev').on('click', function() {
            navigateMedia(-1);
        });
        $('#flmngr-media-next').on('click', function() {
            navigateMedia(1);
        });
        function closeMediaModal() {
            $('#flmngr-media-stage').empty();
            $('#flmngr-media-modal').attr('hidden', true);
        }

        function closeArchiveModal() {
            $('#flmngr-archive-modal').attr('hidden', true);
        }

        $('#flmngr-media-close, #flmngr-media-close-top').on('click', closeMediaModal);
        $('#flmngr-media-modal').on('click', function(e) {
            if (e.target === this) {
                closeMediaModal();
            }
        });
        $('#flmngr-archive-close').off('click').on('click', closeArchiveModal);

        // ---------- 1.38: recently changed, favorites/recent, quick open, edit locks ----------
        renderSideLists();
        $('#flmngr-fav-list, #flmngr-recent-list').on('click', '.flmngr-side-open', function() {
            openPathSmart($(this).attr('data-path'));
        });
        $('#flmngr-fav-list').on('click', '.flmngr-side-remove', function() {
            toggleFavorite($(this).attr('data-path'));
        });
        $('#flmngr-recent-clear').on('click', function() {
            var lists = loadSideLists();
            lists.recent = [];
            saveSideLists(lists);
            renderSideLists();
        });
        $('#flmngr-editor-fav').on('click', function() {
            if (activeTabId !== '__files__') toggleFavorite(activeTabId);
        });

        $('#flmngr-recent-open').on('click', openRecentModal);
        $('#flmngr-recent-close').on('click', closeRecentModal);
        $('#flmngr-recent-form').on('submit', function(e) {
            e.preventDefault();
            runRecentSearch();
        });
        $('#flmngr-recent-results').on('click', '.flmngr-recent-row', function() {
            var path = $(this).attr('data-path');
            closeRecentModal();
            openPathSmart(path);
        });

        $('#flmngr-quick-input').on('input', renderQuickResults).on('keydown', function(e) {
            if (e.key === 'ArrowDown') { e.preventDefault(); moveQuickSelection(1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); moveQuickSelection(-1); }
            else if (e.key === 'Enter') { e.preventDefault(); openQuickSelection(); }
        });
        $('#flmngr-quick-results').on('click', '.flmngr-quick-item', function() {
            openQuickSelection(parseInt($(this).attr('data-idx'), 10));
        });
        $('#flmngr-quick-close').on('click', closeQuickOpen);
        $('#flmngr-quick-open-btn').on('click', openQuickOpen);
        $('#flmngr-recent-modal, #flmngr-quick-modal').on('mousedown', function(e) {
            if (e.target !== this) return;
            if (this.id === 'flmngr-recent-modal') closeRecentModal();
            else closeQuickOpen();
        });

        // Edit locks through the Heartbeat API.
        if (window.wp && wp.heartbeat) {
            wp.heartbeat.interval(15);
        }
        $(document).on('heartbeat-send', function(e, data) {
            var open = openEditorTabs.map(function(tab) { return tab.path; });
            if (!open.length) return;
            data.file_editor_lock = { active: activeTabId !== '__files__' ? activeTabId : '', open: open };
        });
        $(document).on('heartbeat-tick', function(e, data) {
            var locks = data && data.file_editor_lock && data.file_editor_lock.locks ? data.file_editor_lock.locks : null;
            if (!locks) return;
            openEditorTabs.forEach(function(tab) {
                tab.lock = locks[tab.path] || null;
            });
            if (activeTabId !== '__files__') renderLockWarning(findEditorTab(activeTabId));
        });

        // ---------- 1.37: diff, history, search in files ----------
        $('#flmngr-diff-actions').on('click', 'button', function() {
            var btn = diffModalActions[parseInt($(this).attr('data-idx'), 10)];
            closeDiffModal();
            if (btn && typeof btn.action === 'function') btn.action();
        });
        $('#flmngr-diff-close').on('click', closeDiffModal);
        $('#flmngr-editor-changes').on('click', showUnsavedChanges);
        $('#flmngr-editor-history').on('click', openHistoryModal);
        $('#flmngr-history-close').on('click', closeHistoryModal);
        $('#flmngr-history-backups').on('click', '.flmngr-history-view', function() {
            compareBackup($(this).attr('data-id'), $(this).attr('data-time'));
        });
        $('#flmngr-content-search-open').on('click', openContentSearch);
        $('#flmngr-csearch-close').on('click', closeContentSearch);
        $('#flmngr-csearch-form').on('submit', function(e) {
            e.preventDefault();
            runContentSearch();
        });
        $('#flmngr-csearch-results').on('click', '.flmngr-csearch-hit', function() {
            openSearchHit($(this).attr('data-path'), parseInt($(this).attr('data-line'), 10) || 1,
                String($('#flmngr-csearch-input').val() || ''), $('#flmngr-csearch-case').is(':checked'));
        });
        $('#flmngr-diff-modal, #flmngr-history-modal, #flmngr-csearch-modal').on('mousedown', function(e) {
            if (e.target !== this) return;
            if (this.id === 'flmngr-diff-modal') closeDiffModal();
            else if (this.id === 'flmngr-history-modal') closeHistoryModal();
            else closeContentSearch();
        });

        // Ask before leaving the page with unsaved edits.
        window.addEventListener('beforeunload', function(e) {
            var dirty = openEditorTabs.some(function(tab) {
                return tab.isDirty || currentTabContent(tab) !== tab.savedContent;
            });
            if (!dirty) return undefined;
            e.preventDefault();
            e.returnValue = '';
            return '';
        });

        document.addEventListener('keydown', function(e) {
            var key = (e.key || '').toLowerCase();
            if ((e.ctrlKey || e.metaKey) && (key === 's' || e.code === 'KeyS' || e.keyCode === 83) && activeTabId !== '__files__') {
                e.preventDefault();
                e.stopImmediatePropagation();
                saveActiveCodeFile();
                return;
            }
            if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && (key === 'p' || e.code === 'KeyP')) {
                // Quick open instead of the browser's print dialog.
                e.preventDefault();
                e.stopImmediatePropagation();
                openQuickOpen();
                return;
            }
            if ((e.ctrlKey || e.metaKey) && (key === 'f' || key === 'h')) {
                if (activeTabId !== '__files__') {
                    e.preventDefault();
                    toggleSearchPanel(true);
                    return;
                }
            }
            if ($('#flmngr-media-modal').length && !$('#flmngr-media-modal').is('[hidden]')) {
                var targetEl = e.target;
                var tagName = targetEl && targetEl.tagName ? targetEl.tagName.toUpperCase() : '';
                if (tagName !== 'INPUT' && tagName !== 'TEXTAREA' && tagName !== 'SELECT' && !(targetEl && targetEl.isContentEditable)) {
                    if (e.key === 'ArrowLeft') {
                        if (tagName === 'AUDIO' || tagName === 'VIDEO') return;
                        e.preventDefault();
                        e.stopPropagation();
                        navigateMedia(-1);
                        return;
                    }
                    if (e.key === 'ArrowRight') {
                        if (tagName === 'AUDIO' || tagName === 'VIDEO') return;
                        e.preventDefault();
                        e.stopPropagation();
                        navigateMedia(1);
                        return;
                    }
                }
            }
            if (e.key !== 'Escape') return;
            hideRowMenu();
            if (!$('#flmngr-diff-modal').is('[hidden]')) {
                e.preventDefault();
                e.stopPropagation();
                closeDiffModal();
                return;
            }
            if (!$('#flmngr-history-modal').is('[hidden]')) {
                e.preventDefault();
                e.stopPropagation();
                closeHistoryModal();
                return;
            }
            if (!$('#flmngr-csearch-modal').is('[hidden]')) {
                e.preventDefault();
                e.stopPropagation();
                closeContentSearch();
                return;
            }
            if (!$('#flmngr-recent-modal').is('[hidden]')) {
                e.preventDefault();
                e.stopPropagation();
                closeRecentModal();
                return;
            }
            if (!$('#flmngr-quick-modal').is('[hidden]')) {
                e.preventDefault();
                e.stopPropagation();
                closeQuickOpen();
                return;
            }
            if (!$('#flmngr-prompt-modal').is('[hidden]')) {
                e.preventDefault();
                closePromptModal();
                return;
            }
            if ($('#flmngr-archive-modal').length && !$('#flmngr-archive-modal').is('[hidden]')) {
                e.preventDefault();
                closeArchiveModal();
                return;
            }
            if ($('#flmngr-media-modal').length && !$('#flmngr-media-modal').is('[hidden]')) {
                e.preventDefault();
                closeMediaModal();
                return;
            }
            if (activeTabId !== '__files__') {
                if ($('#flmngr-search-panel').is(':visible') && $(e.target).closest('#flmngr-search-panel').length) {
                    e.preventDefault();
                    e.stopPropagation();
                    toggleSearchPanel(false);
                    return;
                }
                e.preventDefault();
                e.stopPropagation();
                closeEditorTab(activeTabId, false);
            }
        }, true);
    });
})(jQuery);
