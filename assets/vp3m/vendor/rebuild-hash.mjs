// Offline, deterministic CommonJS wrapping. No dependency code executes here.
import {createHash} from 'node:crypto';
import {readFileSync, writeFileSync} from 'node:fs';
import {join} from 'node:path';
import {strict as assert} from 'node:assert';

const modules = process.argv[2];
assert(modules, 'Supply the local node_modules directory. See vendor/README.md.');
const path = new URL('../stream-hash.mjs', import.meta.url);
const marker = '// BEGIN VENDORED SOURCE\n';
const original = readFileSync(path, 'utf8');
assert.equal(original.split(marker).length, 2);
let result = original.split(marker)[0] + marker;

const hashes = {
    'hash.js/README.md': '5df660fe115c8ddcdb81c5d733c117b94abb706b91c26dac3ab7dc817dd9ba71',
    'hash.js/lib/hash/utils.js': 'a4ca67e804ab52b5459c9c3e5e966043d53fc519213738d00c1de9e4d4d6a6e1',
    'hash.js/lib/hash/common.js': 'e7f0b5c30a4fd0630cef07f95c54c96375c11a4666c77e5552251d6fa1409ef3',
    'hash.js/lib/hash/sha/common.js': '28c0b8add8bc208930f5f9ca6e30844bc6d7eba06700e4fa04adc79d26807185',
    'hash.js/lib/hash/sha/256.js': '1a7ad8ed3c9f3ffa9c40097dcac66eae788c34a1210cbb70c7efbee7c1c07635',
    'inherits/LICENSE': '5ffe28e7ade7d8f10d85d5337a73fd793dac5c462fb9a28fbf8c5046c7fbca3b',
    'inherits/inherits_browser.js': 'ad322a7b1dec60f3d2ebda2091816469efb55b567d241cf3cf0fa4c5a4afe500',
    'minimalistic-assert/LICENSE': '136fee1129ea96ce18b41c26a72f5d4ba196ee41bfd73b55d0b8509cdda148e9',
    'minimalistic-assert/index.js': 'c62009724a28986193befd6b7746ea8f8a96fef1ac64df78fe3e4b05a8ffeeb2',
};
function source(file) {
    const bytes = readFileSync(join(modules, file));
    assert.equal(createHash('sha256').update(bytes).digest('hex'), hashes[file], file);
    return bytes.toString('utf8');
}

for (const [name, version, license] of [
    ['hash.js', '1.1.7', 'MIT'], ['inherits', '2.0.4', 'ISC'], ['minimalistic-assert', '1.0.1', 'ISC']
]) {
    const manifest = JSON.parse(readFileSync(join(modules, name, 'package.json'), 'utf8'));
    assert.equal(manifest.name, name);
    assert.equal(manifest.version, version);
    assert.equal(manifest.license, license);
    const text = name === 'hash.js' ? source(name + '/README.md').split('#### LICENSE')[1] : source(name + '/LICENSE');
    result += '/*! ' + name + ' ' + version + ' (' + license + ')\n' + text.trim() + '\n*/\n';
}

result += `
const SHA256 = (() => {
    function load(dependencies, body) {
        const module = {exports: {}};
        body(module, module.exports, name => dependencies[name]);
        return module.exports;
    }
`;
for (const [name, file, deps] of [
    ['inherits', 'inherits/inherits_browser.js', '{}'],
    ['assert', 'minimalistic-assert/index.js', '{}'],
    ['utils', 'hash.js/lib/hash/utils.js', "{'minimalistic-assert':assert, inherits}"],
    ['common', 'hash.js/lib/hash/common.js', "{'minimalistic-assert':assert, './utils':utils}"],
    ['shaCommon', 'hash.js/lib/hash/sha/common.js', "{'../utils':utils}"],
    ['sha256', 'hash.js/lib/hash/sha/256.js', "{'minimalistic-assert':assert, '../utils':utils, '../common':common, './common':shaCommon}"]
]) {
    result += '\n    // ' + file + '\n    const ' + name + ' = load(' + deps + ', function(module, exports, require) {\n';
    result += source(file) + '    });\n';
}
result += '    return sha256;\n})();\n';
if (process.argv.includes('--check')) assert(result === original, 'Vendored bundle differs from the pinned input files.');
else writeFileSync(path, result);
