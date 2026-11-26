<?php
use app\service\InstallService;

if (!getenv('TEST_MYSQL_DSN')) { echo "Installer integration requires disposable MySQL\n"; return; }
require __DIR__.'/../app/service/InstallService.php';
$db = new PDO(getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root', getenv('TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$prefix = 'installer_ci_'.bin2hex(random_bytes(5)).'_';
$tables = static fn() => array_values(array_filter($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), static fn($name) => str_starts_with($name, $prefix)));
$install = static fn($publish) => InstallService::install($db, $prefix, "O'Brien", 'fixture-only', $publish);
$checks = 0;
function installCheck($ok, $message) { $GLOBALS['checks']++; if (!$ok) throw new RuntimeException($message); }
try {
    $db->exec("CREATE TABLE `{$prefix}domain` (marker INT)");
    $db->exec("INSERT INTO `{$prefix}domain` VALUES (42)");
    try { $install(static function () {}); throw new LogicException('Existing table was replaced'); }
    catch (RuntimeException $e) { installCheck(str_contains($e->getMessage(),'已有'), 'A conflicting table must stop installation'); }
    installCheck(count($tables()) === 1 && (int)$db->query("SELECT marker FROM `{$prefix}domain`")->fetchColumn() === 42, 'Existing rows remain intact');
    $db->exec("DROP TABLE `{$prefix}domain`");
    try { $install(static function () { throw new RuntimeException('fixture config write failure'); }); throw new LogicException('Expected installation failure'); }
    catch (RuntimeException $e) { installCheck($e->getMessage() === 'fixture config write failure' && !$tables(), 'Failed config publication leaves the prefix available for retry'); }
    $install(static function () {});
    $row = $db->query("SELECT username,password FROM `{$prefix}user`")->fetch(PDO::FETCH_ASSOC);
    installCheck($row['username'] === "O'Brien" && password_verify('fixture-only',$row['password']), 'Fresh installation binds the admin username and hashes the password');
} finally {
    foreach ($tables() as $name) $db->exec("DROP TABLE `$name`");
}
echo "Installer MySQL: $checks checks passed\n";
