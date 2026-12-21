<?php

require __DIR__ . '/../vendor/autoload.php';

// Das Temp-Verzeichnis wird automatisch aufgeraeumt; Fehler bleiben unveraendert sichtbar.
$root = new \Phore\FileSystem\PhoreTempDir();
$dir = $root->withSubPath('data')->assertDirectory(true);

// Schreiben und anhängen, ohne vorab mit exists() zu prüfen.
// Die Dateioperationen uebernehmen Zugriffspruefung, Locking und Fehlerdiagnose.
$file = $dir->withFileName('demo', 'txt')->set_contents("A\n")->append_content('B');
$text = $file->get_contents();
assert($text === "A\nB");

// Wenn möglich atomic: true verwenden. Bei einem Abbruch vor dem Austausch
// bleibt der bisherige Inhalt erhalten. ifChanged überspringt identische Inhalte.
$status = $dir->withFileName('status', 'txt');
$status->set_contents('starting', atomic: true);
$inode = fileinode($status->getUri());
$status->set_contents('starting', atomic: true, ifChanged: true);
clearstatcache();
if (fileinode($status->getUri()) !== $inode) {
    throw new \LogicException('Unchanged file was replaced');
}
$status->set_contents('ready', atomic: true, ifChanged: true);
clearstatcache();
if (fileinode($status->getUri()) === $inode || $status->get_contents() !== 'ready') {
    throw new \LogicException('Expected atomic replacement');
}

// Ohne atomic bleibt der Inode auch bei Änderungen erhalten.
$status->set_contents('stopped', ifChanged: true);
assert($status->get_contents() === 'stopped');

// null verwendet die effektive Prozess-UID; eine explizite UID ist ebenfalls möglich.
$uid = posix_geteuid();
assert($file->isOwnedBy());
assert($file->isOwnedBy($uid));
assert(!$file->isOwnedBy($uid + 1));
assert($file->assertOwnedBy() === $file);
assert($file->assertOwnedBy($uid) === $file);
try {
    $file->assertOwnedBy($uid + 1);
    throw new \LogicException('Unexpected owner was accepted');
} catch (\Phore\FileSystem\Exception\FileAccessException $exception) {
    assert(str_contains($exception->getMessage(), 'owner UID=' . $uid));
}

// Schreibbarkeit ist unabhängig vom Eigentümer; chmod nur für eigene Dateien.
$file->assertWritable();
if ($file->isOwnedBy()) {
    $file->chmod(0666);
}

$dirA = $file->withDirName();
$dirB = $file->getDirname()->asDirectory();
$basename = $file->getBasename();
$filename = $file->getFilename();
$extension = $file->getExtension();
$logFile = $file->withFileExtension('log', true)->set_contents('log');

// mkdir()/createPath() bereiten Elternverzeichnisse vor, set_contents() legt Dateien an.
$appFile = $root->withSubPath('logs/app.txt')->asFile()->createPath()->touch()->set_contents("a\nb\nc");
$lines = $appFile->get_contents_array();
$tail = $appFile->tail(1);
$size = $appFile->getFilesize();
$copy = $root->withSubPath('copy/app.txt')->asFile();
$appFile->copyTo($copy);
$renamed = $root->withSubPath('copy/app-renamed.txt')->asFile();
$copy->rename($renamed);
$renamed->unlink();

// JSON/YAML nicht selbst lesen und parsen: Formatfehler erhalten Dateikontext von Phore.
$jsonFile = $root->withSubPath('data/demo.json')->asFile()->set_json(['hello' => 'json'], true);
$yamlFile = $root->withSubPath('data/demo.yml')->asFile()->set_yaml(['hello' => 'yaml']);
$json = $jsonFile->get_json();
$yaml = $yamlFile->get_yaml();

// assert*() ist fuer eine eigenstaendige Voraussetzung gedacht, nicht vor jedem Lesen.
// Hier wird das nach der Kopie erwartete Verzeichnis explizit verlangt.
$copy->getDirname()->assertDirectory();

// Erwartete Beispielwerte, keine vorgeschaltete Datei-Pruefschicht.
assert((string) $dirA === (string) $dir && (string) $dirB === (string) $dir);
assert($basename === 'demo.txt' && $filename === 'demo' && $extension === 'txt');
assert($logFile->getBasename() === 'demo.log');
assert($lines === ['a', 'b', 'c'] && $tail === 'c' && $size === 5);
assert(!$renamed->exists());
assert($json === ['hello' => 'json'] && $yaml === ['hello' => 'yaml']);

echo "ok\n";
