<?php
// The single command to run the whole suite: no autoloader, no Composer.
// Requires the src/ files tests depend on, discovers every test file under
// tests/Integration/, runs every case through run_test(), and exits
// non-zero on any failure so it's usable as an automated gate.

require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/sessions.php';
require __DIR__ . '/../src/session.php';
require __DIR__ . '/support.php';

$testFiles = glob(__DIR__ . '/Integration/*.php');
sort($testFiles);

$cases = [];

foreach ($testFiles as $testFile) {
    $fileCases = require $testFile;

    foreach ($fileCases as $name => $fn) {
        if (isset($cases[$name])) {
            fwrite(STDERR, "Duplicate test case name: \"{$name}\" (in {$testFile})\n");
            exit(1);
        }

        $cases[$name] = $fn;
    }
}

$passed = 0;
$total = count($cases);

foreach ($cases as $name => $fn) {
    if (run_test($name, $fn)) {
        $passed++;
    }
}

echo "{$passed}/{$total} passed\n";

exit($passed === $total ? 0 : 1);
