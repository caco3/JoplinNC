<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Usage: php tests/roundtrip.php <folder with Joplin sync items (*.md)>
// Checks that ItemSerializer writes every item back byte for byte.
require __DIR__ . '/../lib/Service/ItemParser.php';
require __DIR__ . '/../lib/Service/ItemSerializer.php';
use OCA\JoplinNC\Service\{ItemParser, ItemSerializer};
$p = new ItemParser(); $s = new ItemSerializer();
$ok = 0; $bad = [];
foreach (glob($argv[1] . '/*.md') as $f) {
	$raw = file_get_contents($f);
	$item = $p->parse($raw);
	$out = $s->serialize($item);
	if ($out === $raw) { $ok++; continue; }
	$bad[] = basename($f);
	if (count($bad) <= 3) {
		$a = explode("\n", $raw); $b = explode("\n", $out);
		for ($i = 0; $i < max(count($a), count($b)); $i++) if (($a[$i] ?? null) !== ($b[$i] ?? null)) { echo basename($f), " line $i\n  raw: ", json_encode($a[$i] ?? null), "\n  out: ", json_encode($b[$i] ?? null), "\n"; break; }
	}
}
echo "identical: $ok, different: ", count($bad), "\n";
// a new note must parse back to the same values
$n = $s->newItem(1, ['id' => str_repeat('a', 32), 'title' => 'T', 'body' => "line1\nline2", 'author' => "x\ny", 'created_time' => 1765900000123, 'updated_time' => 1765900000123]);
$back = $p->parse($s->serialize($n));
echo "new note round trip: ", ($back['body'] === "line1\nline2" && $back['author'] === "x\ny" && $back['created_time'] === 1765900000123) ? 'ok' : 'FAIL', "\n";
