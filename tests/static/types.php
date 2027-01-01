<?php

declare(strict_types=1);

use function PHPStan\Testing\assertType;
use Xid\Id;

// Static assertions only. PHPStan must discover these types without loading xid.so.
$id = Id::generate(unixSeconds: 1700000000);
assertType(Id::class, $id);
assertType('non-empty-string', Id::generateString(unixSeconds: null));
assertType(Id::class, Id::fromString(text: (string) $id));
assertType(Id::class, Id::fromNullableString(text: $id->toNullableString()));
assertType(Id::class, Id::fromJson(json: json_encode($id, JSON_THROW_ON_ERROR)));
assertType(Id::class, Id::fromBytes(bytes: $id->bytes()));
assertType('non-empty-string', Id::bytesToString(bytes: $id->bytes()));
assertType('non-empty-string', Id::stringToBytes(text: (string) $id));
assertType('list<Xid\Id>', Id::bytesToIds(bytes: $id->bytes()));
assertType('list<non-empty-string>', Id::bytesToStrings(bytes: $id->bytes()));
assertType('string', Id::stringsToBytes(texts: [(string) $id]));
assertType(Id::class, Id::nil());
assertType('non-empty-string', $id->bytes());
assertType('non-empty-string', $id->__toString());
assertType('non-empty-string|null', $id->toNullableString());
assertType('non-empty-string|null', $id->jsonSerialize());
assertType('int<0, 4294967295>', $id->timestamp());
assertType(DateTimeImmutable::class, $id->toDateTime());
assertType('non-empty-string', $id->machine());
assertType('int<0, 65535>', $id->pid());
assertType('int<0, 16777215>', $id->counter());
assertType('bool', $id->isNil());
assertType('bool', $id->isZero());
assertType('-1|0|1', $id->compare(other: Id::nil()));
