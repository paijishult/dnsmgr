<?php

namespace app\controller;

use app\BaseController;
use app\lib\SecureFiles;
use app\service\InstallService;
use PDO;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Request;
use think\facade\View;

class Install extends BaseController
{
    public function index()
    {
        $envFile = app()->getRootPath().'.env';
        $configured = is_file($envFile);
        if ($configured && (checkTableExists('config') || checkTableExists('user') || checkTableExists('domain'))) {
            return '当前已经安装成功，如果需要重新安装，请手动删除根目录.env文件';
        }
        if (!Request::isPost()) {
            View::assign('dbconfig', $configured ? '1' : '0');
            return view();
        }

        $lock = fopen(app()->getRuntimePath().'install.lock', 'c');
        if (!$lock) return json(['code'=>0,'msg'=>'安装目录不可写']);
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) throw new \RuntimeException('安装正在进行，请稍后重试');
            if (!$configured && is_file($envFile)) throw new \RuntimeException('数据库配置已更新，请刷新安装页');
            $user = input('post.admin_username', '', 'trim');
            $password = input('post.admin_password', '');
            if (!is_string($user) || $user === '' || !is_string($password) || $password === '') throw new \RuntimeException('请填写管理员账号与密码');
            $configData = null;
            if ($configured) {
                $prefix = env('database.prefix', 'dnsmgr_');
                $db = Db::connect()->connect();
            } else {
                $host = input('post.mysql_host', '', 'trim');
                $port = input('post.mysql_port/d', 3306);
                $database = input('post.mysql_name', '', 'trim');
                $dbUser = input('post.mysql_user', '', 'trim');
                $dbPassword = input('post.mysql_pwd', '');
                $prefix = input('post.mysql_prefix', 'dnsmgr_', 'trim');
                $values = ['dbhost'=>$host,'dbport'=>(string)$port,'dbname'=>$database,'dbuser'=>$dbUser,'dbpwd'=>$dbPassword,'dbprefix'=>$prefix];
                foreach ($values as $key=>$value) {
                    if (!is_string($value) || ($key !== 'dbprefix' && $value === '') || strpbrk($value, "\r\n") !== false || str_contains($value, "\0")) {
                        throw new \RuntimeException('数据库配置为空或包含无效字符');
                    }
                }
                if ($port < 1 || $port > 65535 || str_contains($host.$database, ';')) throw new \RuntimeException('数据库连接参数无效');
                $tokens = [];
                foreach ($values as $key=>$value) $tokens['{'.$key.'}'] = '"'.$value.'"';
                $configData = strtr(file_get_contents(app()->getRootPath().'.example.env'), $tokens);
                $parsed = @parse_ini_string($configData, true, INI_SCANNER_RAW);
                $expected = ['HOSTNAME'=>$host,'HOSTPORT'=>(string)$port,'DATABASE'=>$database,'USERNAME'=>$dbUser,'PASSWORD'=>$dbPassword,'PREFIX'=>$prefix];
                foreach ($expected as $key=>$value) {
                    if (($parsed['DATABASE'][$key] ?? null) !== $value) throw new \RuntimeException('数据库配置无法保存为有效的 .env');
                }
                $db = new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4", $dbUser, $dbPassword);
            }
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            InstallService::install($db, $prefix, $user, $password, static function () use ($configData, $envFile) {
                if ($configData !== null) SecureFiles::write($envFile, $configData);
            });
            Cache::clear();
            return json(['code'=>1,'msg'=>'安装完成！']);
        } catch (\Throwable $e) {
            $msg = $e instanceof \PDOException ? '数据库操作失败，请核对连接信息、表权限与目标前缀（'.$e->getCode().'）' : $e->getMessage();
            return json(['code'=>0,'msg'=>$msg]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
