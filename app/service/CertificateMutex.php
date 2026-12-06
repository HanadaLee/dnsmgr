<?php

namespace app\service;

use RuntimeException;
use think\facade\Db;

/** Session-scoped locks: a crashed worker releases ownership without another worker unlocking it. */
final class CertificateMutex
{
    public static function run(string $resource, callable $work)
    {
        $db = Db::connect();
        $key = hash('sha256', $db->getConfig('database') . ':' . $db->getConfig('prefix') . ':' . $resource);
        if ($db->getConfig('type') === 'sqlite') {
            // All processes serving the same SQLite database must lock the same inode.
            $file = $db->getConfig('database') . '.cert-' . strtok($resource, ':') . '-' . substr($key, 0, 2) . '.lock';
            $lock = fopen($file, 'c');
            if (!$lock) throw new RuntimeException('Cannot open certificate operation lock');
            try {
                if (!flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Certificate operation is busy', 102);
                return $work();
            } finally { fclose($lock); }
        }
        $pdo = $db->connect();
        $acquire = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $acquire->execute([$key]);
        if ((int)$acquire->fetchColumn() !== 1) throw new RuntimeException('Certificate operation is busy', 102);
        $acquire->closeCursor();
        try { return $work(); }
        finally { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]); }
    }
}
