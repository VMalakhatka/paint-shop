// Run from the WP or Java repository. Only committed Git blobs; never load the app.
import { execFileSync } from 'node:child_process';
import { extname } from 'node:path';

function git(...args) {
    return execFileSync('git', args, { maxBuffer: 64 * 1024 * 1024 }).toString('utf8');
}
const ref = process.argv[2] || 'HEAD';
const sha = git('rev-parse', '--verify', '--end-of-options', ref + '^{commit}').trim();
const tree = git('ls-tree', '-r', '-z', '--full-tree', sha).split('\0');
const blobs = new Map();
for (const entry of tree) {
    if (!entry.match(/^100(644|755) blob /)) continue;
    const [header, path] = entry.split('\t');
    blobs.set(path, header.split(' ')[2]);
}
const manifest = 'wp-content/deploy_plugins.list';
const wp = blobs.has(manifest);
const plugins = wp ? git('cat-file', 'blob', blobs.get(manifest)).split(/\r?\n/)
    .map(line => line.split('|')[0].trim()).filter(slug => slug && !slug.startsWith('#')) : [];
function owner(path) {
    if (!wp) return /^src\/main\/java\/.*\.java$/.test(path) ? 'java' : '';
    if (!/\.(php|css|m?js)$/.test(path) || /\.min\.|\/(tests?|fixtures|third-party|vendor|node_modules|dist|build)\//.test(path)) return '';
    const [base, group, slug] = path.split('/');
    if (base !== 'wp-content') return '';
    if (group === 'plugins' && plugins.includes(slug)) return slug;
    if (group === 'mu-plugins') return group;
    if (group === 'themes' && ['generatepress-child', 'lavka-storefront'].includes(slug)) return group + '/' + slug;
    return '';
}
const paths = [...blobs.keys()].filter(owner);
if (!paths.length) throw new Error('No matching Lavka sources for ' + sha);
const batch = execFileSync('git', ['cat-file', '--batch'], {
    input: paths.map(p => blobs.get(p)).join('\n') + '\n', maxBuffer: 128 * 1024 * 1024
});
const modules = {}, totals = {}, symbols = new Map();
let offset = 0;
const files = paths.map(path => {
    const end = batch.indexOf(10, offset);
    const [hash, type, length] = batch.toString('ascii', offset, end).split(' ');
    if (hash !== blobs.get(path) || type !== 'blob') throw new Error('Unexpected blob: ' + path);
    offset = end + 1 + Number(length);
    const raw = batch.toString('utf8', end + 1, offset).split('\n');
    offset++;
    if (raw.at(-1) === '') raw.pop();
    const ext = extname(path);
    for (const stats of [modules[owner(path)] ??= {files:0, lines:0}, totals[ext] ??= {files:0, lines:0}]) {
        stats.files++;
        stats.lines += raw.length;
    }
    const ids = [], numbers = [], sizes = [], names = new Set();
    raw.forEach((value, i) => {
        const line = value.trim();
        if (!line) return;
        if (ext === '.js' || ext === '.mjs') {
            const declaration = line.match(/^(?:async\s+)?function\s+([A-Za-z_$][\w$]*)\s*\(/);
            if (declaration) names.add(declaration[1]);
        }
        if (!symbols.has(line)) symbols.set(line, symbols.size);
        ids.push(symbols.get(line));
        numbers.push(i + 1);
        sizes.push(line.length);
    });
    return {path, ext, lines:raw.length, ids, numbers, sizes, names};
});

// Intern lines instead of rewriting literals or identifiers. Longest match per
// distinct file pair only: never sum overlapping matches as "removable lines".
const windowSize = 12, minChars = 240;
const windows = new Map(), pairs = new Map();
files.forEach((file, i) => {
    for (let j = 0; j + windowSize <= file.ids.length; j++) {
        const key = file.ext + ':' + file.ids.slice(j, j + windowSize).join(',');
        const hits = windows.get(key) || [];
        for (const [k, l] of hits) {
            if (i === k) continue;
            const prev = files[k];
            if (j && l && file.ids[j-1] === prev.ids[l-1]) continue;
            let n = windowSize;
            while (j+n < file.ids.length && file.ids[j+n] === prev.ids[l+n]) n++;
            if (n <= (pairs.get(k + ':' + i)?.lines || 0)) continue;
            if (file.sizes.slice(j, j+n).reduce((a,b) => a+b, 0) < minChars) continue;
            pairs.set(k + ':' + i, {lines:n, a:prev.path + ':' + prev.numbers[l], b:file.path + ':' + file.numbers[j]});
        }
        hits.push([i, j]);
        windows.set(key, hits);
    }
});
// Textual leads, not an AST or proof of duplication. Useful across CSS/ID prefixes.
const js = files.filter(f => f.names.size >= 3), jsSignals = [];
for (const [i, a] of js.entries()) {
    for (const b of js.slice(i + 1)) {
        const shared = [...a.names].filter(name => b.names.has(name));
        if (shared.length >= 3) jsSignals.push({a:a.path, b:b.path, shared});
    }
}
const largest = files.map(({path, lines}) => ({path, lines})).sort((a,b) => b.lines - a.lines).slice(0, 10);
console.log(JSON.stringify({sha, files:files.length, totals, modules, largest, windowSize, minChars,
    jsSignals:jsSignals.sort((a,b) => b.shared.length - a.shared.length),
    pairs:[...pairs.values()].sort((a,b) => b.lines - a.lines)}, null, 2));
