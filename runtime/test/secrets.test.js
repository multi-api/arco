'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { resolveSecrets } = require('../lib/secrets');

test('resolves references and keeps exact string values', async () => {
  const calls = { ssm: [], secrets: [] };
  const result = await resolveSecrets(
    {
      APP_NAME: 'Shop',
      APP_KEY: 'arco-ssm:/shop/prod/app-key',
      DB_PASSWORD: 'arco-secret:shop/prod/db#password',
      DB_PORT: 'arco-secret:shop/prod/db#port',
      DB_SSL: 'arco-secret:shop/prod/db#ssl',
      CERT: 'arco-secret:shop/prod/cert',
    },
    {
      getParameters: async (names) => {
        calls.ssm.push(names);
        return { Parameters: [{ Name: '/shop/prod/app-key', Value: 'base64:a#b\nline2' }], InvalidParameters: [] };
      },
      batchGetSecretValue: async (ids) => {
        calls.secrets.push(ids);
        return {
          SecretValues: [
            { ARN: 'arn:aws:secretsmanager:us-east-1:1:secret:shop/prod/db-Ab12', Name: 'shop/prod/db', SecretString: '{"password":"p#ss","port":5432,"ssl":true}' },
            { ARN: 'arn:aws:secretsmanager:us-east-1:1:secret:shop/prod/cert-Cd34', Name: 'shop/prod/cert', SecretString: '-----BEGIN-----\nabc\n-----END-----' },
          ],
          Errors: [],
        };
      },
    },
  );

  assert.deepEqual(result.missing, []);
  assert.deepEqual(result.resolved, {
    APP_KEY: 'base64:a#b\nline2',
    DB_PASSWORD: 'p#ss',
    DB_PORT: '5432',
    DB_SSL: 'true',
    CERT: '-----BEGIN-----\nabc\n-----END-----',
  });
  assert.deepEqual(calls.ssm, [['/shop/prod/app-key']]);
  assert.deepEqual(calls.secrets, [['shop/prod/db', 'shop/prod/cert']]);
});

test('reports missing references and makes no calls without references', async () => {
  const none = await resolveSecrets({ A: 'plain' }, {
    getParameters: async () => assert.fail('no SSM call expected'),
    batchGetSecretValue: async () => assert.fail('no Secrets Manager call expected'),
  });
  assert.deepEqual(none, { resolved: {}, missing: [] });

  const result = await resolveSecrets(
    { A: 'arco-ssm:/nope', B: 'arco-secret:db#missing' },
    {
      getParameters: async () => ({ Parameters: [], InvalidParameters: ['/nope'] }),
      batchGetSecretValue: async () => ({ SecretValues: [{ ARN: 'arn:x', Name: 'db', SecretString: '{"user":"u"}' }], Errors: [] }),
    },
  );
  assert.deepEqual(result.missing, ['arco-ssm:/nope', 'arco-secret:db#missing']);
});

test('batches SSM by 10 and Secrets Manager by 20', async () => {
  const env = {};
  for (let i = 1; i <= 11; i++) env[`P${i}`] = `arco-ssm:/p/${i}`;
  for (let i = 1; i <= 21; i++) env[`S${i}`] = `arco-secret:s/${i}`;
  const ssmBatches = [];
  const secretBatches = [];
  await resolveSecrets(env, {
    getParameters: async (names) => {
      ssmBatches.push(names.length);
      return { Parameters: names.map((n) => ({ Name: n, Value: 'v' })), InvalidParameters: [] };
    },
    batchGetSecretValue: async (ids) => {
      secretBatches.push(ids.length);
      return { SecretValues: ids.map((id) => ({ ARN: `arn:${id}`, Name: id, SecretString: 'v' })), Errors: [] };
    },
  });
  assert.deepEqual(ssmBatches, [10, 1]);
  assert.deepEqual(secretBatches, [20, 1]);
});

const { createFetchers } = require('../lib/aws');

function throttled(responses) {
  const queue = [...responses];
  const calls = [];
  const sleeps = [];
  const fetchers = createFetchers('us-east-1', {
    env: { AWS_ACCESS_KEY_ID: 'AK', AWS_SECRET_ACCESS_KEY: 'SK' },
    post: async () => { calls.push(1); return queue.shift(); },
    sleep: async (ms) => { sleeps.push(ms); },
  });
  return { fetchers, calls, sleeps };
}
const THROTTLE = { status: 400, body: '{"__type":"ThrottlingException"}' };
const OK = { status: 200, body: '{"Parameters":[{"Name":"/a","Value":"v"}]}' };

test('retries GetParameters on HTTP 400 ThrottlingException then succeeds', async () => {
  const { fetchers, calls, sleeps } = throttled([THROTTLE, THROTTLE, OK]);
  const result = await fetchers.getParameters(['/a']);
  assert.equal(result.Parameters[0].Value, 'v');
  assert.equal(calls.length, 3);
  assert.equal(sleeps.length, 2);
  for (const ms of sleeps) assert.ok(ms >= 0 && ms <= 1000);
});

test('retries on 429 and 5xx', async () => {
  const { fetchers, calls } = throttled([{ status: 429, body: '' }, { status: 503, body: '' }, OK]);
  await fetchers.getParameters(['/a']);
  assert.equal(calls.length, 3);
  const second = throttled([{ status: 400, body: '{"__type":"com.amazonaws#ThrottledException"}' }, { status: 200, body: '{"SecretValues":[]}' }]);
  await second.fetchers.batchGetSecretValue(['s']);
  assert.equal(second.calls.length, 2);
});

test('does not retry ParameterNotFound/AccessDenied 400', async () => {
  for (const type of ['ParameterNotFound', 'AccessDeniedException']) {
    const { fetchers, calls, sleeps } = throttled([{ status: 400, body: `{"__type":"${type}"}` }, OK]);
    await assert.rejects(fetchers.getParameters(['/a']), /HTTP 400/);
    assert.equal(calls.length, 1);
    assert.equal(sleeps.length, 0);
  }
});

test('gives up after 4 tries', async () => {
  const { fetchers, calls } = throttled([THROTTLE, THROTTLE, THROTTLE, THROTTLE, OK]);
  await assert.rejects(fetchers.getParameters(['/a']), /ThrottlingException/);
  assert.equal(calls.length, 4);
});
