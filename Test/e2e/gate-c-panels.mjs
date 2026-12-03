// Gate C panel shots on the McpServer staging copy (Kanboard #7472). Run it after `staging-gate.sh --gate C`, while
// staging is still up: it signs in as the scrub's staging-only administrator, seeds one throwaway project with the
// gate's wake agents, and shoots the room panels as that admin and as a non-admin project manager.
//
//   PLAYWRIGHT=~/.claude/render-harness/node_modules/playwright \
//   STAGING_ADMIN=<McpServer>/Test/.staging-admin SCENARIO_CREDS=<gate log>/wakes/creds.json OUT=<dir> \
//   node Test/e2e/gate-c-panels.mjs
//
// Shots: presence (admin and non-admin), Make orchestrator done, tasks, leases, team, skills autocomplete; desktop
// 1280×800 light and dark, presence also on a 375×812 phone. PNGs become WebP with ImageMagick's convert.
import { createRequire } from 'node:module';
import { readFileSync, mkdirSync, unlinkSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { join } from 'node:path';

const BASE = process.env.KB_URL || 'http://127.0.0.1:8197';
if (!['localhost', '127.0.0.1'].includes(new URL(BASE).hostname)) {
  console.error(`refusing: KB_URL must be local, not ${BASE}`);
  process.exit(2);
}
const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright');
const admin = JSON.parse(readFileSync(process.env.STAGING_ADMIN, 'utf8'));
const creds = JSON.parse(readFileSync(process.env.SCENARIO_CREDS, 'utf8')).users;
const OUT = process.env.OUT;
mkdirSync(OUT, { recursive: true });

const basic = (user, secret) => 'Basic ' + Buffer.from(`${user}:${secret}`).toString('base64');

async function rpc(method, params) {
  const response = await fetch(`${BASE}/jsonrpc.php`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: basic(admin.username, admin.password) },
    body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params }),
  });
  const body = await response.json();
  if (body.error || body.result === false) throw new Error(`${method}: ${JSON.stringify(body.error ?? body.result)}`);
  return body.result;
}

async function tool(role, name, args) {
  const { username, token } = creds[role];
  const response = await fetch(`${BASE}/mcp`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: basic(username, token) },
    body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name, arguments: args } }),
  });
  const body = await response.json();
  const text = body.result?.content?.[0]?.text ?? 'null';
  // A refused call (the second session's claim) answers in plain text.
  if (body.result?.isError) return text;
  return body.result?.structuredContent ?? JSON.parse(text);
}

// Seed: a project, a non-admin manager, the three wake agents as members.
const suffix = randomBytes(3).toString('hex');
const manager = { username: `gate-c-manager-${suffix}`, password: randomBytes(18).toString('hex') };
const managerId = await rpc('createUser', { ...manager, name: 'Gate C manager', role: 'app-user' });
const project = await rpc('createProject', { name: `Gate C panels ${suffix}` });
await rpc('addProjectUser', { project_id: project, user_id: managerId, role: 'project-manager' });
for (const role of ['a', 'b', 'c']) {
  await rpc('addProjectUser', { project_id: project, user_id: creds[role].id, role: 'project-member' });
}
const room = `project:${project}`;
await tool('a', 'chat_write', { action: 'claim_project', project_id: project, session: 'claude-a-parent' });
await tool('b', 'chat_write', { action: 'claim_project', project_id: project, session: 'claude-b-parent' });
// Refused (the slot is held), but it records b's second session, which the panel offers to switch to.
await tool('b', 'chat_write', { action: 'claim_project', project_id: project, session: 'claude-b-second' });
await tool('c', 'chat_write', { action: 'claim_project', project_id: project, session: 'codex-c-parent' });
const lease = await tool('b', 'chat_write', { action: 'reserve_paths', project_id: project, repo: '/srv/kanboard-plugins/.git', paths: ['AgentChat/doorbell/lib/Doorbell.php'], ttl_s: 600, reason: 'doorbell fix' });
if (typeof lease === 'string') throw new Error(`reserve_paths: ${lease}`);
await tool('a', 'send_message', { room, to: [creds.b.username], body: 'Please review the doorbell change before the switch.', sender_session: 'claude-a-parent' });
const skills = await fetch(`${BASE}/agentchat/skills`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', Authorization: basic(creds.b.username, creds.b.token) },
  body: JSON.stringify({ skills: ['kanboard:e2e', 'kanboard:plan', 'kanboard:release', 'kanboard:teammate'] }),
});
if (!skills.ok) throw new Error(`skills report: HTTP ${skills.status}`);

const shots = [];
const errors = [];
const browser = await chromium.launch();

async function session(user, viewport, colorScheme) {
  const context = await browser.newContext({ viewport, colorScheme });
  const page = await context.newPage();
  page.on('console', message => { if (message.type() === 'error' && /AgentChat/.test(message.location().url)) errors.push(message.text()); });
  await page.goto(`${BASE}/?controller=AuthController&action=login`);
  await page.fill('input[name="username"]', user.username);
  await page.fill('input[name="password"]', user.password);
  await Promise.all([page.waitForNavigation(), page.click('button[type="submit"], input[type="submit"]')]);
  await page.goto(`${BASE}/project/${project}/chat`);
  await page.click('[data-panel-toggle]');
  return { context, page };
}

async function tab(page, name) {
  await page.click(`#agentchat-tab-${name}`);
  await page.waitForSelector(`#agentchat-panel-${name}:not([hidden]) > *`);
  await page.waitForTimeout(150);
}

async function shoot(page, name, line) {
  const png = join(OUT, `${name}.png`);
  const webp = join(OUT, `${name}.webp`);
  await page.screenshot({ path: png });
  const done = spawnSync('convert', [png, '-strip', '-quality', '80', webp]);
  if (done.status !== 0) throw new Error(`convert ${name}: ${done.stderr}`);
  unlinkSync(png);
  shots.push({ file: webp, line });
}

const desktop = { width: 1280, height: 800 };
const phone = { width: 375, height: 812 };
for (const scheme of ['light', 'dark']) {
  const { context, page } = await session(admin, desktop, scheme);
  await tab(page, 'presence');
  await shoot(page, `presence-admin-${scheme}`, `Presence as admin (${scheme}): active sessions with Switch, Make primary and Make orchestrator; parent slots.`);
  if (scheme === 'light') {
    const form = page.locator('form[data-session-action]:has(input[name="session"][value="claude-b-second"])');
    await form.getByRole('button', { name: 'Make orchestrator' }).click();
    await page.waitForFunction(() => document.querySelector('#agentchat-panel-presence')?.textContent.includes('Orchestrator'));
    await page.waitForTimeout(300);
    await shoot(page, 'presence-admin-orchestrator', `Presence after the admin made ${creds.b.username}'s second session the orchestrator.`);
  }
  for (const [name, line] of [
    ['tasks', 'Tasks: the open ask from one agent to another.'],
    ['leases', 'Leases: the path the agent reserved, with its repo and expiry.'],
    ['team', 'Team: the project\'s agents and people.'],
  ]) {
    await tab(page, name);
    await shoot(page, `${name}-${scheme}`, `${line} (${scheme})`);
  }
  if (scheme === 'light') {
    await page.click('[data-action="close"]');
    await page.fill('#cp-message', '');
    await page.type('#cp-message', `@${creds.b.username} /kan`);
    await page.waitForSelector('#agentchat-skills:not([hidden])');
    await shoot(page, 'skills-autocomplete', `Skills autocomplete: "@${creds.b.username} /kan" offers the skills the agent reported.`);
  }
  await context.close();
}
for (const scheme of ['light', 'dark']) {
  const { context, page } = await session(admin, phone, scheme);
  await tab(page, 'presence');
  await shoot(page, `presence-admin-phone-${scheme}`, `Presence as admin on a phone (${scheme}).`);
  await context.close();
}
{
  const { context, page } = await session(manager, desktop, 'light');
  await tab(page, 'presence');
  const orchestrate = await page.locator('#agentchat-panel-presence').getByRole('button', { name: 'Make orchestrator' }).count();
  if (orchestrate !== 0) errors.push(`non-admin sees ${orchestrate} Make orchestrator buttons`);
  await shoot(page, 'presence-non-admin', 'Presence as a non-admin project manager: Switch and Make primary, no Make orchestrator.');
  await context.close();
}
await browser.close();

for (const shot of shots) console.log(`${shot.file}\t${shot.line}`);
if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
