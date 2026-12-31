// Match replays: every multiplayer match is recorded in this browser and can be watched again.
//
// GTA2's own .rep files hold one computer's inputs, so they cannot play back a multiplayer game. A
// match is simulated in full by every game from everyone's inputs (GTA2's lockstep), so a recording
// here is all of those: whatever the network setting, the core reports the inputs each tick used
// (port/platform/replay_web.cpp), and playing the same ticks again gives the same match. It can be
// watched as any of its players, paused, at other speeds, and from any point.
//
// Ghost and Contact sync races are not one shared simulation: each player has a game of their own.
// Their recordings hold this player's inputs and what the others sent (and, with contact, where the
// stand-ins were put at each tick), so they show the race as this player saw it.
//
// The recording (MatchRecorder) starts with the match and costs a few bytes a tick. It is saved in
// this browser (IndexedDB) every SAVE_EVERY_MS and when the match ends; the newest KEEP stay. A
// recording can be downloaded as a .gta2replay file and opened by anyone with this site.
//
// Playing back (ReplayPlayer) runs the ticks itself, as co-op prediction does (web/rollback.js). For
// going back it keeps a snapshot of the game's memory every KEY_EVERY ticks, as the pages that differ
// from the first one; a seek restores the nearest and plays on from there unseen. Checksums of the
// game taken while recording are compared on the way: a different version of the game, or of the
// map, may play out differently, and then it says so.
//
// File: "GTA2REPL", version u8, header length u32 LE, header (JSON), then gzip of: the ticks (below),
// preceded by their length u32 LE, then JSON {sync: [[tick, checksum]...], chat: [[tick, slot, text]...]}.
// Ticks: a flag byte each, then what the flags name, in this order:
//   1  inputs: a byte with the changed slots, then per slot the u32 XOR its last value (varint)
//   2  players still in the match (a bit per slot)
//   4  players leaving with this tick (a bit per slot)
//   8  contact races, where the stand-ins are put: rows of slot, changed fields, changes (zigzag varints)
//   16 ghost races, what the others sent since the last tick: the same, with their fields
//   32 alone: this many ticks (varint) without any of those
//   64 contact races with combat (version 2): what the others did to this game with this tick (shots,
//      explosions, hits, deaths): rows of slot and 13 numbers (zigzag varints)
// The first record is what came before the first tick (8 and 16 only).

import { TICK_MS } from './clock.js?v=a7cd8196ba';

const MAGIC = 'GTA2REPL';
const VERSION = 2; // 1: no combat in contact races
// The gameplay version: 1 more whenever a change makes a match play out differently from the same
// inputs (weapons, cars, peds, police, scripts, random numbers), never for drawing, sound or menus.
// Each recording says which it was made with; the build then keeps the last build of the version
// before in old/<version>/, and its recordings open there (shell.js watchReplay). scripts/check_replays.py
// plays the reference recordings and says when this number has to go up.
export const GAMEPLAY = 1;
const SAVE_EVERY_MS = 15000;
const MIN_TICKS = 150; // shorter matches (5 s) are not kept
const KEEP = 20;       // recordings kept in this browser (opened files do not count)
const KEEP_TESTS = 10; // and map tests
const MAX_SLOTS = 6;
const MAX_PLAYERS = 16;
const MAX_TICKS = 30 * 3600 * 12;
const MAX_BYTES = 256 << 20; // a file that unpacks to more is refused
const PUPPETS = 16;
const PUPPET_FIELDS = 12;
const GHOST_FIELDS = 21;
const SYNC_EVERY = 90;
const SYNC_ROWS = 1024; // dev_hooks.cpp
export const FILE_EXT = '.gta2replay';

const FL_INPUTS = 1;
const FL_PLAYERS = 2;
const FL_LEFT = 4;
const FL_PUPPETS = 8;
const FL_GHOSTS = 16;
const FL_RUN = 32;
const FL_COMBAT = 64;
const COMBAT_FIELDS = 13; // puppet_web.cpp: kEventValues

// ------------------------------------------------------------------ bytes
class ByteWriter {
  constructor() { this.buf = new Uint8Array(1 << 14); this.n = 0; }

  byte(v) {
    if (this.n === this.buf.length) {
      const bigger = new Uint8Array(this.buf.length * 2);
      bigger.set(this.buf);
      this.buf = bigger;
    }
    this.buf[this.n++] = v;
  }

  varint(v) {
    v >>>= 0;
    while (v > 127) { this.byte((v & 127) | 128); v >>>= 7; }
    this.byte(v);
  }

  zigzag(v) { v |= 0; this.varint((v << 1) ^ (v >> 31)); }

  bytes() { return this.buf.slice(0, this.n); }
}

class ByteReader {
  constructor(buf) { this.buf = buf; this.at = 0; }

  get done() { return this.at >= this.buf.length; }

  byte() {
    if (this.at >= this.buf.length) throw new Error('it ends too early');
    return this.buf[this.at++];
  }

  varint() {
    let v = 0;
    for (let shift = 0; shift < 35; shift += 7) {
      const b = this.byte();
      v |= (b & 127) << shift;
      if (b < 128) return v >>> 0;
    }
    throw new Error('a number in it is damaged');
  }

  zigzag() { const v = this.varint(); return (v >>> 1) ^ -(v & 1); }
}

/** Rows of whole numbers per slot, as changes from the slot's last row (recording and reading alike). */
class RowCoder {
  constructor(fields) { this.fields = fields; this.last = new Map(); }

  previous(slot) {
    if (!this.last.has(slot)) this.last.set(slot, new Int32Array(this.fields));
    return this.last.get(slot);
  }

  write(out, slot, values) {
    const prev = this.previous(slot);
    let mask = 0;
    for (let i = 0; i < this.fields; i++) if (values[i] !== prev[i]) mask |= 1 << i;
    out.byte(slot);
    out.varint(mask);
    for (let i = 0; i < this.fields; i++) {
      if (!(mask & (1 << i))) continue;
      out.zigzag((values[i] - prev[i]) | 0);
      prev[i] = values[i];
    }
  }

  read(r) {
    const slot = r.byte();
    if (slot >= MAX_PLAYERS) throw new Error('a player in it is damaged');
    const prev = this.previous(slot);
    const mask = r.varint();
    for (let i = 0; i < this.fields; i++) if (mask & (1 << i)) prev[i] = (prev[i] + r.zigzag()) | 0;
    return [slot, ...prev];
  }
}

const gzip = async (bytes) => new Uint8Array(await new Response(new Blob([bytes]).stream().pipeThrough(new CompressionStream('gzip'))).arrayBuffer());

/** Unpacks gzip, refusing more than MAX_BYTES. */
async function gunzipLimited(bytes) {
  const reader = new Blob([bytes]).stream().pipeThrough(new DecompressionStream('gzip')).getReader();
  const parts = [];
  let size = 0;
  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    size += value.length;
    if (size > MAX_BYTES) { reader.cancel(); throw new Error('it is too big'); }
    parts.push(value);
  }
  return concat(parts);
}

function concat(parts) {
  const out = new Uint8Array(parts.reduce((n, p) => n + p.length, 0));
  let at = 0;
  for (const p of parts) { out.set(p, at); at += p.length; }
  return out;
}

/** A quick fingerprint of some bytes (FNV-1a), to notice a map that is not the one recorded. */
export function fingerprint(bytes) {
  let h = 2166136261;
  for (let i = 0; i < bytes.length; i++) h = Math.imul(h ^ bytes[i], 16777619);
  return (h >>> 0).toString(16).padStart(8, '0');
}

/** The game's checksum row for a tick (dev_hooks.cpp), as the sync check compares them, or null. */
function checksum(M, history, tick) {
  const p = (history() >> 2) + (tick % SYNC_ROWS) * 9;
  const v = M.HEAP32.subarray(p, p + 9);
  return v[0] === tick ? [1, 3, 4, 5, 6, 7, 8].map((k) => v[k]).join(':') : null;
}

// ------------------------------------------------------------------ storage
// (the versions in old/ open the same database: its version and its records' shape stay as they are)
const DB_NAME = 'gta2-port-replays';
const STORE = 'replays';

function promisify(request) {
  return new Promise((resolve, reject) => {
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error);
  });
}

let dbPromise = null;
function openDb() {
  if (!dbPromise) {
    const req = indexedDB.open(DB_NAME, 1);
    req.onupgradeneeded = () => req.result.createObjectStore(STORE, { keyPath: 'id' });
    dbPromise = promisify(req);
    dbPromise.catch(() => { dbPromise = null; });
  }
  return dbPromise;
}

async function write(fn) {
  const tx = (await openDb()).transaction(STORE, 'readwrite');
  fn(tx.objectStore(STORE));
  await new Promise((resolve, reject) => {
    tx.oncomplete = resolve;
    tx.onerror = () => reject(tx.error);
    tx.onabort = () => reject(tx.error || new Error('the browser refused to store it'));
  });
}

/** The recordings in this browser, newest first, without their data: {id, header, size, opened}. */
export async function listReplays() {
  try {
    const all = await promisify((await openDb()).transaction(STORE, 'readonly').objectStore(STORE).getAll());
    return all.map(({ file, ...rest }) => ({ ...rest, size: file.size })).sort((a, b) => b.header.startedAt - a.header.startedAt);
  } catch {
    return []; // no IndexedDB here (private window, blocked storage)
  }
}

/** A recording's file (Blob), or null. */
export async function replayFile(id) {
  const r = await promisify((await openDb()).transaction(STORE, 'readonly').objectStore(STORE).get(id));
  return r ? r.file : null;
}

export async function deleteReplay(id) {
  await write((store) => store.delete(id));
}

/** Keeps the newest KEEP of this browser's own recordings. */
async function trim() {
  // (map tests are kept apart, so they never push out matches)
  const own = (await listReplays()).filter((r) => !r.opened);
  for (const r of own.filter((x) => !x.header.test).slice(KEEP)) await deleteReplay(r.id);
  for (const r of own.filter((x) => x.header.test).slice(KEEP_TESTS)) await deleteReplay(r.id);
}

/** Adds a recording from a file (opened by the player): returns its id. */
export async function addReplayFile(file) {
  const { header } = await readReplay(file);
  const own = await replayFile(header.id).catch(() => null);
  if (!own) await write((store) => store.put({ id: header.id, header, file: new Blob([file]), opened: true }));
  return header.id;
}

/** A name for a recording's file. */
export function replayFileName(header) {
  const d = new Date(header.startedAt);
  const two = (n) => String(n).padStart(2, '0');
  const map = String(header.label || header.district).replace(/[^A-Za-z0-9 _-]+/g, '').trim().replace(/\s+/g, '-').slice(0, 40) || 'match';
  return `gta2-${map}-${d.getFullYear()}${two(d.getMonth() + 1)}${two(d.getDate())}-${two(d.getHours())}${two(d.getMinutes())}${FILE_EXT}`;
}

const RECORD_KEY = 'gta2-port-record';
/** Whether matches are recorded in this browser (on unless turned off). */
export function recordingOn() {
  try { return localStorage.getItem(RECORD_KEY) !== '0'; } catch { return true; }
}
export function setRecordingOn(on) {
  try { localStorage.setItem(RECORD_KEY, on ? '1' : '0'); } catch { /* storage unavailable */ }
}

// ------------------------------------------------------------------ files
async function packReplay(header, ticks, extra) {
  const text = new TextEncoder();
  const head = text.encode(JSON.stringify(header));
  const length = new Uint8Array(4);
  new DataView(length.buffer).setUint32(0, ticks.length, true);
  const body = await gzip(concat([length, ticks, text.encode(JSON.stringify(extra))]));
  const intro = new Uint8Array(MAGIC.length + 5);
  intro.set(text.encode(MAGIC));
  intro[MAGIC.length] = header.combat ? VERSION : 1;
  new DataView(intro.buffer).setUint32(MAGIC.length + 1, head.length, true);
  return new Blob([intro, head, body], { type: 'application/octet-stream' });
}

/** A header from a file made by anyone: only what this page uses, of the right kind. */
function cleanHeader(h) {
  const str = (v, max) => (typeof v === 'string' ? v.slice(0, max) : '');
  const num = (v, max) => Math.max(0, Math.min(max, Math.round(Number(v) || 0)));
  if (!h || typeof h !== 'object' || !Array.isArray(h.players)) throw new Error('its description is damaged');
  const players = h.players.slice(0, MAX_PLAYERS).map((p, i) => ({ id: `p${i}`, name: str(p && p.name, 16) || `Player ${i + 1}` }));
  const ghost = h.pacing === 'ghost' || h.pacing === 'solid';
  if (!players.length || (!ghost && players.length > MAX_SLOTS)) throw new Error('its players are damaged');
  const crews = (Array.isArray(h.crews) ? h.crews : []).slice(0, 6).map((c) => ({
    name: str(c && c.name, 16), gang: str(c && c.gang, 32), side: str(c && c.side, 8),
    colour: /^#[0-9a-f]{3,8}$/i.test(c && c.colour) ? c.colour : '#cccccc',
    members: (Array.isArray(c && c.members) ? c.members : []).filter((m) => /^p\d{1,2}$/.test(m)),
  }));
  const files = {};
  for (const [k, v] of Object.entries(h.files && typeof h.files === 'object' ? h.files : {}).slice(0, 8)) files[str(k, 16)] = str(v, 16);
  return {
    id: str(h.id, 64).replace(/[^A-Za-z0-9_-]/g, '') || `file${Date.now().toString(36)}`,
    startedAt: num(h.startedAt, 8.64e15), ticks: num(h.ticks, MAX_TICKS), build: str(h.build, 64), files,
    gameplay: num(h.gameplay, 1e6) || 1, // (recordings from before this was written down are 1)
    district: str(h.district, 64), label: str(h.label, 80), mode: ['roam', 'wars', 'ffa', 'teamffa', 'points', 'tag'].includes(h.mode) ? h.mode : 'roam',
    pacing: ghost ? h.pacing : 'lockstep', players, crews, mySlot: num(h.mySlot, players.length - 1),
    lighting: h.lighting === 'dusk' ? 'dusk' : 'noon', police: !!h.police, friendlyFire: !!h.friendlyFire,
    minutes: num(h.minutes, 60), killLimit: num(h.killLimit, 999), pointsTarget: num(h.pointsTarget, 1e8),
    test: !!h.test, combat: h.pacing === 'solid' && !!h.combat,
  };
}

/**
 * Reads a recording: {header, ticks, inputs (6 per tick), players, left, puppets and ghosts (rows per
 * tick, the first before tick 0), sync (Map), chat}. Throws with what is wrong with it.
 */
export async function readReplay(blob) {
  try {
    const bytes = new Uint8Array(await blob.arrayBuffer());
    if (bytes.length < 13 || new TextDecoder().decode(bytes.subarray(0, MAGIC.length)) !== MAGIC) throw new Error('it is not a GTA2 Web replay file');
    if (bytes[MAGIC.length] < 1 || bytes[MAGIC.length] > VERSION) throw new Error('it was made by a newer version of this site');
    const view = new DataView(bytes.buffer);
    const headLength = view.getUint32(MAGIC.length + 1, true);
    const headAt = MAGIC.length + 5;
    if (headLength > 65536 || headAt + headLength >= bytes.length) throw new Error('its description is damaged');
    const header = cleanHeader(JSON.parse(new TextDecoder().decode(bytes.subarray(headAt, headAt + headLength))));
    const body = await gunzipLimited(bytes.subarray(headAt + headLength));
    const length = new DataView(body.buffer).getUint32(0, true);
    if (4 + length > body.length) throw new Error('it ends too early');
    const extra = JSON.parse(new TextDecoder().decode(body.subarray(4 + length)) || '{}');
    return { header, ...readTicks(body.subarray(4, 4 + length)), ...readExtra(extra) };
  } catch (err) {
    throw new Error(`This replay cannot be played: ${String(err.message || err).replace(/\.+$/, '')}.`);
  }
}

function readExtra(extra) {
  const list = (v) => (Array.isArray(v) ? v.filter(Array.isArray) : []);
  return {
    sync: new Map(list(extra.sync).map(([t, h]) => [Number(t), String(h)])),
    chat: list(extra.chat).map(([t, slot, text]) => ({ t: Number(t) || 0, slot: Number(slot) || 0, text: String(text).slice(0, 160) })),
  };
}

function readTicks(bytes) {
  const r = new ByteReader(bytes);
  const puppetRows = new RowCoder(PUPPET_FIELDS);
  const ghostRows = new RowCoder(GHOST_FIELDS);
  const puppets = [];
  const ghosts = [];
  const combat = [];
  const inputs = []; // a Uint32Array per tick that changes any, else the last one again
  const players = [];
  const left = [];
  let now = new Uint32Array(MAX_SLOTS);
  let mask = 0;
  const rows = (coder) => Array.from({ length: r.varint() }, () => coder.read(r));
  for (let first = true; !r.done; first = false) {
    const flags = r.byte();
    if (flags & FL_RUN) {
      const n = r.varint();
      if (inputs.length + n > MAX_TICKS) throw new Error('it is too long');
      for (let i = 0; i < n; i++) { inputs.push(now); players.push(mask); left.push(0); }
      continue;
    }
    if (flags & FL_INPUTS) {
      now = now.slice();
      const changed = r.byte();
      for (let i = 0; i < MAX_SLOTS; i++) if (changed & (1 << i)) now[i] = (now[i] ^ r.varint()) >>> 0;
    }
    if (flags & FL_PLAYERS) mask = r.byte() & 0x3f;
    const gone = flags & FL_LEFT ? r.byte() & 0x3f : 0;
    const at = first ? 0 : inputs.length + 1; // (the first record: before tick 0)
    if (flags & FL_PUPPETS) puppets[at] = rows(puppetRows);
    if (flags & FL_GHOSTS) ghosts[at] = rows(ghostRows);
    if (flags & FL_COMBAT) combat[at] = Array.from({ length: r.varint() }, () => [r.byte(), Array.from({ length: COMBAT_FIELDS }, () => r.zigzag())]);
    if (first) continue;
    if (inputs.length >= MAX_TICKS) throw new Error('it is too long');
    inputs.push(now);
    players.push(mask);
    left.push(gone);
  }
  return { ticks: inputs.length, inputs, players, left, puppets, ghosts, combat };
}

// ------------------------------------------------------------------ recording
/** Records a match while it is played (Module.gta2Recorder: the core calls tick() and puppets()). */
export class MatchRecorder {
  /**
   * @param {object} o
   * @param {object} o.Module the game
   * @param {object} o.coop the match (shell.js: the lobby's match, with its lobby)
   * @param {string} o.label the map's name
   * @param {object} o.files fingerprints of the map's files
   */
  constructor({ Module, coop, label, files }) {
    this.M = Module;
    this.coop = coop;
    this.history = Module.cwrap('gta2_dev_sync_history', 'number', []);
    this.label = label;
    this.files = files;
    this.startedAt = Date.now();
    this.ticks = 0;
    this.out = new ByteWriter();
    this.run = 0; // ticks with nothing new, not written yet
    this.lastInputs = new Uint32Array(MAX_SLOTS);
    this.lastPlayers = 0;
    this.puppetRows = new RowCoder(PUPPET_FIELDS);
    this.ghostRows = new RowCoder(GHOST_FIELDS);
    this.lastPuppets = new Int32Array(PUPPETS * PUPPET_FIELDS);
    this.cur = { first: true, inputs: null, players: 0, left: 0, puppets: [], ghosts: [], combat: [] };
    this.sync = [];
    this.chat = [];
    this.done = false;
    this.build = ''; // the game's version (shell.js sets it once known)
    this.timer = setInterval(() => this.save(), SAVE_EVERY_MS);
  }

  /** The core: a tick's inputs are in. players: a bit per slot in the match, left: who goes now. */
  tick(inputs, players, left) {
    if (this.done) return;
    if (this.ticks >= MAX_TICKS) { this.finish(); return; }
    this.flush();
    this.cur = { first: false, inputs: inputs.slice(0, MAX_SLOTS), players: players & 0x3f, left: left & 0x3f, puppets: [], ghosts: [], combat: [] };
    if (this.ticks && this.ticks % SYNC_EVERY === 0) {
      const h = checksum(this.M, this.history, this.ticks);
      if (h) this.sync.push([this.ticks, h]);
    }
    this.ticks++;
  }

  /** The core, contact races: where the stand-ins are put after this tick. */
  puppets(v) {
    if (this.done) return;
    for (let slot = 0; slot < PUPPETS; slot++) {
      const row = v.subarray(slot * PUPPET_FIELDS, (slot + 1) * PUPPET_FIELDS);
      const last = this.lastPuppets.subarray(slot * PUPPET_FIELDS, (slot + 1) * PUPPET_FIELDS);
      if (row.every((x, i) => x === last[i])) continue;
      last.set(row);
      this.cur.puppets.push([slot, row.slice()]);
    }
  }

  /** The core, contact races: what another player did, taking effect with this tick. */
  combat(slot, v) {
    if (!this.done && this.cur) this.cur.combat.push([slot, v.slice()]);
  }

  /** Ghost races: a state another player sent. */
  ghost(slot, g) {
    if (this.done || slot < 0 || slot >= MAX_PLAYERS || !Array.isArray(g) || g.length !== GHOST_FIELDS || !g.every(Number.isInteger)) return;
    this.cur.ghosts.push([slot, g]);
  }

  /** A chat message (this player's too). */
  message(slot, text) {
    if (!this.done && this.chat.length < 2000) this.chat.push([this.ticks, slot, String(text).slice(0, 160)]);
  }

  /** Writes the tick in progress. */
  flush() {
    const c = this.cur;
    if (!c) return;
    this.cur = null;
    let changed = 0;
    if (c.inputs) for (let i = 0; i < MAX_SLOTS; i++) if (c.inputs[i] !== this.lastInputs[i]) changed |= 1 << i;
    const flags = (changed ? FL_INPUTS : 0) | (c.inputs && c.players !== this.lastPlayers ? FL_PLAYERS : 0) | (c.left ? FL_LEFT : 0) |
      (c.puppets.length ? FL_PUPPETS : 0) | (c.ghosts.length ? FL_GHOSTS : 0) | (c.combat.length ? FL_COMBAT : 0);
    if (!flags && !c.first) { this.run++; return; }
    this.writeRun(this.out);
    this.run = 0;
    const out = this.out;
    out.byte(flags);
    if (flags & FL_INPUTS) {
      out.byte(changed);
      for (let i = 0; i < MAX_SLOTS; i++) {
        if (!(changed & (1 << i))) continue;
        out.varint(c.inputs[i] ^ this.lastInputs[i]);
        this.lastInputs[i] = c.inputs[i];
      }
    }
    if (flags & FL_PLAYERS) { out.byte(c.players); this.lastPlayers = c.players; }
    if (flags & FL_LEFT) out.byte(c.left);
    if (flags & FL_PUPPETS) { out.varint(c.puppets.length); for (const [slot, row] of c.puppets) this.puppetRows.write(out, slot, row); }
    if (flags & FL_GHOSTS) { out.varint(c.ghosts.length); for (const [slot, row] of c.ghosts) this.ghostRows.write(out, slot, row); }
    if (flags & FL_COMBAT) { out.varint(c.combat.length); for (const [slot, v] of c.combat) { out.byte(slot); for (const x of v) out.zigzag(x); } }
  }

  writeRun(out) {
    if (!this.run) return;
    out.byte(FL_RUN);
    out.varint(this.run);
  }

  header() {
    const c = this.coop;
    const list = c.pacing === 'ghost' || c.pacing === 'solid' ? c.lobby.players : c.players; // (a race can be joined under way)
    const ids = list.map((p) => p.id);
    return {
      id: String(c.id || this.startedAt.toString(36)).replace(/[^A-Za-z0-9_-]/g, '').slice(0, 60), startedAt: this.startedAt, ticks: this.written(),
      build: this.build, gameplay: GAMEPLAY, files: this.files, district: c.district, label: this.label, mode: c.mode || 'roam', pacing: c.pacing || 'lockstep',
      // (not the players' connection ids)
      players: list.map((p, i) => ({ id: `p${i}`, name: p.name })), mySlot: c.mySlot,
      crews: (c.crews || []).map((w) => ({ name: w.name, gang: w.gang, side: w.side, colour: w.colour, members: w.members.map((m) => `p${ids.indexOf(m)}`) })),
      lighting: c.lobby.settings.lighting === 'dusk' ? 'dusk' : 'noon', police: !!c.police, friendlyFire: !!c.friendlyFire,
      minutes: c.minutes || 0, killLimit: c.killLimit || 0, pointsTarget: c.pointsTarget || 0,
      test: !!c.lobby.solo, // a map test (played alone)
      combat: !!c.combat,
    };
  }

  /** Ticks already in the file (not the one in progress). */
  written() { return Math.max(0, this.ticks - (this.cur ? 1 : 0)); }

  /** The recording so far, as a file. */
  file() {
    const tail = new ByteWriter();
    this.writeRun(tail);
    const header = this.header();
    return packReplay(header, concat([this.out.bytes(), tail.bytes()]), { sync: this.sync, chat: this.chat }).then((file) => ({ header, file }));
  }

  /** Saves the recording so far in this browser (one save at a time; the last one wins). */
  save() {
    if (this.written() < MIN_TICKS) return Promise.resolve(null);
    const before = this.saving || Promise.resolve();
    this.saving = before.then(async () => {
      const { header, file } = await this.file();
      await write((store) => store.put({ id: header.id, header, file, opened: false }));
      await trim();
      return header.id;
    }).catch((err) => { console.warn('the replay could not be saved:', err); return null; });
    return this.saving;
  }

  /** The match is over: the last tick and the final save. Resolves with the recording's id, or null. */
  finish() {
    if (!this.done) {
      this.flush();
      this.done = true;
      clearInterval(this.timer);
      this.final = this.save();
    }
    return this.final;
  }
}

// ------------------------------------------------------------------ playing back
/** Stands in for the room (net.js CoopLobby) while a replay plays: nobody is there. */
export class ReplayLobby {
  constructor(header) {
    this.players = header.players;
    this.mySlot = header.mySlot;
    this.settings = { lighting: header.lighting };
    this.host = false;
    this.code = '';
    this.started = true;
    this.ready = true;
    this.gone = new Set();
    this.t = { id: `p${header.mySlot}` };
    for (const name of ['onGameMessage', 'onPlayerLeft', 'onWaypoint', 'onSync', 'onChat', 'onGhost', 'onCombat', 'onBundle', 'onLag', 'onClockLost']) this[name] = () => {};
  }

  gameReady() {}
  allLoaded() { return Promise.resolve(); }
  leaveMatch() {}
  sendGame() {}
  shareGhost() {}
  shareCombat() {}
  shareSync() {}
  shareWaypoint() {}
  sendChat() {}
}

const KEY_EVERY = 900;           // ticks between snapshots (30 s)
const KEYS_MAX_BYTES = 400 << 20; // past this every other one goes
const PAGE = 4096;
const SEEK_BUDGET_MS = 30;       // unseen ticks per frame while seeking
export const SPEEDS = [0.25, 0.5, 1, 2, 4, 8];

// Settings the player can change while watching (shell.js, controls.js): done again after going back
// to a snapshot from before. (Rollback's journal also has the keys, which a replay does not use.)
const NOT_SETTINGS = new Set(['gta2_port_key', 'gta2_port_release_all_keys', 'gta2_port_mouse_move', 'gta2_port_mouse_button', 'gta2_port_set_paused']);

export class ReplayPlayer {
  /**
   * @param {object} M the game module
   * @param {object} journal from installJournal (rollback.js)
   * @param {object} replay from readReplay
   */
  constructor(M, journal, replay) {
    this.M = M;
    this.journal = journal;
    this.replay = replay;
    this.ghostRace = replay.header.pacing === 'ghost' || replay.header.pacing === 'solid';
    this.state = M.cwrap('gta2_port_rb_state', 'number', []);
    this.tickFn = M.cwrap('gta2_port_replay_tick', 'number', ['number', 'number', 'number', 'number']);
    this.inputsFn = M.cwrap('gta2_port_replay_inputs', 'number', []);
    this.viewFn = M.cwrap('gta2_port_replay_view', 'number', ['number']);
    this.dueFn = M.cwrap('gta2_port_rb_due', null, ['number']);
    this.history = M.cwrap('gta2_dev_sync_history', 'number', []);
    this.puppetFn = M.cwrap('gta2_port_puppet_set', null, Array(13).fill('number'));
    if (replay.header.combat) {
      this.eventBuffer = M.cwrap('gta2_port_combat_buffer', 'number', []);
      this.eventFn = M.cwrap('gta2_port_combat_event', 'number', ['number']);
    }
    this.t = 0;          // ticks played
    this.view = this.ghostRace ? 0 : replay.header.mySlot; // the core's slot of the player watched
    this.speed = 1;
    this.paused = false;
    this.started = false;
    this.ended = false;  // the game itself ended (or could not go on) before the recording did
    this.seekTo = -1;
    this.drift = null;   // the first tick that did not match
    this.checked = 0;
    this.keys = [];      // {t, clock, end, pages, data, bytes}
    this.keyBytes = 0;
    this.base = null;
    this.settings = new Map();
    this.chatAt = 0;
    this.clockPtr = M._malloc(8);
    this.onChange = () => {};  // position, pause, speed, view, seeking
    this.onView = () => {};    // (slot)
    this.onChat = () => {};    // (slot, text)
    this.onGhost = () => {};   // (slot, g)
    this.onCombat = () => {};  // (slot, event)
    this.onGhostReset = () => {};
    this.onQuiet = () => {};   // (quiet) no sound: paused or seeking
    for (const row of replay.puppets[0] || []) this.placePuppet(row); // before the first tick
  }

  get ticks() { return this.replay.ticks; }
  get atEnd() { return this.ended || this.t >= this.ticks; }
  get seeking() { return this.seekTo >= 0; }

  /** Replay time in ms, between ticks too (it stands still while paused). */
  now() {
    const between = this.paused || this.atEnd || this.seeking || !this.nextDue ? 0
      : Math.max(0, Math.min(1, 1 - (this.nextDue - performance.now()) * this.speed / TICK_MS));
    return (this.t + between) * TICK_MS;
  }

  placePuppet([slot, ...v]) { this.puppetFn(slot, ...v); }

  /** Called before each slice of the core's loop (Module.gta2Rollback, main_web.cpp). */
  frame() {
    const s = this.state() >> 2;
    if (!this.M.HEAP32[s]) return; // not yet in the match
    const now = performance.now();
    if (!this.started) this.begin(now);
    if (this.seeking) { this.seekStep(now); return; }
    if (this.paused || this.atEnd) { this.dueFn(0); this.nextDue = 0; return; }
    if (!this.nextDue || now - this.nextDue > 250) this.nextDue = now; // started, or the page was held up
    let due = 0;
    while (now >= this.nextDue && due < 16) { due++; this.nextDue += TICK_MS / this.speed; }
    this.dueFn(Math.max(0, (this.nextDue - now) * this.speed));
    for (let i = 0; i < due && !this.atEnd; i++) this.play(i === due - 1 || this.t === this.ticks - 1, false);
    if (due) this.onChange();
    if (this.atEnd) this.onQuiet(true);
  }

  begin(now) {
    this.started = true;
    this.M.ccall('gta2_port_map_state', 'number', [], []); // (as in rollback.js: settled before the first snapshot)
    this.journal.calls = [];
    this.journal.on = true;
    this.saveKey();
    this.nextDue = now;
    this.onView(this.view);
    this.onChange();
  }

  /** One tick of the recording. */
  play(show, silent) {
    const { M, replay, t } = this;
    const left = replay.left[t];
    if (left & (1 << this.view)) this.leaveView(replay.players[t] & ~left); // the player watched is leaving
    M.HEAP32.set(replay.inputs[t], this.inputsFn() >> 2);
    for (const row of replay.puppets[t + 1] || []) this.placePuppet(row);
    const events = (this.eventFn && replay.combat[t + 1]) || [];
    for (const [slot, v] of events) {
      M.HEAP32.set(v, this.eventBuffer() >> 2);
      this.eventFn(slot);
    }
    const r = this.tickFn(replay.players[t], left, show ? 1 : 0, silent ? 1 : 0);
    if (r < 0) { this.ended = true; this.note(t); return; }
    this.t++;
    if (!silent) {
      for (const [slot, ...g] of replay.ghosts[t + 1] || []) this.onGhost(slot, g);
      for (const [slot, v] of events) this.onCombat(slot, v);
      while (this.chatAt < replay.chat.length && replay.chat[this.chatAt].t <= this.t) {
        const c = replay.chat[this.chatAt++];
        if (c.t === this.t) this.onChat(c.slot, c.text);
      }
    }
    if (this.t % SYNC_EVERY === 0) {
      const want = replay.sync.get(this.t);
      const got = want && checksum(M, this.history, this.t);
      if (got) {
        this.checked++;
        if (got !== want) {
          if (!this.drift) console.warn(`replay: differs from the recording at tick ${this.t}: ${got}, recorded ${want}`);
          this.note(this.t);
        }
      }
    }
    if (r === 1) { if (this.t < this.ticks) this.ended = true; return; }
    if (this.t % KEY_EVERY === 0 && !this.keys.some((k) => k.t === this.t)) this.saveKey();
  }

  note(tick) {
    if (this.drift !== null && this.drift <= tick) return;
    this.drift = tick;
    this.onChange();
  }

  /** The players who can be watched now (core slots). */
  viewable() {
    const mask = this.replay.players[Math.min(this.t, this.ticks - 1)] || 0;
    return this.ghostRace ? [0] : this.replay.header.players.map((_, i) => i).filter((i) => mask & (1 << i));
  }

  leaveView(mask) {
    for (let i = 0; i < MAX_SLOTS; i++) if (mask & (1 << i) && this.watch(i)) return;
  }

  /** Watches the match as another player. */
  watch(slot) {
    if (!this.viewFn(slot)) return false;
    this.view = slot;
    this.onView(slot);
    this.onChange();
    return true;
  }

  setPaused(paused) {
    if (!paused && this.atEnd) { this.seek(0); this.paused = false; this.onChange(); return; } // play again
    this.paused = paused;
    this.nextDue = 0;
    this.onQuiet(paused || this.seeking);
    this.onChange();
  }

  setSpeed(speed) {
    this.speed = speed;
    this.nextDue = 0;
    this.onChange();
  }

  /** Goes to a tick (from there on it plays, or stays paused). */
  seek(tick) {
    this.seekTo = Math.max(0, Math.min(this.ticks, Math.round(tick)));
    this.onQuiet(true);
    this.onChange();
  }

  seekStep(now) {
    const target = this.seekTo;
    // back, or a snapshot past where we are: from the nearest one
    const key = this.keys.filter((k) => k.t <= target).pop();
    if (key && (target < this.t || key.t > this.t || (this.ended && target !== this.t))) this.restore(key);
    this.dueFn(0);
    while (this.t < target && !this.ended && performance.now() - now < SEEK_BUDGET_MS) this.play(this.t === target - 1, true);
    if (this.t < target && !this.ended && this.seekTo === target) { this.onChange(); return; } // more next frame
    if (this.seekTo !== target) return; // moved on while this one was under way
    this.seekTo = -1;
    this.nextDue = 0;
    this.chatAt = this.replay.chat.findIndex((c) => c.t > this.t);
    if (this.chatAt < 0) this.chatAt = this.replay.chat.length;
    if (this.ghostRace) {
      // the others' states from the last few seconds, as if they had just come in
      this.onGhostReset();
      const t = this.t;
      for (let i = Math.max(0, t - 90); i <= t; i++) {
        this.t = i;
        for (const [slot, ...g] of this.replay.ghosts[i] || []) this.onGhost(slot, g, true);
      }
      this.t = t;
    }
    this.onQuiet(this.paused || this.atEnd);
    this.onChange();
  }

  // ---------------------------------------------------------------- snapshots
  /** The memory a snapshot holds: [0, stack low) and [stack high, heap end), as in rollback.js. */
  ranges() {
    const s = this.state() >> 2;
    const v = this.M.HEAP32;
    return { lo: v[s + 5] >>> 0, hi: v[s + 6] >>> 0, end: v[s + 7] >>> 0 };
  }

  saveKey() {
    const M = this.M;
    const clockPtr = this.clockPtr;
    M.ccall('gta2_port_savestate_prepare', 'number', ['number'], [clockPtr]); // (where the streams are, and the clock)
    const clock = M.HEAPF64[clockPtr >> 3];
    const { lo, hi, end } = this.ranges();
    const key = { t: this.t, clock, end, pages: [], data: null, bytes: 0 };
    if (!this.base) {
      this.lo = lo;
      this.hi = hi;
      this.base = M.HEAPU8.slice(0, end);
      this.baseEnd = end;
    } else {
      const heap = M.HEAP32;
      const base = new Int32Array(this.base.buffer, 0, this.baseEnd >> 2);
      const words = PAGE >> 2;
      for (let p = 0; p * PAGE < end; p++) {
        if ((p + 1) * PAGE > lo && p * PAGE < hi) continue; // the stack (its ends fall on pages: see below)
        const at = p * words;
        let same = (p + 1) * PAGE <= this.baseEnd;
        for (let i = 0; same && i < words; i++) same = heap[at + i] === base[at + i];
        if (!same) key.pages.push(p);
      }
      key.data = new Uint8Array(key.pages.length * PAGE);
      key.pages.forEach((p, i) => key.data.set(M.HEAPU8.subarray(p * PAGE, Math.min((p + 1) * PAGE, M.HEAPU8.length)), i * PAGE));
      key.bytes = key.data.length;
      // the odd bytes around the stack, when its ends are not on a page
      key.below = M.HEAPU8.slice(lo & ~(PAGE - 1), lo);
      key.above = M.HEAPU8.slice(hi, Math.min(end, (hi + PAGE - 1) & ~(PAGE - 1)));
    }
    this.keys.push(key);
    this.keys.sort((a, b) => a.t - b.t);
    this.keyBytes += key.bytes;
    if (this.keyBytes > KEYS_MAX_BYTES) {
      this.keys = this.keys.filter((k, i) => i === 0 || i % 2 === 0);
      this.keyBytes = this.keys.reduce((n, k) => n + k.bytes, 0);
    }
  }

  restore(key) {
    const M = this.M;
    const { lo, hi } = this;
    const now = this.ranges();
    if (now.lo !== lo || now.hi !== hi) throw new Error('replay: the stack moved');
    // what was set since (kept, whatever the snapshot's age)
    for (const [name, sig, args] of this.journal.calls) {
      if (!NOT_SETTINGS.has(name)) this.settings.set(name.startsWith('gta2_port_reg_') ? `${name}:${args[0]}:${args[1]}` : name, [name, sig, args]);
    }
    this.journal.calls = [];
    const heap = M.HEAPU8;
    heap.set(this.base.subarray(0, lo), 0);
    heap.set(this.base.subarray(hi, this.baseEnd), hi);
    key.pages.forEach((p, i) => {
      const to = p * PAGE;
      heap.set(key.data.subarray(i * PAGE, i * PAGE + Math.min(PAGE, heap.length - to)), to);
    });
    if (key.below) heap.set(key.below, lo & ~(PAGE - 1));
    if (key.above) heap.set(key.above, hi);
    const high = Math.max(now.end, this.baseEnd);
    if (high > key.end) heap.fill(0, key.end, high); // above the heap's end: unused, as the allocator expects
    M.ccall('gta2_port_savestate_restored', null, ['number'], [key.clock]);
    this.t = key.t;
    this.ended = false;
    this.journal.replaying = true;
    try {
      for (const [name, sig, args] of this.settings.values()) M.ccall(name, null, [...sig].map((c) => (c === 's' ? 'string' : 'number')), args);
    } finally {
      this.journal.replaying = false;
    }
    const mask = this.replay.players[Math.min(this.t, this.ticks - 1)] || 0;
    if (!this.ghostRace && mask & (1 << this.view)) this.viewFn(this.view);
  }
}

// ------------------------------------------------------------------ controls
const clockText = (ticks) => {
  const s = Math.floor(ticks / 30);
  const two = (n) => String(n).padStart(2, '0');
  return s >= 3600 ? `${Math.floor(s / 3600)}:${two(Math.floor(s / 60) % 60)}:${two(s % 60)}` : `${Math.floor(s / 60)}:${two(s % 60)}`;
};
export const replayLength = clockText;

/** The bar under the game while a replay plays, and its keys. */
export class ReplayBar {
  /**
   * @param {object} o
   * @param {ReplayPlayer} o.player
   * @param {(slot: number) => string} o.name a player's name
   * @param {() => void} o.onExit back to the lobby
   */
  constructor({ player, name, onExit }) {
    this.player = player;
    this.name = name;
    this.onExit = onExit;
    const el = (tag, props = {}) => Object.assign(document.createElement(tag), props);
    this.root = el('div', { id: 'replay-bar' });
    this.playButton = el('button', { type: 'button' });
    this.time = el('span', { className: 'time' });
    this.range = el('input', { type: 'range', min: '0', max: String(player.ticks), step: '1', title: 'Left and right arrow: 5 seconds (Shift: 30)' });
    this.range.setAttribute('aria-label', 'Position');
    this.total = el('span', { className: 'time', textContent: clockText(player.ticks) });
    this.speed = el('select', { title: 'Speed (up and down arrow)' });
    this.speed.setAttribute('aria-label', 'Speed');
    this.speed.append(...SPEEDS.map((v) => el('option', { value: String(v), textContent: `${v}×` })));
    this.who = el('select', { title: 'Whose game to watch (Tab: the next player, or their number)' });
    this.who.setAttribute('aria-label', 'Player to watch');
    const exit = el('button', { type: 'button', textContent: 'Exit' });
    this.note = el('p', { id: 'replay-note', hidden: true });
    this.root.append(this.playButton, this.time, this.range, this.total, this.speed, this.who, exit);
    document.body.append(this.root, this.note);
    this.playButton.addEventListener('click', () => this.player.setPaused(!this.player.paused && !this.player.atEnd));
    this.range.addEventListener('input', () => { this.dragging = true; this.time.textContent = clockText(Number(this.range.value)); });
    this.range.addEventListener('change', () => { this.dragging = false; this.player.seek(Number(this.range.value)); });
    this.speed.addEventListener('change', () => this.player.setSpeed(Number(this.speed.value)));
    this.who.addEventListener('change', () => this.player.watch(Number(this.who.value)));
    exit.addEventListener('click', () => this.onExit());
    // the game's keys stay with the game (the arrows on the slider and lists would act twice)
    for (const c of [this.playButton, this.range, this.speed, this.who]) c.addEventListener('change', () => c.blur());
    this.playButton.addEventListener('pointerup', () => setTimeout(() => this.playButton.blur(), 0));
    player.onChange = () => this.update();
    this.update();
  }

  update() {
    const p = this.player;
    this.root.classList.toggle('still', p.paused || p.atEnd); // (it stays on screen then)
    const text = p.seeking ? '…' : p.atEnd ? '↻' : p.paused ? '▶' : '⏸';
    if (this.playButton.textContent !== text) {
      this.playButton.textContent = text;
      this.playButton.title = p.atEnd ? 'Play again (Space)' : p.paused ? 'Play (Space)' : 'Pause (Space)';
      this.playButton.setAttribute('aria-label', this.playButton.title);
    }
    if (!this.dragging) {
      const at = p.seeking ? p.seekTo : p.t;
      this.range.value = String(at);
      this.time.textContent = clockText(at);
    }
    if (document.activeElement !== this.speed) this.speed.value = String(p.speed);
    const slots = p.viewable();
    const key = slots.join();
    if (key !== this.slots) {
      this.slots = key;
      this.who.replaceChildren(...slots.map((s) => Object.assign(document.createElement('option'), { value: String(s), textContent: this.name(s) })));
      this.who.hidden = slots.length < 2;
    }
    this.who.value = String(p.view);
    const note = p.drift !== null ? `From ${clockText(Math.max(0, p.drift - SYNC_EVERY))} on, this replay no longer plays out as it was recorded: ` +
      'the game or the map has changed since.' : '';
    this.note.textContent = note;
    this.note.hidden = !note;
  }

  /** Keys while watching. Returns true when the key is the replay's. */
  handleKey(e, down) {
    const p = this.player;
    const act = {
      Space: () => p.setPaused(!p.paused && !p.atEnd),
      ArrowLeft: () => p.seek((p.seeking ? p.seekTo : p.t) - (e.shiftKey ? 900 : 150)),
      ArrowRight: () => p.seek((p.seeking ? p.seekTo : p.t) + (e.shiftKey ? 900 : 150)),
      ArrowUp: () => p.setSpeed(SPEEDS[Math.min(SPEEDS.length - 1, SPEEDS.indexOf(p.speed) + 1)]),
      ArrowDown: () => p.setSpeed(SPEEDS[Math.max(0, SPEEDS.indexOf(p.speed) - 1)]),
      Home: () => p.seek(0),
      Period: () => { p.setPaused(true); p.seek(p.t + 1); },
      Comma: () => { p.setPaused(true); p.seek(p.t - 1); },
      Tab: () => {
        const slots = p.viewable();
        if (slots.length > 1) p.watch(slots[(slots.indexOf(p.view) + (e.shiftKey ? slots.length - 1 : 1)) % slots.length]);
      },
    };
    for (let i = 0; i < MAX_SLOTS; i++) act[`Digit${i + 1}`] = () => { if (p.viewable().includes(i)) p.watch(i); };
    const go = act[e.code];
    if (!go) return false;
    if (down && (!e.repeat || e.code.startsWith('Arrow') || e.code === 'Period' || e.code === 'Comma')) go();
    return true;
  }
}
