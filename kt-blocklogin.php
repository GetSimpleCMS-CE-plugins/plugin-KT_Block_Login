<?php
if(!defined('IN_GS')){ die('you cannot load this page directly.'); }

$ktpluginid = basename(__FILE__, ".php");

# add in this plugin's language file
i18n_merge($ktpluginid) || i18n_merge($ktpluginid, 'en_US');

define('KTBLOCKFILE', GSDATAOTHERPATH.'logs/ktblocklogin.data.php'); // attempts per IP
define('KTMAXTRIES', 3);
define('KTBANTIME', 3600); // seconds

register_plugin(
	$ktpluginid,
	i18n_r($ktpluginid.'/LANG_Title'),
	'2.5',
	'MWK, risingisland, bhamann',
	'https://github.com/GetSimpleCMS-CE-plugins/plugin-KT_Block_Login',
	sprintf(i18n_r($ktpluginid.'/LANG_Description'), ceil(KTBANTIME / 3600), KTMAXTRIES),
	'support',
	'kt_blocklogin_display'
);

add_action('successful-login-start', 'kt_before_login'); // runs before the core checks the password
add_action('successful-login-end', 'kt_after_login');    // runs only after a successful login
add_action('index-login', 'kt_login_message');          // message above the login form
add_action('support-sidebar', 'createSideMenu', array($ktpluginid, i18n_r($ktpluginid.'/LANG_Settings')));

// Text from this plugin's language file.
function kt_text($key) {
	return i18n_r('kt-blocklogin/'.$key);
}

// Read, change and write the data file under an exclusive lock.
function kt_update($callback) {
	$fh = @fopen(KTBLOCKFILE, 'c+');
	if (!$fh) return null; // not writable: do not lock out the admin
	flock($fh, LOCK_EX);
	$parts = explode("\n", stream_get_contents($fh), 2);
	$data = isset($parts[1]) ? json_decode($parts[1], true) : array();
	if (!is_array($data)) $data = array();
	foreach ($data as $ip => $e) { // drop expired entries
		if (time() - $e['last'] >= KTBANTIME) unset($data[$ip]);
	}
	$result = $callback($data);
	rewind($fh);
	ftruncate($fh, 0);
	fwrite($fh, "<?php die(); ?>\n".json_encode($data));
	flock($fh, LOCK_UN);
	fclose($fh);
	return $result;
}

// The plugin never checks the password itself, that is the job of the core.
function kt_before_login() {
	$ip = $_SERVER['REMOTE_ADDR'];
	$blocked = kt_update(function (&$data) use ($ip) {
		$count = isset($data[$ip]) ? $data[$ip]['count'] : 0;
		if ($count >= KTMAXTRIES) return true;
		$data[$ip] = array('count' => $count + 1, 'last' => time());
		return false;
	});
	// Backup reset.
	if (!$blocked) register_shutdown_function('kt_check_success');
	if ($blocked) {
		header('HTTP/1.1 429 Too Many Requests');
		header('Content-Type: text/html; charset=utf-8');
		die('<!DOCTYPE html><meta name="viewport" content="width=device-width, initial-scale=1">'
			.'<div style="max-width:30em;margin:4em auto;padding:1.5em;border:2px solid #c00;font-family:sans-serif">'
			.'<h2>'.kt_text('Login_locked').'</h2><p>'
			.sprintf(kt_text('Login_locked_message'), ceil(KTBANTIME / 3600)).'</p></div>');
	}
}

// Only reached after a submitted form if the login did not succeed.
function kt_login_message() {
	if (!isset($_POST['submitted']) || empty($_POST['userid']) || empty($_POST['pwd'])) return;
	$ip = $_SERVER['REMOTE_ADDR'];
	$count = kt_update(function (&$data) use ($ip) { return isset($data[$ip]) ? $data[$ip]['count'] : 0; });
	if ($count === null) return;
	$left = max(0, KTMAXTRIES - $count);
	$text = $left > 0
		? sprintf(kt_text('Login_failed_left'), $left)
		: sprintf(kt_text('Login_failed_locked'), ceil(KTBANTIME / 3600));
	echo '<p role="alert" style="padding:10px;border:2px solid #c00;background:#fee;color:#900">'.$text.'</p>';
}

function kt_after_login() {
	$ip = $_SERVER['REMOTE_ADDR'];
	kt_update(function (&$data) use ($ip) { unset($data[$ip]); });
}

// $authenticated is set by the core only when the password was correct.
function kt_check_success() {
	if (isset($GLOBALS['authenticated']) && $GLOBALS['authenticated'] === true) kt_after_login();
}

// Handle the reset buttons on the admin page.
function kt_handle_reset() {
	if (!isset($_POST['kt_reset']) && !isset($_POST['kt_reset_all'])) return;
	$nonce = isset($_POST['nonce']) ? $_POST['nonce'] : '';
	$done = false;
	if (check_nonce($nonce, 'kt_reset', 'kt-blocklogin')) {
		$all = isset($_POST['kt_reset_all']);
		$ip = isset($_POST['kt_reset']) ? (string)$_POST['kt_reset'] : '';
		$done = kt_update(function (&$data) use ($all, $ip) {
			if ($all) $data = array();
			else unset($data[$ip]);
			return true;
		});
	}
	echo '<p role="status"><strong>'.kt_text($done ? 'Reset_done' : 'Reset_failed').'</strong></p>';
}

function kt_blocklogin_display() {
	echo '<h3>'.kt_text('LANG_Settings').'</h3>';
	kt_handle_reset();
	$rows = kt_update(function (&$data) { return $data; });
	echo '<form method="post" action="load.php?id=kt-blocklogin">'
		.'<input type="hidden" name="nonce" value="'.get_nonce('kt_reset', 'kt-blocklogin').'">'
		.'<table><tr><th>'.kt_text('Col_ip').'</th><th>'.kt_text('Col_attempts')
		.'</th><th>'.kt_text('Col_state').'</th><th>'.kt_text('Col_last').'</th><th></th></tr>';
	if (!$rows) echo '<tr><td colspan="5">'.kt_text('Nothing_found').'</td></tr>';
	foreach ((array)$rows as $ip => $e) {
		echo '<tr><td>'.htmlspecialchars($ip).'</td><td>'.(int)$e['count'].'</td><td>'
			.kt_text($e['count'] >= KTMAXTRIES ? 'State_blocked' : 'State_not_blocked').'</td><td>'.date(kt_text('Date_format'), $e['last']).'</td>'
			.'<td><button type="submit" name="kt_reset" value="'.htmlspecialchars($ip).'">'.kt_text('Btn_reset').'</button></td></tr>';
	}
	echo '</table>';
	if ($rows) echo '<p><button type="submit" name="kt_reset_all" value="1">'.kt_text('Btn_reset_all').'</button></p>';
	echo '</form>';
	// diagnostics
	clearstatcache();
	$yes = kt_text('Yes');
	$no = kt_text('No');
	$info = array(
		'Diag_file' => KTBLOCKFILE,
		'Diag_file_exists' => file_exists(KTBLOCKFILE) ? $yes : $no,
		'Diag_file_writable' => is_writable(KTBLOCKFILE) ? $yes : $no,
		'Diag_folder_exists' => is_dir(dirname(KTBLOCKFILE)) ? $yes : $no,
		'Diag_folder_writable' => is_writable(dirname(KTBLOCKFILE)) ? $yes : $no,
		'Diag_rw_test' => kt_text($rows === null ? 'Test_failed' : 'Test_ok'),
		'Diag_your_ip' => $_SERVER['REMOTE_ADDR'],
	);
	echo '<h4>'.kt_text('Diagnostics').'</h4><ul>';
	foreach ($info as $k => $v) echo '<li>'.kt_text($k).': '.htmlspecialchars($v).'</li>';
	echo '</ul>';
}
