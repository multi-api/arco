'use strict';
// Arco's storage viewer-request CloudFront function (resources/cloudfront/storage-request.js), run the way CloudFront
// runs it: a script defining handler(event), with request.querystring as an object keyed by name.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', '..', 'resources', 'cloudfront', 'storage-request.js'), 'utf8');
const context = vm.createContext({});
vm.runInContext(source, context);

const run = (uri, querystring = {}) => {
  const request = { method: 'GET', uri, headers: { host: { value: 'shop.example' } }, cookies: {}, querystring };
  return context.handler({ version: '1.0', context: { eventType: 'viewer-request' }, viewer: { ip: '192.0.2.1' }, request });
};

test('strips the first path segment', () => {
  assert.equal(run('/files/reports/a.pdf').uri, '/reports/a.pdf');
  assert.equal(run('/anything/x').uri, '/x');
});

test('keeps the bytes after the prefix unchanged', () => {
  assert.equal(run('/files/my%20file%2Bx.pdf').uri, '/my%20file%2Bx.pdf');
});

test('maps the bare prefix to /', () => {
  assert.equal(run('/files').uri, '/');
  assert.equal(run('/files/').uri, '/');
});

test('removes the CloudFront signing parameters and keeps the response overrides', () => {
  const querystring = {
    Expires: { value: '1' },
    Signature: { value: 's' },
    'Key-Pair-Id': { value: 'K1' },
    Policy: { value: 'p' },
    'response-content-disposition': { value: 'attachment; filename="a b.pdf"' },
    'response-content-type': { value: 'application/pdf' },
  };
  const out = run('/files/a.pdf', querystring).querystring;
  assert.deepEqual(Object.keys(out).sort(), ['response-content-disposition', 'response-content-type']);
  assert.equal(out['response-content-disposition'].value, 'attachment; filename="a b.pdf"');
  assert.equal(out['response-content-type'].value, 'application/pdf');
});
