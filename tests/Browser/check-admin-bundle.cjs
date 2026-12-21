// The upstream build shares minified symbols between pages. A syntax check
// alone cannot catch a missing table filter or drawer on a lazy route.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const acorn = require('acorn');
const scope = require('eslint-scope');

function globals(source) {
    const ast = acorn.parse(source, {sourceType:'module', ecmaVersion:'latest', ranges:true});
    const analysed = scope.analyze(ast, {sourceType:'module', ecmaVersion:2024, optimistic:true});
    return new Set(analysed.globalScope.through.map(ref => ref.identifier.name));
}

const manifest = JSON.parse(fs.readFileSync('public/assets/admin/manifest.json','utf8'));
const original = fs.readFileSync('public/assets/admin/' + manifest['index.html'].file,'utf8');
const html = execFileSync('php',['tests/Browser/render-admin.php','USD','$'],{encoding:'utf8'});
const entry = html.match(/src="(\/assets\/admin-display\/[\w-]+\.js)"/);
assert.ok(entry,'missing generated dashboard');
const output = fs.readFileSync('public' + entry[1],'utf8');
assert.doesNotMatch(output,/server\/machine|machine_id|machine-management|machineList/);
const allowed = globals(original);
allowed.add('undefined');
assert.deepEqual([...globals(output)].filter(name => !allowed.has(name)),[]);
console.log('PASS standalone admin bundle references');

