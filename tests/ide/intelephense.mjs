// Exercise the same PHP language server used by VS Code against a consumer project.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtempSync, realpathSync, rmSync } from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { createMessageConnection, StreamMessageReader, StreamMessageWriter } = require('vscode-jsonrpc/node');
const root = realpathSync(process.argv[2]);
const stub = realpathSync(join(root, 'vendor/suyar/php-xid-stubs/xid.stub.php'));
const rootUri = pathToFileURL(root).href;
const uri = pathToFileURL(join(root, 'src/XidProbe.php')).href;
const text = String.raw`<?php
$id = Xid\Id::generate(42);
$id->toDateTime();
foreach (Xid\Id::bytesToIds($id->bytes()) as $item) {
    $item->timestamp();
}
`;

const cache = mkdtempSync(join(tmpdir(), 'xid-intelephense-'));
const server = spawn(process.execPath, [require.resolve('intelephense'), '--stdio'], {
    cwd: root, stdio: ['pipe', 'pipe', 'inherit'], timeout: 30000,
});
const rpc = createMessageConnection(new StreamMessageReader(server.stdout), new StreamMessageWriter(server.stdin));
const indexed = new Promise(resolve => rpc.onNotification('indexingEnded', resolve));
const stopped = new Promise(resolve => server.once('exit', resolve));

function request(method, prefix) {
    const lines = text.split('\n');
    const line = lines.findIndex(s => s.includes(prefix));
    assert.notEqual(line, -1, prefix);
    const position = { line, character: lines[line].indexOf(prefix) + prefix.length };
    return rpc.sendRequest('textDocument/' + method, { textDocument: { uri }, position });
}

async function complete(prefix, ...labels) {
    const result = await request('completion', prefix);
    const names = result.items.map(item => item.label);
    for (const label of labels) assert(names.includes(label), `Missing ${label} completion at ${prefix}`);
}

try {
    rpc.listen();
    await rpc.sendRequest('initialize', {
        processId: process.pid, rootUri, workspaceFolders: [{uri: rootUri, name: 'consumer'}], capabilities: {},
        initializationOptions: { storagePath: cache, globalStoragePath: cache },
    });
    await rpc.sendNotification('initialized', {});
    await rpc.sendNotification('workspace/didChangeConfiguration', {
        settings: { intelephense: { telemetry: { enabled: false } } },
    });
    await rpc.sendNotification('textDocument/didOpen', {
        textDocument: { uri, text, languageId: 'php', version: 1 },
    });
    await Promise.race([indexed, stopped]);
    await complete('Xid\\I', 'Id');
    await complete('Id::', 'generate', 'fromString', 'bytesToIds');
    await complete('$id->', 'toDateTime', 'counter');
    await complete('$item->', 'timestamp', 'compare');
    const help = await request('signatureHelp', 'generate(');
    assert.match(help.signatures[0].label, /\?int \$unixSeconds = null/);
    const hover = await request('hover', 'bytesToI');
    assert.match(hover.contents.value, /list<Id>/);
    assert.match(hover.contents.value, /ValueError/);
    const locations = await request('definition', 'toDate');
    assert.equal(realpathSync(fileURLToPath(locations[0].uri)), stub);
    await rpc.sendRequest('shutdown');
    await rpc.sendNotification('exit');
    console.log('Intelephense verified Xid completions, batch types, parameter hints, hover and go-to-definition');
} finally {
    rpc.dispose();
    server.kill();
    await stopped;
    rmSync(cache, { recursive: true, force: true });
}
