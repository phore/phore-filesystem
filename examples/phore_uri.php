<?php

require __DIR__ . '/../vendor/autoload.php';

// Vertrauenswürdige Konfiguration normalisieren; kein Dateisystemzugriff.
$uri = phore_uri('/demo/src/../main.ts')->clean();
assert($uri->getUri() === '/demo/main.ts');

// Bereits dekodierte Request-Pfade ohne Exceptions prüfen.
assert(phore_uri('/demo/assets/main.js')->isClean());
assert(!phore_uri('/demo/../secret.js')->isClean());

// Für fluente Aufrufe bleibt assertClean() verfügbar.
$requestPath = phore_uri('/demo/assets/main.js')->assertClean();
assert($requestPath->getUri() === '/demo/assets/main.js');
try {
    phore_uri('/demo/../secret.js')->assertClean(new \InvalidArgumentException('Unsafe request path'));
    throw new \LogicException('Unclean path was accepted');
} catch (\InvalidArgumentException $exception) {
    assert($exception->getMessage() === 'Unsafe request path');
}

// rel() liefert eine relative URI. formatUri() erzeugt daraus einen
// absoluten URL-Pfad, ohne "." oder Slashes im Consumer selbst zu behandeln.
$routePath = phore_uri('/app/users')->rel('/app')->formatUri(leadingSlash: true);
$baseRoute = phore_uri('/app')->rel('/app')->formatUri(leadingSlash: true);
$directoryUrl = phore_uri('/app/users/')->rel('/app')->formatUri(
    leadingSlash: true,
    trailingSlash: true
);
assert($routePath === '/users');
assert($baseRoute === '/');
assert($directoryUrl === '/users/');

// Standardmäßig normalisieren, per clean:false bei Bedarf nur formatieren.
assert(phore_uri('/app/./assets//app.js')->formatUri(leadingSlash: true) === '/app/assets/app.js');
assert(phore_uri('/app/./assets//app.js')->formatUri(leadingSlash: true, clean: false) === '/app/./assets//app.js');

// Null lässt die Randslashes unverändert; true/false setzt genau einen/keinen.
assert(phore_uri('///assets///')->formatUri(true, true) === '/assets/');
assert(phore_uri('///assets///')->formatUri(false, false) === 'assets');

// Bei asFile() und asDirectory() werden die Filesystem-Checks ausgeführt.

$root = new \Phore\FileSystem\PhoreTempDir();

// assertDirectory(true) verlangt ein Verzeichnis und darf es bei Bedarf anlegen.
// Ohne true wird ein fehlendes Verzeichnis als Fehler durchgereicht.
$dir = $root->withSubPath('sub')->assertDirectory(true);
$file = $dir->withFileName('demo', 'txt')->set_contents('x');

// Explizite Voraussetzungen: Assert statt if (!is_...) { throw ...; }.
$dir->assertReadable()->assertWritable();
$existingFile = $root->withSubPath('sub/demo.txt')->assertFile();

// null verwendet die effektive Prozess-UID; eine explizite UID ist ebenfalls möglich.
$uid = posix_geteuid();
assert($existingFile->isOwnedBy());
assert($existingFile->isOwnedBy($uid));
assert(!$existingFile->isOwnedBy($uid + 1));
assert($existingFile->assertOwnedBy() === $existingFile);
assert($existingFile->assertOwnedBy($uid) === $existingFile);
try {
    $existingFile->assertOwnedBy($uid + 1);
    throw new \LogicException('Unexpected owner was accepted');
} catch (\Phore\FileSystem\Exception\FileAccessException $exception) {
    assert(str_contains($exception->getMessage(), 'owner UID=' . $uid));
}

// Schreibbarkeit ist unabhängig vom Eigentümer; chmod nur für eigene Dateien.
$existingFile->assertWritable();
if ($existingFile->isOwnedBy()) {
    $existingFile->chmod(0666);
}

// asFile()/asDirectory() wechseln nur den Objekttyp, sie bestaetigen keine Existenz.
$futureDirectory = $root->withSubPath('later')->asDirectory();
$futureDirectory->mkdir();
$futureFile = $futureDirectory->withSubPath('note.txt')->asFile();
$futureFile->set_contents('neu');
$text = $existingFile->get_contents();
assert($text === 'x');

$clean = phore_uri((string) $root . '//sub/./demo.txt')->clean();
$join = $root->join('sub', 'demo.txt');
$joinSecure = $root->join_secure('space name');
$relative = $file->withRelativePath('../other.txt');
$abs = phore_uri('sub/demo.txt')->abs((string) $root);
$rel = $file->rel((string) $root);

// Ohne rootDir ist dies ein unbeschraenkter Neueinstieg. Sobald ein Root gebunden
// ist, behalten withSubPath(), rel() und Typwechsel den Sicherheitskontext.
$isSubpath = $file->isSubpathOf((string) $root);
$matches = $file->fnmatch('*.txt');

assert((string) $clean === (string) $file && (string) $join === (string) $file);
assert($joinSecure->getBasename() === 'space+name');
assert((string) $relative === (string) $root . '/other.txt');
assert((string) $abs === (string) $file && (string) $rel === 'sub/demo.txt');
assert($isSubpath && $matches);

echo "ok\n";
