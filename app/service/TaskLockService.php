<?php
namespace app\service;

/** MySQL session locks survive transactions and cannot be stolen from a live worker. */
class TaskLockService
{
    private $connection;
    private $name;
    private $held = false;

    public function __construct($connection, string $resource)
    {
        $this->connection = $connection;
        $database = (string)config('database.connections.mysql.database', '');
        $prefix = (string)config('database.connections.mysql.prefix', '');
        $this->name = 'dnsmgr:' . substr(hash('sha256', $database . ':' . $prefix . ':' . $resource), 0, 48);
    }

    public function acquire(int $timeout = 0): void
    {
        $result = $this->connection->query('SELECT GET_LOCK(:task_lock, :timeout) AS acquired', ['task_lock' => $this->name, 'timeout' => max(0, $timeout)], true);
        if (!isset($result[0]['acquired']) || (int)$result[0]['acquired'] !== 1) {
            throw new \RuntimeException('任务正在处理中，请稍后再试', 102);
        }
        $this->held = true;
    }

    public function release(): void
    {
        if (!$this->held) return;
        $this->held = false;
        $this->connection->query('SELECT RELEASE_LOCK(:task_lock) AS released', ['task_lock' => $this->name], true);
    }

    /** A dedicated non-reconnecting connection keeps the lock on its original session. */
    public static function mutateMany(string $resource, array $ids, callable $mutation)
    {
        foreach ($ids as $id) if (!is_scalar($id) || filter_var($id, FILTER_VALIDATE_INT) === false || (int)$id <= 0) throw new \InvalidArgumentException('任务ID无效');
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) throw new \InvalidArgumentException('任务ID无效');
        if (count($ids) > 50) throw new \InvalidArgumentException('单次最多操作50个任务，请分批处理');
        sort($ids, SORT_NUMERIC);
        $held = [];
        try {
            foreach ($ids as $id) {
                // MySQL 5.6 allows only one advisory lock per physical connection.
                $db = self::connection();
                $lock = new self($db, $resource . ':' . $id);
                $held[] = [$db, $lock];
                $lock->acquire();
            }
            return $mutation();
        } finally {
            foreach (array_reverse($held) as [$db, $lock]) {
                try { $lock->release(); }
                catch (\Throwable $e) { error_log('Task lock release: ' . \app\lib\SensitiveLog::filter($e->getMessage())); }
                finally {
                    try { $db->close(); }
                    catch (\Throwable $e) { error_log('Task connection close: ' . \app\lib\SensitiveLog::filter($e->getMessage())); }
                }
            }
        }
    }

    public static function connection()
    {
        $config = config('database.connections.mysql');
        $config['break_reconnect'] = false;
        $config['deploy'] = 0;
        $config['rw_separate'] = false;
        $config['params'][\PDO::ATTR_PERSISTENT] = false;
        return \think\facade\Db::connect($config, true);
    }
}
