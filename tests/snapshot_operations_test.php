<?php
/** Verify the read-only snapshot and operations responses using real ThinkPHP queries. */
use app\controller\Domain;
use app\controller\Operations;
use think\facade\Db;

$root = dirname(__DIR__);
$vendor = getenv('DNSMGR_COMPOSER_VENDOR') ?: $root.'/vendor';
if (!is_file($vendor.'/autoload.php')) { echo "Snapshot/operations tests require Composer\n"; return; }
require $vendor.'/autoload.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'POST';
$app = new think\App($root.'/');
$app->setRuntimePath(sys_get_temp_dir().'/dnsmgr-snapshot-test-'.bin2hex(random_bytes(6)).'/');
$app->initialize();
set_exception_handler(static function(Throwable $e){ echo (string)$e; exit(1); });
$app->config->set(['default'=>'sqlite','connections'=>['sqlite'=>['type'=>'sqlite','database'=>':memory:','prefix'=>'t_']]],'database');
foreach ([
    'domain(id INTEGER PRIMARY KEY, name TEXT, aid INTEGER, thirdid TEXT)',
    'account(id INTEGER PRIMARY KEY, type TEXT, config TEXT)',
    'dns_snapshot(id INTEGER PRIMARY KEY, did INTEGER, records TEXT)',
    'cert_order(id INTEGER PRIMARY KEY, fullchain TEXT, expiretime TEXT)',
    'cert_deploy(id INTEGER PRIMARY KEY, oid INTEGER, status INTEGER, remark TEXT, info TEXT, lasttime TEXT)',
    'notification_job(id INTEGER PRIMARY KEY, status INTEGER, attempts INTEGER, nexttime INTEGER, error TEXT)'
] as $schema) Db::execute('CREATE TABLE t_'.$schema);

$checks = 0;
function snapshotCheck($ok, $msg) {
    $GLOBALS['checks']++;
    if (!$ok) throw new RuntimeException($msg);
}
Db::name('account')->insert(['id'=>1,'type'=>'dynv6','config'=>'{"token":"fixture"}']);
Db::name('domain')->insert(['id'=>1,'aid'=>1,'thirdid'=>'fixture-zone','name'=>'one.example']);
$record = ['RecordId'=>'a','Name'=>'www','Type'=>'A','TTL'=>'300','Value'=>'192.0.2.1'];
foreach ([[1,1,[$record,$record]], [2,1,[$record]], [3,2,[$record]]] as [$id,$did,$records]) {
    Db::name('dns_snapshot')->insert(['id'=>$id,'did'=>$did,'records'=>json_encode($records)]);
}
$request = $app->request;
$request->user = ['type'=>'user','level'=>1,'id'=>2,'permission'=>['one.example']];
$request->isApi = false;
$request->withRoute(['id'=>1]);
$domain = new Domain($app);
$history = static function ($id, $base = 0) use ($request, $domain) {
    $request->withPost(['snapshotid'=>$id,'compare_from'=>$base]);
    return $domain->record_history_data()->getData();
};
snapshotCheck($history(2)['data'] === [$record], 'The existing detail response retains all fields');
$diff = $history(2, 1)['data'];
snapshotCheck($diff['removed_count'] === 1 && $diff['added_count'] === 0 && $diff['removed'][0]['Value'] === $record['Value'], 'Comparison preserves multiplicity and direction');
snapshotCheck($history(2, 3)['code'] === -1 && $history(3, 1)['code'] === -1, 'Both snapshot IDs must belong to the authorized zone');
$request->user = ['type'=>'user','level'=>2,'id'=>1];
$cert = require __DIR__.'/fixtures/tls-example.php';
Db::name('cert_order')->insert(['id'=>10,'fullchain'=>$cert,'expiretime'=>'2030-01-01']);
foreach ([1=>10,2=>10,3=>11] as $id=>$oid) Db::name('cert_deploy')->insert(['id'=>$id,'oid'=>$oid,'status'=>1,'remark'=>'deployment','info'=>'{}']);
$ops = new Operations($app);
$request->withPost(['panel'=>'matrix']);
$rows = $ops->data()->getData()['rows'];
snapshotCheck(count($rows) === 3 && $rows[0]['expected_sha256'] === null, 'Missing order does not hide a deployment');
snapshotCheck($rows[1]['expected_sha256'] === app\service\CertVerificationService::fingerprint($cert) && $rows[1]['expected_sha256'] === $rows[2]['expected_sha256'] && !isset($rows[1]['fullchain']), 'Shared orders return only the computed fingerprint');
Db::name('notification_job')->insert(['id'=>1,'status'=>-1,'attempts'=>8,'nexttime'=>0,'error'=>'fixture']);
$request->withPost(['id'=>1,'action'=>'notification_retry']);
snapshotCheck($ops->operation()->getData()['code'] === 0 && $ops->operation()->getData()['code'] === -1, 'A stale retry cannot report that another retry was scheduled');
echo "Snapshot/operations controllers: $checks checks passed\n";
