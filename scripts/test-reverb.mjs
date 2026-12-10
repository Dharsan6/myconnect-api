#!/usr/bin/env node

import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const REPO_ROOT = path.resolve(__dirname, '..');
const ENV_PATH = path.join(REPO_ROOT, '.env');

function runTinker(code) {
  return execFileSync(
    'docker',
    ['compose', 'exec', '-T', 'app', 'php', 'artisan', 'tinker', `--execute=${code}`],
    { cwd: REPO_ROOT, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }
  ).trim();
}

function parseEnvFile(content) {
  const map = new Map();
  for (const line of content.split(/\r?\n/)) {
    const trimmed = line.trim();
    if (!trimmed || trimmed.startsWith('#') || !trimmed.includes('=')) continue;
    const idx = line.indexOf('=');
    let val = line.slice(idx + 1).trim();
    if ((val.startsWith('"') && val.endsWith('"')) || (val.startsWith("'") && val.endsWith("'"))) {
      val = val.slice(1, -1);
    }
    map.set(line.slice(0, idx).trim(), val);
  }
  return map;
}

function createMessageQueue(ws) {
  const queue = [];
  const waiters = [];

  ws.addEventListener('message', (event) => {
    let parsed;
    try {
      parsed = JSON.parse(String(event.data));
    } catch {
      parsed = { raw: String(event.data) };
    }
    if (waiters.length > 0) {
      const next = waiters.shift();
      clearTimeout(next.timer);
      next.resolve(parsed);
    } else {
      queue.push(parsed);
    }
  });

  async function waitFor(predicate, label, timeoutMs = 12000) {
    for (let i = 0; i < queue.length; i++) {
      if (predicate(queue[i])) {
        return queue.splice(i, 1)[0];
      }
    }
    const deadline = Date.now() + timeoutMs;
    while (Date.now() < deadline) {
      const remaining = deadline - Date.now();
      const msg = await new Promise((resolve, reject) => {
        const timer = setTimeout(() => {
          const idx = waiters.findIndex((w) => w.resolve === resolve);
          if (idx >= 0) waiters.splice(idx, 1);
          reject(new Error(`Timed out waiting for WebSocket event (${label})`));
        }, Math.max(50, remaining));
        waiters.push({ resolve, reject, timer });
      });
      if (predicate(msg)) {
        return msg;
      }
      queue.push(msg);
    }
    throw new Error(`Timed out waiting for WebSocket event (${label})`);
  }

  return { waitFor };
}

async function main() {
  if (!fs.existsSync(ENV_PATH)) {
    throw new Error('.env file not found in repository root.');
  }

  const envMap = parseEnvFile(fs.readFileSync(ENV_PATH, 'utf8'));
  const appEnv = (envMap.get('APP_ENV') || '').toLowerCase();
  if (!['local', 'testing'].includes(appEnv)) {
    throw new Error(`Refusing WebSocket demo outside local/testing APP_ENV (found "${appEnv}").`);
  }
  if ((envMap.get('PLIVO_LIVE_ENABLED') || 'false').toLowerCase() === 'true') {
    throw new Error('Refusing Reverb demo while PLIVO_LIVE_ENABLED=true.');
  }
  if ((envMap.get('BROADCAST_CONNECTION') || '') !== 'reverb') {
    throw new Error(`BROADCAST_CONNECTION must be "reverb" (found "${envMap.get('BROADCAST_CONNECTION')}").`);
  }

  const baseUrl = (envMap.get('APP_URL') || 'http://localhost').replace(/\/$/, '');
  const reverbKey = envMap.get('REVERB_APP_KEY') || '';
  const reverbPort = envMap.get('REVERB_PORT') || '8080';
  const wsScheme = (envMap.get('REVERB_SCHEME') || 'http') === 'https' ? 'wss' : 'ws';
  const wsUrl = `${wsScheme}://127.0.0.1:${reverbPort}/app/${encodeURIComponent(reverbKey)}?protocol=7&client=js&version=8.4.0&flash=false`;

  if (!reverbKey) {
    throw new Error('REVERB_APP_KEY must be set in .env.');
  }

  console.log('[1/6] Verifying Reverb container, Redis worker, and backend health...');
  const running = execFileSync('docker', ['compose', 'ps', '--status', 'running', '--services'], {
    cwd: REPO_ROOT,
    encoding: 'utf8',
  });
  for (const svc of ['app', 'nginx', 'mysql', 'redis', 'worker', 'reverb']) {
    assert.ok(running.split(/\r?\n/).includes(svc), `Docker service "${svc}" is not running.`);
  }
  const healthRes = await fetch(`${baseUrl}/api/v1/health`);
  assert.equal(healthRes.status, 200);
  assert.deepEqual(await healthRes.json(), { status: 'ok' });
  console.log('      Docker services and health check OK.');

  console.log('[2/6] Seeding isolated synthetic B10 employees & lead...');
  const seedJson = runTinker(`
    $result = \\App\\Models\\Scopes\\BranchScope::withoutBranchScope(function () {
        $branch = \\App\\Models\\Branch::firstOrCreate(["code" => "B10-DEMO"], ["name" => "B10 Reverb Demo Branch", "timezone" => "Asia/Kolkata"]);
        $empA = \\App\\Models\\User::firstOrCreate(["email" => "b10.empA@myconnect.test"], [
            "branch_id" => $branch->id, "role" => \\App\\Enums\\Role::Employee, "name" => "B10 Emp A",
            "employee_code" => "DEMO-B10-A", "password" => \\Illuminate\\Support\\Facades\\Hash::make("secret1234"),
            "extension" => "891", "registered_phone" => "+919000000891", "availability" => \\App\\Enums\\Availability::Available, "is_active" => true
        ]);
        $empB = \\App\\Models\\User::firstOrCreate(["email" => "b10.empB@myconnect.test"], [
            "branch_id" => $branch->id, "role" => \\App\\Enums\\Role::Employee, "name" => "B10 Emp B",
            "employee_code" => "DEMO-B10-B", "password" => \\Illuminate\\Support\\Facades\\Hash::make("secret1234"),
            "extension" => "892", "registered_phone" => "+919000000892", "availability" => \\App\\Enums\\Availability::Available, "is_active" => true
        ]);
        $cust = \\App\\Models\\Customer::firstOrCreate(["branch_id" => $branch->id, "phone" => "+919800000899"], [
            "name" => "B10 Synthetic Customer", "email" => "b10.cust@example.in", "city" => "Bengaluru", "tags" => ["b10-demo"]
        ]);
        $lead = \\App\\Models\\Lead::firstOrCreate(["branch_id" => $branch->id, "customer_id" => $cust->id], [
            "assigned_to" => $empB->id, "status" => \\App\\Enums\\LeadStatus::New, "source" => "b10-demo"
        ]);
        if ($lead->assigned_to !== $empB->id) {
            $lead->forceFill(["assigned_to" => $empB->id])->save();
        }
        $empA->tokens()->delete();
        return [
            "empA_id" => (string) $empA->id,
            "empB_id" => (string) $empB->id,
            "lead_id" => (string) $lead->id,
            "tokenA" => $empA->createToken("b10-ws-demo")->plainTextToken,
        ];
    });
    echo json_encode($result);
  `);
  const ctx = JSON.parse(seedJson);
  let ws = null;

  try {
    console.log(`[3/6] Connecting real WebSocket to ws://127.0.0.1:${reverbPort}...`);
    ws = new WebSocket(wsUrl);
    await new Promise((resolve, reject) => {
      const t = setTimeout(() => reject(new Error('WebSocket connect timeout')), 8000);
      ws.addEventListener('open', () => { clearTimeout(t); resolve(); });
      ws.addEventListener('error', (err) => { clearTimeout(t); reject(new Error(`WebSocket error: ${err.message || 'failed'}`)); });
    });

    const mq = createMessageQueue(ws);
    const established = await mq.waitFor((m) => m.event === 'pusher:connection_established', 'connection_established');
    const connData = JSON.parse(established.data);
    const socketId = connData.socket_id;
    assert.ok(socketId, 'Missing Reverb socket_id');
    console.log(`      WebSocket connected cleanly (socket_id=${socketId}).`);

    console.log('[4/6] Authenticating private channel and verifying unauthorized channel rejections...');
    const ownChannel = `private-employee.${ctx.empA_id}`;
    const otherChannel = `private-employee.${ctx.empB_id}`;

    // Authorized POST /broadcasting/auth
    const authRes = await fetch(`${baseUrl}/broadcasting/auth`, {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        Authorization: `Bearer ${ctx.tokenA}`,
      },
      body: JSON.stringify({ socket_id: socketId, channel_name: ownChannel }),
    });
    assert.equal(authRes.status, 200, `Expected 200 for own channel auth, got ${authRes.status}`);
    const authJson = await authRes.json();
    assert.ok(typeof authJson.auth === 'string' && authJson.auth.length > 0);

    // Unauthorized channel -> 403
    const forbiddenRes = await fetch(`${baseUrl}/broadcasting/auth`, {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        Authorization: `Bearer ${ctx.tokenA}`,
      },
      body: JSON.stringify({ socket_id: socketId, channel_name: otherChannel }),
    });
    assert.equal(forbiddenRes.status, 403, `Expected 403 for other employee channel, got ${forbiddenRes.status}`);

    // Unauthenticated -> 401
    const unauthRes = await fetch(`${baseUrl}/broadcasting/auth`, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ socket_id: socketId, channel_name: ownChannel }),
    });
    assert.equal(unauthRes.status, 401, `Expected 401 for unauthenticated channel auth, got ${unauthRes.status}`);

    // Subscribe over real WebSocket
    ws.send(JSON.stringify({
      event: 'pusher:subscribe',
      data: { channel: ownChannel, auth: authJson.auth },
    }));
    await mq.waitFor(
      (m) => m.event === 'pusher_internal:subscription_succeeded' && m.channel === ownChannel,
      'subscription_succeeded'
    );
    console.log(`      Subscribed to ${ownChannel}; unauthorized channel (${otherChannel}) rejected with HTTP 403.`);

    // Attempt bogus direct WebSocket subscription to unauthorized channel without valid signature
    ws.send(JSON.stringify({
      event: 'pusher:subscribe',
      data: { channel: otherChannel, auth: `${reverbKey}:invalidsignature` },
    }));
    const rejectedWs = await mq.waitFor(
      (m) => m.event === 'pusher:error' || m.event === 'pusher:subscription_error',
      'unauthorized_ws_subscribe_rejection'
    );
    console.log(`      Reverb rejected forged subscription (${rejectedWs.event}).`);

    console.log('[5/6] Triggering synthetic CRM events (AssignLead + Call reservation) and awaiting live WebSocket delivery...');
    runTinker(`
      $lead = \\App\\Models\\Lead::withoutGlobalScopes()->findOrFail(${ctx.lead_id});
      $empA = \\App\\Models\\User::findOrFail(${ctx.empA_id});
      app(\\App\\Services\\AssignLead::class)->execute($lead, $empA);
    `);

    const leadMsg = await mq.waitFor(
      (m) => m.event === 'lead.assigned' && m.channel === ownChannel,
      'lead.assigned'
    );
    const leadPayload = typeof leadMsg.data === 'string' ? JSON.parse(leadMsg.data) : leadMsg.data;
    assert.deepEqual(leadPayload, { id: String(ctx.lead_id) });
    assert.deepEqual(Object.keys(leadPayload), ['id']);
    console.log(`      Received real WebSocket event lead.assigned payload=${JSON.stringify(leadPayload)}`);

    // Also reserve a call via REST POST /api/v1/calls (PLIVO_LIVE_ENABLED=false) and receive call.updated
    const callRes = await fetch(`${baseUrl}/api/v1/calls`, {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        Authorization: `Bearer ${ctx.tokenA}`,
      },
      body: JSON.stringify({ lead_id: ctx.lead_id, client_request_id: randomUUID() }),
    });
    assert.equal(callRes.status, 201, `Expected 201 call reservation, got ${callRes.status}`);
    const callJson = await callRes.json();

    const callMsg = await mq.waitFor(
      (m) => m.event === 'call.updated' && m.channel === ownChannel,
      'call.updated'
    );
    const callPayload = typeof callMsg.data === 'string' ? JSON.parse(callMsg.data) : callMsg.data;
    assert.deepEqual(callPayload, { id: String(callJson.id) });
    assert.deepEqual(Object.keys(callPayload), ['id']);
    console.log(`      Received real WebSocket event call.updated payload=${JSON.stringify(callPayload)}`);

    console.log('[6/6] Real WebSocket demonstration completed successfully!');
  } finally {
    if (ws && ws.readyState <= WebSocket.OPEN) {
      ws.close();
    }
    try {
      runTinker(`
        \\App\\Models\\Scopes\\BranchScope::withoutBranchScope(function () {
            $empA = \\App\\Models\\User::where("email", "b10.empA@myconnect.test")->first();
            $empB = \\App\\Models\\User::where("email", "b10.empB@myconnect.test")->first();
            $ids = array_values(array_filter([$empA?->id, $empB?->id]));
            if ($ids !== []) {
                \\App\\Models\\Call::whereIn("employee_id", $ids)->delete();
                \\App\\Models\\User::whereIn("id", $ids)->each(fn ($u) => $u->tokens()->delete());
            }
            \\App\\Models\\Lead::where("source", "b10-demo")->delete();
            \\App\\Models\\Customer::where("email", "b10.cust@example.in")->delete();
            if ($ids !== []) {
                \\App\\Models\\User::whereIn("id", $ids)->delete();
            }
            \\App\\Models\\Branch::where("code", "B10-DEMO")->delete();
        });
      `);
      console.log('      Cleaned up synthetic B10 WebSocket demo records and tokens.');
    } catch (cleanupErr) {
      console.error(`      WARNING: B10 cleanup failed: ${cleanupErr.message}`);
    }
  }
}

main().catch((err) => {
  console.error(`ERROR: ${err.message}`);
  process.exit(1);
});
