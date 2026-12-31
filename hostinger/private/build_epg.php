#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Low-memory, streaming XMLTV EPG compiler built for Hostinger shared hosting (PHP CLI).
 *
 * Uses pure C extensions (libcurl, libxml2 XMLReader, zlib) to keep RAM < 30 MB
 * and runtime well within shared-hosting cron limits.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI execution only.\n");
}

@set_time_limit(0);
@ini_set('memory_limit', '256M');
date_default_timezone_set('UTC');

const CHUNK_SIZE = 1048576; // 1 MiB

function logMsg(string $level, string $msg): void
{
    $ts = gmdate('Y-m-d H:i:s');
    fwrite(STDERR, "{$ts} [{$level}] {$msg}\n");
}

function formatBytes(int $bytes): string
{
    $value = (float)$bytes;
    foreach (['B', 'KB', 'MB', 'GB'] as $unit) {
        if ($value < 1024.0 || $unit === 'GB') {
            return sprintf('%.2f %s', $value, $unit);
        }
        $value /= 1024.0;
    }
    return "{$bytes} B";
}

function parseXmltvTime(?string $raw): ?int
{
    if ($raw === null) {
        return null;
    }
    $text = trim($raw);
    if ($text === '') {
        return null;
    }

    $parts = preg_split('/\s+/', $text, 2);
    $dtPart = $parts[0] ?? '';
    $tzPart = $parts[1] ?? '+0000';

    if (strlen($dtPart) < 14) {
        $dtPart = str_pad($dtPart, 14, '0');
    } else {
        $dtPart = substr($dtPart, 0, 14);
    }

    if (!ctype_digit($dtPart)) {
        return null;
    }

    $year   = (int)substr($dtPart, 0, 4);
    $month  = (int)substr($dtPart, 4, 2);
    $day    = (int)substr($dtPart, 6, 2);
    $hour   = (int)substr($dtPart, 8, 2);
    $minute = (int)substr($dtPart, 10, 2);
    $second = (int)substr($dtPart, 12, 2);

    $utcTs = gmmktime($hour, $minute, $second, $month, $day, $year);
    if ($utcTs === false) {
        return null;
    }

    $tzUpper = strtoupper($tzPart);
    if ($tzUpper === 'Z' || $tzUpper === 'UTC' || $tzUpper === 'GMT') {
        $offsetSec = 0;
    } elseif (preg_match('/^([+-])(\d{2})(\d{2})$/', $tzPart, $m)) {
        $sign = ($m[1] === '+') ? 1 : -1;
        $offsetSec = $sign * (((int)$m[2] * 3600) + ((int)$m[3] * 60));
    } else {
        $offsetSec = 0;
    }

    return $utcTs - $offsetSec;
}

function downloadSource(
    string $url,
    string $destPath,
    int $timeout,
    int $connectTimeout,
    int $maxRetries,
    int $backoff,
    string $userAgent
): array {
    $lastErr = null;

    for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
        $tmpPath = $destPath . '.download';
        @unlink($tmpPath);

        logMsg('INFO', "Downloading {$url} (attempt {$attempt}/{$maxRetries})...");
        $fp = @fopen($tmpPath, 'wb');
        if ($fp === false) {
            return [false, "Cannot open temp file {$tmpPath}"];
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 10,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_USERAGENT      => $userAgent,
            CURLOPT_ENCODING       => '', // Enables automatic gzip/deflate decompression in libcurl
            CURLOPT_COOKIEFILE     => '', // In-memory cookie jar for redirect flows
            CURLOPT_HTTPHEADER     => ['Accept: application/xml, text/xml, */*;q=0.8'],
            CURLOPT_FAILONERROR    => true,
        ]);

        $ok = curl_exec($ch);
        $curlErr = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fp);

        if ($ok && $httpCode === 200 && is_file($tmpPath)) {
            $size = filesize($tmpPath);
            if ($size !== false && $size >= 128) {
                // Handle raw .gz file if server sent gzipped payload without Content-Encoding header
                $fh = fopen($tmpPath, 'rb');
                $magic = $fh ? fread($fh, 2) : '';
                if ($fh) {
                    fclose($fh);
                }

                if ($magic === "\x1f\x8b") {
                    $decompressed = $destPath . '.ungz';
                    if (!decompressGzip($tmpPath, $decompressed)) {
                        @unlink($tmpPath);
                        @unlink($decompressed);
                        $lastErr = 'Failed to decompress raw gzip response';
                        logMsg('WARN', "Download failed for {$url}: {$lastErr}");
                        if ($attempt < $maxRetries) {
                            sleep($backoff * $attempt);
                        }
                        continue;
                    }
                    @unlink($tmpPath);
                    rename($decompressed, $destPath);
                } else {
                    rename($tmpPath, $destPath);
                }

                $finalSize = filesize($destPath) ?: 0;
                logMsg('INFO', "Downloaded {$url} (" . formatBytes($finalSize) . ')');
                return [true, null];
            }
            $lastErr = "Downloaded file too small (" . ($size ?: 0) . " bytes)";
        } else {
            $lastErr = "HTTP {$httpCode}: {$curlErr}";
        }

        @unlink($tmpPath);
        logMsg('WARN', "Download failed for {$url} (attempt {$attempt}/{$maxRetries}): {$lastErr}");
        if ($attempt < $maxRetries) {
            sleep($backoff * $attempt);
        }
    }

    return [false, $lastErr ?? 'Unknown download error'];
}

function compressGzip(string $srcPath, string $destGzPath, int $level = 4): bool
{
    $dir = dirname($destGzPath);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    $tmpGz = $destGzPath . '.tmp';
    $in = @fopen($srcPath, 'rb');
    $out = @gzopen($tmpGz, 'wb' . $level);
    if ($in === false || $out === false) {
        if ($in) {
            fclose($in);
        }
        if ($out) {
            gzclose($out);
        }
        @unlink($tmpGz);
        return false;
    }

    while (!feof($in)) {
        $buf = fread($in, CHUNK_SIZE);
        if ($buf === false) {
            fclose($in);
            gzclose($out);
            @unlink($tmpGz);
            return false;
        }
        if ($buf !== '') {
            gzwrite($out, $buf);
        }
    }

    fclose($in);
    gzclose($out);
    return rename($tmpGz, $destGzPath);
}

function decompressGzip(string $srcGzPath, string $destPath): bool
{
    if (!is_file($srcGzPath)) {
        return false;
    }
    $tmp = $destPath . '.tmp';
    $in = @gzopen($srcGzPath, 'rb');
    $out = @fopen($tmp, 'wb');
    if ($in === false || $out === false) {
        if ($in) {
            gzclose($in);
        }
        if ($out) {
            fclose($out);
        }
        @unlink($tmp);
        return false;
    }

    while (!gzeof($in)) {
        $buf = gzread($in, CHUNK_SIZE);
        if ($buf === false) {
            gzclose($in);
            fclose($out);
            @unlink($tmp);
            return false;
        }
        if ($buf !== '') {
            fwrite($out, $buf);
        }
    }

    gzclose($in);
    fclose($out);
    return rename($tmp, $destPath);
}

/**
 * Stream-validate an XMLTV document in pure C libxml2 and count channels & programmes.
 */
function validateSingleXml(string $xmlPath): array
{
    libxml_use_internal_errors(true);
    libxml_clear_errors();

    $reader = new XMLReader();
    $flags = LIBXML_COMPACT | LIBXML_NONET | LIBXML_PARSEHUGE;
    if (!$reader->open($xmlPath, null, $flags)) {
        return [false, 0, 0, "Failed to open XML file {$xmlPath}"];
    }

    $rootTag = null;
    $channels = 0;
    $programmes = 0;

    // Locate root element
    while ($reader->read()) {
        if ($reader->nodeType === XMLReader::ELEMENT) {
            $rootTag = $reader->name;
            break;
        }
    }

    if ($rootTag !== 'tv') {
        $reader->close();
        $errs = libxml_get_errors();
        libxml_clear_errors();
        $detail = !empty($errs) ? trim($errs[0]->message) : "Unexpected root <{$rootTag}>";
        return [false, 0, 0, $detail];
    }

    // Move to first depth-1 child element and step across siblings with next()
    $hasChild = false;
    while ($reader->read()) {
        if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 1) {
            $hasChild = true;
            break;
        }
        if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === 0) {
            break;
        }
    }

    while ($hasChild) {
        if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 1) {
            if ($reader->name === 'channel') {
                $channels++;
            } elseif ($reader->name === 'programme') {
                $programmes++;
            }
        }
        $hasChild = $reader->next();
    }

    // Finish reading to EOF so libxml verifies closing </tv> tag
    while ($reader->read()) {
        // drain
    }

    $reader->close();
    $errors = libxml_get_errors();
    libxml_clear_errors();

    foreach ($errors as $err) {
        if ($err->level === LIBXML_ERR_ERROR || $err->level === LIBXML_ERR_FATAL) {
            return [false, 0, 0, "XML parse error (line {$err->line}): " . trim($err->message)];
        }
    }

    if ($channels === 0 || $programmes === 0) {
        return [false, $channels, $programmes, "Insufficient data (channels={$channels}, programmes={$programmes})"];
    }

    return [true, $channels, $programmes, null];
}

function mergeSources(
    array &$activeSources,
    string $outXmlPath,
    string $outGzPath,
    string $generatorName,
    string $generatorUrl,
    int $nowUtc,
    int $retainPastHours,
    int $gzipLevel,
    bool $writeUncompressedXml,
    string $workDir
): array {
    $cutoffUtc = $nowUtc - ($retainPastHours * 3600);

    // Channel ownership map: channel_id => source index that claimed it (~1-2 MB RAM)
    $claimedChannels = [];

    $totalChannels = 0;
    $duplicateChannels = 0;
    $totalProgrammes = 0;
    $duplicateProgrammes = 0;
    $prunedPastProgrammes = 0;
    $minStartUtc = null;
    $maxStopUtc = null;

    $channelsPart = $workDir . '/channels.part';
    $programmesPart = $workDir . '/programmes.part';

    $chOut = fopen($channelsPart, 'wb');
    $prOut = fopen($programmesPart, 'wb');
    if ($chOut === false || $prOut === false) {
        throw new RuntimeException('Failed to open temporary merge part files');
    }

    $flags = LIBXML_COMPACT | LIBXML_NONET | LIBXML_PARSEHUGE;

    foreach ($activeSources as $srcIdx => &$src) {
        $srcId = $src['id'];
        $xmlPath = $src['xml_path'];
        $srcChAdded = 0;
        $srcPrAdded = 0;

        logMsg('INFO', "Merging source '{$srcId}'...");
        $reader = new XMLReader();
        if (!$reader->open($xmlPath, null, $flags)) {
            fclose($chOut);
            fclose($prOut);
            throw new RuntimeException("Failed to open {$xmlPath} for merging");
        }

        // Advance to first depth-1 element
        $hasChild = false;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 1) {
                $hasChild = true;
                break;
            }
            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === 0) {
                break;
            }
        }

        // Tiny per-channel dedupe map (resets whenever consecutive channel changes -> ~20 KB RAM)
        $lastChanId = null;
        $currentChanStarts = [];

        while ($hasChild) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 1) {
                $tag = $reader->name;

                if ($tag === 'channel') {
                    $cid = trim((string)$reader->getAttribute('id'));
                    if ($cid !== '') {
                        if (!isset($claimedChannels[$cid])) {
                            $claimedChannels[$cid] = $srcIdx;
                            $outer = $reader->readOuterXml();
                            if ($outer !== '') {
                                fwrite($chOut, '  ' . $outer . "\n");
                                $totalChannels++;
                                $srcChAdded++;
                            }
                        } else {
                            $duplicateChannels++;
                        }
                    }
                } elseif ($tag === 'programme') {
                    $cid = trim((string)$reader->getAttribute('channel'));
                    $startRaw = trim((string)$reader->getAttribute('start'));
                    $stopRaw = trim((string)$reader->getAttribute('stop'));

                    if ($cid !== '' && $startRaw !== '') {
                        // Skip programmes for channels already owned by a higher-priority source
                        if (isset($claimedChannels[$cid]) && $claimedChannels[$cid] !== $srcIdx) {
                            $duplicateProgrammes++;
                        } else {
                            $startTs = parseXmltvTime($startRaw);
                            $stopTs = parseXmltvTime($stopRaw) ?? $startTs;

                            if ($stopTs !== null && $stopTs < $cutoffUtc) {
                                $prunedPastProgrammes++;
                            } else {
                                if ($cid !== $lastChanId) {
                                    $lastChanId = $cid;
                                    $currentChanStarts = [];
                                }

                                if (!isset($currentChanStarts[$startRaw])) {
                                    $currentChanStarts[$startRaw] = true;
                                    $outer = $reader->readOuterXml();
                                    if ($outer !== '') {
                                        fwrite($prOut, '  ' . $outer . "\n");
                                        $totalProgrammes++;
                                        $srcPrAdded++;

                                        if ($startTs !== null && ($minStartUtc === null || $startTs < $minStartUtc)) {
                                            $minStartUtc = $startTs;
                                        }
                                        if ($stopTs !== null && ($maxStopUtc === null || $stopTs > $maxStopUtc)) {
                                            $maxStopUtc = $stopTs;
                                        }
                                    }
                                } else {
                                    $duplicateProgrammes++;
                                }
                            }
                        }
                    }
                }
            }

            $hasChild = $reader->next();
        }

        $reader->close();
        $src['merged_channels'] = $srcChAdded;
        $src['merged_programmes'] = $srcPrAdded;
        logMsg('INFO', "Merged '{$srcId}': +{$srcChAdded} channels, +{$srcPrAdded} programmes");
    }
    unset($src);

    fclose($chOut);
    fclose($prOut);

    // Assemble final output files in one streaming pass
    $outDir = dirname($outGzPath);
    if (!is_dir($outDir)) {
        mkdir($outDir, 0755, true);
    }

    $tmpXml = $writeUncompressedXml ? ($outXmlPath . '.tmp') : ($workDir . '/guide.xml.tmp');
    $tmpGz = $outGzPath . '.tmp';

    $genNameEsc = htmlspecialchars($generatorName, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $genUrlEsc = htmlspecialchars($generatorUrl, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $header = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
        . "<tv generator-info-name=\"{$genNameEsc}\" generator-info-url=\"{$genUrlEsc}\">\n";
    $footer = "</tv>\n";

    logMsg('INFO', 'Writing guide.xml and guide.xml.gz...');
    $xmlFp = fopen($tmpXml, 'wb');
    $gzFp = gzopen($tmpGz, 'wb' . $gzipLevel);
    if ($xmlFp === false || $gzFp === false) {
        if ($xmlFp) {
            fclose($xmlFp);
        }
        if ($gzFp) {
            gzclose($gzFp);
        }
        @unlink($tmpXml);
        @unlink($tmpGz);
        throw new RuntimeException('Failed to open output files for writing');
    }

    fwrite($xmlFp, $header);
    gzwrite($gzFp, $header);

    foreach ([$channelsPart, $programmesPart] as $partPath) {
        $in = fopen($partPath, 'rb');
        if ($in === false) {
            fclose($xmlFp);
            gzclose($gzFp);
            @unlink($tmpXml);
            @unlink($tmpGz);
            throw new RuntimeException("Failed to read {$partPath}");
        }
        while (!feof($in)) {
            $chunk = fread($in, CHUNK_SIZE);
            if ($chunk !== false && $chunk !== '') {
                fwrite($xmlFp, $chunk);
                gzwrite($gzFp, $chunk);
            }
        }
        fclose($in);
        @unlink($partPath);
    }

    fwrite($xmlFp, $footer);
    gzwrite($gzFp, $footer);
    fclose($xmlFp);
    gzclose($gzFp);

    // Final XML well-formedness check before atomic swap
    logMsg('INFO', 'Validating assembled XML well-formedness...');
    [$ok, $vCh, $vPr, $err] = validateSingleXml($tmpXml);
    if (!$ok) {
        @unlink($tmpXml);
        @unlink($tmpGz);
        throw new RuntimeException("Merged guide failed XML validation: {$err}");
    }

    $xmlBytes = filesize($tmpXml) ?: 0;
    $gzBytes = filesize($tmpGz) ?: 0;

    $futureHours = ($maxStopUtc !== null)
        ? round(($maxStopUtc - $nowUtc) / 3600.0, 1)
        : 0.0;

    return [
        'tmp_xml'                      => $tmpXml,
        'tmp_gz'                       => $tmpGz,
        'total_channels'               => $totalChannels,
        'verified_channels'            => $vCh,
        'duplicate_channels_skipped'   => $duplicateChannels,
        'total_programmes'             => $totalProgrammes,
        'verified_programmes'          => $vPr,
        'duplicate_programmes_skipped' => $duplicateProgrammes,
        'pruned_past_programmes'       => $prunedPastProgrammes,
        'min_start_utc'                => $minStartUtc ? gmdate('c', $minStartUtc) : null,
        'max_stop_utc'                 => $maxStopUtc ? gmdate('c', $maxStopUtc) : null,
        'future_coverage_hours'        => $futureHours,
        'xml_bytes'                    => $xmlBytes,
        'gz_bytes'                     => $gzBytes,
    ];
}

function writeStatusHtml(array $status, string $baseUrl, bool $hasXml, string $path): void
{
    $m = $status['metrics'];
    $base = rtrim($baseUrl, '/');
    $gzUrl = ($base !== '') ? "{$base}/guide.xml.gz" : 'guide.xml.gz';
    $xmlUrl = ($base !== '') ? "{$base}/guide.xml" : 'guide.xml';

    $rows = '';
    foreach ($status['sources'] as $s) {
        $st = $s['status'];
        $color = ($st === 'fresh') ? '#16a34a' : (($st === 'cached') ? '#d97706' : '#dc2626');
        $label = ($st === 'fresh') ? 'Fresh' : (($st === 'cached') ? 'Cached Fallback' : 'Failed');
        $name = htmlspecialchars((string)$s['name'], ENT_QUOTES, 'UTF-8');
        $id = htmlspecialchars((string)$s['id'], ENT_QUOTES, 'UTF-8');
        $note = htmlspecialchars((string)($s['error'] ?? 'OK'), ENT_QUOTES, 'UTF-8');
        $rows .= "<tr>"
            . "<td><strong>{$name}</strong> <code>{$id}</code></td>"
            . "<td><span class='badge' style='background:{$color}'>{$label}</span></td>"
            . "<td>" . number_format((int)$s['raw_channels']) . "</td>"
            . "<td>" . number_format((int)$s['raw_programmes']) . "</td>"
            . "<td>{$note}</td>"
            . "</tr>";
    }

    $gzEsc = htmlspecialchars($gzUrl, ENT_QUOTES, 'UTF-8');
    $xmlEsc = htmlspecialchars($xmlUrl, ENT_QUOTES, 'UTF-8');
    $builtAt = htmlspecialchars((string)$status['built_at_utc'], ENT_QUOTES, 'UTF-8');
    $xmlItem = $hasXml
        ? "<li><strong>Uncompressed XML (<code>.xml</code> — fallback):</strong> <a href=\"{$xmlEsc}\"><code>{$xmlEsc}</code></a> (" . formatBytes((int)$m['xml_bytes']) . ")</li>"
        : '';

    $html = <<<HTML
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>IPTV EPG Guide Status</title>
  <style>
    :root { color-scheme: dark light; font-family: system-ui, -apple-system, sans-serif; }
    body { max-width: 820px; margin: 2rem auto; padding: 0 1rem; line-height: 1.5; }
    .card { border: 1px solid #8884; border-radius: 10px; padding: 1.25rem; margin-bottom: 1.25rem; }
    .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 0.75rem; }
    .stat { padding: 0.75rem; border-radius: 8px; background: #8881; }
    .stat .label { font-size: 0.8rem; opacity: 0.75; }
    .stat .val { font-size: 1.25rem; font-weight: 700; }
    code { background: #8882; padding: 0.15rem 0.35rem; border-radius: 4px; word-break: break-all; }
    table { width: 100%; border-collapse: collapse; margin-top: 0.5rem; }
    th, td { text-align: left; padding: 0.5rem; border-bottom: 1px solid #8883; }
    .badge { color: #fff; padding: 0.15rem 0.5rem; border-radius: 999px; font-size: 0.8rem; font-weight: 600; }
  </style>
</head>
<body>
  <h1>IPTV EPG Guide (CA + US + UK)</h1>
  <p>Last updated: <code>{$builtAt}</code> &middot; Rebuilds automatically every 12 hours.</p>

  <div class="card">
    <h2>Download URLs for Your IPTV Player</h2>
    <ul>
      <li><strong>Recommended — Compressed (<code>.xml.gz</code>):</strong> <a href="{$gzEsc}"><code>{$gzEsc}</code></a> ({$m['gz_size_human']})</li>
      {$xmlItem}
      <li><strong>Machine-readable status:</strong> <a href="status.json"><code>status.json</code></a></li>
    </ul>
  </div>

  <div class="card">
    <h2>Latest Build Metrics</h2>
    <div class="grid">
      <div class="stat"><div class="label">Channels</div><div class="val">{$m['channels_fmt']}</div></div>
      <div class="stat"><div class="label">Programmes</div><div class="val">{$m['programmes_fmt']}</div></div>
      <div class="stat"><div class="label">Future Coverage</div><div class="val">{$m['future_coverage_hours']}h</div></div>
      <div class="stat"><div class="label">Compressed Size</div><div class="val">{$m['gz_size_human']}</div></div>
    </div>
  </div>

  <div class="card">
    <h2>Upstream Source Health</h2>
    <table>
      <thead><tr><th>Source</th><th>Status</th><th>Channels</th><th>Programmes</th><th>Details</th></tr></thead>
      <tbody>{$rows}</tbody>
    </table>
  </div>
</body>
</html>

HTML;

    $tmp = $path . '.tmp';
    file_put_contents($tmp, $html);
    rename($tmp, $path);
}

function removeDirRecursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $p = $dir . '/' . $item;
        if (is_dir($p)) {
            removeDirRecursive($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
}

function main(): int
{
    $t0 = microtime(true);
    $opts = getopt('', ['config:', 'cache-dir:', 'out-dir:', 'base-url::']);

    $baseDir = __DIR__;
    $configPath = $opts['config'] ?? ($baseDir . '/config.json');
    $cacheDir = rtrim($opts['cache-dir'] ?? ($baseDir . '/cache'), '/');
    $outDir = rtrim($opts['out-dir'] ?? ($baseDir . '/dist'), '/');

    if (!is_file($configPath)) {
        logMsg('ERROR', "Config file not found: {$configPath}");
        return 1;
    }

    $cfg = json_decode((string)file_get_contents($configPath), true);
    if (!is_array($cfg) || empty($cfg['sources'])) {
        logMsg('ERROR', "Invalid config.json: {$configPath}");
        return 1;
    }

    if (!is_dir($cacheDir)) {
        mkdir($cacheDir, 0755, true);
    }
    if (!is_dir($outDir)) {
        mkdir($outDir, 0755, true);
    }

    // Prevent overlapping cron runs
    $lockFp = fopen($cacheDir . '/build.lock', 'c');
    if ($lockFp === false || !flock($lockFp, LOCK_EX | LOCK_NB)) {
        logMsg('WARN', 'Another EPG build is already running; exiting.');
        return 0;
    }

    $workDir = $cacheDir . '/work-' . getmypid();
    if (!is_dir($workDir)) {
        mkdir($workDir, 0755, true);
    }

    try {
        $fetchCfg = $cfg['fetch'] ?? [];
        $mergeCfg = $cfg['merge'] ?? [];
        $valCfg = $cfg['validation'] ?? [];

        $timeout = (int)($fetchCfg['timeout_seconds'] ?? 120);
        $connectTimeout = (int)($fetchCfg['connect_timeout_seconds'] ?? 20);
        $maxRetries = (int)($fetchCfg['max_retries'] ?? 3);
        $backoff = (int)($fetchCfg['retry_backoff_seconds'] ?? 5);
        $userAgent = (string)($fetchCfg['user_agent'] ?? 'iptv-epg-compiler/1.0');

        $retainPastHours = (int)($mergeCfg['retain_past_hours'] ?? 24);
        $gzipLevel = max(1, min(9, (int)($mergeCfg['gzip_level'] ?? 6)));
        $writeUncompressedXml = (bool)($mergeCfg['write_uncompressed_xml'] ?? true);

        $baseUrl = (string)($opts['base-url'] ?? ($cfg['base_url'] ?? ''));

        $nowUtc = time();
        $prevStatusPath = $cacheDir . '/previous_status.json';
        $prevStatus = is_file($prevStatusPath)
            ? json_decode((string)file_get_contents($prevStatusPath), true)
            : null;

        $sourceReports = [];
        $activeSources = [];

        foreach ($cfg['sources'] as $src) {
            $srcId = (string)$src['id'];
            $srcName = (string)($src['name'] ?? $srcId);
            $srcUrl = (string)$src['url'];

            $workXml = "{$workDir}/{$srcId}.xml";
            $cacheGz = "{$cacheDir}/source-{$srcId}.xml.gz";

            $report = [
                'id'             => $srcId,
                'name'           => $srcName,
                'url'            => $srcUrl,
                'status'         => 'failed',
                'raw_channels'   => 0,
                'raw_programmes' => 0,
                'error'          => null,
            ];

            [$dlOk, $dlErr] = downloadSource(
                $srcUrl,
                $workXml,
                $timeout,
                $connectTimeout,
                $maxRetries,
                $backoff,
                $userAgent
            );

            if ($dlOk) {
                [$valid, $chCnt, $prCnt, $valErr] = validateSingleXml($workXml);
                if ($valid) {
                    compressGzip($workXml, $cacheGz, 4);
                    $report['status'] = 'fresh';
                    $report['raw_channels'] = $chCnt;
                    $report['raw_programmes'] = $prCnt;
                    $activeSources[] = ['id' => $srcId, 'name' => $srcName, 'xml_path' => $workXml];
                    $sourceReports[] = $report;
                    logMsg('INFO', "Source '{$srcId}' fresh & valid ({$chCnt} channels, {$prCnt} programmes)");
                    continue;
                }
                $dlErr = "Validation failed: {$valErr}";
                logMsg('WARN', "Source '{$srcId}' downloaded but invalid: {$valErr}");
            }

            // Fallback to cached copy
            logMsg('WARN', "Attempting cached fallback for source '{$srcId}'...");
            if (decompressGzip($cacheGz, $workXml)) {
                [$valid, $chCnt, $prCnt, $valErr] = validateSingleXml($workXml);
                if ($valid) {
                    $report['status'] = 'cached';
                    $report['raw_channels'] = $chCnt;
                    $report['raw_programmes'] = $prCnt;
                    $report['error'] = "Used cached copy ({$dlErr})";
                    $activeSources[] = ['id' => $srcId, 'name' => $srcName, 'xml_path' => $workXml];
                    $sourceReports[] = $report;
                    logMsg('WARN', "Source '{$srcId}' recovered from cache ({$chCnt} channels, {$prCnt} programmes)");
                    continue;
                }
                $dlErr = "{$dlErr}; cache invalid: {$valErr}";
            }

            $report['error'] = $dlErr ?? 'Unknown failure';
            $sourceReports[] = $report;
            logMsg('ERROR', "Source '{$srcId}' failed with no usable cache: {$report['error']}");
        }

        $minSourcesOk = (int)($valCfg['min_sources_ok'] ?? 1);
        if (count($activeSources) < $minSourcesOk) {
            logMsg('ERROR', 'Aborting publish: only ' . count($activeSources) . " sources succeeded (min_sources_ok={$minSourcesOk})");
            return 1;
        }

        $outXml = "{$outDir}/guide.xml";
        $outGz = "{$outDir}/guide.xml.gz";

        $result = mergeSources(
            $activeSources,
            $outXml,
            $outGz,
            (string)($cfg['generator_name'] ?? 'iptv-epg-compiler-php'),
            (string)($cfg['generator_url'] ?? $baseUrl),
            $nowUtc,
            $retainPastHours,
            $gzipLevel,
            $writeUncompressedXml,
            $workDir
        );

        $tmpXml = $result['tmp_xml'];
        $tmpGz = $result['tmp_gz'];
        unset($result['tmp_xml'], $result['tmp_gz']);

        // Pre-publish validation gate (refuse to touch live files if checks fail)
        $failures = [];
        $minChannels = (int)($valCfg['min_channels'] ?? 100);
        $minProgrammes = (int)($valCfg['min_programmes'] ?? 1000);
        $minFutureHours = (float)($valCfg['min_future_hours'] ?? 24);
        $maxDropRatio = (float)($valCfg['max_channel_drop_ratio'] ?? 0.5);

        if ($result['total_channels'] < $minChannels) {
            $failures[] = "total_channels {$result['total_channels']} < min_channels {$minChannels}";
        }
        if ($result['total_programmes'] < $minProgrammes) {
            $failures[] = "total_programmes {$result['total_programmes']} < min_programmes {$minProgrammes}";
        }
        if ($result['future_coverage_hours'] < $minFutureHours) {
            $failures[] = "future_coverage_hours {$result['future_coverage_hours']} < min_future_hours {$minFutureHours}";
        }

        if (is_array($prevStatus) && isset($prevStatus['metrics']['total_channels'])) {
            $prevCh = (int)$prevStatus['metrics']['total_channels'];
            if ($prevCh > 0) {
                $dropRatio = ($prevCh - $result['total_channels']) / $prevCh;
                if ($dropRatio > $maxDropRatio) {
                    $failures[] = sprintf(
                        'channel count dropped by %.1f%% (%d -> %d), exceeding %.0f%%',
                        $dropRatio * 100,
                        $prevCh,
                        $result['total_channels'],
                        $maxDropRatio * 100
                    );
                }
            }
        }

        if (!empty($failures)) {
            @unlink($tmpXml);
            @unlink($tmpGz);
            logMsg('ERROR', 'Validation gate FAILED — keeping existing live guide untouched:');
            foreach ($failures as $reason) {
                logMsg('ERROR', "  - {$reason}");
            }
            return 1;
        }

        // Atomic publish
        rename($tmpGz, $outGz);
        if ($writeUncompressedXml) {
            rename($tmpXml, $outXml);
        } else {
            @unlink($tmpXml);
        }

        $elapsed = round(microtime(true) - $t0, 1);
        $peakMem = formatBytes(memory_get_peak_usage(true));

        $statusPayload = [
            'built_at_utc'     => gmdate('Y-m-d\TH:i:s\Z', $nowUtc),
            'elapsed_seconds'  => $elapsed,
            'peak_memory'      => $peakMem,
            'metrics'          => $result,
            'sources'          => $sourceReports,
        ];

        $jsonStr = json_encode($statusPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        file_put_contents("{$outDir}/status.json.tmp", $jsonStr);
        rename("{$outDir}/status.json.tmp", "{$outDir}/status.json");
        file_put_contents($prevStatusPath, $jsonStr);

        // Add display-formatted fields for HTML rendering
        $htmlStatus = $statusPayload;
        $htmlStatus['metrics']['channels_fmt'] = number_format((int)$result['total_channels']);
        $htmlStatus['metrics']['programmes_fmt'] = number_format((int)$result['total_programmes']);
        $htmlStatus['metrics']['gz_size_human'] = formatBytes((int)$result['gz_bytes']);
        writeStatusHtml($htmlStatus, $baseUrl, $writeUncompressedXml, "{$outDir}/index.html");

        logMsg(
            'INFO',
            sprintf(
                'SUCCESS in %.1fs (peak RAM %s): %d channels, %d programmes, %.1fh future | guide.xml=%s, guide.xml.gz=%s',
                $elapsed,
                $peakMem,
                $result['total_channels'],
                $result['total_programmes'],
                $result['future_coverage_hours'],
                formatBytes((int)$result['xml_bytes']),
                formatBytes((int)$result['gz_bytes'])
            )
        );
        return 0;
    } catch (Throwable $e) {
        logMsg('ERROR', 'Unhandled exception: ' . $e->getMessage());
        return 1;
    } finally {
        removeDirRecursive($workDir);
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
}

exit(main());
