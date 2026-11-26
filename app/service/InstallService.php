<?php
namespace app\service;

use PDO;
use RuntimeException;

/** Build a fresh schema privately and publish it without replacing existing tables. */
class InstallService
{
    public static function install(PDO $db, string $prefix, string $user, string $password, callable $publish): void
    {
        $schema = file_get_contents(__DIR__.'/../sql/install.sql');
        $features = file_get_contents(__DIR__.'/../sql/features.sql');
        preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?`dnsmgr_(\w+)`/', $schema."\n".$features, $matches);
        if (!preg_match('/\A[a-zA-Z0-9_]*\z/D', $prefix) || mb_strlen($prefix) + max(array_map('strlen', $matches[1])) > 64) {
            throw new RuntimeException('表前缀含无效字符或过长');
        }
        $existing = array_flip($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
        foreach ($matches[1] as $name) {
            if (isset($existing[$prefix.$name])) throw new RuntimeException('目标数据库已有同名前缀的项目表，请核对数据库或选择空闲前缀');
        }

        $stage = 'install_'.bin2hex(random_bytes(8)).'_';
        $created = [];
        try {
            foreach (explode(';', $schema) as $sql) {
                $sql = trim($sql);
                if ($sql === '') continue;
                $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TABLE', $sql);
                $db->exec(str_replace('`dnsmgr_', '`'.$stage, $sql));
                if (preg_match('/^CREATE TABLE `dnsmgr_(\w+)`/', $sql, $match)) $created[] = $match[1];
            }
            $db->prepare("INSERT INTO `{$stage}config` (`key`, `value`) VALUES ('sys_key', ?)")->execute([bin2hex(random_bytes(32))]);
            $db->prepare("INSERT INTO `{$stage}user` (username,password,level,regtime,lasttime,status) VALUES (?,?,2,NOW(),NOW(),1)")
                ->execute([$user, password_hash($password, PASSWORD_DEFAULT)]);

            $rename = static function ($from, $to) use ($db, $created) {
                $pairs = array_map(static fn($name) => "`$from$name` TO `$to$name`", $created);
                $db->exec('RENAME TABLE '.implode(', ', $pairs));
            };
            $rename($stage, $prefix);
            try { $publish(); }
            catch (\Throwable $e) { $rename($prefix, $stage); throw $e; }
            $created = [];
        } finally {
            if ($created) {
                $names = array_map(static fn($name) => "`$stage$name`", $created);
                $db->exec('DROP TABLE IF EXISTS '.implode(', ', $names));
            }
        }
    }
}
