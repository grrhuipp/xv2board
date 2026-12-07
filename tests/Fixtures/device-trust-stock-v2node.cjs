// Isolated adapter test only. This intentionally presents a *legacy* panel to a stock
// binary. No installed service or existing panel is involved and no URLs are accepted.
'use strict';
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const net = require('node:net');
const http = require('node:http');
const crypto = require('node:crypto');
const {spawn} = require('node:child_process');
const {once} = require('node:events');
const assert = require('node:assert/strict');

const sha256 = 'd519d34ac7b2643b764bbc806a8851ec35d7c6de487430ce5197796f06acb3a2';
const local = '127.0.0.1';
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));

async function listen(server) {
  server.listen(0, local);
  await once(server, 'listening');
  return server.address().port;
}

async function roundTrip(port, destinationPort, credential, size) {
  const socket = net.createConnection(port, local);
  socket.setTimeout(4000, () => socket.destroy(new Error('VLESS echo timed out')));
  const expected = crypto.randomBytes(size);
  const target = Buffer.from([1, 127, 0, 0, 1]);
  const number = Buffer.alloc(2);
  number.writeUInt16BE(destinationPort);
  try {
    await once(socket, 'connect');
    socket.write(Buffer.concat([Buffer.from([0]), Buffer.from(credential.uuid.replace(/-/g, ''), 'hex'),
      Buffer.from([0, 1]), number, target, expected]));
    let reply = Buffer.alloc(0);
    for await (const chunk of socket) {
      reply = Buffer.concat([reply, chunk]);
      if (reply.length >= size + 2) break;
    }
    assert.deepEqual(reply.subarray(0, 2), Buffer.from([0, 0]));
    assert.equal(reply.length, expected.length + 2);
    assert.ok(crypto.timingSafeEqual(reply.subarray(2), expected));
  } finally {
    socket.destroy();
  }
}

async function main() {
  const snapshot = JSON.parse(fs.readFileSync(0, 'utf8'));
  assert.equal(snapshot.credentials.length, 2);
  assert.equal(new Set(snapshot.credentials.map(c => c.account_id)).size, 1);
  assert.equal(new Set(snapshot.credentials.map(c => c.credential_id)).size, 2);
  const binary = path.resolve(process.argv[2]);
  assert.equal(crypto.createHash('sha256').update(fs.readFileSync(binary)).digest('hex'), sha256, 'Unexpected stock V2Node artifact');

  const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'xv2b-pilot-'));
  const auth = crypto.randomBytes(24).toString('hex');
  const echo = net.createServer(s => { s.on('error', () => {}); s.pipe(s); });
  const calls = new Set(), totals = new Map();
  // Keep distinct runtime UIDs; forwarding these numeric IDs to unmodified XV2B billing is incorrect.
  const users = snapshot.credentials.map(c => ({
    id: Number(c.credential_id), uuid: c.uuid, speed_limit: c.account_speed_limit, device_limit: c.account_device_limit,
  }));
  let panel, child, exited = false;
  const errors = [];
  try {
    const dest = await listen(echo);
    const reservation = net.createServer();
    const port = await listen(reservation);
    await new Promise(resolve => reservation.close(resolve));
    const config = {protocol:'vless', listen_ip:local, server_port:port, tls:0, network:'tcp', network_settings:{}, flow:'',
      base_config:{pull_interval:1,push_interval:1,device_online_min_traffic:0,node_report_min_traffic:0},
      routes:[{id:1,match:[],action:'default_out',action_value:JSON.stringify({
        protocol:'freedom',tag:'owned-test-echo',settings:{finalRules:[{action:'allow',network:'tcp',ip:['127.0.0.1/32'],port:String(dest)}]},
      })}]};
    panel = http.createServer(async (req, res) => {
      try {
        const u = new URL(req.url, 'http://127.0.0.1');
        assert.equal(u.searchParams.get('token'), auth);
        assert.equal(u.searchParams.get('node_id'), '1');
        calls.add(u.pathname);
        const body = [];
        for await (const chunk of req) body.push(chunk);
        let reply;
        switch (u.pathname) {
          case '/api/v2/server/config': reply = config; break;
          case '/api/v1/server/UniProxy/user': reply = {users}; break;
          case '/api/v1/server/UniProxy/alivelist': reply = {alive:{}}; break;
          case '/api/v1/server/UniProxy/alive': reply = {data:true}; break;
          case '/api/v1/server/UniProxy/push':
            for (const [uid, counts] of Object.entries(JSON.parse(Buffer.concat(body).toString()))) {
              assert.ok(users.some(u => String(u.id) === uid));
              const prev = totals.get(uid) || [0,0];
              totals.set(uid, [prev[0]+counts[0], prev[1]+counts[1]]);
            }
            reply = {data:true};
            break;
          default: throw new Error('Unexpected panel path: ' + u.pathname);
        }
        res.setHeader('Content-Type', 'application/json');
        res.end(JSON.stringify(reply));
      } catch (err) {
        errors.push(err.message.replaceAll(auth, '[redacted]'));
        res.writeHead(400); res.end();
      }
    });
    const apiPort = await listen(panel);
    fs.writeFileSync(path.join(temp, 'config.json'), JSON.stringify({Log:{Level:'none',Access:'none',Output:'none'},
      Nodes:[{ApiHost:'http://127.0.0.1:' + apiPort,NodeID:1,ApiKey:auth,Timeout:4}]}));
    child = spawn(binary, ['server','--config',path.join(temp,'config.json'),'--watch=false'],
      {cwd:temp,stdio:'ignore',windowsHide:true});
    child.once('exit', () => { exited = true; });
    const startedAt = Date.now();
    let listening = false;
    while (!exited && Date.now()-startedAt < 12000) {
      try {
        const connected = net.createConnection(port, local);
        await once(connected, 'connect');
        connected.destroy(); listening = true; break;
      } catch { await delay(90); }
    }
    assert.ok(listening && !exited, 'V2Node did not start its loopback listener');
    const sizes = [8192, 12288];
    for (let i = 0; i < users.length; i++) await roundTrip(port, dest, snapshot.credentials[i], sizes[i]);
    const deadline = Date.now() + 10000;
    while (Date.now() < deadline && users.some((u, i) => (totals.get(String(u.id)) || [0])[0] < sizes[i])) await delay(100);
    assert.deepEqual(errors, []);
    const perCredential = users.map((u, i) => {
      const pair = totals.get(String(u.id));
      assert.deepEqual(pair, [sizes[i], sizes[i]]);
      return [String(u.id), ...pair];
    });
    console.log(JSON.stringify({version:'0.4.6',protocol:'vless-tcp',perCredential,parentAccount:snapshot.credentials[0].account_id,
      rawBytesEachDirection:sizes.reduce((a,b)=>a+b,0),legacyPanelPaths:[...calls].sort(),nativeDeviceEndpoints:false}));
  } finally {
    if (child && !exited) {
      const stop = once(child, 'exit');
      child.kill();
      await stop;
    }
    if (panel) {
      panel.closeAllConnections();
      await new Promise(resolve => panel.close(resolve));
    }
    await new Promise(resolve => echo.close(resolve));
    for (const filename of ['config.json', 'none']) fs.rmSync(path.join(temp, filename), {force:true});
    fs.rmdirSync(temp);
  }
}
main().catch(e => { console.error(e.message); process.exitCode=1; });
