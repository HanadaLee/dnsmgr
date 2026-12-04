<?php

declare(strict_types=1);

// Run with: php tests/acme-finalization.php (OpenSSL; no external CA or DNS).
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'app\\')) {
        require dirname(__DIR__) . '/' . str_replace('\\', '/', $class) . '.php';
    }
});

use app\lib\acme\ACME_Exception;
use app\lib\acme\ACMECert;
use app\lib\acme\ResumableOrderKey;
use app\lib\cert\letsencrypt;

final class ScriptedAcme extends ACMECert
{
    public function __construct(private array $responses)
    {
        parent::__construct('https://ca.example/directory');
        $this->setLogger(false);
    }

    protected function request($type, $payload = '', $retry = false)
    {
        $next = array_shift($this->responses);
        if (!$next || $next[0] !== $type || ($next[1] === 'csr' ? empty($payload['csr']) : $payload !== '')) {
            throw new LogicException('Unexpected ACME request: ' . $type);
        }
        if ($next[2] instanceof Throwable) {
            throw $next[2];
        }
        return ['body' => $next[2], 'headers' => $next[3] ?? []];
    }

    public function assertFinished(): void
    {
        if ($this->responses) throw new LogicException('Expected ACME requests were not made');
    }
}

function check(bool $condition, string $message): void
{
    if (!$condition) throw new LogicException($message);
}

$orderUrl = 'https://ca.example/order/1';
$finalizeUrl = 'https://ca.example/finalize/1';
$certUrl = 'https://ca.example/certificate/1';
$order = ['location' => $orderUrl, 'finalize' => $finalizeUrl, 'status' => 'pending'];
$ready = ['status' => 'ready', 'finalize' => $finalizeUrl];
$valid = ['status' => 'valid', 'certificate' => $certUrl];
$domains = ['example.com'];
$provider = new letsencrypt(['mode' => 'staging']);
$key = $provider->getOrderPrivateKey($order, 'ECC', '384');
$keyGenerator = new ScriptedAcme([]);
$certificate = $keyGenerator->generateALPNCertificate($key, $domains[0], str_repeat('ab', 32));
$download = [$certUrl, '', $certificate, ['content-type' => 'application/pem-certificate-chain']];

$client = new ScriptedAcme([[$orderUrl, '', $ready], [$finalizeUrl, 'csr', $valid], $download]);
check($client->finalizeOrder($domains, $order, $key) === $certificate, 'Ready order must be finalized');
$client->assertFinished();

$client = new ScriptedAcme([[$orderUrl, '', $valid], $download]);
$csr = $keyGenerator->generateCSR($key, $domains);
check($client->finalizeOrder($domains, $order, $csr) === $certificate, 'A valid order must be downloaded, not finalized again');
$client->assertFinished();

$client = new ScriptedAcme([[$orderUrl, '', ['status' => 'processing']], [$orderUrl, '', $valid], $download]);
check($client->finalizeOrder($domains, $order, $key) === $certificate, 'A processing order must be polled');
$client->assertFinished();

$orderNotReady = new ACME_Exception('urn:ietf:params:acme:error:orderNotReady', 'already valid');
$client = new ScriptedAcme([[$orderUrl, '', $ready], [$finalizeUrl, 'csr', $orderNotReady], [$orderUrl, '', $valid], $download]);
check($client->finalizeOrder($domains, $order, $key) === $certificate, 'A finalize race must re-read the remote order');
$client->assertFinished();

$client = new ScriptedAcme([[$orderUrl, '', $ready], [$finalizeUrl, 'csr', $orderNotReady], [$orderUrl, '', ['status' => 'pending']]]);
try {
    $client->finalizeOrder($domains, $order, $key);
    throw new LogicException('An order that is still pending must not be downloaded');
} catch (ACME_Exception $e) {
    check($e === $orderNotReady, 'Order-not-ready without progress must remain an error');
}
$client->assertFinished();

$client = new ScriptedAcme([[$orderUrl, '', $valid], $download]);
try {
    $client->finalizeOrder($domains, $order, $keyGenerator->generateECKey('384'));
    throw new LogicException('Must not return a certificate that uses a different key');
} catch (Exception $e) {
    check(str_contains($e->getMessage(), '密钥不匹配'), 'A mismatched key must fail explicitly');
}
$client->assertFinished();

$persisted = json_decode(json_encode($order + [ResumableOrderKey::FIELD => $key], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
$resumedKey = (new letsencrypt(['mode' => 'staging']))->getOrderPrivateKey($persisted, 'ECC', '384');
check($resumedKey === $key, 'A fresh provider instance must reuse the previously persisted order key');
$client = new ScriptedAcme([[$orderUrl, '', $valid], $download]);
check($client->finalizeOrder($domains, $persisted, $resumedKey) === $certificate, 'A resumed order must return the matching certificate');
$client->assertFinished();

echo "7 ACME finalization regressions passed\n";
