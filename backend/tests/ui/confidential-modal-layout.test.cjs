const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '../../..');
const sharedCss = fs.readFileSync(path.join(root, 'shared/ui-components.css'), 'utf8');
const superAdminCss = fs.readFileSync(path.join(root, 'Super Admin/super-admin.css'), 'utf8');

test('modal action buttons share consistent size, typography, and spacing', () => {
  assert.match(sharedCss, /body \.modal-foot \.btn\s*\{[^}]*height:40px;[^}]*min-height:40px;[^}]*padding:8px 14px;[^}]*border-radius:var\(--radius-sm,7px\);[^}]*font-size:\.78rem;[^}]*font-weight:600;/s);
  assert.match(sharedCss, /body \.modal-foot\s*\{[^}]*align-items:center;[^}]*gap:8px;/s);
  assert.match(sharedCss, /@media\(max-width:600px\)\s*\{[^}]*body \.modal-foot \.btn\s*\{ height:44px; min-height:44px;/s);
});

test('Confidential Access actions stay in one desktop row and wrap deliberately at smaller widths', () => {
  assert.match(superAdminCss, /#activeModal > \.modal:has\(\.service-confidentiality-permission-check\)\s*\{[^}]*width:min\(780px,calc\(100vw - 32px\)\);[^}]*max-width:780px;/s);
  assert.match(superAdminCss, /#activeModal > \.modal:has\(\.service-confidentiality-permission-check\) > \.modal-foot\s*\{[^}]*flex-wrap:nowrap;[^}]*gap:8px;/s);
  assert.ok(superAdminCss.includes('@media(max-width:760px)'));
  assert.ok(superAdminCss.includes('#activeModal > .modal:has(.service-confidentiality-permission-check) > .modal-foot { flex-wrap:wrap;'));
  assert.ok(superAdminCss.includes('@media(max-width:480px)'));
  assert.ok(superAdminCss.includes('#activeModal > .modal:has(.service-confidentiality-permission-check) > .modal-foot .btn { flex:1 1 100%;'));
});
