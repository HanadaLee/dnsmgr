<?php

declare(strict_types=1);
namespace Tests\Unit;

use app\lib\acme\ACMECert;
use app\lib\acme\ACME_Exception;
use app\service\CertificateRenewalSchedule;
use app\utils\CertDnsUtils;
use PHPUnit\Framework\TestCase;

final class AcmeHardeningTest extends TestCase
{
    private function mockCa(): ACMECert
    {
        return new class extends ACMECert {
            public array $sent = [];
            public function __construct() {
                parent::__construct('https://ca.example/directory');
                $this->resources = ['newAccount'=>'https://ca.example/a', 'newNonce'=>'https://ca.example/n', 'keyChange'=>'https://ca.example/k'];
                $this->nonce='test'; $this->setLogger(false);
            }
            protected function http_request($url, $data=null) {
                $this->sent[] = json_decode($data, true); $this->nonce='next';
                return ['code'=>200, 'body'=>[], 'headers'=>['location'=>'https://ca.example/account/current']];
            }
        };
    }

    public function testRegistrationRefreshAndBothRolloverSignatures(): void
    {
        $ca=$this->mockCa(); $old=$ca->generateRSAKey(2048); $new=$ca->generateRSAKey(2048);
        $ca->loadAccountKey($old); $ca->setAccount('https://ca.example/obsolete');
        self::assertSame('https://ca.example/account/current', $ca->register(true));
        $ca->keyChange($new);
        $decode=fn($s)=>base64_decode(strtr($s, '-_', '+/'));
        $outer=$ca->sent[1]; $inner=json_decode($decode($outer['payload']), true);
        $payload=json_decode($decode($inner['payload']), true);
        self::assertSame($ca->getAccountID(), $payload['account']);
        self::assertSame(json_decode($decode($ca->sent[0]['protected']),true)['jwk'], $payload['oldKey']);
        self::assertArrayNotHasKey('nonce', json_decode($decode($inner['protected']),true));
        foreach ([[$outer,$old],[$inner,$new]] as [$jws,$pem]) {
            $pub=openssl_pkey_get_details(openssl_pkey_get_private($pem))['key'];
            self::assertSame(1,openssl_verify($jws['protected'].'.'.$jws['payload'],$decode($jws['signature']),$pub,OPENSSL_ALGO_SHA256));
        }
    }

    public function testBadKeyErrorsContainNoKeyMaterial(): void
    {
        $ca=$this->mockCa();
        foreach ([fn()=>$ca->loadAccountKey('DUMMY-KEY-FIXTURE'),fn()=>$ca->generateCSR('DUMMY-KEY-FIXTURE',['example.test'])] as $call) {
            try { $call(); } catch (\Exception $e) { self::assertStringNotContainsString('DUMMY-KEY-FIXTURE',$e->getMessage()); continue; }
            self::fail('Invalid key should have failed');
        }
    }

    public function testPendingOrderAndSelectedChallengeErrors(): void
    {
        $ca=new class('https://ca.example') extends ACMECert {
            public array $body=[];
            protected function request($type,$payload='',$retry=false){ return ['body'=>$this->body]; }
        }; $ca->setLogger(false);
        $ca->body=['status'=>'pending']; $order=['location'=>'order','status'=>'pending','challenges'=>[]];
        try { $ca->authOrder($order); self::fail(); } catch (\Exception $e) { self::assertStringContainsString('no actionable challenges',$e->getMessage()); }
        $ca->body=['status'=>'ready']; $ca->authOrder($order);
        $ca->body=['status'=>'invalid','challenges'=>[['url'=>'http'],['url'=>'dns','error'=>['type'=>'dns','detail'=>'DNS fixture']]]];
        $order['challenges'][]=['domain'=>'example.test','auth_url'=>'auth','challenge_url'=>'dns'];
        $this->expectException(ACME_Exception::class); $this->expectExceptionMessage('DNS fixture'); $ca->authOrder($order);
    }

    public function testTxtComparisonAndSharedRecordSets(): void
    {
        $match=new \ReflectionMethod(CertDnsUtils::class,'valueMatches');
        self::assertFalse($match->invoke(null,'AbC',['abc'],'TXT'));
        self::assertTrue($match->invoke(null,'Target.Example',['target.example.'],'CNAME'));
        $dns=new class {
            public array $calls=[];
            function addDomainRecord(...$args){$this->calls[]='add';return true;}
            function deleteDomainRecord($id){$this->calls[]='delete';return true;}
            function replaceChallengeTxtValues($id,$v){$this->calls[]=$v;return true;}
        };
        $change=fn($provider,$values,$add)=>CertDnsUtils::changeValues($dns,$provider,'_acme-challenge','TXT','mine','default',[['RecordId'=>'1','Value'=>$values]],$add);
        self::assertTrue($change('other','another-order',true));
        self::assertFalse($change('other','mine',true));
        self::assertFalse($change('other','another-order',false));
        self::assertTrue($change('huawei',['"another-order"'],true));
        self::assertFalse($change('huawei',['"another-order"','"mine"'],false));
        self::assertSame(['add',['"another-order"','"mine"'],['"another-order"']],$dns->calls);
        $logs=[];CertDnsUtils::delDns(['example.test'=>[['type'=>'TXT','name'=>'_acme-challenge','value'=>'legacy']]],function($msg)use(&$logs){$logs[]=$msg;});
        self::assertStringContainsString('left unchanged',$logs[0]);
    }

    public function testRenewalWindowIsStableAndFixedPolicyNeedsNoCa(): void
    {
        $now=1800000000; $response=['certId'=>'id','suggestedWindow'=>['start'=>$now+20,'end'=>$now+300],'retryAfter'=>'120'];
        $a=CertificateRenewalSchedule::fromWindow($response,'certificate',$now+86400,$now);
        $b=CertificateRenewalSchedule::fromWindow($response,'certificate',$now+86400,$now+3);
        self::assertSame($a['at'],$b['at']);self::assertGreaterThanOrEqual($now+20,$a['at']);self::assertLessThan($now+300,$a['at']);self::assertSame($now+120,$a['refresh']);
        $budget=3; $row=['expiretime'=>date('Y-m-d H:i:s',$now+8*86400),'aid'=>1,'type'=>'tencent','fullchain'=>'test'];
        self::assertSame([false,null],CertificateRenewalSchedule::decide($row,false,7,$now,$budget));
        self::assertSame([true,null],CertificateRenewalSchedule::decide($row,true,9,$now,$budget));
        self::assertSame(3,$budget);
        $this->expectException(\UnexpectedValueException::class);CertificateRenewalSchedule::fromWindow($response,'test',$now,$now);
    }

    public function testAriCertIdPreservesTheDerSignByte(): void
    {
        $ca=new class('https://ca.example') extends ACMECert {
            public function parseCertificate($pem){return ['extensions'=>['authorityKeyIdentifier'=>$pem],'serialNumberHex'=>'87654321'];}
        };
        $id=new \ReflectionMethod(ACMECert::class,'getARICertID');
        foreach(['keyid:01:02:03','01:02:03'] as $aki) self::assertSame('AQID.AIdlQyE',$id->invoke($ca,$aki));
    }
}
