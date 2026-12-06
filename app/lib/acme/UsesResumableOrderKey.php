<?php

namespace app\lib\acme;

trait UsesResumableOrderKey
{
    public function renewalInfo(string $certificate): array
    {
        $info = $this->ac->getARI($certificate, $id);
        return ['certId' => $id] + $info;
    }

    private function createAcmeOrder(array $domains, $previous): array
    {
        $options = empty($previous['_dnsmgr_ari_replaces']) ? [] : ['replaces' => $previous['_dnsmgr_ari_replaces']];
        return $this->ac->createOrder($domains, $options);
    }

    public function getOrderPrivateKey(array $order, $keytype, $keysize): string
    {
        if (!empty($order[ResumableOrderKey::FIELD])) {
            return $order[ResumableOrderKey::FIELD];
        }

        return $keytype == 'ECC'
            ? $this->ac->generateECKey($keysize ?: '384')
            : $this->ac->generateRSAKey($keysize ?: '3072');
    }
}
