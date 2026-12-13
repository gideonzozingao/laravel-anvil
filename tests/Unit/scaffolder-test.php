<?php

declare(strict_types=1);

require __DIR__.'/../../src/Frontend/StubLocator.php';
require __DIR__.'/../../src/Frontend/FrontendScaffold.php';
require __DIR__.'/../../src/Frontend/DesignSystemScaffolder.php';

use Zuqongtech\LaravelAnvil\Frontend\DesignSystemScaffolder;
use Zuqongtech\LaravelAnvil\Frontend\FrontendScaffold;
use Zuqongtech\LaravelAnvil\Frontend\StubLocator;

$pass = 0;
$fail = 0;
function check(string $what, mixed $actual, mixed $expected): void
{
    global $pass, $fail;
    if ($actual === $expected) {
        $pass++;

        return;
    }
    $fail++;
    echo "FAIL  {$what}\n   expected: ".var_export($expected, true)."\n   actual:   ".var_export($actual, true)."\n";
}

$packageStubs = __DIR__.'/../../stubs/frontend';
$app = sys_get_temp_dir().'/anvil-app-'.getmypid();
exec('rm -rf '.escapeshellarg($app));
mkdir($app.'/resources', 0777, true);

$locator = StubLocator::make(null, $app.'/stubs/anvil/frontend', $packageStubs);
$tokens = ['APP_NAME' => 'Fixture App', 'ACCENT_NAME' => 'Steel blue'];

// ── first run ───────────────────────────────────────────────────────────
$s = new DesignSystemScaffolder($locator, $app.'/resources');
check('first run succeeds', $s->scaffold($tokens), true);

$scaffold = FrontendScaffold::make($app.'/resources');
check('all required components present', $scaffold->missing(), []);
check('tokens stylesheet written', is_file($app.'/resources/css/anvil-tokens.css'), true);
check('app stylesheet written', is_file($app.'/resources/css/app.css'), true);

$css = file_get_contents($app.'/resources/css/anvil-tokens.css');
check('APP_NAME substituted', str_contains($css, 'Fixture App'), true);
check('ACCENT_NAME substituted', str_contains($css, 'Steel blue'), true);
check('no unresolved tokens remain', preg_match('/%[A-Z][A-Z0-9_]*%/', $css), 0);

// controls/ must NOT be published — the generators render those per column
check('controls not published', is_dir($app.'/resources/views/controls'), false);
check('no control stub leaked into components',
    is_file($app.'/resources/views/components/relation-select.blade.php'), false);

$statuses = array_column($s->log(), 'status');
check('every entry written on first run', array_unique($statuses), ['written']);

// ── idempotent re-run ───────────────────────────────────────────────────
$s2 = new DesignSystemScaffolder($locator, $app.'/resources');
check('re-run succeeds', $s2->scaffold($tokens), true);
check('unchanged files report current', array_unique(array_column($s2->log(), 'status')), ['current']);

// ── a hand-edited file is skipped, not clobbered ────────────────────────
file_put_contents($app.'/resources/views/components/button.blade.php', 'HAND EDITED');
$s3 = new DesignSystemScaffolder($locator, $app.'/resources');
$s3->scaffold($tokens);
$byPath = array_column($s3->log(), 'status', 'path');
check('modified file is skipped', $byPath['views/components/button.blade.php'], 'skipped');
check('hand edit preserved', file_get_contents($app.'/resources/views/components/button.blade.php'), 'HAND EDITED');

// ── --force overwrites ──────────────────────────────────────────────────
$s4 = new DesignSystemScaffolder($locator, $app.'/resources', force: true);
$s4->scaffold($tokens);
check('force overwrites', file_get_contents($app.'/resources/views/components/button.blade.php') !== 'HAND EDITED', true);

// ── --dry-run writes nothing ────────────────────────────────────────────
$fresh = $app.'-dry';
exec('rm -rf '.escapeshellarg($fresh));
mkdir($fresh.'/resources', 0777, true);
$s5 = new DesignSystemScaffolder($locator, $fresh.'/resources', dryRun: true);
check('dry run succeeds', $s5->scaffold($tokens), true);
check('dry run wrote nothing', is_dir($fresh.'/resources/css'), false);
check('dry run reports intent', array_unique(array_column($s5->log(), 'status')), ['would write']);

// ── unresolved token throws rather than writing invalid CSS ─────────────
$bare = $app.'-bare';
exec('rm -rf '.escapeshellarg($bare));
mkdir($bare.'/resources', 0777, true);
try {
    (new DesignSystemScaffolder($locator, $bare.'/resources'))->scaffold([]);
    check('missing token throws', 'no throw', 'RuntimeException');
} catch (RuntimeException $e) {
    check('missing token throws', 'threw', 'threw');
    check('error names the token', str_contains($e->getMessage(), '%APP_NAME%'), true);
}

// ── consumer stub override wins ─────────────────────────────────────────
mkdir($app.'/stubs/anvil/frontend/components', 0777, true);
file_put_contents($app.'/stubs/anvil/frontend/components/badge.blade.php.stub', 'OVERRIDDEN BADGE');
$over = StubLocator::make(null, $app.'/stubs/anvil/frontend', $packageStubs);
$s6 = new DesignSystemScaffolder($over, $app.'/resources', force: true);
$s6->scaffold($tokens);
check('published stub overrides package',
    file_get_contents($app.'/resources/views/components/badge.blade.php'), 'OVERRIDDEN BADGE');
check('non-overridden stub still from package',
    str_contains(file_get_contents($app.'/resources/views/components/card.blade.php'), 'x-card'), true);

echo "\n{$pass} passed, {$fail} failed\n";
echo "fixture app: {$app}\n";
exit($fail === 0 ? 0 : 1);
