<?php
// No-progress watchdog tests (plain assert, like tests/airflow.php): php tests/watchdog.php
// Runs App::control() against fake thermostats/vents, shifting state timestamps back 60 s per "minute".

namespace Monolog { if (!class_exists('Monolog\Logger')) { class Logger {
    public $lines = [];
    public function __call($m, $a) { $this->lines[] = $m . ': ' . $a[0]; }
} } }

namespace {
use Thermostat\iThermostat;
ini_set('zend.assertions', 1); ini_set('assert.exception', 1);
require_once __DIR__ . '/../adapters/thermostat/ithermostat.php';
require_once __DIR__ . '/../lib/airflow.php';
require_once __DIR__ . '/../app.php';

class FakeTstat implements iThermostat {
    public $mode = 'heat', $call = 'off', $temp = 70.0, $target = 70, $overrides = 0, $removes = 0;
    public function getMode() { return $this->mode; }
    public function getCall() { return $this->call; }
    public function setLogger($l) {}
    public function getCurrentTemperature() { return $this->temp; }
    public function getChecksum() { return md5($this->mode . $this->target); }
    public function setOverride() { $this->overrides++; $this->target += 2; }
    public function removeOverride() { $this->removes++; $this->target -= 2; }
}
class FakeVent {
    public $pos = null; private $n;
    public function __construct($n) { $this->n = $n; }
    public function setOpen($p) { $this->pos = $p; }
    public function errorPresent() { return false; }
    public function getHumanReadableName() { return $this->n; }
}

function setup() {
    $log = new \Monolog\Logger();
    $app = new App('zones/bedrooms.hb.json', $log);
    $t = [1 => new FakeTstat(), 2 => new FakeTstat(), 3 => new FakeTstat()];
    $v = [1 => [new FakeVent('MasterVent1')], 2 => [new FakeVent('MiddleVent1'), new FakeVent('MiddleVent2')], 3 => [new FakeVent('GuestVent')]];
    $now = time();
    $state = (object)['last_update' => $now, 'init_time' => $now - 7200, 'master_checksum' => '', 'override_present' => false,
        'vent_error_timestamp' => new stdClass(), 'homebridge_unique_id' => new stdClass(), 'progress' => new stdClass(),
        'watchdog_lockout' => null, 'watchdog_last_trip' => null];
    foreach (['tstatInstance' => $t, 'ventInstance' => $v, 'masterZoneId' => 3, 'state' => $state, 'ventMoveDelay' => 0] as $k => $val) {
        $r = new ReflectionProperty('App', $k); $r->setAccessible(true); $r->setValue($app, $val);
    }
    return [$app, $t, $v, $log, $state];
}
function minute($app, $state) {
    $m = new ReflectionMethod('App', 'control'); $m->setAccessible(true); $m->invoke($app);
    // age everything by 60 s
    $state->init_time -= 60;
    foreach (get_object_vars($state->progress) as $p) { $p->since -= 60; $p->last_seen -= 60; }
    if (!empty($state->watchdog_lockout)) { $state->watchdog_lockout->since -= 60; }
}
putenv('STATE_FILE='); // control() saves state; keep it in memory

// 1. Frozen data (the 2026-12-19 incident): master bedroom "calling heat" at a constant 67F, equipment on.
list($app, $t, $v, $log, $state) = setup();
$t[1]->call = 'heat'; $t[1]->temp = 67.0; $t[3]->call = 'heat';
$t[3]->call = 'off';
minute($app, $state);                        // override gets set (master idle), equipment then "runs"
assert($state->override_present && $t[3]->overrides == 1, 'override set');
$t[3]->call = 'heat';
for ($i = 0; $i < 30 && empty($state->watchdog_lockout); $i++) { minute($app, $state); }
assert(!empty($state->watchdog_lockout), 'watchdog trips on frozen temperature');
assert($i >= 14 && $i <= 16, "trips after ~15 min, got $i");
assert($t[3]->removes == 1 && !$state->override_present, 'override removed once');
assert($v[1][0]->pos == 100 && $v[2][0]->pos == 100 && $v[3][0]->pos == 100, 'vents at default');
minute($app, $state); minute($app, $state);
assert($t[3]->removes == 1 && $t[3]->overrides == 1, 'lockout: no new override / removal');
assert($v[2][0]->pos == 100 && $v[3][0]->pos == 100, 'lockout keeps defaults');
// zone stops calling -> lockout clears, normal zoning resumes
$t[1]->call = 'off'; $t[3]->call = 'off';
minute($app, $state);
assert(empty($state->watchdog_lockout), 'lockout cleared when zone stops calling');
assert(!empty($state->watchdog_last_trip), 'last trip kept for monitoring');

// 2. Temperature rising (0.9F every 10 min): never trips.
list($app, $t, $v, $log, $state) = setup();
$t[1]->call = 'heat'; $t[1]->temp = 67.0; $t[3]->call = 'heat';
for ($i = 0; $i < 90; $i++) { if ($i % 10 == 9) { $t[1]->temp += 0.9; } minute($app, $state); }
assert(empty($state->watchdog_lockout), 'no trip while temperature rises');
assert($v[1][0]->pos == 100 && $v[3][0]->pos == 0, 'normal zoning: master bedroom open, south closed');

// 3. Equipment idle (master not calling, override not effective): never trips.
list($app, $t, $v, $log, $state) = setup();
$t[1]->call = 'heat'; $t[1]->temp = 67.0; $t[3]->call = 'off';
for ($i = 0; $i < 90; $i++) { minute($app, $state); }
assert(empty($state->watchdog_lockout), 'no trip while equipment idle');

// 4. Cooling, frozen: trips too.
list($app, $t, $v, $log, $state) = setup();
foreach ($t as $x) { $x->mode = 'cool'; } $t[1]->call = 'cool'; $t[1]->temp = 79.0; $t[3]->call = 'cool';
for ($i = 0; $i < 31; $i++) { minute($app, $state); }
assert(!empty($state->watchdog_lockout), 'cooling trips too');

// 5. progress_timeout 0 disables.
list($app, $t, $v, $log, $state) = setup();
$r = new ReflectionProperty('App', 'appConfig'); $r->setAccessible(true); $c = $r->getValue($app); $c->progress_timeout = 0;
$t[1]->call = 'heat'; $t[1]->temp = 67.0; $t[3]->call = 'heat';
for ($i = 0; $i < 60; $i++) { minute($app, $state); }
assert(empty($state->watchdog_lockout), 'disabled with progress_timeout 0');

echo "watchdog tests passed\n";
}
