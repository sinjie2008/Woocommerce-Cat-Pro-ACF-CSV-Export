<?php
/**
 * WooCommerce → Categories JSON + Products CSV (dedup measure_result*)
 * - JSON: no IDs/levels, products only under leaf categories
 * - ACF: REST (preferred) + meta fallback with smart de-dup
 * - CSV: preserves JSON order; collapses all measure_result* fields into ONE column:
 *        "acf.measure_result" (values joined by ", ")
 * - Excludes ACF keys: download_file, swe_custom_term_id, site-sidebar-layout, site-content-layout, theme-transparent-header-meta
 */

@set_time_limit(0);

// ==============================
// CONFIG
// ==============================
const WC_BASE_URL        = '';
const WC_CONSUMER_KEY    = '';
const WC_CONSUMER_SEC    = '';

const WC_PER_PAGE        = 100;        // Woo max
const PRODUCT_STATUS     = 'publish';  // or 'any'
const HIDE_EMPTY_CAT     = false;      // include empty categories to keep full tree
const USE_FIELDS_FILTER  = true;       // use _fields to trim payload

// ACF REST concurrent fetch
const ACF_MULTI_CONCURRENCY = 8;
const ACF_TIMEOUT_SEC       = 20;

// Meta parsing mode (false = include ALL non-private meta keys)
const META_STRICT_REF_PAIRS = false;

// ACF keys to remove from output
const EXCLUDED_ACF_KEYS = [
    'download_file',
    'swe_custom_term_id',
    'site-sidebar-layout',
    'site-content-layout',
    'theme-transparent-header-meta',
];

// Export paths
const EXPORT_DIR      = __DIR__ . DIRECTORY_SEPARATOR . 'export';
const JSON_FILENAME   = 'catalog.json';
const CSV_FILENAME    = 'products.csv';

// ==============================
// FS helpers
// ==============================
function ensure_dir(string $dir): void {
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException("Failed to create directory: $dir");
    }
}
function save_json(string $path, $data): void {
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) throw new RuntimeException('JSON encode failed: ' . json_last_error_msg());
    if (file_put_contents($path, $json) === false) throw new RuntimeException("Failed to write: $path");
}

// ==============================
// HTTP helpers
// ==============================
final class Http {
    public static function curlHandle(array $headers = []): \CurlHandle {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_ENCODING       => '',
            CURLOPT_HTTPHEADER     => array_merge([
                'User-Agent: wc-json-export/1.7',
                'Accept: application/json',
            ], $headers),
        ]);
        return $ch;
    }
    public static function getJson(\CurlHandle $ch, string $url): array {
        curl_setopt($ch, CURLOPT_URL, $url);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($body === false || $code < 200 || $code >= 300) {
            $err = $body === false ? curl_error($ch) : ("HTTP $code");
            throw new RuntimeException("HTTP error: $err");
        }
        $data = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('JSON decode error: ' . json_last_error_msg());
        }
        return is_array($data) ? $data : [];
    }
}

// ==============================
// Woo API client (OAuth 1.0a + cURL reuse)
// ==============================
final class WooApiClient {
    private string $baseUrl;
    private string $ck;
    private string $cs;
    private \CurlHandle $ch;
    public function __construct(string $baseUrl, string $consumerKey, string $consumerSecret) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->ck = $consumerKey;
        $this->cs = $consumerSecret;
        $this->ch = Http::curlHandle();
    }
    public function __destruct() { if ($this->ch) curl_close($this->ch); }
    public function get(string $endpoint, array $params = []): array {
        $url = $this->signedUrl($endpoint, $params);
        return Http::getJson($this->ch, $url);
    }
    public function fetchAll(string $endpoint, array $params = [], int $perPage = WC_PER_PAGE): array {
        $all = []; $page = 1;
        do {
            $batch = $this->get($endpoint, $params + ['per_page' => $perPage, 'page' => $page]);
            if (!$batch) break;
            $all = array_merge($all, $batch);
            $count = count($batch);
            $page++;
        } while ($count === $perPage);
        return $all;
    }
    private function signedUrl(string $endpoint, array $params): string {
        $url = $this->baseUrl . '/wp-json/wc/v3/' . ltrim($endpoint, '/');
        $oauth = [
            'oauth_consumer_key'     => $this->ck,
            'oauth_timestamp'        => time(),
            'oauth_nonce'            => md5(uniqid(mt_rand(), true)),
            'oauth_signature_method' => 'HMAC-SHA1',
        ];
        $query = $oauth + $params;
        ksort($query);
        $baseString = 'GET&' . rawurlencode($url) . '&' .
            rawurlencode(http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $signature = base64_encode(hash_hmac('sha1', $baseString, WC_CONSUMER_SEC . '&', true));
        $query['oauth_signature'] = $signature;
        return $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}

// ==============================
// ACF utilities
// ==============================
final class AcfUtil {
    public static function maybeDecode($v) {
        if (!is_string($v)) return $v;
        $s = trim($v);
        if ($s !== '' && preg_match('/^(a|O|s|i|b|d):/', $s)) {
            $un = @unserialize($s);
            if ($un !== false || $s === 'b:0;') return self::deepNormalize($un);
        }
        $j = json_decode($s, true);
        if (json_last_error() === JSON_ERROR_NONE) return self::deepNormalize($j);
        return $v;
    }
    public static function deepNormalize($v) {
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $val) $out[$k] = self::deepNormalize($val);
            return $out;
        }
        return $v;
    }
    public static function filterExcluded(array $acf): array {
        if (empty(EXCLUDED_ACF_KEYS)) return $acf;
        foreach (EXCLUDED_ACF_KEYS as $rawKey) {
            $k = trim((string)$rawKey);
            if ($k !== '' && array_key_exists($k, $acf)) unset($acf[$k]);
        }
        return $acf;
    }

    // Smart merge: avoid raw meta expansions if container is present in primary
    public static function mergeSmart(array $primary, array $fallback): array {
        foreach ($fallback as $k => $v) {
            if (array_key_exists($k, $primary)) continue;
            $root = self::rootKeyFromMetaName($k);
            if ($root !== null && self::primaryHasContainer($primary, $root)) {
                continue;
            }
            if (is_array($v) && is_array($primary[$k] ?? null)) {
                $primary[$k] = self::mergeSmart($primary[$k], $v);
            } else {
                $primary[$k] = $v;
            }
        }
        return $primary;
    }
    private static function rootKeyFromMetaName(string $key): ?string {
        if (preg_match('/^([A-Za-z0-9\-_]+)_(\d+)_/', $key, $m)) return $m[1]; // repeater index
        if (preg_match('/^([A-Za-z0-9\-_]+)_[A-Za-z0-9\-_]+$/', $key, $m)) return $m[1]; // group subfield
        return null;
    }
    private static function primaryHasContainer(array $primary, string $root): bool {
        return isset($primary[$root]) && is_array($primary[$root]);
    }
}

final class AcfMetaParser {
    public static function fromMeta(array $product): array {
        $acf = [];
        if (empty($product['meta_data']) || !is_array($product['meta_data'])) return $acf;
        $meta = [];
        foreach ($product['meta_data'] as $m) {
            if (!isset($m['key'])) continue;
            $meta[$m['key']] = $m['value'] ?? null;
        }
        if (META_STRICT_REF_PAIRS) {
            foreach ($meta as $k => $v) {
                if ($k === '' || $k[0] === '_') continue;
                $ref = '_' . $k;
                if (array_key_exists($ref, $meta)) $acf[$k] = AcfUtil::maybeDecode($v);
            }
        } else {
            foreach ($meta as $k => $v) {
                if ($k === '' || $k[0] === '_') continue;
                $acf[$k] = AcfUtil::maybeDecode($v);
            }
        }
        return $acf;
    }
}

final class AcfRestFetcher {
    private string $baseUrl;
    private int $concurrency;
    public function __construct(string $baseUrl, int $concurrency = ACF_MULTI_CONCURRENCY) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->concurrency = max(1, $concurrency);
    }
    public function isAvailable(): bool {
        $ch = Http::curlHandle();
        curl_setopt($ch, CURLOPT_TIMEOUT, ACF_TIMEOUT_SEC);
        try { Http::getJson($ch, $this->baseUrl . '/wp-json/acf/v3'); return true; }
        catch (\Throwable $e) { return false; }
        finally { curl_close($ch); }
    }
    public function bulkFetch(array $ids): array {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) return [];
        $mh = curl_multi_init();
        $active = 0; $index = 0; $results = [];
        for ($i = 0; $i < $this->concurrency && $index < count($ids); $i++, $index++) {
            $ch = $this->makeHandle($ids[$index]);
            curl_multi_add_handle($mh, $ch);
        }
        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) curl_multi_select($mh, 1.0);
            while ($info = curl_multi_info_read($mh)) {
                $ch   = $info['handle'];
                $id   = (int) curl_getinfo($ch, CURLINFO_PRIVATE);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $body = curl_multi_getcontent($ch);
                $acf = [];
                if ($body !== false && $code >= 200 && $code < 300) {
                    $json = json_decode($body, true);
                    if (json_last_error() === JSON_ERROR_NONE && is_array($json)) {
                        if (isset($json['acf']) && is_array($json['acf'])) $acf = AcfUtil::deepNormalize($json['acf']);
                        elseif (isset($json['data']['acf']) && is_array($json['data']['acf'])) $acf = AcfUtil::deepNormalize($json['data']['acf']);
                    }
                }
                $results[$id] = $acf;
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                if ($index < count($ids)) {
                    $next = $this->makeHandle($ids[$index++]);
                    curl_multi_add_handle($mh, $next);
                    $active++;
                }
            }
        } while ($active > 0 && $status === CURLM_OK);
        curl_multi_close($mh);
        return $results;
    }
    private function makeHandle(int $productId): \CurlHandle {
        $url = $this->baseUrl . '/wp-json/acf/v3/product/' . $productId;
        $ch  = Http::curlHandle();
        curl_setopt_array($ch, [
            CURLOPT_URL     => $url,
            CURLOPT_TIMEOUT => ACF_TIMEOUT_SEC,
            CURLOPT_PRIVATE => (string)$productId,
        ]);
        return $ch;
    }
}

// ==============================
// Catalog exporter (JSON tree)
// ==============================
final class CatalogExporter {
    private WooApiClient $api;
    private ?AcfRestFetcher $acfFetcher;
    public function __construct(WooApiClient $api, ?AcfRestFetcher $acfFetcher = null) {
        $this->api = $api; $this->acfFetcher = $acfFetcher;
    }
    public function export(): array {
        // Categories
        $catParams = ['hide_empty' => HIDE_EMPTY_CAT ? 'true' : 'false'];
        if (USE_FIELDS_FILTER) $catParams['_fields'] = 'id,name,parent,menu_order';
        $categories = $this->api->fetchAll('products/categories', $catParams);
        if (!$categories) return [];

        // Products
        $prodParams = ['status' => PRODUCT_STATUS];
        if (USE_FIELDS_FILTER) $prodParams['_fields'] = 'id,name,menu_order,categories,meta_data,acf';
        $products = $this->api->fetchAll('products', $prodParams);

        // ACF via REST (concurrent)
        $acfById = [];
        if ($this->acfFetcher && $this->acfFetcher->isAvailable()) {
            $ids = array_column($products, 'id');
            $acfById = $this->acfFetcher->bulkFetch($ids);
        }

        // parent → children index
        $childrenByParent = [];
        foreach ($categories as $c) {
            $parent = (int)($c['parent'] ?? 0);
            $childrenByParent[$parent][] = $c;
        }
        foreach ($childrenByParent as &$siblings) {
            usort($siblings, function ($a, $b) {
                $ao = (int)($a['menu_order'] ?? 0);
                $bo = (int)($b['menu_order'] ?? 0);
                if ($ao !== $bo) return $ao <=> $bo;
                return strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? ''));
            });
        } unset($siblings);

        // products by category id (with full ACF de-duplicated)
        $productsByCat = [];
        foreach ($products as $p) {
            $pid    = (int)$p['id'];
            $acfRes = $acfById[$pid] ?? ($p['acf'] ?? []);
            $acfMet = AcfMetaParser::fromMeta($p);

            // Merge smart (avoid raw repeater/group expansions), then filter
            $acf = AcfUtil::mergeSmart(is_array($acfRes) ? $acfRes : [], $acfMet);
            $acf = AcfUtil::filterExcluded($acf);

            $prodOut = ['name' => (string)($p['name'] ?? ''), 'acf' => $acf];

            if (!empty($p['categories']) && is_array($p['categories'])) {
                foreach ($p['categories'] as $c) {
                    if (!isset($c['id'])) continue;
                    $cid = (int)$c['id'];
                    $productsByCat[$cid][] = $prodOut;
                }
            }
        }
        foreach ($productsByCat as &$plist) {
            usort($plist, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        } unset($plist);

        return $this->buildJsonFromParent(0, $childrenByParent, $productsByCat);
    }
    private function buildJsonFromParent(int $parentId, array &$childrenByParent, array &$productsByCat): array {
        if (empty($childrenByParent[$parentId])) return [];
        $out = [];
        foreach ($childrenByParent[$parentId] as $cat) {
            $id = (int)$cat['id'];
            $node = ['name' => (string)($cat['name'] ?? '')];
            if (!empty($childrenByParent[$id])) {
                $children = $this->buildJsonFromParent($id, $childrenByParent, $productsByCat);
                if ($children) $node['children'] = $children;
            } else {
                if (!empty($productsByCat[$id])) $node['products'] = $productsByCat[$id];
            }
            $out[] = $node;
        }
        return $out;
    }
}

// ==============================
// CSV helpers (preserve JSON order; collapse arrays; collapse measure_result* keys)
// ==============================
function is_sequential_array(array $arr): bool {
    return array_keys($arr) === range(0, count($arr) - 1);
}

/** Flatten to dot-keys (keeps insertion order) */
function flatten_for_csv($data, string $prefix = '', array &$out = []): array {
    if (!is_array($data)) {
        if (!is_scalar($data) && $data !== null) $data = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($prefix !== '') $out[$prefix] = $data;
        return $out;
    }

    if (is_sequential_array($data)) {
        if ($data === []) { if ($prefix !== '') $out[$prefix] = ''; return $out; }
        $allScalars = true;
        foreach ($data as $v) { if (is_array($v)) { $allScalars = false; break; } }
        if ($allScalars) {
            $joined = implode(', ', array_map(function($v){
                return is_scalar($v) || $v === null ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }, $data));
            if ($prefix !== '') $out[$prefix] = $joined;
            return $out;
        }
        // array of objects: collect each subkey across rows
        $subkeys = [];
        foreach ($data as $row) {
            if (!is_array($row)) continue;
            foreach ($row as $k => $_) $subkeys[$k] = true;
        }
        foreach (array_keys($subkeys) as $k) {
            $vals = [];
            foreach ($data as $row) {
                $val = $row[$k] ?? '';
                $vals[] = (is_scalar($val) || $val === null) ? (string)$val : json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $key = $prefix === '' ? (string)$k : $prefix . '.' . $k;
            $out[$key] = implode(', ', array_filter($vals, fn($x) => $x !== '' && $x !== 'null'));
        }
        return $out;
    }

    foreach ($data as $k => $v) {
        $key = $prefix === '' ? (string)$k : $prefix . '.' . $k;
        flatten_for_csv($v, $key, $out);
    }
    return $out;
}

/** Build rows from tree (preserves ACF field order) */
function collect_product_rows(array $tree, array $path = []): array {
    $rows = [];
    foreach ($tree as $node) {
        $name = (string)($node['name'] ?? '');
        $newPath = array_merge($path, [$name]);

        if (!empty($node['children'])) {
            $rows = array_merge($rows, collect_product_rows($node['children'], $newPath));
        } elseif (!empty($node['products'])) {
            foreach ($node['products'] as $prod) {
                $row = [
                    'category_path' => implode(' > ', $newPath),
                    'product_name'  => (string)($prod['name'] ?? '')
                ];
                if (isset($prod['acf']) && is_array($prod['acf'])) {
                    $acfFlat = [];
                    flatten_for_csv($prod['acf'], 'acf', $acfFlat);
                    foreach ($acfFlat as $k => $v) { $row[$k] = $v; }
                }
                $rows[] = $row;
            }
        }
    }
    return $rows;
}

/** Utility: is a value "present" (keep zeros) */
function has_value($v): bool {
    if ($v === null) return false;
    if (is_string($v)) return trim($v) !== '' && strtolower(trim($v)) !== 'null';
    if (is_numeric($v)) return true;
    if (is_bool($v)) return true;
    return true;
}

/**
 * Collapse all measure_result* keys into a single "acf.measure_result" column.
 * - Consumes keys:
 *   • acf.measure_result
 *   • acf.measure_result.<subkey>
 *   • acf.measure_result_<idx>_<subkey> (any idx, any subkey)
 * - Joins non-empty values with ", " in index order, and subkey order (frequency, il, coreloss).
 */
function collapse_measure_result_columns(array $rows): array {
    foreach ($rows as &$r) {
        $values = [];

        // 1) take base acf.measure_result if present
        if (isset($r['acf.measure_result']) && has_value($r['acf.measure_result'])) {
            $values[] = trim((string)$r['acf.measure_result']);
        }

        // 2) dot-subkeys: acf.measure_result.frequency / il / coreloss
        $dotSubs = [];
        foreach ($r as $k => $v) {
            if (preg_match('/^acf\.measure_result\.(.+)$/', $k, $m)) {
                if (has_value($v)) {
                    $dotSubs[$m[1]] = trim((string)$v);
                }
                unset($r[$k]);
            }
        }
        foreach (['frequency','il','coreloss'] as $sub) {
            if (isset($dotSubs[$sub]) && $dotSubs[$sub] !== '') $values[] = $dotSubs[$sub];
        }
        // include any other subkeys deterministically
        foreach ($dotSubs as $sub => $val) {
            if (in_array($sub, ['frequency','il','coreloss'], true)) continue;
            if ($val !== '') $values[] = $val;
        }

        // 3) underscore-indexed: acf.measure_result_#_frequency/il/coreloss
        $byIdx = []; // idx => [sub => val]
        foreach ($r as $k => $v) {
            if (preg_match('/^acf\.measure_result_(\d+)_(.+)$/', $k, $m)) {
                $idx = (int)$m[1];
                $sub = $m[2];
                if (!isset($byIdx[$idx])) $byIdx[$idx] = [];
                if (has_value($v)) $byIdx[$idx][$sub] = trim((string)$v);
                unset($r[$k]); // consume
            }
        }
        ksort($byIdx, SORT_NUMERIC);
        foreach ($byIdx as $idx => $subs) {
            foreach (['frequency','il','coreloss'] as $sub) {
                if (isset($subs[$sub]) && $subs[$sub] !== '') $values[] = $subs[$sub];
            }
            // include any extra subs in stable order
            foreach ($subs as $sub => $val) {
                if (in_array($sub, ['frequency','il','coreloss'], true)) continue;
                if ($val !== '') $values[] = $val;
            }
        }

        // 4) write back single column & remove base if it was empty
        $r['acf.measure_result'] = implode(', ', array_filter($values, fn($x) => $x !== ''));
    }
    unset($r);
    return $rows;
}

/** Build header after collapsing, so no duplicate columns appear */
function build_header_preserving_order(array $rows): array {
    $header = ['category_path', 'product_name'];
    $seen   = array_fill_keys($header, true);
    foreach ($rows as $r) {
        foreach ($r as $k => $_) {
            if (!isset($seen[$k])) { $header[] = $k; $seen[$k] = true; }
        }
    }
    return $header;
}

function write_csv(string $path, array $rows): void {
    $fp = fopen($path, 'wb');
    if ($fp === false) throw new RuntimeException("Failed to write: $path");
    $header = build_header_preserving_order($rows);
    fputcsv($fp, $header);
    foreach ($rows as $r) {
        $line = [];
        foreach ($header as $h) $line[] = array_key_exists($h, $r) ? $r[$h] : '';
        fputcsv($fp, $line);
    }
    fclose($fp);
}

// ==============================
// Run
// ==============================
try {
    $api        = new WooApiClient(WC_BASE_URL, WC_CONSUMER_KEY, WC_CONSUMER_SEC);
    $acfFetcher = new AcfRestFetcher(WC_BASE_URL, ACF_MULTI_CONCURRENCY);
    $exporter   = new CatalogExporter($api, $acfFetcher);

    $result = $exporter->export();

    ensure_dir(EXPORT_DIR);
    $jsonPath = EXPORT_DIR . DIRECTORY_SEPARATOR . JSON_FILENAME;
    $csvPath  = EXPORT_DIR . DIRECTORY_SEPARATOR . CSV_FILENAME;

    // Save JSON
    save_json($jsonPath, $result);

    // CSV rows
    $rows = collect_product_rows($result);
    // Collapse duplicated measure_result* into one column
    $rows = collapse_measure_result_columns($rows);
    // Write CSV
    write_csv($csvPath, $rows);

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'json_saved' => $jsonPath,
        'csv_saved'  => $csvPath,
        'products'   => count($rows)
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

} catch (\Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
}
