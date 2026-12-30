<?php
// Exercise the real entry point with a minimal WordPress API stub. No site/DB/network access.
define('ABSPATH', __DIR__.'/');
$GLOBALS['hooks'] = [];
$GLOBALS['admin'] = true;
function plugin_dir_path($f) { return dirname($f).'/'; }
function plugin_dir_url($f) { return 'https://example.invalid/plugins/file-editor/'; }
function plugin_basename($f) { return basename(dirname($f)).'/'.basename($f); }
function add_action($h,$cb,$p=10,$a=1) { $GLOBALS['hooks'][$h][]=$cb; }
function add_filter($h,$cb,$p=10,$a=1) { add_action($h,$cb,$p,$a); }
function register_activation_hook($f,$cb) { $GLOBALS['activation']=$cb; }
function shortcode_exists($n) { return false; }
function add_shortcode($n,$cb) { $GLOBALS['shortcode']=$cb; }
function is_admin() { return true; }
function is_multisite() { return false; }
function current_user_can($cap) { return $GLOBALS['admin']; }
function is_super_admin() { return false; }
function apply_filters($f,$v) { return $v; }
function current_time($format) { return '20261230-150600'; }
function __($s,$d='') { return $s; }
function get_allowed_mime_types() { return ['jpg|jpeg'=>'image/jpeg','txt'=>'text/plain']; }
function wp_get_mime_types() { return ['jpg|jpeg'=>'image/jpeg','txt'=>'text/plain','html'=>'text/html','js'=>'text/javascript']; }
function wp_check_filetype($name,$allowed) { $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION)); foreach ($allowed as $k=>$v) { if(in_array($ext,explode('|',$k),true)) return ['ext'=>$ext,'type'=>$v]; } return ['ext'=>false,'type'=>false]; }
function get_option($k,$d=false) { return $d; }
function load_plugin_textdomain($domain,$deprecated,$dir) { $GLOBALS['localeDir']=$dir; }
class WP_Error { private $code; public function __construct($c,$msg=''){$this->code=$c;} public function get_error_code(){return $this->code;} }
function is_wp_error($v){return $v instanceof WP_Error;}
require dirname(__DIR__).'/file-editor.php';
$checks=0;
function check($v,$m) { global $checks; if(!$v)throw new RuntimeException($m); $checks++; }
check(FILE_EDITOR_VERSION==='1.40','Version');
check(file_editor_get_default_options()['backups_per_file']===0,'No retention by default');
foreach($GLOBALS['hooks']['plugins_loaded'] as $cb) $cb();
foreach(['update_plugins_github.com','plugins_api','wp_ajax_file_editor_history_list','wp_ajax_file_editor_backup_read','wp_ajax_file_editor_search_content','wp_ajax_file_editor_recent_files','wp_ajax_file_editor_file_index','heartbeat_received','simple_history/add_custom_logger','admin_post_file_editor_save_settings'] as $hook) check(!empty($GLOBALS['hooks'][$hook]),'Missing hook '.$hook);
foreach($GLOBALS['hooks']['after_setup_theme'] as $cb) $cb();
check(substr($GLOBALS['localeDir'],-10)==='/languages','WordPress localization registration');
foreach($GLOBALS['hooks']['admin_init'] as $cb) check(is_array($cb),'No destructive upgrade callback');
class FixtureSecurity extends FILE_EDITOR_Security {
    public $root; public $limit=0; public $logged=[];
    public function get_root_dir(){return $this->root;}
    public function get_backup_dir($ensure=true){return $this->root.'/backup';}
    public function get_options(){return ['backups_per_file'=>$this->limit];}
    public function user_has_access(){return true;}
    public function log_action($action,$target,$details='',$extra=[]){$this->logged[]=$action;}
}
$dir=sys_get_temp_dir().'/file-editor-merge-'.bin2hex(random_bytes(8)); mkdir($dir,0700); mkdir($dir.'/backup',0700);
try {
 $sec=new FixtureSecurity();$sec->root=$dir; $f=$dir.'/source.txt';
 for($i=0;$i<12;$i++){file_put_contents($f,'source-'.$i);check($sec->create_protected_backup($f),'Create unique backup');}
 $list=$sec->list_backups($f);check(count($list)===12,'Same-second backups retained');
 check($sec->read_backup($f,$list[0]['id'])==='source-11','Newest first');
 check($sec->read_backup($f,$list[11]['id'])==='source-0','Original preserved');
 check($sec->prune_all_backups()===0 && count($sec->list_backups($f))===12,'Unlimited retains history');
 check(is_wp_error($sec->read_backup($f,'../source.txt')),'Reject traversal');
 $sec->limit=3;check($sec->prune_all_backups()===9,'Explicit limit prunes only excess');
 check(count($sec->list_backups($f))===3 && $sec->read_backup($f,$sec->list_backups($f)[0]['id'])==='source-11','Newest versions preserved');
 $GLOBALS['admin']=false; check(!$sec->user_can_view_history(),'Restricted roles cannot view history');
 check((new FILE_EDITOR_History($sec))->get_last_edit('/source.txt')===null,'History has no cross-scope leak');
 check($sec->is_allowed_type_for_current_user('image.jpg'),'Allowed image');
 check(!$sec->is_allowed_type_for_current_user('image.php.jpg'),'Reject executable inner extension');
 check(!$sec->is_allowed_type_for_current_user('image.html.jpg'),'Reject forbidden inner MIME');
 $GLOBALS['admin']=true;check($sec->user_can_view_history(),'Administrator retains history');
} finally {foreach(glob($dir.'/backup/*') as $p)unlink($p);rmdir($dir.'/backup');unlink($dir.'/source.txt');rmdir($dir);}
// Standard .mo and JS JSON files must ship, with the new backup label present.
$base=dirname(__DIR__).'/languages/';$mo=file_get_contents($base.'file-editor-ru_RU.mo');check(strpos($mo,'0 keeps all backups;')!==false && strpos($mo,'Редактор файлов')!==false,'Russian MO');
$js=json_decode(file_get_contents($base.'file-editor-ru_RU-'.md5('assets/js/flmngr-wp-admin.js').'.json'),true);check(is_array($js['locale_data']['messages']??null) && count($js['locale_data']['messages'])>100,'JS translation catalog');
echo "Merge checks: $checks passed.\n";
