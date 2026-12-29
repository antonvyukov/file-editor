(function($) {
    'use strict';

    if (typeof FlmngrWPConfig === 'undefined') {
        return;
    }

    var cfg = FlmngrWPConfig;
    function t(text) {
        return cfg.locale && cfg.locale.indexOf('ru') === 0 && cfg.translations && cfg.translations[text]
            ? cfg.translations[text]
            : text;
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

        renderTabsBar();
        ensureCodeMirrorReady();

        if (cmInstance && cmInstance.codemirror) {
            var cm = cmInstance.codemirror;
            isProgrammaticCmSet = true;
            cm.setOption('mode', tab.mime);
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
                isDirty: false,
                cursor: { line: 0, ch: 0 },
                scrollInfo: { left: 0, top: 0 }
            };
            openEditorTabs.push(newTab);
            if (!options.restore) switchTab(newTab.path);
            else saveWorkspaceState();
            if (options.done) options.done(true);
        }).fail(function(xhr) {
            if (!options.restore) showNotice(extractAjaxError(xhr, null, t('Could not read the file')), 'error');
            if (options.done) options.done(false);
        });
    }

    function saveActiveCodeFile() {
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
        tab.saving = true;
        updateSaveButton(tab);
        $('#flmngr-editor-status').text(t('Saving...'));
        $.post(cfg.ajaxUrl, {
            action: cfg.prefix + '_editor_save',
            nonce: cfg.nonce,
            path: tab.path,
            content: content
        }).done(function(res) {
            if (res.success) {
                tab.savedContent = content;
                tab.saving = false;
                tab.isDirty = tab.content !== tab.savedContent;
                renderTabsBar();
                if (activeTabId === tab.path) {
                    updateSaveButton(tab);
                }
                var note = t('Saved (') + res.data.bytes + ' ' + t('B') + (res.data.backup ? t(', backup created') : '') + ')';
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

        document.addEventListener('keydown', function(e) {
            var key = (e.key || '').toLowerCase();
            if ((e.ctrlKey || e.metaKey) && (key === 's' || e.code === 'KeyS' || e.keyCode === 83) && activeTabId !== '__files__') {
                e.preventDefault();
                e.stopImmediatePropagation();
                saveActiveCodeFile();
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
