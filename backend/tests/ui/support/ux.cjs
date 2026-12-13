// Shared UI test harness: loads the real UniServeUX helpers from shared/ui-components.js
// (the first module block, which attaches UniServeUX to its global) so tests exercise the
// actual formatting, status-label and loading-state code. Tests override only network calls.
const fs = require('node:fs'), path = require('node:path'), vm = require('node:vm');
const file = path.resolve(__dirname, '../../../../shared/ui-components.js');
const source = fs.readFileSync(file, 'utf8');
const end = source.indexOf('})(globalThis);');
if (end < 0) throw new Error('UniServeUX module boundary not found in shared/ui-components.js');
const moduleSource = source.slice(0, end + '})(globalThis);'.length);

/** Returns a fresh real UniServeUX object; `overrides` replace members such as request. */
function realUniServeUX(overrides = {}, globals = {}) {
  const sandbox = { console, setTimeout, clearTimeout, URLSearchParams, Intl, Date, ...globals };
  sandbox.globalThis = sandbox;
  vm.createContext(sandbox);
  vm.runInContext(moduleSource, sandbox, { filename: file });
  return Object.assign(sandbox.UniServeUX, overrides);
}

/**
 * Returns the exact source text of a top-level `function name(...) {...}` declared in `source`,
 * so a test that loads a slice of an app file can include the real helpers that slice calls.
 */
function functionSource(source, name) {
  const match = new RegExp('(?:^|\\n)[ \\t]*(?:async[ \\t]+)?function[ \\t]+' + name + '[ \\t]*\\(').exec(source);
  if (!match) throw new Error('function ' + name + ' not found');
  const start = source.indexOf('function', match.index) - (/async[ \t]+function/.test(match[0]) ? match[0].trimStart().indexOf('function') : 0);
  const skipQuoted = (index, quote) => {
    for (let cursor = index + 1; cursor < source.length; cursor++) {
      if (source[cursor] === '\\') { cursor++; continue; }
      if (source[cursor] === quote) return cursor;
    }
    return source.length - 1;
  };
  const findParameterEnd = open => {
    let depth = 0;
    for (let cursor = open; cursor < source.length; cursor++) {
      const ch = source[cursor];
      if (ch === "'" || ch === '"' || ch === '`') { cursor = skipQuoted(cursor, ch); continue; }
      if (ch === '/' && source[cursor + 1] === '/') { cursor = source.indexOf('\n', cursor + 2); if (cursor < 0) return -1; continue; }
      if (ch === '/' && source[cursor + 1] === '*') { const close = source.indexOf('*/', cursor + 2); cursor = close < 0 ? source.length : close + 1; continue; }
      if (ch === '(') depth++;
      else if (ch === ')' && --depth === 0) return cursor;
    }
    return -1;
  };
  const parameterStart = source.indexOf('(', start);
  const parameterEnd = findParameterEnd(parameterStart);
  if (parameterEnd < 0) throw new Error('unbalanced parameters for function ' + name);
  let i = source.indexOf('{', parameterEnd), depth = 0;
  const regexCanStart = index => {
    let cursor = index - 1;
    while (cursor >= start && /\s/.test(source[cursor])) cursor--;
    if (cursor < start) return true;
    if ('([{,:;=!?&|+-*%^~<>'.includes(source[cursor])) return true;
    const prefix = source.slice(Math.max(start, cursor - 12), cursor + 1);
    return /(?:return|case|throw|typeof|instanceof|in|of|yield|await|delete|void|new)\s*$/.test(prefix);
  };
  for (; i < source.length; i++) {
    const ch = source[i];
    if (ch === "'" || ch === '"' || ch === '`') { i = skipQuoted(i, ch); continue; }
    if (ch === '/' && source[i + 1] === '/') { i = source.indexOf('\n', i + 2); if (i < 0) break; continue; }
    if (ch === '/' && source[i + 1] === '*') { const close = source.indexOf('*/', i + 2); i = close < 0 ? source.length : close + 1; continue; }
    if (ch === '/' && regexCanStart(i)) {
      i++;
      let inClass = false;
      for (; i < source.length; i++) {
        if (source[i] === '\\') { i++; continue; }
        if (source[i] === '[') inClass = true;
        else if (source[i] === ']') inClass = false;
        else if (source[i] === '/' && !inClass) break;
        else if (source[i] === '\n') break;
      }
      while (/[a-z]/i.test(source[i + 1] || '')) i++;
      continue;
    }
    if (ch === '{') depth++; else if (ch === '}' && --depth === 0) return source.slice(start, i + 1);
  }
  throw new Error('unbalanced function ' + name);
}

/**
 * Loads the real UI module without a document (no page wiring runs) and returns the globals it
 * defines: UniServeUX plus page helpers such as reasonSelectHtml. `overrides` replace UniServeUX members.
 */
function realUiGlobals(overrides = {}) {
  const sandbox = { console, setTimeout, clearTimeout, URLSearchParams, Intl, Date };
  sandbox.globalThis = sandbox;
  const builtins = new Set(Object.keys(sandbox));
  vm.createContext(sandbox);
  vm.runInContext(moduleSource, sandbox, { filename: file });
  sandbox.UniServeUX.install(); // the page installs openModal, closeModal, toast and statusPill at startup
  Object.assign(sandbox.UniServeUX, overrides);
  return Object.fromEntries(Object.entries(sandbox).filter(([key]) => !builtins.has(key)));
}

/**
 * Fills browser defaults a page always has, without replacing anything the test defined:
 * the real UniServeUX, `window` as the global object, and document query methods that
 * report no match (null / empty list) for elements the test did not provide.
 */
function prepareContext(context) {
  context.UniServeUX ??= realUniServeUX();
  if (!('statusPill' in context)) context.statusPill = realUiGlobals().statusPill;
  if (!('window' in context)) context.window = context;
  if (context.document && typeof context.document === 'object') {
    context.document.querySelector ??= () => null;
    context.document.querySelectorAll ??= () => [];
  }
  return context;
}

/** Source text of a top-level `const|let|var NAME = ...;` declaration (single statement). */
function declarationSource(source, name) {
  const match = new RegExp('(?:^|\\n)[ \\t]*(?:const|let|var)[ \\t]+' + name + '[ \\t]*=').exec(source);
  if (!match) throw new Error('declaration ' + name + ' not found');
  const start = match.index + (match[0].startsWith('\n') ? 1 : 0);
  let round = 0, square = 0, curly = 0;
  for (let i = source.indexOf('=', start) + 1; i < source.length; i++) {
    const ch = source[i];
    if (ch === "'" || ch === '"' || ch === '`') {
      for (let cursor = i + 1; cursor < source.length; cursor++) {
        if (source[cursor] === '\\') { cursor++; continue; }
        if (source[cursor] === ch) { i = cursor; break; }
      }
      continue;
    }
    if (ch === '/' && source[i + 1] === '/') { i = source.indexOf('\n', i + 2); if (i < 0) break; continue; }
    if (ch === '/' && source[i + 1] === '*') { const close = source.indexOf('*/', i + 2); i = close < 0 ? source.length : close + 1; continue; }
    if (ch === '(') round++; else if (ch === ')') round--;
    else if (ch === '[') square++; else if (ch === ']') square--;
    else if (ch === '{') curly++; else if (ch === '}') curly--;
    else if (ch === ';' && round === 0 && square === 0 && curly === 0) return source.slice(start, i + 1);
    if (round < 0 || square < 0 || curly < 0) break;
  }
  throw new Error('declaration ' + name + ' has no terminating semicolon');
}

/**
 * Real helper code from an app file (path relative to the repository root): each name is
 * loaded as its function declaration, or as its const/let/var declaration when it is not a function.
 */
function appHelpers(relativePath, names) {
  const source = fs.readFileSync(path.resolve(__dirname, '../../../..', relativePath), 'utf8');
  return names.map(name => { try { return functionSource(source, name); } catch { return declarationSource(source, name); } }).join('\n');
}

module.exports = { realUniServeUX, functionSource, realUiGlobals, prepareContext, appHelpers };
