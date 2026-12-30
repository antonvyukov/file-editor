<?php
// Isolated updater contract test: no WordPress database or network access.
define('ABSPATH', __DIR__ . '/');
define('FILE_EDITOR_PLUGIN_FILE', '/example/wp-content/plugins/file-editor/file-editor.php');
define('HOUR_IN_SECONDS', 3600);
define('MINUTE_IN_SECONDS', 60);
$GLOBALS['hooks'] = [];
$GLOBALS['cache'] = false;
$GLOBALS['ttl'] = 0;
$GLOBALS['requests'] = 0;
$GLOBALS['http'] = [];
function add_filter($hook, $callback, $priority, $argc) { $GLOBALS['hooks'][$hook] = [$callback, $priority, $argc]; }
function plugin_basename($path) { return basename(dirname($path)) . '/' . basename($path); }
function get_site_transient($key) { if ($key !== 'file_editor_github_release') throw new Exception('Wrong cache key'); return $GLOBALS['cache']; }
function set_site_transient($key, $value, $ttl) { $GLOBALS['cache'] = $value; $GLOBALS['ttl'] = $ttl; }
function wp_remote_get($url, $args) { if ($url !== 'https://api.github.com/repos/antonvyukov/file-editor/releases/latest') throw new Exception('Wrong endpoint'); $GLOBALS['requests']++; return $GLOBALS['http']; }
function is_wp_error($r) { return $r === false; }
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function esc_html($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function wpautop($s) { return '<p>' . $s . '</p>'; }
require __DIR__ . '/../includes/class-file-editor-updater.php';
$checks = 0;
function check($ok, $message) { global $checks; if (!$ok) throw new RuntimeException($message); $checks++; }
function respond($body, $code = 200) { $GLOBALS['cache'] = false; $GLOBALS['http'] = ['code' => $code, 'body' => json_encode($body)]; }
$u = new FILE_EDITOR_Updater(); $u->register_hooks();
check(isset($GLOBALS['hooks']['update_plugins_github.com'], $GLOBALS['hooks']['plugins_api']), 'WordPress hooks');
$installed = ['Version'=>'1.40','RequiresWP'=>'6.0','RequiresPHP'=>'7.4'];
$file = plugin_basename(FILE_EDITOR_PLUGIN_FILE);
$package = 'https://github.com/antonvyukov/file-editor/releases/download/v1.41/file-editor-1.41.zip';
$release = ['draft'=>false,'prerelease'=>false,'tag_name'=>'v1.41','published_at'=>'2026-12-30T00:00:00Z','body'=>'<script>alert(1)</script>','assets'=>[['name'=>'file-editor-1.41.zip','browser_download_url'=>$package,'state'=>'uploaded']]];
respond($release);
check($u->check_update('unrelated', $installed, 'something/another.php') === 'unrelated' && $GLOBALS['requests'] === 0, 'Preserve other plugins');
$update = $u->check_update(false, $installed, $file);
check($update['version'] === '1.41' && $update['package'] === $package && version_compare($update['version'], $installed['Version'], '>'), 'Correct update package');
check($GLOBALS['ttl'] === HOUR_IN_SECONDS, 'One-hour cache');
$info = $u->plugin_info(false, 'plugin_information', (object)['slug'=>'file-editor']);
check($info->download_link === $package && strpos($info->sections['changelog'], '<script>') === false, 'Details and escaped notes');
check($GLOBALS['requests'] === 1, 'Shared cached release');
check($u->plugin_info('unchanged','plugin_information',(object)['slug'=>'custom-facet-filter']) === 'unchanged','Other plugin info');
foreach (['draft','prerelease'] as $flag) { $bad=$release; $bad[$flag]=true; respond($bad); check($u->check_update(false,$installed,$file)===false, 'Reject '.$flag); }
$invalids = [array_merge($release,['tag_name'=>'v1.41-beta']),array_merge($release,['assets'=>[]]),array_merge($release,['assets'=>[['name'=>'file-editor-1.41.zip','browser_download_url'=>'https://example.org/payload.zip','state'=>'uploaded']]]),array_merge($release,['assets'=>[['name'=>'file-editor-1.41.zip','browser_download_url'=>$package,'state'=>'new']]])];
foreach ($invalids as $bad) { respond($bad); check($u->check_update(false,$installed,$file)===false, 'Reject invalid metadata'); }
respond([],403); $before=$GLOBALS['requests'];
check($u->check_update(false,$installed,$file)===false && $GLOBALS['ttl']===15*MINUTE_IN_SECONDS, 'HTTP error failure cache');
check($u->check_update(false,$installed,$file)===false && $GLOBALS['requests']===$before+1, 'No repeated failed HTTP request');
echo "Updater: $checks checks passed\n";
