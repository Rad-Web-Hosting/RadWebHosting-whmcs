<?php
declare(strict_types=1);
namespace ModulesGarden\DomainsReseller\Registrar\RadWebPro\Core;

/** Production feed decoder and credential-free HTTPS client. */
final class PricingFeed
{
    private const MAX_BYTES = 2000000;
    private const EXPECTED_COUNT = 1047;
    private const PUBLIC_KEY_HEX = '64b0ec1a7c791f9295fffac44766be427b4d6c4d9ce5d5d7fd55378dbdd708ea';

    /** Validate all rows before handing anything to the native import callback. */
    public static function decode(string $raw, int $now): array
    {
        if (!function_exists('sodium_crypto_sign_verify_detached') || strlen($raw) > self::MAX_BYTES) {
            throw new \RuntimeException('DPDS signature support or size limit failed');
        }
        $e = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($e) || count($e) !== 2 || !is_string($e['message'] ?? null) || !is_string($e['signature'] ?? null)) {
            throw new \RuntimeException('DPDS envelope invalid');
        }
        $msg = base64_decode($e['message'], true);
        $sig = base64_decode($e['signature'], true);
        if ($msg === false || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES ||
            !sodium_crypto_sign_verify_detached($sig, $msg, hex2bin(self::PUBLIC_KEY_HEX))) {
            throw new \RuntimeException('DPDS signature invalid');
        }
        $p = json_decode($msg, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($p) || count($p) !== 8 || ($p['schema'] ?? null) !== 2 || ($p['purpose'] ?? null) !== 'production' ||
            !is_int($p['created'] ?? null) || $p['created'] > $now + 30 || $p['created'] < $now - 7200 ||
            !is_int($p['source_created'] ?? null) || !is_int($p['valid_until'] ?? null) ||
            $p['source_created'] > $p['created'] || $p['source_created'] < $now - 129600 ||
            $p['valid_until'] <= $now || $p['valid_until'] <= $p['created'] ||
            $p['valid_until'] > min($p['created'] + 7200, $p['source_created'] + 129600)) {
            throw new \RuntimeException('DPDS schema, purpose or freshness invalid');
        }
        foreach (['retail_sha256','metadata_sha256'] as $field) {
            if (!is_string($p[$field] ?? null) || !preg_match('/\A[0-9a-f]{64}\z/', $p[$field])) {
                throw new \RuntimeException('DPDS source hash invalid');
            }
        }
        $rows = $p['prices'] ?? null;
        if (!is_array($rows) || count($rows) !== self::EXPECTED_COUNT || array_keys($rows) !== range(0,self::EXPECTED_COUNT-1)) {
            throw new \RuntimeException('DPDS catalog count invalid');
        }
        $seen = [];
        foreach ($rows as $r) {
            if (!is_array($r) || count($r) !== 10 || !is_string($r['tld'] ?? null) ||
                !preg_match('/\A\.[a-z0-9-]+(?:\.[a-z0-9-]+)*\z/', $r['tld']) ||
                $r['tld'] === '.org.ai' || isset($seen[$r['tld']]) ||
                ($r['currencyCode'] ?? null) !== 'USD' || ($r['years'] ?? null) !== [1]) {
                throw new \RuntimeException('DPDS TLD identity or terms invalid');
            }
            $seen[$r['tld']] = true;
            foreach (['registrationPrice','renewalPrice','transferPrice','graceFee','redemptionFee'] as $field) {
                if (!is_string($r[$field] ?? null) || !preg_match('/\A-?[0-9]{1,12}\.[0-9]{2}\z/', $r[$field]) ||
                    (in_array($field,['registrationPrice','renewalPrice'],true) && (float)$r[$field] <= 0) ||
                    ($field === 'transferPrice' && (float)$r[$field] < 0)) {
                    throw new \RuntimeException('DPDS price invalid');
                }
            }
            foreach (['graceDays','redemptionDays'] as $field) {
                if (!is_int($r[$field] ?? null) || $r[$field] < -1 || $r[$field] > 3650) {
                    throw new \RuntimeException('DPDS period invalid');
                }
            }
        }
        return $rows;
    }

    private const URL = 'https://pricing.radwebhosting.com/v1/prices.json';

    /** HTTPS only, no redirects, no provider credentials, bounded body and time. */
    public static function request(?string $etag): array
    {
        if (!function_exists('curl_init')) { throw new \RuntimeException('DPDS cURL unavailable'); }
        $ch = curl_init(self::URL);
        $body = ''; $responseEtag = null;
        $headers = ['Accept: application/json'];
        if ($etag !== null) { $headers[] = 'If-None-Match: '.$etag; }
        if (!curl_setopt_array($ch, [CURLOPT_PROXY=>'', CURLOPT_HTTPHEADER=>$headers, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>15, CURLOPT_RETURNTRANSFER=>false,
            CURLOPT_USERAGENT=>'RadWebPro/5.1.0 DPDS', CURLOPT_ENCODING=>'',
            CURLOPT_HEADERFUNCTION=>static function($ch, $line) use (&$responseEtag) {
                if (stripos($line, 'HTTP/') === 0) { $responseEtag = null; }
                if (stripos($line, 'ETag:') === 0) { $responseEtag = trim(substr($line,5)); }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION=>static function($ch, $chunk) use (&$body) {
                if (strlen($body)+strlen($chunk)>self::MAX_BYTES) { return 0; }
                $body .= $chunk; return strlen($chunk);
            }])) { curl_close($ch); throw new \RuntimeException('DPDS HTTPS configuration failed'); }
        try {
            if (curl_exec($ch) === false) { throw new \RuntimeException('DPDS HTTPS transport failed'); }
            return [(int)curl_getinfo($ch,CURLINFO_HTTP_CODE), $responseEtag, $body];
        } finally { curl_close($ch); }
    }

    private static function safeEtag($value): ?string
    {
        return is_string($value) && preg_match('/\A(?:W\/)?"[a-zA-Z0-9._:-]{1,128}"\z/', $value) ? $value : null;
    }

    /** Conditional transport; never serves cached prices after an HTTP failure. */
    public static function resolve(callable $request, ?array $cache, int $now): array
    {
        $etag = null; $cachedRows = null; $oldCreated = null;
        if ($cache !== null && is_string($cache['body'] ?? null)) {
            try {
                $e = json_decode($cache['body'], true, 32, JSON_THROW_ON_ERROR);
                $p = json_decode(base64_decode($e['message'], true), true, 32, JSON_THROW_ON_ERROR);
                // Validate signature and structure even for an expired replay watermark.
                self::decode($cache['body'], $p['created']);
                $oldCreated = $p['created'];
                $cachedRows = self::decode($cache['body'], $now);
                $etag = self::safeEtag($cache['etag'] ?? null);
            } catch (\Throwable $ignored) { $cachedRows = null; $etag = null; }
        }
        [$status,$newEtag,$raw] = $request($etag);
        if ($status === 304 && $etag !== null && $cachedRows !== null && $raw === '' &&
            ($newEtag === null || self::safeEtag($newEtag) === $etag)) {
            return [$cachedRows,$cache];
        }
        if ($status !== 200 || !is_string($raw)) { throw new \RuntimeException('DPDS HTTP response unavailable'); }
        $rows = self::decode($raw,$now);
        $e = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        $p = json_decode(base64_decode($e['message'],true),true,32,JSON_THROW_ON_ERROR);
        if ($oldCreated !== null && ($p['created'] < $oldCreated || ($p['created'] === $oldCreated && $raw !== $cache['body']))) {
            throw new \RuntimeException('DPDS generation rollback or conflict');
        }
        return [$rows,['etag'=>self::safeEtag($newEtag),'body'=>$raw]];
    }

    /** Resolve a private cache without interpreting an empty CLI document root as cwd. */
    private static function validateCacheDirectory(string $dir): string
    {
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        $web = null;
        if (!is_string($documentRoot) || ($documentRoot === '' && !in_array(PHP_SAPI, ['cli', 'phpdbg'], true))) {
            throw new \RuntimeException('DPDS private cache directory invalid');
        }
        if ($documentRoot !== '') {
            $web = realpath($documentRoot);
            if ($web === false || !is_dir($web)) {
                throw new \RuntimeException('DPDS private cache directory invalid');
            }
        }
        $real = realpath($dir);
        $module = realpath(__DIR__.'/../../../..');
        if ($real === false || $real !== $dir || !is_dir($real) || (fileperms($real)&0777)!==0700 ||
            !function_exists('posix_geteuid') || fileowner($real)!==posix_geteuid() || $module === false ||
            ($web !== null && ($real===$web || strpos($real,rtrim($web,'/').'/')===0)) ||
            ($real===$module || strpos($real,rtrim($module,'/').'/')===0)) {
            throw new \RuntimeException('DPDS private cache directory invalid');
        }
        return $real;
    }

    /** Optional private persistent cache; disabled unless explicitly configured. */
    public static function fetch(): array
    {
        $dir = getenv('RWH_DPDS_CACHE_DIR');
        if ($dir === false || $dir === '') {
            [, $next] = self::resolve([self::class,'request'],null,time());
            return self::decode($next['body'],time());
        }
        $real = self::validateCacheDirectory($dir);
        $lockPath = $real.'/dpds.lock'; $path = $real.'/dpds.json';
        if (is_link($lockPath) || is_link($path)) { throw new \RuntimeException('DPDS cache symlink rejected'); }
        $lock = fopen($lockPath,'c');
        if (!$lock) { throw new \RuntimeException('DPDS cache lock unavailable'); }
        $tmp = null;
        try {
            chmod($lockPath,0600);
            if (!flock($lock,LOCK_EX|LOCK_NB)) { throw new \RuntimeException('DPDS cache busy'); }
            $cache = null;
            if (is_file($path)) {
                $raw = file_get_contents($path,false,null,0,self::MAX_BYTES*2);
                try { $cache = json_decode($raw,true,32,JSON_THROW_ON_ERROR); } catch (\Throwable $ignored) {}
                if (!is_array($cache)) { $cache=null; }
            }
            [, $next] = self::resolve([self::class,'request'],$cache,time());
            $rows = self::decode($next['body'],time());
            $tmp = tempnam($real,'dpds-');
            if ($tmp === false || !chmod($tmp,0600)) { throw new \RuntimeException('DPDS cache creation failed'); }
            $encoded = json_encode($next,JSON_THROW_ON_ERROR);
            if (file_put_contents($tmp,$encoded)!==strlen($encoded) || !rename($tmp,$path)) { throw new \RuntimeException('DPDS cache write failed'); }
            return $rows;
        } finally { if (is_string($tmp) && is_file($tmp)) { unlink($tmp); } flock($lock,LOCK_UN); fclose($lock); }
    }
}
