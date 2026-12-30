=== File Editor ===
Contributors: WP Studio Developer
Tags: file manager, zip archive, code editor, media preview, upload
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.40
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Standalone WordPress file manager with a directory tree, file uploads and downloads, ZIP archive tools, media previews, and a full-screen code editor with syntax highlighting.

== Description ==

Standalone WordPress file manager with no external CDN or Composer dependencies:
* Sidebar directory tree and active theme folder opened by default.
* Filters (All / Code / Archives / Media) and quick filename search.
* Open files and folders with one click, close file tabs with Esc, and use the actions menu (right-click and ⋮) to duplicate items or copy names, relative links, or full URLs.
* Upload files (drag and drop, multiple selection) and download files individually or together as a ZIP.
* ZIP archive tools: create archives, inspect contents without extracting, and extract safely (Zip-Slip protection).
* Full-screen CodeMirror editor with syntax highlighting, line wrapping, and theme selection.
* Preview images, audio, and video with HTTP Range support.

== Installation ==

1. Upload file-editor-1.40.zip via Plugins -> Add New -> Upload Plugin.
2. Activate the plugin.
3. Open File Editor from the WordPress admin menu.

== Changelog ==

= 1.40 =
* Unified the extended 1.38 edition with native GitHub updates and the SVG menu icon of public 1.39.
* Includes file history, quick open, content search, edit conflict detection, Heartbeat warnings, linting and Simple History integration.
* File backups default to unlimited (0); no automatic pruning on upgrade. An explicitly enabled/lowered positive limit applies only after administrator action or subsequent saves. Same-second backups no longer overwrite each other.
* History and backup retrieval are administrator-only; executable inner filename extensions are not accepted for restricted roles.
* Ships standard Russian .po/.mo and JavaScript translation files.


= 1.38 =
* Recently changed files: lists files changed during the last 1, 7, 30 or 90 days in the current folder and all subfolders, newest first; executable files in uploads are flagged.
* Linting in the editor for JS, CSS, JSON and HTML files with the linters bundled with WordPress (JSHint, CSSLint, JSONLint, HTMLHint).
* Favorites and recent files in the sidebar; Go to file (Ctrl+P) by name or part of the path.
* Edit locks through the Heartbeat API: the editor warns when another user is editing the same file.
* Health check after saving PHP files now loads the latest post, the latest page, a 404 page and an admin page (with the current user's cookies), uses the same loopback settings as Site Health, and has a filter `file_editor/healthcheck_checks`.
* Audit log rotation keeps several 1 MB files (5 by default, filter `file_editor/audit_logs_kept`) instead of one previous file.
* Translations moved to standard .po/.mo files in languages/ and JSON for JavaScript (wp_set_script_translations()); a .pot template is included.

= 1.37 =
* Simple History integration: when Simple History is active, File Editor logs who edited, created, renamed, deleted, uploaded or downloaded files, with a diff for edits.
* New action hook `file_editor/action_logged` fired for every audit event.
* Backup rotation: keeps the last N backups per file (setting, default 10); old backups left by previous versions are cleaned once after the update and whenever the limit is lowered.
* Optional removal of backups and the audit log when the plugin is deleted.
* Save conflict protection: if a file was changed on the server after it was opened, saving asks before overwriting.
* Health check after saving PHP files now reports when it could not be completed instead of silently treating it as success.
* Security: users below Administrator (uploads mode) can create, upload, rename to, extract or edit only file types allowed in the Media Library; HTML, SVG and JS are refused unless the role has unfiltered_html, which prevents stored XSS against administrators.
* Security: health check markers are only printed for tokens issued by a running save request, so the plugin can no longer be detected or used to bypass page caches with ?flmngr_hc=.
* Security: the allowed roles setting accepts only existing roles and warns about roles that cannot upload files.
* File history: the History button in the editor lists the file's backups and recent actions (who did what and when); any backup can be compared with the editor and restored.
* Diff: the Changes button shows unsaved changes; changes are shown before saving (WordPress system files by default, configurable); a save conflict shows what changed on the server and offers to load the server version or overwrite.
* The editor shows who last changed the file and when.
* Warning before leaving the page with unsaved changes.
* Search in files: plain-text search inside the files of the current folder and its subfolders, with links to the matching lines.
