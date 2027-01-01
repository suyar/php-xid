--TEST--
PDO round-trip through nullable text and binary columns
--EXTENSIONS--
pdo
pdo_sqlite
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';
$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE ids (text_id TEXT, raw BLOB)');
$insert = $db->prepare('INSERT INTO ids VALUES (?, ?)');
$ids = [Id::nil(), Id::generate(), Id::fromBytes("\0\xff" . str_repeat("\0", 10))];
foreach ($ids as $id) {
    $insert->bindValue(1, $id->toNullableString(), $id->isNil() ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $insert->bindValue(2, $id->bytes(), PDO::PARAM_LOB);
    $insert->execute();
}
$rows = $db->query('SELECT * FROM ids ORDER BY rowid')->fetchAll(PDO::FETCH_NUM);
check(count($rows) === count($ids), 'row count');
foreach ($rows as $i => [$text, $raw]) {
    check(Id::fromNullableString($text) == $ids[$i] && Id::fromBytes($raw) == $ids[$i], 'round trip');
}
echo "ok\n";
?>
--EXPECT--
ok
