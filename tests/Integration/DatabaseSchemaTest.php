<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use think\App;
use think\facade\Db;

final class DatabaseSchemaTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';
    private static bool $enabled = false;

    public static function setUpBeforeClass(): void
    {
        self::$enabled = getenv('DNSMGR_TEST_DATABASE') === '1';
        if (!self::$enabled) {
            return;
        }

        $host = getenv('PHP_DATABASE_HOSTNAME') ?: '127.0.0.1';
        $port = getenv('PHP_DATABASE_HOSTPORT') ?: '3306';
        $database = getenv('PHP_DATABASE_DATABASE') ?: 'dnsmgr_test';
        $username = getenv('PHP_DATABASE_USERNAME') ?: 'root';
        $password = getenv('PHP_DATABASE_PASSWORD') ?: 'test';
        $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec("SET sql_mode = ''");
        foreach (explode(';', (string)file_get_contents(self::ROOT . '/app/sql/install.sql')) as $statement) {
            if (trim($statement) !== '') {
                $pdo->exec($statement);
            }
        }

        (new App(realpath(self::ROOT)))->initialize();
    }

    protected function setUp(): void
    {
        if (!self::$enabled) {
            self::markTestSkipped('设置 DNSMGR_TEST_DATABASE=1 后运行 MySQL 集成测试');
        }
    }

    public function testCertificateLockCannotBeStolenByAStaleWorker(): void
    {
        $aid = Db::name('cert_account')->insertGetId(['name'=>'test','type'=>'letsencrypt','config'=>'{}']);
        $oid = Db::name('cert_order')->insertGetId(['aid'=>$aid,'status'=>0]);
        Db::name('cert_domain')->insert(['oid'=>$oid,'domain'=>'example.test','sort'=>1]);
        $worker = new \app\service\CertOrderService($oid);
        $db = Db::connect();
        $other = new PDO('mysql:host='.$db->getConfig('hostname').';port='.$db->getConfig('hostport').';dbname='.$db->getConfig('database'), $db->getConfig('username'), $db->getConfig('password'));
        $name=hash('sha256',$db->getConfig('database').':'.$db->getConfig('prefix').':order:'.$oid);
        $q=$other->prepare('SELECT GET_LOCK(?,0)'); $q->execute([$name]); self::assertSame(1,(int)$q->fetchColumn()); $q->closeCursor();
        try {
            try { $worker->reset(); self::fail('Second session entered a held order lock'); }
            catch (\RuntimeException $e) { self::assertSame(102,$e->getCode()); }
        } finally { $other->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]); }
        Db::name('cert_order')->where('id',$oid)->update(['islock'=>1,'locktime'=>date('Y-m-d H:i:s')]);
        try { $worker->reset(); self::fail('Stale worker cleared an active legacy lock'); }
        catch (\Exception $e) { self::assertSame(102,$e->getCode()); }
        self::assertEquals(1,Db::name('cert_order')->where('id',$oid)->value('islock'));
        Db::name('cert_order')->where('id',$oid)->update(['locktime'=>'2000-01-01 00:00:00']);
        $worker->reset(); self::assertEquals(0,Db::name('cert_order')->where('id',$oid)->value('islock'));
    }

    public function testAriCachePrecedesFallbackAndTurningItOffIgnoresCache(): void
    {
        $now=time(); $row=['id'=>47,'aid'=>987654,'type'=>'letsencrypt','fullchain'=>'fixture','expiretime'=>date('Y-m-d H:i:s',$now+3*86400)];
        $key='cert_ari_'.hash('sha256','47:987654:fixture'); $budget=1;
        \think\facade\Cache::set($key,['at'=>$now+3600,'refresh'=>$now+86400,'id'=>'fixture-id']);
        try {
            self::assertSame([false,'fixture-id'],\app\service\CertificateRenewalSchedule::decide($row,true,7,$now,$budget));
            self::assertSame([true,null],\app\service\CertificateRenewalSchedule::decide($row,false,7,$now,$budget));
            self::assertSame([true,'fixture-id'],\app\service\CertificateRenewalSchedule::decide($row,true,0,$now+3601,$budget));
        } finally { \think\facade\Cache::delete($key); }
        try { self::assertSame([true,null],\app\service\CertificateRenewalSchedule::decide($row,true,7,$now,$budget)); }
        finally { \think\facade\Cache::delete($key); }
    }

    public function testInstallSchemaCreatesEveryFeatureTable(): void
    {
        $expected = [
            'account', 'axisnow_rule_automation', 'axisnow_rule_automation_log',
            'cert_account', 'cert_cname', 'cert_deploy', 'cert_domain', 'cert_order',
            'config', 'dmlog', 'dmtask', 'domain', 'domain_alias', 'domain_category',
            'log', 'optimizeip', 'permission', 'sctask', 'user',
        ];
        $rows = Db::query("SHOW TABLES LIKE 'dnsmgr_%'");
        $actual = [];
        foreach ($rows as $row) {
            $name = (string)reset($row);
            $actual[] = substr($name, strlen('dnsmgr_'));
        }
        sort($actual);

        self::assertSame($expected, $actual);
    }

    public function testCoreConfigurationCanBeReadAndUpdatedThroughThinkOrm(): void
    {
        self::assertSame('1050', Db::name('config')->where('key', 'version')->value('value'));
        self::assertTrue(config_set('test_key', 'test_value'));
        self::assertSame('test_value', config_get('test_key', null, true));
        self::assertTrue(checkTableExists('config'));
        self::assertFalse(checkTableExists('missing_table'));
    }

    public function testFeatureSchemasContainRequiredColumns(): void
    {
        $requirements = [
            'account' => ['id', 'type', 'name', 'config'],
            'domain' => ['id', 'aid', 'name', 'thirdid'],
            'dmtask' => ['id', 'did', 'recordid', 'type', 'active'],
            'sctask' => ['id', 'did', 'recordid', 'switchtype', 'nexttime'],
            'optimizeip' => ['id', 'did', 'recordnum', 'active'],
            'cert_order' => ['id', 'aid', 'status', 'fullchain', 'privatekey'],
            'cert_deploy' => ['id', 'aid', 'oid', 'status'],
            'axisnow_rule_automation' => ['id', 'account_id', 'rule_uuid', 'primary_pool', 'failover_state'],
            'axisnow_rule_automation_log' => ['id', 'automation_id', 'action', 'status'],
        ];

        foreach ($requirements as $table => $columns) {
            $actual = array_column(Db::query('SHOW COLUMNS FROM `dnsmgr_' . $table . '`'), 'Field');
            foreach ($columns as $column) {
                self::assertContains($column, $actual, sprintf('dnsmgr_%s 缺少字段 %s', $table, $column));
            }
        }
    }
}
