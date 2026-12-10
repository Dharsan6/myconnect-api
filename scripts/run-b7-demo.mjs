#!/usr/bin/env node

import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const REPO_ROOT = path.resolve(__dirname, '..');
const ENV_PATH = path.join(REPO_ROOT, '.env');
const COLLECTION_PATH = path.join(REPO_ROOT, 'docs/postman/MY-CONNECT-B7.postman_collection.json');

const args = new Set(process.argv.slice(2));
const KEEP_DATA = args.has('--keep-data');
const SKIP_ENV_TOGGLE = args.has('--no-env-toggle');

function runComposeApp(artisanArgs) {
  return execFileSync(
    'docker',
    ['compose', 'exec', '-T', 'app', 'php', 'artisan', ...artisanArgs],
    {
      cwd: REPO_ROOT,
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'pipe'],
    }
  );
}

function parseEnvFile(content) {
  const lines = content.split(/\r?\n/);
  const map = new Map();
  for (const line of lines) {
    const trimmed = line.trim();
    if (!trimmed || trimmed.startsWith('#') || !trimmed.includes('=')) continue;
    const idx = line.indexOf('=');
    const key = line.slice(0, idx).trim();
    const val = line.slice(idx + 1).trim();
    map.set(key, val);
  }
  return map;
}

function setEnvValue(content, key, value) {
  const lines = content.split(/\r?\n/);
  const prefix = `${key}=`;
  let updated = false;
  const nextLines = lines.map((line) => {
    if (line.startsWith(prefix)) {
      updated = true;
      return `${key}=${value}`;
    }
    return line;
  });
  if (!updated) {
    if (nextLines.length > 0 && nextLines[nextLines.length - 1] !== '') {
      nextLines.push(`${key}=${value}`);
    } else if (nextLines.length > 0) {
      nextLines.splice(nextLines.length - 1, 0, `${key}=${value}`);
    } else {
      nextLines.push(`${key}=${value}`);
    }
  }
  return nextLines.join('\n');
}

function createExpectation(actual) {
  const check = (value) => ({
    to: {
      eql(expected) {
        assert.deepEqual(value, expected);
      },
      include(item) {
        assert.ok(Array.isArray(value) || typeof value === 'string', 'Expected array or string for include()');
        assert.ok(value.includes(item), `Expected ${JSON.stringify(value)} to include ${JSON.stringify(item)}`);
      },
      have: {
        property(prop) {
          assert.ok(value !== null && typeof value === 'object' && prop in value, `Expected property ${prop}`);
        },
      },
      be: {
        a(typeName) {
          if (typeName === 'array') {
            assert.ok(Array.isArray(value), `Expected array, got ${typeof value}`);
          } else {
            assert.equal(typeof value, typeName);
          }
          return {
            and: {
              not: {
                get empty() {
                  assert.ok(value && value.length > 0, 'Expected non-empty value');
                  return true;
                },
              },
            },
          };
        },
        an(typeName) {
          return this.a(typeName);
        },
      },
    },
  });
  return check(actual);
}

function replaceVariables(template, vars) {
  if (typeof template !== 'string') return template;
  return template.replace(/\{\{([^}]+)\}\}/g, (_, rawName) => {
    const name = rawName.trim();
    if (name === '$guid') {
      return randomUUID();
    }
    return vars.has(name) ? String(vars.get(name)) : '';
  });
}

function runScripts(events, listenType, contextState) {
  const matching = (events || []).filter((e) => e.listen === listenType && e.script && Array.isArray(e.script.exec));
  for (const ev of matching) {
    const code = ev.script.exec.join('\n');
    const sandbox = {
      pm: contextState.pm,
      console,
    };
    vm.runInNewContext(code, sandbox, { timeout: 2000 });
  }
}

async function main() {
  if (!fs.existsSync(ENV_PATH)) {
    throw new Error('.env file not found in repository root.');
  }
  if (!fs.existsSync(COLLECTION_PATH)) {
    throw new Error(`Postman collection not found at ${COLLECTION_PATH}`);
  }

  const originalEnvContent = fs.readFileSync(ENV_PATH, 'utf8');
  const envMap = parseEnvFile(originalEnvContent);
  const appEnv = (envMap.get('APP_ENV') || '').toLowerCase();
  const plivoLive = (envMap.get('PLIVO_LIVE_ENABLED') || 'false').toLowerCase();

  if (!['local', 'testing'].includes(appEnv)) {
    throw new Error(`Refusing B7 demo outside local/testing APP_ENV (found "${appEnv}").`);
  }
  if (plivoLive === 'true' || plivoLive === '1') {
    throw new Error('Refusing B7 demo while PLIVO_LIVE_ENABLED=true.');
  }

  const collection = JSON.parse(fs.readFileSync(COLLECTION_PATH, 'utf8'));
  const vars = new Map();
  for (const entry of collection.variable || []) {
    vars.set(entry.key, entry.value ?? '');
  }
  const baseUrl = (process.env.B7_BASE_URL || envMap.get('APP_URL') || 'http://localhost').replace(/\/$/, '');
  vars.set('base_url', baseUrl);

  let demoPrepared = false;
  let envModified = false;
  let totalTests = 0;
  let passedTests = 0;

  try {
    if (!SKIP_ENV_TOGGLE && (envMap.get('MYCONNECT_WEB_DEMO_ENABLED') || 'false').toLowerCase() !== 'true') {
      fs.writeFileSync(ENV_PATH, setEnvValue(originalEnvContent, 'MYCONNECT_WEB_DEMO_ENABLED', 'true'), 'utf8');
      envModified = true;
      runComposeApp(['config:clear']);
    }

    console.log('[1/4] Preparing isolated synthetic B7 demonstration data...');
    const seedOut = runComposeApp(['demo:b7-pending-call']);
    demoPrepared = true;

    const leadMatch = seedOut.match(/^DEMO_LEAD_ID=(.+)$/m);
    const callMatch = seedOut.match(/^DEMO_PENDING_CALL_ID=(.+)$/m);
    const tokenMatch = seedOut.match(/^DEMO_ACCESS_TOKEN=(.+)$/m);

    if (!leadMatch || !callMatch || !tokenMatch) {
      throw new Error('Failed to parse demo IDs/token from php artisan demo:b7-pending-call.');
    }

    vars.set('lead_id', leadMatch[1].trim());
    vars.set('pending_call_id', callMatch[1].trim());
    vars.set('access_token', tokenMatch[1].trim());
    console.log(`      Seeded DEMO-B7-799 (lead_id=${vars.get('lead_id')}, pending_call_id=${vars.get('pending_call_id')}, token=***redacted***).`);

    console.log('[2/4] Executing B7 Postman collection workflow against live Nginx/Laravel...');
    for (const item of collection.item || []) {
      if (item.name.startsWith('02 - Employee login')) {
        console.log(`  - SKIP ${item.name} (uses pre-issued isolated token per docs/b7-cross-client-demo.md Section 4)`);
        continue;
      }

      const testResults = [];
      const pmApi = {
        collectionVariables: {
          get: (k) => vars.get(k),
          set: (k, v) => vars.set(k, v),
        },
        environment: {
          get: (k) => vars.get(k),
          set: (k, v) => vars.set(k, v),
        },
        variables: {
          replaceIn: (str) => replaceVariables(str, vars),
        },
        test(name, fn) {
          totalTests += 1;
          try {
            fn();
            passedTests += 1;
            testResults.push({ name, ok: true });
          } catch (err) {
            testResults.push({ name, ok: false, error: err.message });
          }
        },
        expect: createExpectation,
        response: null,
      };

      runScripts(item.event, 'prerequest', { pm: pmApi });

      const url = replaceVariables(typeof item.request.url === 'string' ? item.request.url : item.request.url.raw, vars);
      const headers = {};
      for (const h of item.request.header || []) {
        headers[h.key] = replaceVariables(h.value, vars);
      }
      const method = item.request.method || 'GET';
      let body;
      if (item.request.body && item.request.body.mode === 'raw' && item.request.body.raw) {
        body = replaceVariables(item.request.body.raw, vars);
      }

      const res = await fetch(url, { method, headers, body });
      const rawText = await res.text();
      let parsedJson = null;
      try {
        parsedJson = JSON.parse(rawText);
      } catch {
        parsedJson = null;
      }

      pmApi.response = {
        code: res.status,
        to: {
          have: {
            status(expected) {
              assert.equal(
                res.status,
                expected,
                `Expected HTTP ${expected}, got ${res.status}: ${rawText.slice(0, 300)}`
              );
            },
          },
        },
        json() {
          if (parsedJson === null) {
            throw new Error(`Response was not valid JSON (HTTP ${res.status}): ${rawText.slice(0, 200)}`);
          }
          return parsedJson;
        },
      };

      runScripts(item.event, 'test', { pm: pmApi });

      for (const tr of testResults) {
        if (tr.ok) {
          console.log(`  ✓ ${item.name} -> HTTP ${res.status} (${tr.name})`);
        } else {
          console.error(`  ✗ ${item.name} -> HTTP ${res.status} (${tr.name}): ${tr.error}`);
          throw new Error(`Postman assertion failed on "${item.name}": ${tr.error}`);
        }
      }
    }

    console.log(`[3/4] All ${passedTests}/${totalTests} Postman B7 assertions passed!`);
  } finally {
    console.log('[4/4] Cleaning up synthetic B7 records and restoring safe .env defaults...');
    if (demoPrepared && !KEEP_DATA) {
      try {
        const cleanOut = runComposeApp(['demo:b7-pending-call', '--cleanup']);
        console.log(`      ${cleanOut.trim()}`);
      } catch (cleanupErr) {
        console.error(`      WARNING: B7 cleanup failed: ${cleanupErr.message}`);
      }
    }
    if (envModified) {
      fs.writeFileSync(ENV_PATH, originalEnvContent, 'utf8');
      runComposeApp(['config:clear']);

      const webDemoFlag = runComposeApp([
        'tinker',
        '--execute=echo json_encode(config("myconnect.web_demo_enabled"));',
      ]).trim();
      if (webDemoFlag !== 'false') {
        throw new Error(`Expected config('myconnect.web_demo_enabled') to be false after cleanup, got ${webDemoFlag}`);
      }

      const guardCheck = await fetch(`${baseUrl}/internal/web/calls`, {
        method: 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: '{}',
      });
      if (![401, 404].includes(guardCheck.status)) {
        throw new Error(`Expected /internal/web/calls to reject unauthenticated requests with 401/404 after cleanup, got ${guardCheck.status}`);
      }
      console.log(`      Restored MYCONNECT_WEB_DEMO_ENABLED in .env (config=false, HTTP=${guardCheck.status}).`);
    }
  }
}

main().catch((err) => {
  console.error(`ERROR: ${err.message}`);
  process.exit(1);
});
