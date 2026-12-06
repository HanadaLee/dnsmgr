<?php

namespace app\utils;

use Exception;
use think\facade\Db;
use app\lib\DnsHelper;

class CertDnsUtils
{
    private static function zone($zone)
    {
        $query = fn($name) => Db::name('domain')->alias('A')->join('account B', 'A.aid = B.id')->where('A.name', $name)->field('A.*,B.type')->find();
        return $query($zone) ?: (str_starts_with($zone, 'xn--') ? $query(idn_to_utf8($zone)) : null);
    }

    public static function addDns($dnsList, callable $log, $cname = false, ?callable $remember = null)
    {
        foreach ($dnsList as $zone => $list) foreach ($list as $index => $row) {
            $name = $row['name'];
            $drow = self::zone($zone);
            if (!$drow && $cname) {
                $domain = preg_replace('/^_acme-challenge\./', '', $name . '.' . $zone);
                $target = Db::name('cert_cname')->alias('A')->join('domain B', 'A.did = B.id')->where('A.domain', $domain)->field('A.rr,B.name')->find();
                if ($target) { $name = $target['rr']; $drow = self::zone($target['name']); }
            }
            if (!$drow) throw new Exception('域名' . $zone . '未在本系统添加');
            $receipt = ['zone' => $drow['name'], 'did' => $drow['id'], 'name' => $name];
            self::mutateRecord($drow, $name, $row, true, function ($created) use ($remember, $zone, $index, $receipt, $row) {
                if ($remember) $remember($zone, $index, $created ? $receipt : ($row['owned'] ?? false));
            });
            $log('DNS record present: ' . $name . '.' . $drow['name'] . ' ' . $row['type']);
        }
    }

    public static function delDns($dnsList, callable $log, $cname = false, ?callable $forget = null)
    {
        foreach ($dnsList as $zone => $list) foreach ($list as $index => $row) {
            // An existing matching record, or a legacy order without a receipt, has no proven owner.
            if (empty($row['owned'])) {
                if (!array_key_exists('owned', $row)) $log('Untracked DNS record left unchanged: ' . $row['name'] . '.' . $zone);
                continue;
            }
            $owner = $row['owned'];
            $drow = self::zone($owner['zone']);
            if (!$drow || $drow['id'] != $owner['did']) throw new Exception('DNS challenge zone changed');
            self::mutateRecord($drow, $owner['name'], $row, false);
            if ($forget) $forget($zone, $index);
            $log('DNS challenge cleanup: ' . $owner['name'] . '.' . $owner['zone'] . ' ' . $row['type']);
        }
    }

    private static function mutateRecord($zone, $name, $row, $add, ?callable $remember = null)
    {
        $dns = DnsHelper::getModel($zone['aid'], $zone['name'], $zone['thirdid']);
        if (!$dns) throw new Exception('DNS模块不存在');
        $line = DnsHelper::$line_name[$zone['type']]['DEF'] ?? 'default';
        $key = 'dns:' . strtolower($zone['name'] . '/' . $name . '/' . $row['type']);
        \app\service\CertificateMutex::run($key, function () use ($dns, $zone, $name, $row, $line, $add, $remember) {
            $sets = []; $page = 0; $count = 0;
            do {
                $result = $dns->getSubDomainRecords($name, ++$page, 100);
                if (!$result) throw new Exception('读取 DNS 记录失败：' . $dns->getError());
                foreach ($result['list'] as $rr) {
                    if ($rr['Type'] === $row['type'] && strcasecmp($rr['Name'], $name) === 0 && (string)$rr['Line'] === (string)$line) $sets[] = $rr;
                }
                $count += count($result['list']);
            } while ($result['list'] && $count < ($result['total'] ?? $count));
            $ownership = self::changeValues($dns, $zone['type'], $name, $row['type'], $row['value'], $line, $sets, $add);
            if ($remember) $remember($ownership);
        });
    }

    /** Change only the requested value. Huawei represents all TXT values as one RRset. */
    public static function changeValues($dns, $provider, $name, $type, $value, $line, array $sets, bool $add): bool
    {
        $ttl = $provider === 'namesilo' ? 3600 : 600;
        if ($provider === 'huawei' && $type === 'TXT' && $sets) {
            $set = $sets[0]; $values = $set['Value']; $quoted = '"' . $value . '"';
            $found = in_array($quoted, $values, true);
            if ($found === $add) return false;
            $values = $add ? array_merge($values, [$quoted]) : array_values(array_diff($values, [$quoted]));
            $ok = $values ? $dns->replaceChallengeTxtValues($set['RecordId'], $values) : $dns->deleteDomainRecord($set['RecordId']);
        } else {
            foreach ($sets as $rr) {
                $actual = $rr['Value'];
                if ($type === 'TXT' && is_string($actual) && strlen($actual) >= 2 && $actual[0] === '"' && str_ends_with($actual, '"')) $actual = substr($actual, 1, -1);
                if ($actual !== $value && !($type === 'CNAME' && is_string($actual) && strcasecmp(rtrim($actual, '.'), rtrim($value, '.')) === 0)) continue;
                if ($add) return false;
                if (!$dns->deleteDomainRecord($rr['RecordId'])) throw new Exception('清理 DNS 记录失败：' . $dns->getError());
                return false;
            }
            if (!$add) return false;
            $ok = $dns->addDomainRecord($name, $type, $value, $line, $ttl);
        }
        if (!$ok) throw new Exception('更新 DNS 记录失败：' . $dns->getError());
        return $add;
    }

    public static function verifyDns($dnsList)
    {
        if (empty($dnsList)) return true;
        foreach ($dnsList as $mainDomain => $list) {
            foreach ($list as $row) {
                if ($row['type'] == 'CAA') continue;
                $domain = $row['name'] . '.' . $mainDomain;
                $result = DnsQueryUtils::get_dns_records($domain, $row['type']);
                if (!self::valueMatches($row['value'], $result, $row['type'])) {
                    $result = DnsQueryUtils::query_dns_doh($domain, $row['type']);
                    if (!self::valueMatches($row['value'], $result, $row['type'])) {
                        return false;
                    }
                }
            }
        }
        return true;
    }

    private static function valueMatches($expected, $result, $type)
    {
        if (empty($result)) return false;
        if (in_array($expected, $result, true)) return true;
        if ($type === 'CNAME') {
            foreach ($result as $v) if (strcasecmp(rtrim($expected, '.'), rtrim($v, '.')) === 0) return true;
        } elseif ($type === 'AAAA' || $type === 'A') {
            $bin = @inet_pton($expected);
            foreach ($result as $v) if ($bin !== false && $bin === @inet_pton($v)) return true;
        }
        return false;
    }
}
