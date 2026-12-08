<?php
/**
 * tests/update-versions-test.php
 *
 * Plain-PHP tests (no framework) for scripts/update-versions.php. Run with:
 *
 *     php tests/update-versions-test.php
 *
 * Uses inline fixtures (not the live versions.json or the network), so it stays
 * valid regardless of which versions are current.
 */

define('FACTORIO_UPDATER_LIB', 1);
require __DIR__ . '/../scripts/update-versions.php';

$fails = 0;
function check(string $label, bool $cond): void
{
    global $fails;
    echo ($cond ? "  ok  " : "  FAIL ") . $label . "\n";
    if (!$cond) {
        $fails++;
    }
}

/**
 * Archive fixture: 120 filler stable versions 0.0.x (to pass ARCHIVE_MIN_VERSIONS)
 * plus a realistic 2.0 / 2.1 tail.
 */
function archive_fixture(array $overrides = []): array
{
    $a = [];
    for ($i = 1; $i <= 120; $i++) {
        $a["0.0.$i"] = 'stable';
    }
    $a += [
        '2.0.7'  => 'stable',
        '2.0.16' => 'experimental',
        '2.0.20' => 'stable',
        '2.0.77' => 'stable',
        '2.1.12' => 'experimental',
        '2.1.13' => 'experimental',
        '2.1.14' => 'experimental',
        '2.1.15' => 'experimental',
        '2.1.23' => 'stable',
        '2.1.24' => 'stable',
        '2.1.25' => 'stable',
        '2.1.26' => 'experimental',
    ];
    return array_merge($a, $overrides);
}

function data_fixture(): array
{
    return [
        // 2.0.16 wrongly in BOTH lists, 2.1.13 / 2.1.15 missing (the real bugs).
        'factorio' => ['stable' => ['2.0.7', '2.0.16', '2.0.20', '2.0.77', '2.1.23', '2.1.24', '2.1.25'],
                       'experimental' => ['2.0.16', '2.1.12', '2.1.14', '2.1.26']],
        'demo'     => ['stable' => ['2.0.77', '2.1.23'], 'experimental' => []],
        'server'   => ['stable' => ['2.0.77', '2.1.23', '2.1.24', '2.1.25'],
                       'experimental' => ['2.1.12', '2.1.13', '2.1.14', '2.1.15', '2.1.26']],
        'spaceage' => ['stable' => ['2.0.7', '2.0.77', '2.1.23', '2.1.24', '2.1.25'],
                       'experimental' => ['2.1.12', '2.1.14', '2.1.26']],
    ];
}

$latest = [
    'stable'       => ['alpha' => '2.1.25', 'demo' => '2.1.23', 'headless' => '2.1.25', 'expansion' => '2.1.25'],
    'experimental' => ['alpha' => '2.1.26', 'demo' => '2.1.23', 'headless' => '2.1.26', 'expansion' => '2.1.26'],
];

// ---------------------------------------------------------------------------
echo "PARSER: archive HTML\n";
$html = '<div>
  <a class="
      slot-button-inline
        version-button-experimental
    " href="/download/archive/2.1.26">2.1.26</a>
  <a href="/download/archive/2.1.25" class="slot-button-inline version-button-stable">2.1.25</a>
  <a class="slot-button-inline" href="/download/archive/9.9.9">no channel class</a>
  <a class="version-button-stable" href="/download/">not a version</a>
</div>';
$parsed = factorio_parse_archive($html);
check('2.1.26 experimental', ($parsed['2.1.26'] ?? null) === 'experimental');
check('2.1.25 stable (href before class)', ($parsed['2.1.25'] ?? null) === 'stable');
check('ignores links without channel class', !isset($parsed['9.9.9']));
check('exactly 2 versions parsed', count($parsed) === 2);

echo "PARSER: version page\n";
$page = '<a href="/get-download/2.1.23/demo/win64">x</a><a href="/get-download/2.1.23/headless/linux64">y</a>';
$b = factorio_parse_version_page($page, '2.1.23');
check('demo detected', !empty($b['demo']));
check('headless detected', !empty($b['headless']));
check('other version ignored', factorio_parse_version_page($page, '2.1.2') === []);

// ---------------------------------------------------------------------------
echo "CASO 1: versoes que sumiram (2.1.13 / 2.1.15) entram como experimental\n";
$r = factorio_compute_update(data_fixture(), archive_fixture(), $latest, []);
$f = $r['data']['factorio'];
check('factorio: 2.1.13 experimental', in_array('2.1.13', $f['experimental'], true));
check('factorio: 2.1.15 experimental', in_array('2.1.15', $f['experimental'], true));
check('factorio: 2.1.13 NAO stable', !in_array('2.1.13', $f['stable'], true));
check('spaceage: 2.1.15 experimental', in_array('2.1.15', $r['data']['spaceage']['experimental'], true));
check('channels: 2.1.13 experimental', $r['data']['channels']['2.1.13'] === 'experimental');
check('channels: 2.1.25 stable', $r['data']['channels']['2.1.25'] === 'stable');

echo "CASO 2: versao nas duas listas vai so para o canal oficial\n";
check('2.0.16 so experimental', in_array('2.0.16', $f['experimental'], true) && !in_array('2.0.16', $f['stable'], true));
$disjoint = true;
foreach (array_keys(DISTROS) as $d) {
    if (array_intersect($r['data'][$d]['stable'], $r['data'][$d]['experimental'])) {
        $disjoint = false;
    }
}
check('nenhuma distro tem versao nos dois canais', $disjoint);

echo "CASO 3: idempotencia\n";
$r2 = factorio_compute_update($r['data'], archive_fixture(), $latest, []);
check('segunda execucao sem mudancas', $r2['changes'] === [] && $r2['data'] === $r['data']);

echo "CASO 4: promocao experimental -> stable pelo latest-releases antes do archive atualizar\n";
$latest4 = $latest;
$latest4['stable']['alpha'] = '2.1.26';
$r4 = factorio_compute_update($r['data'], archive_fixture(), $latest4, []);
check('2.1.26 stable no jogo base', in_array('2.1.26', $r4['data']['factorio']['stable'], true));
check('2.1.26 fora de experimental', !in_array('2.1.26', $r4['data']['factorio']['experimental'], true));
check('log contem "promoted 2.1.26"', (bool) array_filter($r4['changes'], fn($c) => str_contains($c, 'promoted 2.1.26')));
check('channels: 2.1.26 stable', $r4['data']['channels']['2.1.26'] === 'stable');

echo "CASO 5: archive promove versao antiga (2.1.24 era experimental)\n";
$d5 = $r['data'];
$d5['factorio']['stable'] = array_values(array_diff($d5['factorio']['stable'], ['2.1.24']));
$d5['factorio']['experimental'][] = '2.1.24';
$r5 = factorio_compute_update($d5, archive_fixture(), $latest, []);
check('2.1.24 volta para stable', in_array('2.1.24', $r5['data']['factorio']['stable'], true));

echo "CASO 6: nova versao ainda fora do archive vira experimental\n";
$latest6 = $latest;
$latest6['experimental'] = ['alpha' => '2.1.27', 'demo' => '2.1.23', 'headless' => '2.1.27', 'expansion' => '2.1.27'];
$r6 = factorio_compute_update($r['data'], archive_fixture(), $latest6, []);
foreach (['factorio', 'server', 'spaceage'] as $d) {
    check("$d: 2.1.27 experimental", in_array('2.1.27', $r6['data'][$d]['experimental'], true));
}
check('demo nao ganha 2.1.27', !in_array('2.1.27', array_merge(...array_values($r6['data']['demo'])), true));
check('factorio_new_versions detecta 2.1.27', in_array('2.1.27', factorio_new_versions($r['data'], archive_fixture(), $latest6), true));

echo "CASO 7: demo so entra quando a pagina da versao tem link de demo\n";
$r7 = factorio_compute_update($r['data'], archive_fixture(), $latest, [], ['2.1.24' => ['demo' => true, 'headless' => true]]);
check('demo: 2.1.24 stable', in_array('2.1.24', $r7['data']['demo']['stable'], true));
check('demo: 2.1.25 ausente', !in_array('2.1.25', array_merge(...array_values($r7['data']['demo'])), true));

echo "CASO 8: archive fora do ar / truncado nao reclassifica nada\n";
$r8 = factorio_compute_update($r['data'], null, $latest, []);
check('sem archive: nenhuma mudanca', $r8['changes'] === []);
$r8b = factorio_compute_update($r['data'], ['2.1.25' => 'experimental'], $latest, []);
check('archive truncado e ignorado', $r8b['changes'] === []);

echo "CASO 9: updater headless so aceita versoes que existem no archive\n";
$avail = [HEADLESS_PACKAGE => [['from' => '0.0.1', 'to' => '0.0.2'], ['from' => '5.0.0', 'to' => '5.0.1']]];
$r9 = factorio_compute_update($r['data'], archive_fixture(), $latest, $avail);
$srv = array_merge($r9['data']['server']['stable'], $r9['data']['server']['experimental']);
check('0.0.2 (no archive) aceito', in_array('0.0.2', $srv, true));
check('5.0.1 (fora do archive) ignorado', !in_array('5.0.1', $srv, true));

echo "\n" . ($fails === 0 ? "TODOS OS TESTES PASSARAM\n" : "$fails ASSERCOES FALHARAM\n");
exit($fails === 0 ? 0 : 1);
