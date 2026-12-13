<?php

declare(strict_types=1);

require __DIR__.'/../../src/Frontend/BindingMode.php';
require __DIR__.'/../../src/Frontend/ColumnShape.php';
require __DIR__.'/../../src/Frontend/ControlDefinition.php';
require __DIR__.'/../../src/Frontend/ControlResolver.php';
require __DIR__.'/../../src/Frontend/StubLocator.php';
require __DIR__.'/../../src/Frontend/FrontendScaffold.php';

use Zuqongtech\LaravelAnvil\Frontend\BindingMode;
use Zuqongtech\LaravelAnvil\Frontend\ColumnShape;
use Zuqongtech\LaravelAnvil\Frontend\ControlResolver;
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

$r = new ControlResolver;

// ── type -> stub ────────────────────────────────────────────────────────
foreach (
    [
        ['character varying(255)', [], null, 'text'],
        ['varchar', [], null, 'text'],
        ['text', [], null, 'textarea'],
        ['jsonb', [], null, 'textarea'],
        ['boolean', [], null, 'toggle'],
        ['int4', [], null, 'integer'],
        ['bigint', [], null, 'integer'],
        ['numeric(12,2)', [], null, 'decimal'],
        ['double precision', [], null, 'decimal'],
        ['date', [], null, 'date'],
        ['timestamp(3) with time zone', [], null, 'datetime'],
        ['timestamp without time zone', [], null, 'datetime'],
        ['time with time zone', [], null, 'text'],
        ['core."order_status"', ['draft', 'paid'], null, 'enum-select'],
        ['int4', [], 'employers', 'relation-select'],
        ['numeric(12,2)[]', [], null, 'decimal'],
        ['geometry', [], null, 'text'],
    ] as [$type, $enum, $fk, $expected]
) {
    $col = ColumnShape::fromArray([
        'name' => 'sample_col',
        'type' => $type,
        'enum_values' => $enum,
        'foreign_table' => $fk,
    ]);
    check("stub for {$type}", $r->resolve($col, 'form.sample_col')->stub, $expected);
}

// ── THE PIPELINE CASE ───────────────────────────────────────────────────
// LaravelAnvilServiceProvider::GENERATORS runs ViewGenerator and
// LivewireComponentGenerator in one run. One singleton resolver must serve
// both with different binding attributes, in either order, with no bleed.
$email = ColumnShape::fromArray(['name' => 'email', 'type' => 'varchar(255)', 'nullable' => false]);

$blade = $r->resolve($email, 'email', BindingMode::Blade)->tokens['BINDING'];
$wire = $r->resolve($email, 'form.email', BindingMode::Livewire)->tokens['BINDING'];
$blade2 = $r->resolve($email, 'email', BindingMode::Blade)->tokens['BINDING'];

check('blade binding', $blade, 'value="email"');
check('livewire binding', $wire, 'wire:model="form.email"');
check('no bleed after livewire call', $blade2, 'value="email"');
check(
    'live modifier',
    $r->resolve($email, 'form.email', BindingMode::LivewireLive)->tokens['BINDING'],
    'wire:model.live="form.email"'
);

// Default applies only when no mode is passed.
check(
    'default binding used when omitted',
    $r->resolve($email, 'form.email')->tokens['BINDING'],
    'wire:model="form.email"'
);

$bladeDefault = ControlResolver::fromArray(['binding_attribute' => 'value']);
check('config default honoured', $bladeDefault->resolve($email, 'email')->tokens['BINDING'], 'value="email"');
check(
    'explicit mode overrides config default',
    $bladeDefault->resolve($email, 'form.email', BindingMode::Livewire)->tokens['BINDING'],
    'wire:model="form.email"'
);

// An unrecognised binding must throw, not silently emit plain Blade into a
// Livewire component where two-way binding would never fire.
try {
    BindingMode::fromConfig('wire-model-maybe');
    check('bad binding throws', 'no throw', 'InvalidArgumentException');
} catch (InvalidArgumentException) {
    check('bad binding throws', 'threw', 'threw');
}
check('binding alias normalises', BindingMode::fromConfig('Livewire'), BindingMode::Livewire);
check('binding plain alias', BindingMode::fromConfig('blade'), BindingMode::Blade);

// ── key normalisation + modifier recovery ───────────────────────────────
$c = ColumnShape::fromArray(['name' => 'employer_id', 'type' => 'int4', 'foreignTable' => 'employers', 'FOREIGN-COLUMN' => 'id']);
check('camelCase key', $c->foreignTable, 'employers');
check('kebab upper key', $c->foreignColumn, 'id');
check('fk label strips _id', $c->label(), 'Employer');

$m = ColumnShape::fromArray(['name' => 'amount', 'type' => 'numeric(12,2)']);
check('numeric precision', $m->precision, 12);
check('numeric scale', $m->scale, 2);
check('numeric has no length', $m->length, null);

$ts = ColumnShape::fromArray(['name' => 'posted_at', 'type' => 'timestamp(3) with time zone']);
check('timestamp precision ignored', $ts->precision, null);

check(
    'explicit length wins',
    ColumnShape::fromArray(['name' => 'code', 'type' => 'varchar(50)', 'length' => 10])->length,
    10
);

// ── tokens ──────────────────────────────────────────────────────────────
$t = $r->resolve($email, 'form.email')->tokens;
check('required attr', $t['REQUIRED_ATTR'], ' required');
check('email input type', $t['INPUT_TYPE'], 'email');
check('maxlength from modifier', $t['MAXLENGTH_ATTR'], ' maxlength="255"');
check('autocomplete', $t['AUTOCOMPLETE_ATTR'], ' autocomplete="email"');

check(
    'nullable not required',
    $r->resolve(ColumnShape::fromArray(['name' => 'nickname', 'type' => 'varchar(50)', 'nullable' => true]), 'f.n')->tokens['REQUIRED_ATTR'],
    ''
);
check(
    'default makes optional',
    $r->resolve(ColumnShape::fromArray(['name' => 'status', 'type' => 'varchar(20)', 'default' => 'active']), 'f.s')->tokens['REQUIRED_ATTR'],
    ''
);

$e = ColumnShape::fromArray(['name' => 'order_status', 'type' => 'core.order_status', 'enum_values' => ['draft', 'part_paid']]);
$expr = $r->resolve($e, 'f.o')->tokens['OPTIONS_EXPRESSION'];
check('enum expr', $expr, "['draft' => 'Draft', 'part_paid' => 'Part paid']");
check('enum expr evaluates', eval("return {$expr};"), ['draft' => 'Draft', 'part_paid' => 'Part paid']);

check(
    'options property',
    $r->resolve(ColumnShape::fromArray(['name' => 'member_account_id', 'type' => 'int8', 'foreign_table' => 'members_db.accounts']), 'f.m')->tokens['OPTIONS_EXPRESSION'],
    '$memberAccountOptions'
);

check(
    'hint escaped',
    $r->resolve(ColumnShape::fromArray(['name' => 'tin', 'type' => 'varchar(20)', 'comment' => 'IRC "taxpayer" number']), 'f.t')->tokens['HINT_ATTR'],
    ' hint="IRC &quot;taxpayer&quot; number"'
);

check('id omitted', $r->isOmitted(ColumnShape::fromArray(['name' => 'id', 'type' => 'int8'])), true);
check('created_at omitted', $r->isOmitted(ColumnShape::fromArray(['name' => 'created_at', 'type' => 'timestamptz'])), true);
check('email not omitted', $r->isOmitted($email), false);
check('stub path', $r->resolve($email, 'f.e')->stubPath(), 'controls/text.blade.php.stub');

$custom = ControlResolver::fromArray(['controls' => ['geometry' => 'map-picker']]);
check(
    'config control override',
    $custom->resolve(ColumnShape::fromArray(['name' => 'location', 'type' => 'geometry(Point,4326)']), 'f.l')->stub,
    'map-picker'
);

// ── StubLocator precedence ──────────────────────────────────────────────
$tmp = sys_get_temp_dir().'/anvil-stub-test-'.getmypid();
@mkdir($tmp.'/published/controls', 0777, true);
@mkdir($tmp.'/package/controls', 0777, true);
file_put_contents($tmp.'/package/controls/text.blade.php.stub', 'PACKAGE');
file_put_contents($tmp.'/package/controls/date.blade.php.stub', 'PACKAGE-DATE');
file_put_contents($tmp.'/published/controls/text.blade.php.stub', 'PUBLISHED');

$loc = StubLocator::make(null, $tmp.'/published', $tmp.'/package');
check('published copy wins', $loc->contents('controls/text.blade.php.stub'), 'PUBLISHED');
check('falls through to package', $loc->contents('controls/date.blade.php.stub'), 'PACKAGE-DATE');
check('has() false for absent', $loc->has('controls/nope.blade.php.stub'), false);

try {
    $loc->path('controls/nope.blade.php.stub');
    check('missing stub throws', 'no throw', 'RuntimeException');
} catch (RuntimeException) {
    check('missing stub throws', 'threw', 'threw');
}

// ── FrontendScaffold guard ──────────────────────────────────────────────
@mkdir($tmp.'/resources/views/components', 0777, true);
$scaffold = FrontendScaffold::make($tmp.'/resources');
check('reports missing when empty', $scaffold->isGenerated(), false);
check('lists every required component', count($scaffold->missing()), count(FrontendScaffold::REQUIRED_COMPONENTS));

foreach (FrontendScaffold::REQUIRED_COMPONENTS as $name) {
    file_put_contents($tmp.'/resources/views/components/'.$name.'.blade.php', '');
}
check('reports generated once present', $scaffold->isGenerated(), true);
check('message is reassuring when complete', $scaffold->message(), 'Frontend design system present.');

unlink($tmp.'/resources/views/components/field.blade.php');
check('detects a later deletion', $scaffold->missing(), ['field']);

exec('rm -rf '.escapeshellarg($tmp));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
