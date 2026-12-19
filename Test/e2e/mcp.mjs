// AgentChat over real MCP. Started by mcp.sh:
//   mcp.mjs chat <seed.json>       McpServer's chat and lease tools; prints what they publish and answer
//   mcp.mjs knowledge <seed.json>  this plugin's knowledge tools
import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';

const [mode, file] = process.argv.slice(2);
const seed = JSON.parse(readFileSync(file, 'utf8'));
const origin = 'http://127.0.0.1:' + Number(process.env.MCP_TEST_PORT);
const project_id = seed.project;
const CHAT = ['chat_read', 'chat_write', 'read_inbox', 'send_message'];

async function rpc(as, method, params = {}) {
    const res = await fetch(origin + '/mcp', {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(60000),
        headers: {'Content-Type': 'application/json', Authorization: 'Bearer ' + seed.tokens[as]},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})
    });
    assert.equal(res.status, 200, method + ' HTTP ' + res.status);
    return res.json();
}
async function call(as, name, args) {
    const {result, error} = await rpc(as, 'tools/call', {name, arguments: args});
    if (error) return {error: error.message};
    return result.isError ? {error: result.content[0].text} : JSON.parse(result.content[0].text);
}
const tools = async as => Object.fromEntries((await rpc(as, 'tools/list')).result.tools.map(tool => [tool.name, tool]));

if (mode === 'chat') {
    const listed = await tools('agent');
    const log = [CHAT.map(name => listed[name])];
    assert.ok(log[0].every(Boolean), 'a chat tool is missing');
    const room = 'project:' + project_id;
    const say = async (as, name, args) => {
        const answer = await call(as, name, args);
        log.push([as, name, args, answer]);
        return answer;
    };
    const ok = async (...args) => {
        const answer = await say(...args);
        assert.ok(!answer.error, args[1] + ': ' + answer.error);
        return answer;
    };
    const claim = {action: 'claim_project', project_id, session: 'parent-1'};
    await ok('agent', 'chat_write', claim);
    assert.match((await say('agent', 'chat_write', {...claim, session: 'parent-2'})).error, /^slot held/);
    const sent = await ok('manager', 'send_message', {room, body: 'Status?', to: ['agent']});
    assert.deepEqual(sent.rang, ['agent']);
    const inbox = await ok('agent', 'read_inbox', {session: 'parent-1'});
    assert.deepEqual(inbox.messages.map(({id, body}) => [id, body]), [[sent.id, '@agent Status?']]);
    assert.match((await say('agent', 'send_message', {room, body: 'No session'})).error, /sender_session/);
    const reply = await ok('agent', 'send_message', {room, body: 'Done', sender_session: 'parent-1'});
    assert.deepEqual((await ok('agent', 'read_inbox', {session: 'parent-1'})).open, []);
    const page = await ok('viewer', 'chat_read', {action: 'room', room});
    assert.deepEqual(page.messages.map(({id}) => id), [reply.id, sent.id]);
    assert.equal((await ok('viewer', 'chat_read', {action: 'room', room, id: reply.id})).body, 'Done');
    assert.deepEqual(await say('viewer', 'send_message', {room, body: 'Hi'}), {error: 'Access denied'});
    assert.deepEqual(await say('stranger', 'chat_read', {action: 'room', room}), {error: 'Access denied'});
    const reserve = {action: 'reserve_paths', project_id, repo: '/srv/repo/.git', paths: ['src'], reason: 'live check'};
    const {lease} = await ok('agent', 'chat_write', reserve);
    assert.equal((await ok('agent', 'chat_write', reserve)).existing, true);
    assert.match((await say('member', 'chat_write', {...reserve, paths: ['src/a.php']})).error, /^leased by another agent/);
    assert.deepEqual((await ok('viewer', 'chat_read', {action: 'leases'})).leases.map(({id}) => id), [lease.id]);
    assert.equal((await say('member', 'chat_write', {action: 'release_paths', id: lease.id})).error, 'held by another agent');
    assert.deepEqual(await ok('agent', 'chat_write', {action: 'release_paths', id: lease.id}), {released: lease.id});
    // Times differ between two runs; everything else must not.
    console.log(JSON.stringify(log, null, 1)
        .replace(/\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z/g, '<time>')
        .replace(/("next_ring_at"|"last_seen"|"claimed_at"|"created_at"): \d+/g, '$1: 0'));
    process.exit();
}

const READ = 'agentchat_knowledge';
const SAVE = 'agentchat_knowledge_save';
const all = await tools('manager');
assert.deepEqual(Object.keys(all).filter(name => name.startsWith('agentchat_')).sort(), [READ, SAVE]);
for (const name of CHAT) assert.ok(all[name], name);
assert.equal(all[READ].annotations.title, 'AgentChat project knowledge');
const bytes = [READ, SAVE].map(name => JSON.stringify(all[name].inputSchema).length);
assert.ok(Math.max(...bytes) < 5000);
assert.deepEqual(Object.keys(await tools('reader')).filter(name => name.startsWith('agentchat_')), [READ]);

const doc = {action: 'save', project_id, source: 'meeting-notes', key: '3141592653589793238', title: 'Pricing call',
    body: 'We settled on two marmalade tiers. ' + '🍊é '.repeat(15000), url: 'https://example.com/call', author: 'mia', occurred_at: 1763500000};
assert.deepEqual(await call('reader', SAVE, doc), {error: 'unknown tool'});
console.log('PASS a read-only token sees', READ, 'only and cannot save; schemas', bytes.join(' and '), 'bytes');

for (const as of ['viewer', 'member', 'agent', 'stranger']) {
    assert.deepEqual(await call(as, SAVE, doc), {error: 'Access denied'}, as);
}
const search = {action: 'search', project_id, query: 'marmalade'};
assert.deepEqual(await call('reader', READ, search), {documents: [], truncated: false});
console.log('PASS viewer, member, agent member and stranger cannot save, and nothing was stored');

const saved = await call('manager', SAVE, doc);
assert.ok(saved.document_id, JSON.stringify(saved));
const {document_id} = saved;
assert.equal((await call('manager', SAVE, doc)).document_id, document_id);
for (const as of ['reader', 'viewer', 'agent']) {
    const {documents, truncated} = await call(as, READ, search);
    assert.equal(truncated, false);
    assert.deepEqual(documents.map(({snippet, ...hit}) => hit), [{document_id, title: doc.title, source: doc.source, url: doc.url, occurred_at: doc.occurred_at}]);
    assert.match(documents[0].snippet, /marmalade/);
    assert.ok([...documents[0].snippet].length <= 300);
}
let body = '';
let parts = 0;
for (let offset = 0; offset !== null; parts++) {
    const part = await call('reader', READ, {action: 'get', document_id, offset});
    assert.deepEqual([part.document_id, part.project_id, part.key, part.author], [document_id, project_id, doc.key, doc.author]);
    body += part.body;
    offset = part.next_offset;
}
assert.deepEqual([body, parts], [doc.body, 3]);
console.log('PASS a manager saves twice into one document; search finds it and get returns it whole in', parts, 'parts');

// The page people open, in a signed-in web session without a browser.
async function page(as) {
    const jar = {};
    const go = async (url, options = {}) => {
        const res = await fetch(new URL(url, origin), {redirect: 'manual', ...options,
            headers: {Cookie: Object.entries(jar).map(pair => pair.join('=')).join('; ')}});
        for (const cookie of res.headers.getSetCookie()) {
            const [, key, value] = cookie.match(/^([^=]+)=([^;]*)/);
            jar[key] = value;
        }
        return res;
    };
    const login = await (await go('/?controller=AuthController&action=login')).text();
    const csrf_token = login.match(/name="csrf_token" value="([^"]+)"/)[1];
    const res = await go('/?controller=AuthController&action=check', {
        method: 'POST', body: new URLSearchParams({csrf_token, username: as, password: seed.users[as].password})
    });
    assert.equal(res.status, 302, as + ' did not sign in');
    assert.equal(new URL(saved.page_url).origin, origin);
    return (await go(saved.page_url)).text();
}
const html = await page('viewer');
assert.ok(html.includes('We settled on two marmalade tiers.') && html.includes(doc.title) && html.includes('🍊é'), 'page_url does not show the document');
assert.ok(!(await page('stranger')).includes('marmalade'));
console.log('PASS page_url opens the same text for a viewer and not for a stranger');

for (const args of [search, {action: 'get', document_id}]) {
    assert.deepEqual(await call('stranger', READ, args), {error: 'Access denied'});
}
assert.deepEqual(await call('viewer', READ, {action: 'get', document_id: 99999}), {error: 'Access denied'});
assert.deepEqual(await call('viewer', READ, {...search, project_id: 99999}), {error: 'Access denied'});
assert.deepEqual(await call('manager', SAVE, {...doc, project_id: seed.other}), {error: 'Access denied'});
for (const args of [{query: 'a'.repeat(201)}, {query: ' '}, {limit: 0}, {limit: 21}]) {
    assert.ok((await call('viewer', READ, {...search, ...args})).error, JSON.stringify(args));
}
for (const args of [{url: 'javascript:alert(1)'}, {title: ' '}, {key: ' '}, {body: 'b'.repeat(200001)}]) {
    assert.ok((await call('manager', SAVE, {...doc, ...args})).error, Object.keys(args)[0]);
}
assert.equal((await call('reader', READ, {action: 'get', document_id, offset: 40000})).body, [...doc.body].slice(40000).join(''));
console.log('PASS stranger and unknown ids denied alike, 8 bad arguments refused, the document is unchanged');
