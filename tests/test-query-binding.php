<?php
/**
 * Module, option and meta lookups bind their values, and the css and js routes
 * only serve published modules.
 *
 * Runs stand-alone, needs only PHP with pdo_sqlite:
 *
 *   php tests/test-query-binding.php
 *
 * The routing, controllers, library and wp_conn code are the real files. Only
 * the MySQL driver is replaced (SQLite in memory), and it records every query.
 * A route ends in exit(), so each request runs in its own PHP process.
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', 'stderr');

// ---------------------------------------------------------------------------
// Bootstrap
// ---------------------------------------------------------------------------
class SimpleMySQLi
{
	public static $queries = array();
	private static $pdo;
	private $rows = array();

	public function __construct(...$args)
	{
		if (self::$pdo) return;
		self::$pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
		self::$pdo->exec("
			create table wp_posts (ID integer, post_type text, post_name text, post_title text, post_content text, post_status text);
			create table wp_postmeta (post_id integer, meta_key text, meta_value text);
			create table wp_options (option_name text, option_value text);
			insert into wp_posts values (1, 'demo_module', 'a', 'A', 'REAL-MODULE-CODE', 'publish');
			insert into wp_posts values (2, 'other_module', 'other', 'Other', 'OTHER-CODE', 'publish');
			insert into wp_postmeta values (1, 'color', 'red'), (2, 'token', 'OTHER-META');
			insert into wp_options values ('known', 'known-value'), ('other', 'OTHER-OPTION');
		");
	}

	public function query($sql, $values = array())
	{
		if (stripos($sql, 'SET NAMES') === 0) return $this;
		self::$queries[] = array('sql' => trim(preg_replace('/\s+/', ' ', $sql)), 'values' => $values);
		$st = self::$pdo->prepare($sql);
		$st->execute($values);
		$this->rows = $st->fetchAll(PDO::FETCH_ASSOC);
		return $this;
	}

	public function fetchAll($type)
	{
		return $this->rows;
	}

	public function close()
	{
	}
}

function awx_bootstrap()
{
	$core = dirname(__DIR__);
	foreach (array(
		'IS_WP' => false, 'WP_DEBUG' => false, 'AWESOME_DEBUG' => false, 'DEVELOP_FOR_AWESOMEUI' => false,
		'USE_ENV_CACHE' => false, 'SET_ENV_CACHE' => false, 'SITE_URL' => 'http://example.test',
		'DB_HOST' => '', 'DB_USER' => '', 'DB_PASSWORD' => '', 'DB_NAME' => '',
		'AWESOME_PATH' => $core,
	) as $name => $value) {
		define($name, $value);
	}
	$GLOBALS['table_prefix'] = 'wp_';

	require_once $core . '/includes/aw2_library.php';
	require_once $core . '/includes/error_log.php';
	require_once $core . '/includes/awesome_flow.php';
	require_once $core . '/includes/awesome_app.php';
	require_once $core . '/includes/awesome-controllers.php';
	require_once $core . '/core-handlers/utils/clean.php';
	require_once $core . '/core-handlers/connectors/wp_conn.php';

	$ref = &aw2_library::get_array_ref();
	$ref['code_connections'] = array('#default' => array(
		'connection_service' => 'wp_conn', 'db_host' => '', 'db_user' => '', 'db_password' => '', 'db_name' => '', 'redis_db' => 0,
	));
	$ref['apps'] = array('demo' => array(
		'name' => 'Demo', 'slug' => 'demo', 'post_id' => 9,
		'collection' => array(
			'modules' => array('post_type' => 'demo_module'),
			// a rights module that does not exist: the app is public
			'config'  => array('post_type' => 'demo_config'),
		),
	));
}

// Child process: serve one request, then report the status and the queries.
// The app has no "rights" module, so check_rights() takes its no-WordPress exit.
if (($argv[1] ?? '') === '--request') {
	awx_bootstrap();
	ob_start();
	register_shutdown_function(function () {
		$body = ob_get_clean();
		echo json_encode(array('status' => http_response_code() ?: 200, 'body' => $body, 'queries' => SimpleMySQLi::$queries));
	});
	$query = new stdClass();
	$query->request = $argv[2];
	$query->query_vars = array();
	awesome_flow::app_takeover($query);
	exit;
}

awx_bootstrap();

// ---------------------------------------------------------------------------
// Harness
// ---------------------------------------------------------------------------
$passed = 0;
$failed = 0;

function assert_true($cond, $msg)
{
	global $passed, $failed;
	if ($cond) {
		$passed++;
		echo "  [PASS] $msg\n";
	} else {
		$failed++;
		echo "  [FAIL] $msg\n";
	}
}

/** $path as in the browser, still URL encoded. WordPress strips the outer slashes. */
function request($path)
{
	$cmd = array(PHP_BINARY, __FILE__, '--request', trim($path, '/'));
	$p   = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	proc_close($p);
	$res = json_decode($out, true);
	if (!is_array($res)) {
		echo "  request failed: $out\n$err\n";
		exit(1);
	}
	return $res;
}

/** Run $fn and return array(result, queries it sent). */
function capture($fn)
{
	SimpleMySQLi::$queries = array();
	try {
		$result = $fn();
	} catch (Throwable $e) {
		$result = get_class($e);
	}
	return array($result, SimpleMySQLi::$queries);
}

function sql_of($queries)
{
	return array_column($queries, 'sql');
}

// ---------------------------------------------------------------------------
echo "1. Requests\n";
// ---------------------------------------------------------------------------
foreach (array('js', 'css') as $route) {
	$ok = request("/demo/$route/a/");
	assert_true($ok['status'] === 200 && $ok['body'] === 'REAL-MODULE-CODE', "$route: a real module is still served");

	$r = request("/demo/$route/" . rawurlencode("it's") . '/');
	assert_true(count($r['queries']) > 0 && strpos(implode("\n", sql_of($r['queries'])), "it's") === false, "$route: the name is not in the SQL text");
	assert_true($r['status'] === 404, "$route: a name with a quote answers 404");

	$r = request("/demo/$route/no-such-module/");
	assert_true($r['status'] === 404 && strpos($r['body'], 'no-such-module') === false, "$route: unknown module answers 404");
	$r = request("/demo/$route/");
	assert_true($r['status'] === 404, "$route: missing module name answers 404");
}

// ---------------------------------------------------------------------------
echo "2. Each lookup, without the 404 check in front\n";
// ---------------------------------------------------------------------------
$conn    = array('connection' => '#default');
$lookups = array(
	'wp_conn module.get: module'         => fn($v) => \aw2\wp_conn\module\get($conn + array('post_type' => 'demo_module', 'module' => $v)),
	'wp_conn module.get: post_type'      => fn($v) => \aw2\wp_conn\module\get($conn + array('post_type' => $v, 'module' => 'a')),
	'wp_conn module.meta: module'        => fn($v) => \aw2\wp_conn\module\meta($conn + array('post_type' => 'demo_module', 'module' => $v)),
	'wp_conn module.meta: post_type'     => fn($v) => \aw2\wp_conn\module\meta($conn + array('post_type' => $v, 'module' => 'a')),
	'wp_conn collection.get: post_type'  => fn($v) => \aw2\wp_conn\collection\get($conn + array('post_type' => $v)),
	'wp_conn collection.list: post_type' => fn($v) => \aw2\wp_conn\collection\_list($conn + array('post_type' => $v)),
	'aw2_library::post_exists: slug'     => fn($v) => aw2_library::post_exists($v, 'demo_module'),
	'aw2_library::post_exists: type'     => fn($v) => aw2_library::post_exists('a', $v),
	'aw2_library::get_option'            => fn($v) => aw2_library::get_option($v),
	'aw2_library::get_post_meta'         => fn($v) => aw2_library::get_post_meta($v),
);
foreach ($lookups as $name => $fn) {
	list(, $plain) = capture(fn() => $fn('zz'));
	list($result, $quoted) = capture(fn() => $fn("it's"));
	assert_true(sql_of($plain) === sql_of($quoted) && count($quoted) === 1, "$name: same SQL text for any value");
	assert_true(empty($result), "$name: finds nothing");
}

// ---------------------------------------------------------------------------
echo "3. Normal lookups return what they did before\n";
// ---------------------------------------------------------------------------
$m = \aw2\wp_conn\module\get($conn + array('post_type' => 'demo_module', 'module' => 'a'));
assert_true($m['code'] === 'REAL-MODULE-CODE' && $m['module'] === 'a' && $m['post_type'] === 'demo_module', 'module.get finds the module');
assert_true($m['id'] === '1', 'module.get keeps the ID a string');
assert_true(\aw2\wp_conn\module\meta($conn + array('post_type' => 'demo_module', 'module' => 'a')) === array('color' => 'red'), 'module.meta reads the meta');
assert_true(array_keys(\aw2\wp_conn\collection\get($conn + array('post_type' => 'demo_module'))) === array('a'), 'collection.get lists the modules');
$list = \aw2\wp_conn\collection\_list($conn + array('post_type' => 'demo_module'));
assert_true(count($list) === 1 && $list[0]['ID'] === '1', 'collection.list lists the modules, ID a string');
assert_true(aw2_library::post_exists('a', 'demo_module') === true, 'post_exists finds the post');
assert_true(aw2_library::get_option('known') === array(array('option_value' => 'known-value')), 'get_option reads the option');
assert_true(aw2_library::get_post_meta(1, 'color') === 'red', 'get_post_meta reads the meta');

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
