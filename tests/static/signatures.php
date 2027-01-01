<?php

declare(strict_types=1);

use Xid\Id;

// Reflect in separate processes so the stub can never mask a missing extension.
if ($argv[1] === 'stub') {
    require __DIR__ . '/../../stubs/xid.stub.php';
} elseif (!extension_loaded('xid')) {
    throw new RuntimeException('The native xid extension did not load');
}

$class = new ReflectionClass(Id::class);
if ($class->isInternal() !== ($argv[1] === 'native')) {
    throw new RuntimeException('Unexpected source for Xid\\Id');
}
$interfaces = $class->getInterfaceNames();
sort($interfaces);
$methods = [];
foreach ($class->getMethods() as $method) {
    $parameters = [];
    foreach ($method->getParameters() as $parameter) {
        $parameters[] = [
            'name' => $parameter->getName(),
            'type' => (string) $parameter->getType(),
            'reference' => $parameter->isPassedByReference(),
            'variadic' => $parameter->isVariadic(),
            'optional' => $parameter->isOptional(),
            'default' => $parameter->isDefaultValueAvailable() ? [$parameter->getDefaultValue()] : [],
        ];
    }
    $methods[$method->getName()] = [
        'modifiers' => Reflection::getModifierNames($method->getModifiers()),
        'parameters' => $parameters,
        'return' => (string) $method->getReturnType(),
        'reference' => $method->returnsReference(),
    ];
}
ksort($methods);
echo json_encode([
    'class' => $class->getName(),
    'modifiers' => Reflection::getModifierNames($class->getModifiers()),
    'interfaces' => $interfaces,
    'methods' => $methods,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
