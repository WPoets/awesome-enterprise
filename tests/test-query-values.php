<?php
/**
 * Values are stored and logged as given: hashids binds them, and the comment
 * added to every mysqli.* query keeps them as plain text.
 *
 * Runs stand-alone, needs only PHP with pdo_sqlite:
 *
 *   php tests/test-query-values.php
 *
 * The library and handlers are the real files. The MySQL driver (SQLite in
 * memory) and the Hashids package are replaced.
 */

namespace Hashids {
	class Hashids
	{
		public function encode($id)
		{
			return 'h' . $id;
		}

		public function decode($hash)
		{
			return array((int) substr($hash, 1));
		}
	}
}

namespace {

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

class SimpleMySQLi
{
	private static $pdo;
	private $rows = array();

	public function __construct(...$args)
	{
		if (self::$pdo) return;
		self::$pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
		self::$pdo->exec('create table wp_options (option_id integer primary key, option_name text, option_value text, autoload text)');
	}

	public function query($sql, $values = array())
	{
		if (stripos($sql, 'SET NAMES') === 0) return $this;
		$st = self::$pdo->prepare($sql);
		$st->execute($values);
		$this->rows = $st->fetchAll(PDO::FETCH_ASSOC);
		return $this;
	}

	public function fetchAll($type)
	{
		return $this->rows;
	}

	public function insertId()
	{
		return (int) self::$pdo->lastInsertId();
	}
}

foreach (array('DB_HOST', 'DB_USER', 'DB_PASSWORD', 'DB_NAME') as $name) define($name, '');
define('IS_WP', false);
define('DEVELOP_FOR_AWESOMEUI', false);
define('SITE_URL', 'http://example.test');

$core = dirname(__DIR__);
require_once $core . '/includes/aw2_library.php';
require_once $core . '/core-handlers/database/mysqli.php';
require_once $core . '/core-handlers/utils/hashids.php';

$failed = 0;
function assert_true($cond, $msg)
{
	global $failed;
	if (!$cond) $failed++;
	echo ($cond ? '  [PASS] ' : '  [FAIL] ') . "$msg\n";
}

foreach (array('plain', "it's", '{"a":"b"}', '[a.b]', '') as $value) {
	try {
		$hash  = \aw2\hashids\set(array('value' => $value));
		$reply = \aw2\hashids\get(array('hash' => $hash));
	} catch (Throwable $e) {
		$reply = array('status' => get_class($e));
	}
	assert_true($reply === array('status' => 'success', 'value' => $value), 'hashids keeps the value: ' . json_encode($value));
}

foreach (array('user@example.test', 'a*b@example.test') as $email) {
	aw2_library::set('app.user.email', $email);
	$sql = \aw2\mysqli\add_comment_to_sql('SELECT 1');
	assert_true(substr_count($sql, '*') === 4 && strpos($sql, 'SELECT 1') !== false, "query comment is well formed: $email");
}

echo $failed ? "\n$failed failed\n" : "\nall passed\n";
exit($failed ? 1 : 0);

}
