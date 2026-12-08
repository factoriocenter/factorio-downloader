<?php
/**
 * scripts/update-versions.php
 *
 * Keeps versions.json in sync with Factorio's OFFICIAL data. Run daily by
 * .github/workflows/update-versions.yml (and manually via `php scripts/update-versions.php`).
 *
 * Source of truth
 * ---------------
 * The official archive page (https://factorio.com/download/archive/) lists EVERY
 * released version and tags each one with a CSS class:
 *
 *     <a class="slot-button-inline version-button-stable"       href="/download/archive/2.1.25">
 *     <a class="slot-button-inline version-button-experimental" href="/download/archive/2.1.26">
 *
 * That page is what the factorio.com version picker shows (stable in white,
 * experimental in gray), so it is the authority for:
 *   - which versions exist (no more versions lost because they were the
 *     experimental head for less than a day, e.g. 2.1.13 / 2.1.15), and
 *   - the stable/experimental channel of every version (old versions included).
 *
 * Other sources (used to complement / as fallback):
 *   - https://factorio.com/api/latest-releases
 *       current stable/experimental head per build. Used for versions the
 *       archive does not list yet, and as the trigger for the demo build.
 *   - https://updater.factorio.com/get-available-versions
 *       headless (server) package history. Only versions that the archive also
 *       lists are accepted, so old incremental patches never leak in.
 *   - https://factorio.com/download/archive/<version>
 *       fetched ONLY for versions new to this run (a handful a day) to detect
 *       whether a demo / headless package was published for them.
 *
 * Which distro gets which version
 * -------------------------------
 *   factorio (alpha)      every version on the archive page.
 *   spaceage (expansion)  every archive version >= 2.0.7 (Space Age launch).
 *   server   (headless)   versions already known + headless updater history +
 *                         latest-releases heads + archive pages with a headless link.
 *   demo                  versions already known + latest-releases demo heads +
 *                         archive pages with a demo link (the demo is not
 *                         released for every version).
 *
 * Channel rule (same for every distro):
 *   1. A version that is the current STABLE head of that build in latest-releases
 *      is stable (covers the minutes/hours before the archive page updates).
 *   2. Otherwise the archive page class decides.
 *   3. A version not on the archive page yet is experimental.
 * Every version is in exactly ONE list (stable XOR experimental) per distro.
 *
 * Safety: if the archive page cannot be fetched or parsed (or looks truncated),
 * nothing already known is reclassified or removed; only latest-releases heads
 * are applied, like the old updater did.
 *
 * Output: versions.json keeps the same per-distro shape the site already uses,
 * plus two derived keys: "all" (every version, descending) and "channels"
 * (version => "stable" | "experimental", for the version picker colors).
 * The file is written only when something actually changed.
 *
 * Testability: defining FACTORIO_UPDATER_LIB before including this file loads the
 * helpers without running the fetch/write "main".
 */

const ARCHIVE_URL            = 'https://factorio.com/download/archive/';
const ARCHIVE_VERSION_URL    = 'https://factorio.com/download/archive/%s';
const LATEST_RELEASES_URL    = 'https://factorio.com/api/latest-releases';
const AVAILABLE_VERSIONS_URL = 'https://updater.factorio.com/get-available-versions';

// distro (versions.json key) => build name (latest-releases / get-download key)
const DISTROS = [
    'factorio' => 'alpha',
    'demo'     => 'demo',
    'server'   => 'headless',
    'spaceage' => 'expansion',
];

const HEADLESS_PACKAGE   = 'core-linux_headless64';
const SPACE_AGE_FIRST    = '2.0.7';
// The archive lists 135 versions as of 2.1.26; anything far below that means the
// page changed or came back truncated, so we refuse to trust it.
const ARCHIVE_MIN_VERSIONS = 100;
// Upper bound of per-version archive pages fetched in one run (rate-limit friendly).
const MAX_VERSION_PAGES  = 15;

// ---------------------------------------------------------------------------
// Pure helpers (no I/O)
// ---------------------------------------------------------------------------
function is_valid_version($v): bool
{
    return is_string($v) && preg_match('/^\d+\.\d+\.\d+$/', $v) === 1;
}

function uniq_sorted_asc(array $versions): array
{
    $versions = array_values(array_unique(array_filter($versions, 'is_valid_version')));
    usort($versions, 'version_compare');
    return $versions;
}

function uniq_sorted_desc(array $versions): array
{
    return array_reverse(uniq_sorted_asc($versions));
}

/**
 * Parse the archive index HTML into [version => 'stable'|'experimental'].
 * Attribute order inside the <a> tag does not matter.
 */
function factorio_parse_archive(string $html): array
{
    $channels = [];
    if (!preg_match_all('/<a\b[^>]*>/i', $html, $tags)) {
        return $channels;
    }
    foreach ($tags[0] as $tag) {
        if (!preg_match('#href\s*=\s*["\'][^"\']*/download/archive/(\d+\.\d+\.\d+)/?["\']#i', $tag, $h)) {
            continue;
        }
        if (!preg_match('/version-button-(stable|experimental)\b/i', $tag, $c)) {
            continue;
        }
        $channels[$h[1]] = strtolower($c[1]);
    }
    return $channels;
}

/**
 * Parse one /download/archive/<version> page into the builds it offers
 * WITHOUT login (demo and headless are public; alpha/expansion need login and
 * are not detectable there). Returns e.g. ['demo' => true, 'headless' => true].
 */
function factorio_parse_version_page(string $html, string $version): array
{
    $builds = [];
    $v = preg_quote($version, '#');
    if (preg_match_all("#/get-download/$v/([a-z]+)/#i", $html, $m)) {
        foreach ($m[1] as $b) {
            $builds[strtolower($b)] = true;
        }
    }
    return $builds;
}

/** Every version a distro currently holds (stable + experimental). */
function distro_versions(array $data, string $distro): array
{
    return array_merge(
        $data[$distro]['stable'] ?? [],
        $data[$distro]['experimental'] ?? []
    );
}

/**
 * Versions that are new to this run: listed by the archive or a latest-releases
 * head, but not present in ANY distro of the current data. These are the only
 * ones worth fetching an archive page for.
 */
function factorio_new_versions(array $data, ?array $archive, array $latest): array
{
    $known = [];
    foreach (array_keys(DISTROS) as $d) {
        foreach (distro_versions($data, $d) as $v) {
            $known[$v] = true;
        }
    }
    $candidates = $archive !== null ? array_keys($archive) : [];
    foreach (['stable', 'experimental'] as $ch) {
        foreach (($latest[$ch] ?? []) as $v) {
            $candidates[] = $v;
        }
    }
    $new = [];
    foreach (uniq_sorted_desc($candidates) as $v) {
        if (!isset($known[$v])) {
            $new[] = $v;
        }
    }
    return $new;
}

/**
 * Pure core. Given the current data and what the official sources returned,
 * return the rebuilt data and a human-readable list of what changed.
 *
 * @param array      $data       current versions.json (may be partial/empty)
 * @param array|null $archive    factorio_parse_archive() result, or null if unavailable
 * @param array      $latest     latest-releases JSON (may be [])
 * @param array      $available  get-available-versions JSON (may be [])
 * @param array      $pages      [version => factorio_parse_version_page() result]
 * @return array{data: array, changes: string[]}
 */
function factorio_compute_update(array $data, ?array $archive, array $latest, array $available, array $pages = []): array
{
    if ($archive !== null && count($archive) < ARCHIVE_MIN_VERSIONS) {
        $archive = null; // truncated/changed page: do not trust it
    }

    $stableHead = function (string $build) use ($latest): ?string {
        $v = $latest['stable'][$build] ?? null;
        return is_valid_version($v) ? $v : null;
    };
    $experimentalHead = function (string $build) use ($latest): ?string {
        $v = $latest['experimental'][$build] ?? null;
        return is_valid_version($v) ? $v : null;
    };

    // Headless versions from the updater, restricted to real archive releases.
    $headless = [];
    foreach (($available[HEADLESS_PACKAGE] ?? []) as $entry) {
        $to = $entry['to'] ?? null;
        if (is_valid_version($to) && ($archive === null ? false : isset($archive[$to]))) {
            $headless[] = $to;
        }
    }

    $out = [];
    $changes = [];

    foreach (DISTROS as $distro => $build) {
        $oldStable = uniq_sorted_asc($data[$distro]['stable'] ?? []);
        $oldExperimental = uniq_sorted_asc($data[$distro]['experimental'] ?? []);
        $members = array_merge($oldStable, $oldExperimental);

        // Heads from latest-releases always belong to the distro.
        foreach ([$stableHead($build), $experimentalHead($build)] as $v) {
            if ($v !== null) {
                $members[] = $v;
            }
        }

        if ($archive !== null) {
            if ($distro === 'factorio') {
                $members = array_merge($members, array_keys($archive));
            } elseif ($distro === 'spaceage') {
                foreach (array_keys($archive) as $v) {
                    if (version_compare($v, SPACE_AGE_FIRST, '>=')) {
                        $members[] = $v;
                    }
                }
            } elseif ($distro === 'server') {
                $members = array_merge($members, $headless);
            }
        }
        // Builds confirmed by a version's own archive page.
        foreach ($pages as $v => $builds) {
            if (!empty($builds[$build])) {
                $members[] = $v;
            }
        }

        $members = uniq_sorted_asc($members);

        // Classify every member into exactly one channel.
        $stable = [];
        $experimental = [];
        $head = $stableHead($build);
        foreach ($members as $v) {
            if ($v === $head) {
                $channel = 'stable';
            } elseif ($archive !== null && isset($archive[$v])) {
                $channel = $archive[$v];
            } elseif ($archive === null && in_array($v, $oldStable, true) && !in_array($v, $oldExperimental, true)) {
                $channel = 'stable';      // no authority available: keep what we had
            } else {
                $channel = 'experimental';
            }
            if ($channel === 'stable') {
                $stable[] = $v;
            } else {
                $experimental[] = $v;
            }
        }

        // Change log, per version, compared to the previous state.
        foreach ($members as $v) {
            $wasS = in_array($v, $oldStable, true);
            $wasE = in_array($v, $oldExperimental, true);
            $isS = in_array($v, $stable, true);
            if (!$wasS && !$wasE) {
                $changes[] = "$distro: +" . ($isS ? 'stable' : 'experimental') . " $v";
            } elseif ($isS && $wasE && !$wasS) {
                $changes[] = "$distro: promoted $v (experimental -> stable)";
            } elseif ($isS && $wasE && $wasS) {
                $changes[] = "$distro: $v fixed (was in both lists, is stable)";
            } elseif (!$isS && $wasS && $wasE) {
                $changes[] = "$distro: $v fixed (was in both lists, is experimental)";
            } elseif (!$isS && $wasS) {
                $changes[] = "$distro: $v fixed (stable -> experimental)";
            }
        }

        $out[$distro] = ['stable' => $stable, 'experimental' => $experimental];
    }

    // Master display list and the channel map used by the version picker.
    $all = [];
    foreach (array_keys(DISTROS) as $d) {
        $all = array_merge($all, distro_versions($out, $d));
    }
    $all = uniq_sorted_desc($all);

    $channels = [];
    foreach ($all as $v) {
        if ($archive !== null && isset($archive[$v])) {
            $channels[$v] = $archive[$v];
        } else {
            // Fall back to the base game list (what factorio.com colors by).
            $channels[$v] = in_array($v, $out['factorio']['stable'], true) ? 'stable' : 'experimental';
        }
        // A current stable head is stable even before the archive catches up.
        foreach (DISTROS as $build) {
            if ($stableHead($build) === $v) {
                $channels[$v] = 'stable';
            }
        }
    }

    $out['all'] = $all;
    $out['channels'] = $channels;

    return ['data' => $out, 'changes' => $changes];
}

// ---------------------------------------------------------------------------
// I/O helpers
// ---------------------------------------------------------------------------
function http_get(string $url, int $retries = 2): string
{
    for ($attempt = 0; ; $attempt++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_USERAGENT      => 'factorio-downloader-updater/2.0 (+https://github.com/factoriocenter/factorio-downloader)',
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body !== false && $status >= 200 && $status < 300) {
            return $body;
        }
        $retryable = $body === false || $status === 429 || $status >= 500;
        if (!$retryable || $attempt >= $retries) {
            throw new RuntimeException($body === false
                ? "request failed for $url: $err"
                : "unexpected HTTP $status for $url");
        }
        sleep(5 * ($attempt + 1));
    }
}

function http_get_json(string $url): array
{
    $json = json_decode(http_get($url), true);
    if (!is_array($json)) {
        throw new RuntimeException("invalid JSON from $url");
    }
    return $json;
}

// ---------------------------------------------------------------------------
// Main (skipped when the file is included as a library for tests)
// ---------------------------------------------------------------------------
if (!defined('FACTORIO_UPDATER_LIB')) {
    $root = dirname(__DIR__);
    $file = $root . '/versions.json';

    $raw = @file_get_contents($file);
    if ($raw === false) {
        fwrite(STDERR, "update-versions: cannot read $file\n");
        exit(1);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        fwrite(STDERR, "update-versions: versions.json is not valid JSON\n");
        exit(1);
    }

    // latest-releases is required; the others degrade gracefully.
    try {
        $latest = http_get_json(LATEST_RELEASES_URL);
    } catch (Throwable $e) {
        fwrite(STDERR, 'update-versions: ' . $e->getMessage() . "\n");
        exit(1);
    }

    $archive = null;
    try {
        $archive = factorio_parse_archive(http_get(ARCHIVE_URL));
        if (count($archive) < ARCHIVE_MIN_VERSIONS) {
            fwrite(STDERR, 'update-versions: archive page parsed only ' . count($archive)
                . " versions; ignoring it this run\n");
            $archive = null;
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'update-versions: archive unavailable (' . $e->getMessage() . "); heads only\n");
    }

    $available = [];
    try {
        $available = http_get_json(AVAILABLE_VERSIONS_URL);
    } catch (Throwable $e) {
        fwrite(STDERR, 'update-versions: updater unavailable (' . $e->getMessage() . ")\n");
    }

    // Detect demo/headless for brand-new versions only (rate-limit friendly).
    $pages = [];
    foreach (array_slice(factorio_new_versions($data, $archive, $latest), 0, MAX_VERSION_PAGES) as $v) {
        try {
            $pages[$v] = factorio_parse_version_page(http_get(sprintf(ARCHIVE_VERSION_URL, $v)), $v);
        } catch (Throwable $e) {
            fwrite(STDERR, "update-versions: could not read archive page for $v (" . $e->getMessage() . ")\n");
        }
        usleep(500000);
    }

    $result = factorio_compute_update($data, $archive, $latest, $available, $pages);
    $changes = $result['changes'];
    $newJson = json_encode($result['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    $changed = ($newJson !== $raw);

    if ($changed) {
        if (file_put_contents($file, $newJson) === false) {
            fwrite(STDERR, "update-versions: failed to write $file\n");
            exit(1);
        }
        echo "versions.json updated:\n";
        foreach ($changes as $c) {
            echo "  - $c\n";
        }
    } else {
        echo "versions.json: no changes\n";
    }

    // Machine-readable output for the GitHub Action (commit message stays short).
    $deltaSummary = '';
    if ($changed) {
        $deltaSummary = empty($changes) ? 'update version data' : implode('; ', array_slice($changes, 0, 8));
        if (count($changes) > 8) {
            $deltaSummary .= '; +' . (count($changes) - 8) . ' more';
        }
    }
    $ghOutput = getenv('GITHUB_OUTPUT');
    if ($ghOutput !== false && $ghOutput !== '') {
        file_put_contents($ghOutput, 'changed=' . ($changed ? 'true' : 'false') . "\n", FILE_APPEND);
        file_put_contents($ghOutput, 'delta=' . str_replace(["\r", "\n"], ' ', $deltaSummary) . "\n", FILE_APPEND);
    }

    exit(0);
}
