<?php
// The same fixture is executed by two released application versions in separate containers.
use app\lib\acme\ResumableOrderKey;
use app\lib\cert\letsencrypt;
use app\service\CertOrderService;
use think\facade\Db;

require '/app/www/vendor/autoload.php';
(new think\App('/app/www'))->initialize();
set_exception_handler(function (Throwable $e) { fwrite(STDERR, $e->getMessage().' at '.$e->getFile().':'.$e->getLine().PHP_EOL); exit(1); });
$database='/state/orders.sqlite';
think\facade\Config::set(['default'=>'upgrade','connections'=>['upgrade'=>['type'=>'sqlite','database'=>$database,'prefix'=>'dnsmgr_','fields_cache'=>false]]], 'database');
function check($condition,$message) { if (!$condition) throw new RuntimeException($message); }
if ($argv[1]==='seed') {
    $pdo=new PDO('sqlite:'.$database);
    $pdo->exec("CREATE TABLE dnsmgr_cert_order(id INTEGER PRIMARY KEY,aid INTEGER,status INTEGER,retry INTEGER,retry2 INTEGER,processid TEXT,locktime TEXT,islock INTEGER,expiretime TEXT,keytype TEXT,keysize TEXT,info TEXT,dns TEXT,error TEXT,updatetime TEXT,retrytime TEXT);
    CREATE TABLE dnsmgr_cert_domain(oid INTEGER,domain TEXT,sort INTEGER);
    CREATE TABLE dnsmgr_cert_account(id INTEGER PRIMARY KEY,type TEXT,config TEXT,ext TEXT);
    CREATE TABLE dnsmgr_config(key TEXT PRIMARY KEY,value TEXT);
    INSERT INTO dnsmgr_cert_account VALUES(1,'letsencrypt','{}',NULL);
    INSERT INTO dnsmgr_cert_domain VALUES(1,'example.test',1);
    INSERT INTO dnsmgr_cert_order(id,aid,status,retry,retry2,islock,keytype,keysize) VALUES(1,1,2,0,0,0,'ECC','384')");
    config_set('cert_renewdays','11');
    $service=new CertOrderService(1);
    $offline=new class([]) extends letsencrypt {
        public function createOrder($domains,&$order,$type,$size) {
            $order=['location'=>'https://ca.example/order/1'];
            return ['example.test'=>[['name'=>'_acme-challenge','type'=>'TXT','value'=>'existing-challenge']]];
        }
        public function finalizeOrder($domains,$order,$type,$size) { throw new RuntimeException('fixture interruption'); }
    };
    (new ReflectionProperty(CertOrderService::class,'client'))->setValue($service,$offline);
    $service->createOrder();
    try { $service->finalizeOrder(); } catch (RuntimeException $e) { check($e->getMessage()==='fixture interruption','unexpected interruption'); }
    $row=Db::name('cert_order')->where('id',1)->find(); $info=json_decode($row['info'],true);
    check(!empty($info[ResumableOrderKey::FIELD]), 'old service did not persist original CSR key');
    file_put_contents('/state/checksum',hash('sha256',$row['info'].$row['dns']));
} else {
    $row=Db::name('cert_order')->where('id',1)->find(); $info=json_decode($row['info'],true);
    check(hash('sha256',$row['info'].$row['dns'])===file_get_contents('/state/checksum'),'persisted order modified');
    check(config_get('cert_renewdays',null,true)==='11','admin renewal setting lost');
    $ca=new letsencrypt([]); check($ca->getOrderPrivateKey($info,'ECC',384)===$info[ResumableOrderKey::FIELD],'pending CSR key changed');
    $logs=[]; app\utils\CertDnsUtils::delDns(json_decode($row['dns'],true),function($msg)use(&$logs){$logs[]=$msg;});
    check(count($logs)===1 && str_contains($logs[0],'left unchanged'),'untracked TXT not isolated');
    $service=new CertOrderService(1);
    app\service\CertificateMutex::run('order:1',function()use($service){
        try { $service->reset(); } catch (RuntimeException $e) { check($e->getCode()===102,'unexpected lock error'); return; }
        throw new RuntimeException('contending process modified pending order');
    });
    $after=Db::name('cert_order')->where('id',1)->find(); check($after['status']==$row['status'] && $after['info']===$row['info'],'locked state lost');
}
echo 'Certificate upgrade fixture: '.$argv[1].' passed'.PHP_EOL;
