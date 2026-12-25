// Run "npm ci && npm run build" here after a change to this directory or to resources/theme/pages.js.
import {build} from 'esbuild';
import {existsSync, readdirSync, readFileSync, rmSync, writeFileSync} from 'node:fs';
import {fileURLToPath} from 'node:url';

const root = fileURLToPath(new URL('../../', import.meta.url));
const shared = {absWorkingDir:root, logLevel:'info'};

const output = root + 'public/assets/editor/';
rmSync(output, {recursive:true, force:true});
const {metafile} = await build({
    ...shared, metafile:true, entryPoints:['resources/editor/editor.js', 'resources/editor/editor.css'], outdir:'public/assets/editor',
    bundle:true, minify:true, format:'esm', target:'es2020', legalComments:'none', charset:'utf8',
});
// The licenses of the packages in the bundle ask to be passed on with it.
const used = Object.values(metafile.outputs).flatMap(({inputs}) => Object.keys(inputs).filter(file => inputs[file].bytesInOutput));
const packages = [...new Set(used.map(file => file.match(/^.*node_modules\/(?:@[^/]+\/)?[^/]+/)?.[0]).filter(Boolean))].sort();
writeFileSync(output + 'licenses.txt', packages.map(directory => {
    const {name, version, license} = JSON.parse(readFileSync(root + directory + '/package.json'));
    const file = existsSync(root + directory + '/LICENSE') ? 'LICENSE' : readdirSync(root + directory).find(entry => /^licen[cs]e/i.test(entry));
    return `${name} ${version} (${license})\n\n${file ? readFileSync(root + directory + '/' + file, 'utf8').trim() : ''}`;
}).join('\n\n---\n\n').replace(/\r/g, '') + '\n');
// The compiled member theme runs in ES2015 browsers, so its pages must too.
await build({
    ...shared, entryPoints:['resources/theme/pages.js'], outfile:'resources/theme/pages.es2015.js', target:'es2015', charset:'utf8',
    banner:{js:'// Built from pages.js by resources/editor/build.mjs. Do not edit.'},
});
